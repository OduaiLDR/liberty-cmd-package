<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit\SettlementApprovalEmail;

use Cmd\Reports\SettlementApprovalEmail\{ApprovalEmail, ApprovalGateway, ApprovalLedger, ApprovalNotifier, ApprovalProcessor};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ApprovalProcessorTest extends TestCase
{
    private function email(string $company = 'LDR', string $message = 'mail-1'): ApprovalEmail
    {
        return new ApprovalEmail($company, '123', '456', 'Example Bank', '0012', $message);
    }

    private function setupFlow(array $approveFor = ['LDR', 'PLAW']): array
    {
        $crm = new FakeApprovalCrm();
        $ledger = new FakeApprovalLedger();
        $mail = new FakeApprovalMail();
        return [new ApprovalProcessor($crm, $ledger, $mail, $approveFor), $crm, $ledger, $mail];
    }

    public function test_lease_cleanup_failure_never_hides_the_original_processing_failure(): void
    {
        [$flow, $crm, $ledger] = $this->setupFlow();
        $crm->fail = 'before_status';
        $ledger->releaseError = new RuntimeException('cleanup failed');
        try {
            $flow->process($this->email(), 'body');
            self::fail('Expected original processing failure.');
        } catch (RuntimeException $e) {
            self::assertSame('timeout', $e->getMessage());
        }
        self::assertSame(1, $ledger->releases);
        self::assertSame('status_attempting', $ledger->rows[$this->email()->key()]['stage']);
    }

    public function test_vba_payment_type_rules_for_both_companies_and_exact_note(): void
    {
        foreach (['LDR', 'PLAW'] as $company) {
            foreach ([15, 16, 132, 6, 20, 21, 999] as $type) {
                [$flow, $crm, $ledger, $mail] = $this->setupFlow();
                $crm->record['offer_status'] = $company === 'LDR' ? 2075 : 2266;
                $crm->record['json'] = json_encode(['start_date' => '12/31/2099', 'pay_type' => (string) $type]);
                $email = $this->email($company);
                self::assertSame('completed', $flow->process($email, 'original body'));
                self::assertSame(in_array($type, [15, 16, 132], true) ? 'Accepted' : 'Client complete/ P-Creditor', $crm->label);
                self::assertSame(['status', 'note'], $crm->writes);
                self::assertSame($company === 'LDR'
                    ? '#0012 - CLIENT AUTHORIZATION OBTAINED- Client approved the settlement'
                    : '#0012 - CLIENT AUTHORIZATION OBTAINED - Client approved the settlement', $crm->note);
                self::assertSame([['Client Approved Settlement', 'original body']], $mail->sent);
                self::assertSame('completed', $ledger->rows[$email->key()]['stage']);
                self::assertSame(1, $ledger->releases);
            }
        }
    }

    public function test_preview_has_no_processing_or_external_side_effects(): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        self::assertSame(['outcome' => 'would_approve', 'target' => 'Accepted'], $flow->preview($this->email()));
        self::assertSame([], $ledger->rows);
        self::assertSame([], $crm->writes);
        self::assertSame([], $mail->sent);
        $crm->record = null;
        self::assertSame(['outcome' => 'retry_offer_missing'], $flow->preview($this->email()));
    }

    public static function offerStatusFormats(): array
    {
        return [
            'Forth numeric status_id' => [['object' => 'settlement_offer_status', 'status_id' => 2075, 'label' => 'Fixture']],
            'Forth string status_id' => [['object' => 'settlement_offer_status', 'status_id' => '2075', 'label' => 'Fixture']],
            'legacy numeric id' => [['id' => 2075]],
            'legacy string id' => [['id' => '2075']],
            'flat numeric status' => [2075],
            'flat string status' => ['2075'],
        ];
    }

    #[DataProvider('offerStatusFormats')]
    public function test_preview_accepts_forth_and_legacy_numeric_status_formats(mixed $status): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        $crm->record['offer_status'] = $status;

        self::assertSame(['outcome' => 'would_approve', 'target' => 'Accepted'], $flow->preview($this->email()));
        self::assertSame([], $ledger->rows);
        self::assertSame([], $crm->writes);
        self::assertSame([], $mail->sent);
    }

    public static function invalidNestedStatuses(): array
    {
        return [
            'missing ID' => [['label' => '2075']],
            'null ID' => [['status_id' => null]],
            'boolean ID' => [['status_id' => true]],
            'float ID' => [['status_id' => 2075.0]],
            'array ID' => [['status_id' => ['id' => 2075]]],
            'label instead of ID' => [['status_id' => 'Accepted']],
            'negative ID' => [['status_id' => '-2075']],
        ];
    }

    #[DataProvider('invalidNestedStatuses')]
    public function test_invalid_nested_status_stops_before_crm_or_notification_writes(array $status): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        $crm->record['offer_status'] = $status;
        try {
            $flow->process($this->email(), 'body');
            self::fail('Expected invalid status rejection.');
        } catch (RuntimeException $error) {
            self::assertSame('Offer status is missing or invalid.', $error->getMessage());
        }
        self::assertSame([], $crm->writes);
        self::assertSame([], $mail->sent);
        self::assertSame('ready', $ledger->rows[$this->email()->key()]['stage']);
    }

    public function test_missing_offer_is_retryable_without_note_or_notification(): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        $crm->record = null;
        self::assertSame('retry_offer_missing', $flow->process($this->email(), 'body'));
        self::assertSame([], $crm->writes);
        self::assertSame([], $mail->sent);
        self::assertSame('ready', $ledger->rows[$this->email()->key()]['stage']);
    }

    public function test_ineligible_status_sends_skipped_result_and_is_not_approved(): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        $crm->record['offer_status'] = '2590';
        self::assertSame('skipped', $flow->process($this->email(), 'body'));
        self::assertSame([], $crm->writes);
        self::assertSame('Client Approved Settlement - Skipped', $mail->sent[0][0]);
        self::assertSame('skipped', $flow->process($this->email(message: 'duplicate'), 'body'));
        self::assertCount(1, $mail->sent);
    }

    public function test_duplicate_email_for_same_settlement_cannot_repeat_any_effect(): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        self::assertSame('completed', $flow->process($this->email(), 'body'));
        self::assertSame('completed', $flow->process($this->email(message: 'second-email'), 'body'));
        self::assertSame(['status', 'note'], $crm->writes);
        self::assertCount(1, $mail->sent);
        self::assertCount(1, $ledger->rows);
    }

    public function test_nothing_is_approved_until_the_company_is_switched_on(): void
    {
        foreach ([[], ['PLAW']] as $approveFor) {
            [$flow, $crm, $ledger, $mail] = $this->setupFlow($approveFor);
            self::assertSame('would_approve', $flow->preview($this->email())['outcome']);
            self::assertSame('skipped', $flow->process($this->email(), 'body'));
            self::assertSame([], $crm->writes);
            self::assertSame([['Client Approved Settlement - Skipped', 'body']], $mail->sent);
            self::assertSame('skipped', $ledger->rows[$this->email()->key()]['stage']);
        }
    }

    public function test_the_other_companys_waiting_status_is_not_eligible(): void
    {
        [$flow, $crm] = $this->setupFlow();
        $crm->record['offer_status'] = 2266;
        self::assertSame(['outcome' => 'would_skip', 'current_status' => 2266, 'required_status' => 2075, 'reason' => 'status_not_2075'], $flow->preview($this->email()));
        self::assertSame('would_approve', $flow->preview($this->email('PLAW'))['outcome']);
    }

    public static function approvalDates(): array
    {
        return [
            'before both dates' => ['2026-12-20T18:00:00Z', '2026-12-30', '12/25/2026', 'Accepted', ''],
            'on the start date' => ['2026-12-25T18:00:00Z', '2026-12-30', '12/25/2026', 'Accepted', ''],
            'late evening Pacific is still the same day' => ['2026-12-26T06:30:00Z', '2026-12-30', '12/25/2026', 'Accepted', ''],
            'after the start date' => ['2026-12-26T18:00:00Z', '2026-12-30', '12/25/2026', 'Accepted out of timestamp', ' - Out of Timestamp'],
            'after valid until' => ['2026-12-31T18:00:00Z', '2026-12-30', '01/04/2027', 'Accepted out of timestamp', ' - Out of Timestamp'],
        ];
    }

    #[DataProvider('approvalDates')]
    public function test_a_late_approval_is_never_accepted_as_normal(string $received, string $validUntil, string $start, string $label, string $suffix): void
    {
        [$flow, $crm, , $mail] = $this->setupFlow();
        $crm->record = array_replace($crm->record, ['offer_valid_date' => $validUntil, 'json' => ['start_date' => $start, 'pay_type' => 15]]);
        $email = new ApprovalEmail('LDR', '123', '456', 'Example Bank', '0012', 'mail-1', $received);
        self::assertSame('completed', $flow->process($email, 'body'));
        self::assertSame($label, $crm->label);
        self::assertSame('Client Approved Settlement' . $suffix, $mail->sent[0][0]);
    }

    public function test_an_offer_without_usable_dates_is_left_for_the_team(): void
    {
        foreach ([['offer_valid_date' => null], ['offer_valid_date' => '0000-00-00'], ['json' => ['pay_type' => 15]], ['json' => ['start_date' => 'soon', 'pay_type' => 15]]] as $patch) {
            [$flow, $crm, , $mail] = $this->setupFlow();
            $crm->record = array_replace($crm->record, $patch);
            self::assertSame('missing_dates', $flow->preview($this->email())['reason']);
            self::assertSame('skipped', $flow->process($this->email(), 'body'));
            self::assertSame([], $crm->writes);
            self::assertSame('Client Approved Settlement - Skipped', $mail->sent[0][0]);
        }
    }

    public function test_payment_type_comes_from_snowflake_when_the_api_leaves_it_out(): void
    {
        foreach ([[15, 'Accepted'], [21, 'Client complete/ P-Creditor']] as [$type, $label]) {
            [$flow, $crm] = $this->setupFlow();
            unset($crm->record['json']['pay_type']);
            $crm->snowflakePaymentType = $type;
            self::assertSame('completed', $flow->process($this->email(), 'body'));
            self::assertSame($label, $crm->label);
        }
    }

    public function test_customer_mismatch_or_bad_payment_data_never_mutates_crm(): void
    {
        foreach ([['contact_id' => '999'], ['json' => '{"start_date":"12/31/2099"}'], ['json' => 'broken json']] as $patch) {
            [$flow, $crm, $ledger, $mail] = $this->setupFlow();
            $crm->record = array_replace($crm->record, $patch);
            try { $flow->process($this->email(), 'body'); self::fail('Expected validation failure.'); }
            catch (\RuntimeException|\JsonException $e) { self::assertNotSame('', $e->getMessage()); }
            self::assertSame([], $crm->writes);
            self::assertSame([], $mail->sent);
            self::assertSame(1, $ledger->releases);
        }
    }

    public function test_successful_status_put_followed_by_timeout_is_reconciled_without_second_put(): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        $crm->fail = 'after_status';
        try { $flow->process($this->email(), 'body'); self::fail('Expected timeout.'); } catch (RuntimeException) {}
        self::assertSame('status_attempting', $ledger->rows[$this->email()->key()]['stage']);
        $crm->fail = '';
        self::assertSame('completed', $flow->process($this->email(), 'body'));
        self::assertSame(['status', 'note'], $crm->writes);
        self::assertCount(1, $mail->sent);
    }

    public function test_unverified_status_attempt_is_reviewed_instead_of_retried(): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        $crm->fail = 'before_status';
        try { $flow->process($this->email(), 'body'); self::fail('Expected timeout.'); } catch (RuntimeException) {}
        $crm->fail = '';
        self::assertSame('needs_review', $flow->process($this->email(), 'body'));
        self::assertSame([], $crm->writes);
        self::assertSame([], $mail->sent);
    }

    public function test_uncertain_note_or_notification_is_never_automatically_repeated(): void
    {
        foreach (['note', 'mail'] as $fault) {
            [$flow, $crm, $ledger, $mail] = $this->setupFlow();
            if ($fault === 'note') $crm->fail = 'after_note';
            else $mail->fail = true;
            try { $flow->process($this->email(), 'body'); self::fail('Expected uncertain operation.'); } catch (RuntimeException) {}
            $crm->fail = ''; $mail->fail = false;
            self::assertSame('needs_review', $flow->process($this->email(), 'body'));
            self::assertSame(['status', 'note'], $crm->writes);
            self::assertCount($fault === 'mail' ? 1 : 0, $mail->sent);
            self::assertSame('needs_review', $flow->process($this->email(), 'body'));
        }
    }

    public function test_missing_recipients_blocks_the_status_change_and_can_be_fixed(): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        $mail->ready = false;
        try { $flow->process($this->email(), 'body'); self::fail('Expected preflight failure.'); } catch (RuntimeException) {}
        self::assertSame([], $crm->writes);
        self::assertSame('ready', $ledger->rows[$this->email()->key()]['stage']);
        $mail->ready = true;
        self::assertSame('completed', $flow->process($this->email(), 'body'));
    }

    public function test_a_competing_worker_does_not_touch_the_crm(): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        $ledger->busy = true;
        self::assertSame('busy', $flow->process($this->email(), 'body'));
        self::assertSame([], $crm->writes);
    }

    public function test_a_later_status_change_blocks_a_resumed_authorization_note(): void
    {
        [$flow, $crm, $ledger, $mail] = $this->setupFlow();
        $email = $this->email();
        $ledger->rows[$email->key()] = ['stage' => 'status_updated', 'target_status' => '7', 'result' => 'completed'];
        $crm->record['offer_status'] = 99;
        self::assertSame('needs_review', $flow->process($email, 'body'));
        self::assertSame([], $crm->writes);
        self::assertSame([], $mail->sent);
    }
}

