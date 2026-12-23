<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit;

use Cmd\Reports\Pmod\Enums\PmodActionType;
use Cmd\Reports\Pmod\Services\ForthPayPmodExecutionGateway;
use Cmd\Reports\Tests\TestCase;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Psr\Log\AbstractLogger;

/**
 * ForthPayPmodExecutionGateway::uploadContactDocument against faked Forth responses. The request
 * shape is the legacy bot's UploadFile (Docs/pmodLdr.md) and DebtPlete's DPP::uploadDebtDocument():
 * POST /contacts/{id}/documents/upload with a LIST of {file_content, file_url, file_name,
 * description, doc_type}. No host app bootstrap: memory cache holds the API key, all HTTP is fake.
 */
final class ForthDocumentUploadGatewayTest extends TestCase
{
    private ?Container $previous = null;
    /** @var list<array{string, string}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = Container::getInstance();
        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository([
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        ]));
        $container->instance('cache', new CacheManager($container));
        $container->instance(Factory::class, new Factory());
        $logged = &$this->logged;
        $container->instance('log', new class ($logged) extends AbstractLogger {
            public function __construct(private array &$sink) {}
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->sink[] = [(string) $level, (string) $message];
            }
        });
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        Cache::put('pmod_api_key_LDR', 'test-key', 60);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Container::setInstance($this->previous);
        Facade::setFacadeApplication($this->previous);
        parent::tearDown();
    }

    private function workItem(): \Cmd\Reports\Pmod\Data\PmodWorkItem
    {
        return $this->makeWorkItem([
            'tenantId'   => 'ldr',
            'contactId'  => '542851741',
            'actionType' => PmodActionType::ADD_BANK_ACCOUNT,
        ]);
    }

    public function test_posts_a_list_with_the_file_and_document_type_to_documents_upload(): void
    {
        Http::fake(['api.forthcrm.com/v1/contacts/542851741/documents/upload' => Http::response([
            'response' => ['id' => '9001'],
            'status' => ['code' => 200],
        ])]);

        $result = (new ForthPayPmodExecutionGateway())->uploadContactDocument(
            $this->workItem(), 'JVBERi0xLjcK', 'auth.pdf', 'Bank account authorization', '29',
        );

        self::assertSame(['id' => '9001'], $result);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.forthcrm.com/v1/contacts/542851741/documents/upload'
                && $request->hasHeader('Api-Key', 'test-key')
                && $request->data() === [[
                    'file_content' => 'JVBERi0xLjcK',
                    'file_url'     => '',
                    'file_name'    => 'auth.pdf',
                    'description'  => 'Bank account authorization',
                    'doc_type'     => '29',
                ]];
        });
    }

    public function test_an_error_in_status_code_is_a_failure_even_with_http_200(): void
    {
        Http::fake(['api.forthcrm.com/v1/contacts/*' => Http::response([
            'response' => [],
            'status' => ['code' => 400, 'message' => 'Invalid document type'],
        ])]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to upload contact document');

        (new ForthPayPmodExecutionGateway())->uploadContactDocument($this->workItem(), 'JVBERi0xLjcK', 'auth.pdf', 'x', '29');
    }

    public function test_an_http_error_is_a_failure(): void
    {
        Http::fake(['api.forthcrm.com/v1/contacts/*' => Http::response('Server Error', 500)]);

        try {
            (new ForthPayPmodExecutionGateway())->uploadContactDocument($this->workItem(), 'JVBERi0xLjcK', 'auth.pdf', 'x', '29');
            self::fail('Expected the upload to fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Failed to upload contact document', $exception->getMessage());
        }

        // The log names the failure but never carries the file content.
        self::assertContains(['error', 'PMOD: Failed to upload contact document'], $this->logged);
        foreach ($this->logged as [, $message]) {
            self::assertStringNotContainsString('JVBERi0xLjcK', $message);
        }
    }
}
