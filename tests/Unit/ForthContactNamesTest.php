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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Psr\Log\AbstractLogger;

/** The names an account holder is checked against, from faked Forth contacts. */
final class ForthContactNamesTest extends TestCase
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

    public function test_reads_the_client_and_the_co_applicant(): void
    {
        Http::fake([
            'api.forthcrm.com/v1/contacts/542851741' => Http::response(['response' => ['id' => 542851741, 'first_name' => 'John', 'last_name' => 'Doe', 'linked_coapp' => ['id' => 77]]]),
            'api.forthcrm.com/v1/contacts/77' => Http::response(['response' => ['id' => 77, 'first_name' => 'Jane', 'last_name' => 'Roe']]),
        ]);

        self::assertSame([
            ['first_name' => 'John', 'last_name' => 'Doe'],
            ['first_name' => 'Jane', 'last_name' => 'Roe'],
        ], (new ForthPayPmodExecutionGateway())->getContactNames($this->workItem()));
    }

    public function test_reads_only_the_client_when_there_is_no_co_applicant(): void
    {
        foreach ([null, [], ['id' => null], ['id' => 0]] as $linked) {
            Http::fake(['api.forthcrm.com/v1/contacts/542851741' => Http::response(['response' => ['first_name' => 'John', 'last_name' => 'Doe', 'linked_coapp' => $linked]])]);

            self::assertCount(1, (new ForthPayPmodExecutionGateway())->getContactNames($this->workItem()));
        }
    }

    public function test_an_unreadable_co_applicant_still_leaves_the_client(): void
    {
        Http::fake([
            'api.forthcrm.com/v1/contacts/542851741' => Http::response(['response' => ['first_name' => 'John', 'last_name' => 'Doe', 'linked_coapp' => ['id' => 77]]]),
            'api.forthcrm.com/v1/contacts/77' => Http::response([], 404),
        ]);

        self::assertSame([['first_name' => 'John', 'last_name' => 'Doe']], (new ForthPayPmodExecutionGateway())->getContactNames($this->workItem()));
        self::assertSame([['error', 'PMOD: Failed to read a contact']], $this->logged);
    }

    public function test_an_unreadable_client_is_an_error(): void
    {
        Http::fake(['api.forthcrm.com/v1/contacts/542851741' => Http::response(['error' => 'x'], 403)]);

        $this->expectExceptionMessage("Failed to read the client's name");

        (new ForthPayPmodExecutionGateway())->getContactNames($this->workItem());
    }
}
