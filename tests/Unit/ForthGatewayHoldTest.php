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

/**
 * Reading a client's gateway hold and asking Forth to release it, against faked Forth Pay responses. The
 * hold fields are what GET /clients/{id} returned for the test clients on both accounts (2026-12-23).
 */
final class ForthGatewayHoldTest extends TestCase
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

    public function test_reads_the_hold_and_its_reason(): void
    {
        Http::fake(['api.forthpay.com/v1/clients/542851741' => Http::response([
            'response' => ['id' => 542851741, 'paused' => false, 'dpg_hold' => ['on_hold' => true, 'hold_reason' => 'Authorization Invalid', 'hold_notes' => null]],
        ])]);

        self::assertSame(
            ['on_hold' => true, 'reason' => 'Authorization Invalid'],
            (new ForthPayPmodExecutionGateway())->getGatewayHold($this->workItem()),
        );
    }

    public function test_reads_a_client_who_is_not_on_hold(): void
    {
        Http::fake(['api.forthpay.com/v1/clients/542851741' => Http::response([
            'response' => ['id' => 542851741, 'paused' => false, 'dpg_hold' => ['on_hold' => false, 'hold_reason' => null, 'hold_notes' => null]],
        ])]);

        self::assertSame(
            ['on_hold' => false, 'reason' => null],
            (new ForthPayPmodExecutionGateway())->getGatewayHold($this->workItem()),
        );
    }

    public function test_an_answer_without_the_hold_field_is_a_failure_not_no_hold(): void
    {
        Http::fake(['api.forthpay.com/v1/clients/*' => Http::response(['response' => ['id' => 542851741]])]);

        $this->expectExceptionMessage('Failed to read the gateway hold');

        (new ForthPayPmodExecutionGateway())->getGatewayHold($this->workItem());
    }

    public function test_requests_the_release_with_the_notes_and_the_reply_address_when_set(): void
    {
        Http::fake(['api.forthpay.com/v1/clients/542851741/request-release' => Http::response(['status' => ['code' => 200], 'response' => []])]);
        $gateway = new ForthPayPmodExecutionGateway();

        $gateway->requestHoldRelease($this->workItem(), 'Please release');
        config(['services.pmod.hold_release_reply_to' => 'team@example.com']);
        $gateway->requestHoldRelease($this->workItem(), 'Please release');

        $sent = Http::recorded()->map(static fn (array $pair): array => [$pair[0]->method(), $pair[0]->data()])->all();
        self::assertSame([
            ['POST', ['notes' => 'Please release']],
            ['POST', ['reply_to_email' => 'team@example.com', 'notes' => 'Please release']],
        ], $sent);
    }

    public function test_a_refusal_is_a_failure_even_with_http_200(): void
    {
        foreach ([200, 400] as $http) {
            Http::swap(new Factory());
            Http::fake(['api.forthpay.com/*' => Http::response(['status' => ['code' => 400, 'message' => 'Not approved']], $http)]);

            try {
                (new ForthPayPmodExecutionGateway())->requestHoldRelease($this->workItem(), 'Please release');
                self::fail('Expected the request to fail.');
            } catch (\RuntimeException $exception) {
                self::assertSame('Failed to request the gateway hold release', $exception->getMessage());
            }
        }
    }

    public function test_a_dry_run_sends_nothing(): void
    {
        Http::fake();

        (new ForthPayPmodExecutionGateway())->requestHoldRelease($this->makeWorkItem(['tenantId' => 'ldr', 'dryRun' => true]), 'x');

        Http::assertNothingSent();
    }
}