final class FakeApprovalCrm implements ApprovalGateway
{
    public ?array $record = ['id' => '456', 'contact_id' => '123', 'offer_status' => '2075', 'offer_valid_date' => '2099-12-31', 'json' => ['start_date' => '12/31/2099', 'pay_type' => 15]];
    public ?int $snowflakePaymentType = null;
    public array $writes = [];
    public string $fail = '';
    public string $label = '';
    public string $note = '';
    public function offer(ApprovalEmail $email): ?array { return $this->record; }
    private const LABELS = ['Accepted' => '7', 'Client complete/ P-Creditor' => '99', 'Accepted out of timestamp' => '2590'];
    public function paymentType(ApprovalEmail $email): ?int { return $this->snowflakePaymentType; }
    public function statusId(ApprovalEmail $email, string $label): string { return self::LABELS[$label]; }
    public function assertReady(ApprovalEmail $email): void {}
    public function updateStatus(ApprovalEmail $email, string $statusId): void
    {
        if ($this->fail === 'before_status') throw new RuntimeException('timeout');
        $this->label = array_search($statusId, self::LABELS, true);
        $this->writes[] = 'status'; $this->record['offer_status'] = $statusId;
        if ($this->fail === 'after_status') throw new RuntimeException('timeout');
    }
    public function addNote(ApprovalEmail $email): void
    {
        $this->writes[] = 'note'; $this->note = $email->note();
        if ($this->fail === 'after_note') throw new RuntimeException('timeout');
    }
}

final class FakeApprovalLedger implements ApprovalLedger
{
    public array $rows = [];
    public int $releases = 0;
    public bool $busy = false;
    public ?\Throwable $releaseError = null;
    public function claim(ApprovalEmail $email): ?array
    {
        if ($this->busy) return null;
        return $this->rows[$email->key()] ??= ['stage' => 'ready'];
    }
    public function save(ApprovalEmail $email, array $changes): void { $this->rows[$email->key()] = array_replace($this->rows[$email->key()], $changes); }
    public function release(ApprovalEmail $email): void
    {
        $this->releases++;
        if ($this->releaseError !== null) throw $this->releaseError;
    }
}

final class FakeApprovalMail implements ApprovalNotifier
{
    public array $sent = [];
    public bool $fail = false;
    public bool $ready = true;
    public function assertReady(): void { if (!$this->ready) throw new RuntimeException('recipients missing'); }
    public function send(string $subject, string $body): void
    {
        $this->sent[] = [$subject, $body];
        if ($this->fail) throw new RuntimeException('timeout');
    }
}
