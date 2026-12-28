<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit\Pmod\Actions;

use Cmd\Reports\Pmod\Actions\AddBankAccountAction;
use Cmd\Reports\Pmod\Enums\PmodActionType;
use Cmd\Reports\Pmod\Enums\PmodCompany;
use Cmd\Reports\Tests\Support\FakePmodExecutionGateway;
use Cmd\Reports\Tests\TestCase;

final class AddBankAccountActionTest extends TestCase
{
    private function validBanking(): array
    {
        return [
            'account_number' => '123456789',
            'routing_number' => '021000021',
            'account_type'   => 'checking',
            'bank_name'      => 'Test Bank',
            'account_holder_name' => 'John Doe',
        ];
    }

    /** The signed authorization as the portal sends it (banking_update.attachments). */
    private function authorization(): array
    {
        return [[
            'file_name'      => 'DPG Amended Payment Schedule(12-14-2026).pdf',
            'content_type'   => 'application/pdf',
            'content_base64' => base64_encode('%PDF-1.7 signed authorization'),
        ]];
    }

    private function request(array $overrides = []): array
    {
        return array_merge([
            'actionType'    => PmodActionType::ADD_BANK_ACCOUNT,
            'bankingUpdate' => $this->validBanking(),
            'attachments'   => $this->authorization(),
        ], $overrides);
    }

    // --- Unit: validation / capture paths ---

    public function test_captures_when_banking_update_is_empty(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);

