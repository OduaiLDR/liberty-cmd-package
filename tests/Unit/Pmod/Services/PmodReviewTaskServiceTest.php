<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit\Pmod\Services;

use Cmd\Reports\Pmod\Actions\CapturePmodRequestAction;
use Cmd\Reports\Pmod\Data\PmodResult;
use Cmd\Reports\Pmod\Data\PmodWorkItem;
use Cmd\Reports\Pmod\Enums\PmodActionType;
use Cmd\Reports\Pmod\Services\DebtPletePmodExecutionGateway;
use Cmd\Reports\Pmod\Services\PmodEmailNotificationService;
use Cmd\Reports\Pmod\Services\PmodReviewTaskService;
use Cmd\Reports\Tests\Support\FakePmodExecutionGateway;
use Cmd\Reports\Tests\TestCase;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Psr\Log\NullLogger;

final class PmodReviewTaskServiceTest extends TestCase
{
    private ?Container $previous = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = Container::getInstance();
        $container = new Container();
        $container->instance('log', new NullLogger());
        $container->instance('config', new \Illuminate\Config\Repository());
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Container::setInstance($this->previous);
        Facade::setFacadeApplication($this->previous);
        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    private function request(array $overrides = []): PmodWorkItem
    {
        return $this->makeWorkItem($overrides + ['tenantId' => 'ldr', 'contactId' => '123']);
    }

    private function captured(): PmodResult
    {
        return new PmodResult('captured_for_manual_review', 'Captured.', ['reason' => 'no_matching_transaction']);
    }

    public function test_a_request_for_a_person_becomes_a_billing_task(): void
    {
        foreach (['ldr' => [50114, 26913], 'plaw' => [50115, 30180]] as $tenant => [$type, $team]) {
            $gateway = new FakePmodExecutionGateway();

            $id = (new PmodReviewTaskService($gateway, true))->create($this->request(['tenantId' => $tenant]), $this->captured());

            self::assertSame('900', $id);
            self::assertCount(1, $gateway->tasks);
            $task = $gateway->tasks[0];
            self::assertSame([$tenant, 123, $type, $team], [$task['tenant_id'], $task['contact_id'], $task['defined_task'], $task['team_id']]);
            self::assertSame(['object' => 'team', 'id' => $team], $task['assigned_to']);
            self::assertSame('Payment Modification Manual Review - Skip Payment', $task['title']);
            self::assertStringContainsString('Reason: no matching transaction.', $task['task_note']);
            self::assertStringContainsString('Complete this task only after the change is made in Forth', $task['task_note']);
        }
    }

    public function test_the_note_for_the_client_shows_a_plain_name(): void
    {
        $gateway = new FakePmodExecutionGateway();

        (new CapturePmodRequestAction($gateway, PmodActionType::ADD_BANK_ACCOUNT))
            ->handle($this->request(['actionType' => PmodActionType::ADD_BANK_ACCOUNT]));

        self::assertStringStartsWith('Add Bank Account — Requires Manual Review', $gateway->notes[0]['content']);
        self::assertStringNotContainsString('add_bank_account', $gateway->notes[0]['content']);
    }

    public function test_a_half_finished_request_gets_a_task_too(): void
    {
        $gateway = new FakePmodExecutionGateway();

        (new PmodReviewTaskService($gateway, true))->create($this->request(), new PmodResult('partial_update', 'Updated 18 of 20.'));

        self::assertStringContainsString('Only part of it was changed automatically.', $gateway->tasks[0]['task_note']);
    }

    public function test_no_task_when_nobody_has_to_act_or_it_is_switched_off(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $on = new PmodReviewTaskService($gateway, true);

        self::assertNull($on->create($this->request(), new PmodResult('updated', 'Done.')));
        self::assertNull($on->create($this->request(), PmodResult::failed('Forth is down.')));
        self::assertNull($on->create($this->request(['dryRun' => true]), $this->captured()));
        self::assertNull($on->create($this->request(['tenantId' => 'lt']), $this->captured()));
        self::assertNull((new PmodReviewTaskService($gateway, false))->create($this->request(), $this->captured()));
        self::assertNull((new PmodReviewTaskService($gateway))->create($this->request(), $this->captured()), 'off by default');
        $withoutTasks = (new \ReflectionClass(DebtPletePmodExecutionGateway::class))->newInstanceWithoutConstructor();
        self::assertNull((new PmodReviewTaskService($withoutTasks, true))->create($this->request(), $this->captured()));
        self::assertSame([], $gateway->tasks);
    }

    public function test_a_task_problem_never_breaks_the_request(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $gateway->createTaskException = 'Forth is down';

        self::assertNull((new PmodReviewTaskService($gateway, true))->create($this->request(), $this->captured()));
    }

    public function test_the_email_only_asks_for_the_change_when_there_is_no_task(): void
    {
        $body = new \ReflectionMethod(PmodEmailNotificationService::class, 'body');
        $emails = new PmodEmailNotificationService();
        $request = $this->request(['actionType' => PmodActionType::ADD_BANK_ACCOUNT, 'bankingUpdate' => ['account_number' => '999888777']]);

        $withTask = $body->invoke($emails, $request, 'Captured', 'Captured.', [], false, '900');
        $withoutTask = $body->invoke($emails, $request, 'Captured', 'Captured.', [], false, null);

        self::assertStringContainsString('given to Billing as Forth task 900', $withTask);
        self::assertStringContainsString('Please do not make the change from this email.', $withTask);
        self::assertStringContainsString('needs to be completed manually in Forth CRM', $withoutTask);
        self::assertStringNotContainsString('999888777', $withTask . $withoutTask);
    }
}
