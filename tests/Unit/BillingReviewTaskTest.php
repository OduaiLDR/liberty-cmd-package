<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit;

use Cmd\Reports\Console\Commands\GenerateResumePayments\BillingReviewTask;
use Cmd\Reports\Tests\TestCase;

/**
 * Rules for the Billing "NSF - Manual Review for Cancellation" task that replaces the Cancellation Audit
 * email. Task shapes below mirror live GET contacts/{id}/tasks rows (2026-12-01), values only.
 */
final class BillingReviewTaskTest extends TestCase
{
    private const TYPE = 51234;

    public function test_an_open_task_of_the_same_type_blocks_a_new_one(): void
    {
        $tasks = [
            $this->task('46350', completedBy: '10172539'),
            $this->task((string) self::TYPE, completedBy: null),
        ];

        self::assertTrue(BillingReviewTask::hasOpenTask($tasks, self::TYPE));
    }

    public function test_a_completed_task_of_the_same_type_does_not_block(): void
    {
        $tasks = [$this->task((string) self::TYPE, completedBy: '9453622')];

        self::assertFalse(BillingReviewTask::hasOpenTask($tasks, self::TYPE));
    }

    public function test_open_tasks_of_other_types_never_block(): void
    {
        // e.g. an open AUDIT AND CANCEL task: Rama 2026-12-01, "if the task is not the same, create a new one".
        $tasks = [$this->task('46311', completedBy: null), $this->task('0', completedBy: null)];

        self::assertFalse(BillingReviewTask::hasOpenTask($tasks, self::TYPE));
    }

    public function test_an_unconfigured_type_never_matches(): void
    {
        self::assertFalse(BillingReviewTask::hasOpenTask([$this->task('0', completedBy: null)], 0));
    }

    public function test_decide_creates_when_the_full_list_has_no_open_task(): void
    {
        $list = ['tasks' => [$this->task((string) self::TYPE, completedBy: '1')], 'total' => 1];

        self::assertSame('create', BillingReviewTask::decide($list, self::TYPE, $this->mustNotAsk()));
    }

    public function test_decide_skips_an_open_task_in_the_list_without_asking_snowflake(): void
    {
        $list = ['tasks' => [$this->task((string) self::TYPE, completedBy: null)], 'total' => 152];

        self::assertSame('open', BillingReviewTask::decide($list, self::TYPE, $this->mustNotAsk()));
    }

    public function test_decide_asks_snowflake_when_forth_cut_the_list_off(): void
    {
        // Forth returned the oldest 100 of 152: our open task may be among the 52 missing.
        $list = ['tasks' => array_fill(0, 100, $this->task('46350', completedBy: '1')), 'total' => 152];

        self::assertSame('open', BillingReviewTask::decide($list, self::TYPE, fn () => true));
        self::assertSame('create', BillingReviewTask::decide($list, self::TYPE, fn () => false));
        self::assertSame('unknown', BillingReviewTask::decide($list, self::TYPE, fn () => null));
    }

    public function test_decide_is_unknown_when_forth_failed_or_no_type(): void
    {
        $list = ['tasks' => [], 'total' => 0];

        self::assertSame('unknown', BillingReviewTask::decide(null, self::TYPE, $this->mustNotAsk()));
        self::assertSame('unknown', BillingReviewTask::decide($list, 0, $this->mustNotAsk()));
    }

    public function test_completion_reads_completed_by_then_the_completed_flag(): void
    {
        self::assertTrue(BillingReviewTask::isCompleted($this->task('1', completedBy: '9910245')));
        self::assertFalse(BillingReviewTask::isCompleted($this->task('1', completedBy: null)));
        self::assertFalse(BillingReviewTask::isCompleted(['task_completed_by' => ['object' => 'user', 'id' => '0']]));
        self::assertTrue(BillingReviewTask::isCompleted(['task_completed_by' => null, 'task_completed' => '1']));
        self::assertFalse(BillingReviewTask::isCompleted(['task_completed_by' => null, 'task_completed' => '0']));
    }