        $result = $action->handle($this->makeWorkItem($this->request(['bankingUpdate' => []])));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertSame('missing_banking_info', $result->metadata['reason']);
        self::assertCount(1, $gateway->notes);
        self::assertCount(0, $gateway->bankAccountCalls);
        self::assertCount(0, $gateway->documentUploads);
    }

    public function test_captures_when_account_number_missing(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);
        $banking = $this->validBanking();
        unset($banking['account_number']);

        $result = $action->handle($this->makeWorkItem($this->request(['bankingUpdate' => $banking])));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertSame('missing_required_fields', $result->metadata['reason']);
        self::assertContains('account_number', $result->metadata['missing_fields']);
        self::assertCount(0, $gateway->bankAccountCalls);
    }

    public function test_captures_when_routing_number_missing(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);
        $banking = $this->validBanking();
        unset($banking['routing_number']);

        $result = $action->handle($this->makeWorkItem($this->request(['bankingUpdate' => $banking])));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertContains('routing_number', $result->metadata['missing_fields']);
        self::assertCount(0, $gateway->bankAccountCalls);
    }

    public function test_captures_when_account_type_missing(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);
        $banking = $this->validBanking();
        unset($banking['account_type']);

        $result = $action->handle($this->makeWorkItem($this->request(['bankingUpdate' => $banking])));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertContains('account_type', $result->metadata['missing_fields']);
        self::assertCount(0, $gateway->bankAccountCalls);
    }

    public function test_captures_when_routing_number_is_not_nine_digits(): void
    {
        foreach (['02100002', '0210000211', '02100002X'] as $routing) {
            $gateway = new FakePmodExecutionGateway();
            $action  = new AddBankAccountAction($gateway, true);
            $banking = ['routing_number' => $routing] + $this->validBanking();

            $result = $action->handle($this->makeWorkItem($this->request(['bankingUpdate' => $banking])));

            self::assertSame('invalid_routing_number', $result->metadata['reason'], $routing);
            self::assertCount(0, $gateway->documentUploads);
            self::assertCount(0, $gateway->bankAccountCalls);
        }
    }

    public function test_captures_when_the_signed_authorization_is_missing(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);

        $result = $action->handle($this->makeWorkItem($this->request(['attachments' => []])));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertSame('missing_authorization_document', $result->metadata['reason']);
        self::assertSame(0, $result->metadata['attachments_received']);
        self::assertCount(0, $gateway->documentUploads);
        self::assertCount(0, $gateway->bankAccountCalls);
        self::assertStringContainsString('signed authorization', $gateway->notes[0]['content']);
    }

    public function test_captures_when_the_attachment_is_not_valid_base64(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);

        $result = $action->handle($this->makeWorkItem($this->request([
            'attachments' => [['file_name' => 'auth.pdf', 'content_type' => 'application/pdf', 'content_base64' => 'not base64 !!']],
        ])));

        self::assertSame('missing_authorization_document', $result->metadata['reason']);
        self::assertSame(1, $result->metadata['attachments_received']);
        self::assertCount(0, $gateway->bankAccountCalls);
    }

    public function test_captures_for_an_account_without_an_authorization_document_type(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);

        $result = $action->handle($this->makeWorkItem($this->request(['company' => PmodCompany::LT, 'tenantId' => 'lt'])));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertSame('authorization_document_type_unknown', $result->metadata['reason']);
        self::assertCount(0, $gateway->documentUploads);
        self::assertCount(0, $gateway->bankAccountCalls);
    }

    public function test_progress_law_files_the_authorization_as_ach_authorization_too(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);

        $result = $action->handle($this->makeWorkItem($this->request(['company' => PmodCompany::PLAW, 'tenantId' => 'plaw'])));

        self::assertSame('updated', $result->status);
        self::assertSame('29', $gateway->documentUploads[0]['doc_type']);
        self::assertSame(['uploadContactDocument', 'addBankAccount', 'getGatewayHold', 'resumeContact'], $gateway->callOrder);
    }

    public function test_captures_when_live_updates_disabled(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, false);

        $result = $action->handle($this->makeWorkItem($this->request()));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertSame('live_draft_updates_disabled', $result->metadata['reason']);
        self::assertCount(0, $gateway->documentUploads);
        self::assertCount(0, $gateway->bankAccountCalls);
    }

    public function test_captures_when_dry_run_and_reports_the_authorization_without_its_content(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);

        $result = $action->handle($this->makeWorkItem($this->request(['dryRun' => true])));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertSame('dry_run_only', $result->metadata['reason']);
        self::assertSame('DPG Amended Payment Schedule(12-14-2026).pdf', $result->metadata['authorization']['file_name']);
        self::assertSame('29', $result->metadata['authorization']['doc_type']);
        self::assertSame(strlen('%PDF-1.7 signed authorization'), $result->metadata['authorization']['bytes']);
        self::assertStringNotContainsString($this->authorization()[0]['content_base64'], (string) json_encode($result->metadata));
        self::assertCount(0, $gateway->documentUploads);
        self::assertCount(0, $gateway->bankAccountCalls);
    }

    // --- Whose account it is ---

    public function test_sends_an_account_in_another_name_to_a_person(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $banking = ['account_holder_name' => 'Mark Smith'] + $this->validBanking();

        $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request(['bankingUpdate' => $banking])));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertSame('account_holder_name_mismatch', $result->metadata['reason']);
        self::assertSame([], $gateway->callOrder);
        self::assertStringContainsString('Name on Account: Mark Smith', $gateway->notes[0]['content']);
        self::assertStringContainsString('Routing Number: ***0021', $gateway->notes[0]['content']);
        self::assertStringContainsString('Account Number: ***6789', $gateway->notes[0]['content']);
        self::assertStringNotContainsString('123456789', $gateway->notes[0]['content']);
        self::assertStringNotContainsString('021000021', $gateway->notes[0]['content']);
    }

    public function test_accepts_the_co_applicants_account(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $banking = ['account_holder_name' => 'JANE A DOE'] + $this->validBanking();

        $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request(['bankingUpdate' => $banking])));

        self::assertSame('updated', $result->status);
    }

    public function test_captures_when_the_name_on_the_account_is_missing(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $banking = ['account_holder_name' => ' '] + $this->validBanking();

        $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request(['bankingUpdate' => $banking])));

        self::assertSame('missing_account_holder_name', $result->metadata['reason']);
        self::assertSame([], $gateway->callOrder);
    }

    public function test_changes_nothing_when_the_name_cannot_be_checked(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $gateway->getContactNamesException = 'Forth is down';

        $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request()));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertSame('account_holder_check_failed', $result->metadata['reason']);
        self::assertSame([], $gateway->callOrder);
    }

    // --- Unit: happy path ---

    public function test_uploads_the_authorization_then_changes_the_bank_account(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);

        $result = $action->handle($this->makeWorkItem($this->request()));

        self::assertSame('updated', $result->status);
        self::assertSame(['uploadContactDocument', 'addBankAccount', 'getGatewayHold', 'resumeContact'], $gateway->callOrder);

        self::assertCount(1, $gateway->documentUploads);
        self::assertSame('29', $gateway->documentUploads[0]['doc_type']);
        self::assertSame('DPG Amended Payment Schedule(12-14-2026).pdf', $gateway->documentUploads[0]['file_name']);
        self::assertSame($this->authorization()[0]['content_base64'], $gateway->documentUploads[0]['base64_content']);

        self::assertCount(1, $gateway->bankAccountCalls);
        self::assertSame('123456789', $gateway->bankAccountCalls[0]['payload']['account_number']);
        self::assertSame('021000021', $gateway->bankAccountCalls[0]['payload']['routing_number']);
        self::assertSame('checking', $gateway->bankAccountCalls[0]['payload']['account_type']);

        self::assertCount(1, $gateway->notes);
        self::assertStringContainsString('Request Status: Successful', $gateway->notes[0]['content']);
        self::assertStringContainsString('Authorization: Uploaded (DPG Amended Payment Schedule(12-14-2026).pdf)', $gateway->notes[0]['content']);
        self::assertStringContainsString('***6789', $gateway->notes[0]['content']);
        self::assertStringContainsString('***0021', $gateway->notes[0]['content']);
        self::assertStringNotContainsString($this->authorization()[0]['content_base64'], (string) json_encode($result->metadata));
    }

    public function test_never_sends_bank_name_but_passes_the_account_holder(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);
        $banking = array_merge($this->validBanking(), [
            'bank_name'           => 'Chase',
            'account_holder_name' => 'John Doe',
        ]);

        $action->handle($this->makeWorkItem($this->request(['bankingUpdate' => $banking])));

        // Forth derives the bank from the routing number and 404s when bank_name is sent (2026-08-28).
        self::assertArrayNotHasKey('bank_name', $gateway->bankAccountCalls[0]['payload']);
        self::assertSame('John Doe', $gateway->bankAccountCalls[0]['payload']['account_holder_name']);
    }

    public function test_falls_back_to_name_on_account_when_account_holder_name_absent(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);
        $banking = array_merge($this->validBanking(), ['name_on_account' => 'Jane Doe']);
        unset($banking['account_holder_name']);

        $action->handle($this->makeWorkItem($this->request(['bankingUpdate' => $banking])));

        self::assertSame('Jane Doe', $gateway->bankAccountCalls[0]['payload']['account_holder_name']);
    }

    // --- Gateway hold after the change ---

    public function test_asks_forth_to_release_a_hold_the_new_bank_account_can_clear(): void
    {
        foreach (['Banking Information Changed', 'Invalid Bank Account', 'Authorization Invalid'] as $reason) {
            $gateway = new FakePmodExecutionGateway();
            $gateway->gatewayHold = ['on_hold' => true, 'reason' => $reason];

            $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request()));

            self::assertSame(['uploadContactDocument', 'addBankAccount', 'getGatewayHold', 'requestHoldRelease', 'resumeContact'], $gateway->callOrder);
            self::assertSame(['Updated authorization uploaded for your review, please release hold. Thank you.'], $gateway->holdReleaseNotes);
            self::assertSame('release_requested', $result->metadata['gateway_hold']['result']);
            self::assertStringContainsString("Gateway Hold: {$reason}. Release requested.", $gateway->notes[0]['content']);
        }
    }

    public function test_leaves_a_hold_with_another_cause_for_a_person(): void
    {
        foreach (['Client Requests Account Closure', 'Returned Payments Hold', null] as $reason) {
            $gateway = new FakePmodExecutionGateway();
            $gateway->gatewayHold = ['on_hold' => true, 'reason' => $reason];

            $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request()));

            self::assertSame('updated', $result->status);
            self::assertSame([], $gateway->holdReleaseNotes);
            self::assertSame('needs_review', $result->metadata['gateway_hold']['result']);
            self::assertStringContainsString('Gateway Hold: ' . ($reason ?? 'Unknown reason') . '. Release not requested, please review.', $gateway->notes[0]['content']);
        }
    }

    public function test_asks_for_nothing_when_the_client_is_not_on_hold(): void
    {
        $gateway = new FakePmodExecutionGateway();

        $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request()));

        self::assertSame([], $gateway->holdReleaseNotes);
        self::assertSame('not_on_hold', $result->metadata['gateway_hold']['result']);
        self::assertStringContainsString('Gateway Hold: None', $gateway->notes[0]['content']);
    }

    public function test_a_hold_problem_never_fails_the_finished_bank_change(): void
    {
        foreach (['getGatewayHoldException', 'requestHoldReleaseException'] as $failure) {
            $gateway = new FakePmodExecutionGateway();
            $gateway->gatewayHold = ['on_hold' => true, 'reason' => 'Banking Information Changed'];
            $gateway->{$failure} = 'Forth is down';

            $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request()));

            self::assertSame('updated', $result->status);
            self::assertSame('failed', $result->metadata['gateway_hold']['result']);
            self::assertCount(1, $gateway->bankAccountCalls);
            self::assertStringContainsString('Release could not be requested, please check the hold in Forth.', $gateway->notes[0]['content']);
        }
    }

    // --- Resuming paused payments ---

    public function test_resumes_paused_payments_after_the_change(): void
    {
        foreach (['resumed' => 'Payments: Resumed', 'not_paused' => 'Payments: Were not paused'] as $answer => $note) {
            $gateway = new FakePmodExecutionGateway();
            $gateway->resumeResult = $answer;

            $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request()));

            self::assertSame($answer, $result->metadata['resume_payments']['result']);
            self::assertStringContainsString($note, $gateway->notes[0]['content']);
        }
    }

    public function test_leaves_payments_paused_while_the_hold_needs_a_person(): void
    {
        foreach (['Client Requests Account Closure' => null, 'Banking Information Changed' => 'Forth is down'] as $reason => $releaseError) {
            $gateway = new FakePmodExecutionGateway();
            $gateway->gatewayHold = ['on_hold' => true, 'reason' => $reason];
            $gateway->requestHoldReleaseException = $releaseError;

            $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request()));

            self::assertNotContains('resumeContact', $gateway->callOrder);
            self::assertSame('skipped', $result->metadata['resume_payments']['result']);
            self::assertStringContainsString('Payments: Not resumed, please check the hold first.', $gateway->notes[0]['content']);
        }
    }

    public function test_a_resume_problem_never_fails_the_finished_bank_change(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $gateway->resumeContactException = 'Forth is down';

        $result = (new AddBankAccountAction($gateway, true))->handle($this->makeWorkItem($this->request()));

        self::assertSame('updated', $result->status);
        self::assertSame('failed', $result->metadata['resume_payments']['result']);
        self::assertStringContainsString('Payments: Could not be resumed, please check in Forth.', $gateway->notes[0]['content']);
    }

    // --- Edge cases ---

    public function test_a_failed_upload_leaves_the_bank_account_unchanged(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $gateway->uploadContactDocumentException = 'Failed to upload contact document';
        $action  = new AddBankAccountAction($gateway, true);

        $result = $action->handle($this->makeWorkItem($this->request()));

        self::assertSame('captured_for_manual_review', $result->status);
        self::assertSame('authorization_upload_failed', $result->metadata['reason']);
        self::assertSame('Failed to upload contact document', $result->metadata['error']);
        self::assertCount(0, $gateway->bankAccountCalls);
    }

    public function test_capture_note_does_not_expose_full_account_number(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $action  = new AddBankAccountAction($gateway, true);

        $action->handle($this->makeWorkItem($this->request()));

        $noteContent = $gateway->notes[0]['content'];
        self::assertStringNotContainsString('123456789', $noteContent);
        self::assertStringNotContainsString('021000021', $noteContent);
    }

    public function test_gateway_exception_propagates_so_job_retries(): void
    {
        $gateway                        = new FakePmodExecutionGateway();
        $gateway->addBankAccountException = 'CRM API 500';
        $action                         = new AddBankAccountAction($gateway, true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CRM API 500');

        $action->handle($this->makeWorkItem($this->request()));
    }

    public function test_action_type_is_add_bank_account(): void
    {
        $action = new AddBankAccountAction(new FakePmodExecutionGateway());
        self::assertSame(PmodActionType::ADD_BANK_ACCOUNT, $action->actionType());
    }
}
