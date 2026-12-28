<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit;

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
 * ForthPayPmodExecutionGateway::getContactTasks / createTask against faked Forth responses.
 * No host app bootstrap: memory cache holds the API key, all HTTP is fake.
 * Response shapes copy live GET responses (2026-12-01): {response: {results, count}, status: {code}}.
 */
final class ForthTaskGatewayTest extends TestCase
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

    public function test_lists_a_contacts_tasks_from_response_results(): void
    {
        Http::fake(['api.forthcrm.com/v1/contacts/123/tasks' => Http::response([
            'response' => ['results' => [['id' => '1', 'defined_task' => '46350'], ['id' => '2', 'defined_task' => '0']], 'count' => '2'],
            'status' => ['code' => 200],
        ])]);

        $list = (new ForthPayPmodExecutionGateway())->getContactTasks('ldr', '123');

        self::assertSame(['1', '2'], array_column($list['tasks'], 'id'));
        self::assertSame(2, $list['total']);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->hasHeader('Api-Key', 'test-key'));
        self::assertSame([], $this->logged);
    }

    public function test_a_failed_or_odd_list_is_null_not_empty(): void
    {
        Http::fakeSequence('api.forthcrm.com/v1/contacts/*')
            ->push(['status' => ['code' => 500]], 500)
            ->push(['response' => ['something' => 'else'], 'status' => ['code' => 200]]);
        $gateway = new ForthPayPmodExecutionGateway();

        self::assertNull($gateway->getContactTasks('ldr', '123'));
        self::assertNull($gateway->getContactTasks('ldr', '123'));
    }

    public function test_a_cut_off_list_reports_the_real_total(): void
    {
        // Live 2026-12-01: a contact with 152 tasks -> 100 results (the oldest), count "152".
        $results = array_map(fn (int $i) => ['id' => (string) (51567877 + $i)], range(0, 99));
        Http::fake(['api.forthcrm.com/*' => Http::response([
            'response' => ['results' => $results, 'count' => '152'],
            'status' => ['code' => 200],
        ])]);

        $list = (new ForthPayPmodExecutionGateway())->getContactTasks('ldr', '123');

        self::assertCount(100, $list['tasks']);
        self::assertSame(152, $list['total']);
    }

    public function test_a_missing_count_falls_back_to_the_list_size(): void
    {
        Http::fake(['api.forthcrm.com/*' => Http::response([
            'response' => ['results' => [['id' => '1']]],
            'status' => ['code' => 200],
        ])]);

        self::assertSame(1, (new ForthPayPmodExecutionGateway())->getContactTasks('ldr', '123')['total']);
    }

    public function test_reads_one_task_and_answers_null_when_it_is_gone(): void
    {
        Http::fakeSequence('api.forthcrm.com/v1/tasks/75312798')
            ->push(['response' => ['object' => 'task', 'id' => '75312798', 'task_completed' => '1'], 'status' => ['code' => 200]])
            ->push(['status' => ['code' => 404]], 404)
            ->push(['response' => ['id' => '5'], 'status' => ['code' => 200]]);
        $gateway = new ForthPayPmodExecutionGateway();

        self::assertSame('1', $gateway->getTask('ldr', '75312798')['task_completed']);
        self::assertNull($gateway->getTask('ldr', '75312798'));
        self::assertNull($gateway->getTask('ldr', '75312798'), 'another task is never taken for this one');
    }

    public function test_create_posts_the_payload_and_returns_the_new_id(): void
    {
        Http::fake(['api.forthcrm.com/v1/tasks' => Http::response([
            'response' => ['object' => 'task', 'id' => '80000001'],
            'status' => ['code' => 200],
        ])]);
        $payload = ['contact_id' => 123, 'defined_task' => 51234, 'assigned_to' => ['object' => 'team', 'id' => 26913], 'team_id' => 26913];

        self::assertSame('80000001', (new ForthPayPmodExecutionGateway())->createTask('ldr', $payload));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data() === $payload);
    }

    public function test_create_fails_closed_on_errors_and_missing_ids(): void
    {
        Http::fakeSequence('api.forthcrm.com/v1/tasks')
            ->push(['status' => ['code' => 422, 'message' => 'bad']], 422)
            ->push(['response' => ['id' => '9'], 'status' => ['code' => 400]])
            ->push(['response' => ['object' => 'task'], 'status' => ['code' => 200]]);
        $gateway = new ForthPayPmodExecutionGateway();

        self::assertNull($gateway->createTask('ldr', ['contact_id' => 1]));
        self::assertNull($gateway->createTask('ldr', ['contact_id' => 1]));
        self::assertNull($gateway->createTask('ldr', ['contact_id' => 1]));
        self::assertCount(3, array_filter($this->logged, fn ($l) => $l === ['error', 'Forth tasks: create rejected']));
    }
}