    public function test_payload_assigns_the_billing_department_team_per_company(): void
    {
        $ldr = BillingReviewTask::payload('ldr', '123456', '2026-12-01', 'note', false, self::TYPE);
        $plaw = BillingReviewTask::payload('PLAW', '654321', '2026-12-01', 'note', false, self::TYPE);

        self::assertSame([
            'contact_id' => 123456,
            'defined_task' => self::TYPE,
            'title' => 'NSF - Manual Review for Cancellation',
            'task_due_date' => '2026-12-01',
            'task_note' => 'note',
            'assigned_to' => ['object' => 'team', 'id' => 26913],
            'team_id' => 26913,
        ], $ldr);
        self::assertSame(['object' => 'team', 'id' => 30180], $plaw['assigned_to']);
        self::assertSame(30180, $plaw['team_id']);
    }

    public function test_urgent_payload_is_titled_urgent(): void
    {
        $payload = BillingReviewTask::payload('ldr', '1', '2026-12-01', 'n', true, self::TYPE);

        self::assertSame('URGENT - NSF - Manual Review for Cancellation', $payload['title']);
    }

    public function test_payload_refuses_an_unconfigured_type(): void
    {
        $this->expectException(\LogicException::class);

        BillingReviewTask::payload('ldr', '1', '2026-12-01', 'n', false, 0);
    }

    public function test_payload_refuses_a_bad_contact_id_or_date(): void
    {
        foreach ([['12a', '2026-12-01'], ['12', '12/01/2026']] as [$contact, $date]) {
            try {
                BillingReviewTask::payload('ldr', $contact, $date, 'n', false, self::TYPE);
                self::fail("Expected a rejection for {$contact} / {$date}");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_unknown_tenant_has_no_team(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        BillingReviewTask::teamId('lt');
    }

    public function test_cancel_program_reasons_read_in_billing_terms(): void
    {
        // Exact DppSeleniumService::cancelProgram manual_audit messages.
        self::assertSame(
            'Scheduled settlement still pending. Void or resolve it before cancelling.',
            BillingReviewTask::plainReason('pending settlements present; manual review'),
        );
        self::assertSame(
            'Balance covers the scheduled settlements. Check them before cancelling.',
            BillingReviewTask::plainReason('balance >= scheduled settlements; manual review required'),
        );
        self::assertSame(
            'Positive balance with EPF. Verify and refund before cancelling.',
            BillingReviewTask::plainReason('EPF_UNVERIFIED: positive balance + EPF, no settlement — capture path not yet validated; needs a supervised cancel'),
        );
        self::assertSame('Something new', BillingReviewTask::plainReason('Something new'));
        self::assertSame('Manual review required.', BillingReviewTask::plainReason('  '));
    }

    public function test_note_carries_the_reason_and_the_amounts(): void
    {
        $note = BillingReviewTask::note('pending settlements present; manual review', 1234.5, 99.0, 2000.0);

        self::assertStringStartsWith('Client is due to be cancelled for NSF but needs a manual review first.', $note);
        self::assertStringContainsString('Reason: Scheduled settlement still pending.', $note);
        self::assertStringContainsString('Balance: $1,234.50 | EPF: $99.00 | Scheduled settlements: $2,000.00', $note);
    }

    public function test_urgent_note_says_the_client_was_not_dropped(): void
    {
        $note = BillingReviewTask::note('Partial settlement void: offer 9 failed', 10, 0, 500, urgent: true);

        self::assertStringStartsWith('URGENT: a settlement void stopped partway. The client was NOT dropped or refunded.', $note);
        self::assertStringContainsString('Reason: Partial settlement void: offer 9 failed', $note);
    }

    public function test_fallback_email_is_per_company(): void
    {
        self::assertSame('billing@libertydebtrelief.com', BillingReviewTask::fallbackEmail('LDR'));
        self::assertSame('billing@progresslaw.com', BillingReviewTask::fallbackEmail('plaw'));
    }

    private function mustNotAsk(): \Closure
    {
        return function (): ?bool {
            self::fail('Snowflake must only be asked when the Forth list is cut off.');
        };
    }

    /** @return array<string, mixed> */
    private function task(string $definedTask, ?string $completedBy): array
    {
        return [
            'object' => 'task',
            'id' => '70257173',
            'task_name' => '',
            'defined_task' => $definedTask,
            'task_status' => '0',
            'task_type' => '0',
            'team_id' => '0',
            'assigned_to' => ['object' => 'user', 'id' => '10172539'],
            'task_completed_by' => $completedBy === null ? null : ['object' => 'user', 'id' => $completedBy],
        ];
    }
}
