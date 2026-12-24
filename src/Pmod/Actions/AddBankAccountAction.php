<?php

declare(strict_types=1);

namespace Cmd\Reports\Pmod\Actions;

use Cmd\Reports\Pmod\Contracts\PmodActionHandler;
use Cmd\Reports\Pmod\Contracts\PmodExecutionGateway;
use Cmd\Reports\Pmod\Data\PmodResult;
use Cmd\Reports\Pmod\Data\PmodWorkItem;
use Cmd\Reports\Pmod\Enums\PmodActionType;
use Throwable;

final class AddBankAccountAction implements PmodActionHandler
{
    /**
     * Forth document type the signed bank authorization is filed under, per Forth account. 29 is the
     * Forth system type "ACH Authorization", the same id in the LDR and Progress Law accounts (read
     * from GET /documents/types on both, 2026-12-23) and the legacy bot's value (UploadFile,
     * Docs/pmodLdr.md). Custom types differ per account, so an account not listed here captures for
     * manual review rather than filing the authorization under a guessed type.
     */
    private const AUTHORIZATION_DOC_TYPE = [
        'LDR'  => '29',
        'PLAW' => '29',
    ];

    /**
     * The holds that a new bank account with a signed authorization can clear. Any other hold (returned
     * payments, account closure, cancelled...) has a different cause, so it is left for a person.
     */
    private const BANK_HOLD_REASONS = [
        'Banking Information Changed',
        'Invalid Bank Account',
        'Authorization Invalid',
        'Authorization Not Complete',
        'Authorization Not Received',
        'Authorization Not Signed',
    ];

    /** The legacy bot's words to Forth. */
    private const HOLD_RELEASE_NOTES = 'Updated authorization uploaded for your review, please release hold. Thank you.';

    public function __construct(
        private readonly PmodExecutionGateway $gateway,
        private readonly bool $allowLiveDraftUpdates = false,
    ) {}

    public function actionType(): PmodActionType
    {
        return PmodActionType::ADD_BANK_ACCOUNT;
    }

    public function handle(PmodWorkItem $workItem): PmodResult
    {
        $bankingUpdate = $workItem->bankingUpdate;

        if (empty($bankingUpdate)) {
            return $this->capture($workItem, 'Add Bank Account requires banking information.', ['reason' => 'missing_banking_info']);
        }

        $requiredFields = ['account_number', 'routing_number', 'account_type'];
        $missingFields  = array_values(array_filter($requiredFields, fn ($f) => empty($bankingUpdate[$f])));

        if (!empty($missingFields)) {
            return $this->capture($workItem, 'Add Bank Account requires: ' . implode(', ', $missingFields), [
                'reason'         => 'missing_required_fields',
                'missing_fields' => $missingFields,
            ]);
        }

        // ABA routing numbers are 9 digits; the legacy bot refused anything else (Len = 9).
        if (preg_match('/^\d{9}$/', (string) $bankingUpdate['routing_number']) !== 1) {
            return $this->capture($workItem, 'Add Bank Account requires a 9-digit routing number.', ['reason' => 'invalid_routing_number']);
        }

        // The legacy bot never changed a bank account without the client's signed authorization: an
        // email with no attachment was archived unprocessed. Here it is sent for manual review instead.
        $authorization = $this->authorizationDocument($workItem);
        if ($authorization === null) {
            return $this->capture($workItem, 'Add Bank Account requires the signed authorization document.', [
                'reason'               => 'missing_authorization_document',
                'attachments_received' => count($workItem->attachments),
            ]);
        }

        $docType = self::AUTHORIZATION_DOC_TYPE[$workItem->company->value] ?? null;
        if ($docType === null) {
            return $this->capture($workItem, sprintf('No authorization document type is set up for %s yet.', $workItem->company->value), [
                'reason'        => 'authorization_document_type_unknown',
                'authorization' => $this->describe($authorization),
            ]);
        }

        if (!$this->allowLiveDraftUpdates || $workItem->dryRun) {
            return $this->capture($workItem, 'Add Bank Account matched but live updates are disabled.', [
                'reason'        => $workItem->dryRun ? 'dry_run_only' : 'live_draft_updates_disabled',
                'banking_data'  => array_keys($bankingUpdate),
                'authorization' => $this->describe($authorization) + ['doc_type' => $docType],
            ]);
        }

        // Authorization first, then the bank change. If the upload fails nothing has changed in
        // Forth, so a person can finish it; the reverse order could leave a new account with no
        // authorization on file. (The bot changed the bank first, then uploaded.)
        try {
            $upload = $this->gateway->uploadContactDocument(
                $workItem,
                $authorization['content_base64'],
                $authorization['file_name'],
                'Bank account authorization - client portal request',
                $docType,
            );
        } catch (Throwable $exception) {
            return $this->capture($workItem, 'Uploading the signed authorization failed, so the bank account was not changed.', [
                'reason'        => 'authorization_upload_failed',
                'error'         => $exception->getMessage(),
                'authorization' => $this->describe($authorization) + ['doc_type' => $docType],
            ]);
        }

        $result = $this->gateway->addBankAccount($workItem, [
            'account_number'      => $bankingUpdate['account_number'],
            'routing_number'      => $bankingUpdate['routing_number'],
            'account_type'        => $bankingUpdate['account_type'],
            // bank_name is deliberately NOT sent. Forth derives it from the routing
            // number and 404s the entire request if it is present: "Bank Name will
            // be searched with Routing Number. Do not pass any value for bank_name."
            // Verified against production 2026-08-28 — this was the June failure.
            'account_holder_name' => $bankingUpdate['account_holder_name'] ?? $bankingUpdate['name_on_account'] ?? null,
        ]);

        $hold = $this->releaseHold($workItem);
        $resume = $this->resumePayments($workItem, $hold['result']);

        $noteLines = [
            'Add Bank Account Request:',
            'Request Status: Successful',
            'Name: ' . ($workItem->normalizedPayload['name'] ?? 'Client'),
            'Customer Id: ' . $workItem->contactId,
            'Action: Add Bank Account',
            'Account Type: ' . $bankingUpdate['account_type'],
            'Routing Number: ***' . substr((string) $bankingUpdate['routing_number'], -4),
            'Account Number: ***' . substr((string) $bankingUpdate['account_number'], -4),
            'Authorization: Uploaded (' . $authorization['file_name'] . ')',
            'Gateway Hold: ' . $hold['note'],
            'Payments: ' . $resume['note'],
            'User: ' . ($workItem->requestedBy ?? 'Client'),
        ];

        $this->gateway->createContactNote($workItem, implode("\n", $noteLines));

        return new PmodResult(
            status:   'updated',
            message:  sprintf('Add Bank Account completed for contact [%s].', $workItem->contactId),
            metadata: [
                'action_type'          => $workItem->actionType->value,
                'contact_id'           => $workItem->contactId,
                'account_type'         => $bankingUpdate['account_type'],
                'authorization'        => $this->describe($authorization) + ['doc_type' => $docType],
                'authorization_upload' => $upload,
                'bank_account_result'  => $result,
                'gateway_hold'         => $hold,
                'resume_payments'      => $resume,
            ],
        );
    }

    /**
     * Asks Forth to release the hold, as the legacy bot did after a bank change. The bank account is
     * already changed by now, so a problem here goes in the note instead of failing the request.
     *
     * @return array{result: string, reason: ?string, note: string}
     */
    private function releaseHold(PmodWorkItem $workItem): array
    {
        $reason = null;

        try {
            $hold = $this->gateway->getGatewayHold($workItem);
            if (!$hold['on_hold']) {
                return ['result' => 'not_on_hold', 'reason' => null, 'note' => 'None'];
            }

            $reason = $hold['reason'];
            if (!in_array($reason, self::BANK_HOLD_REASONS, true)) {
                return ['result' => 'needs_review', 'reason' => $reason, 'note' => ($reason ?: 'Unknown reason') . '. Release not requested, please review.'];
            }

            $this->gateway->requestHoldRelease($workItem, self::HOLD_RELEASE_NOTES);

            return ['result' => 'release_requested', 'reason' => $reason, 'note' => $reason . '. Release requested.'];
        } catch (Throwable) {
            // The gateway logged the cause.
            return ['result' => 'failed', 'reason' => $reason, 'note' => 'Release could not be requested, please check the hold in Forth.'];
        }
    }

    /**
     * Resumes the client's payments if they are paused, as the legacy bot did. A hold that still needs a
     * person comes first, so the payments stay paused until someone has looked at it.
     *
     * @return array{result: string, note: string}
     */
    private function resumePayments(PmodWorkItem $workItem, string $holdResult): array
    {
        if (!in_array($holdResult, ['not_on_hold', 'release_requested'], true)) {
            return ['result' => 'skipped', 'note' => 'Not resumed, please check the hold first.'];
        }

        try {
            $result = $this->gateway->resumeContact($workItem->tenantId, $workItem->contactId)['result'];
        } catch (Throwable) {
            // The gateway logged the cause.
            return ['result' => 'failed', 'note' => 'Could not be resumed, please check in Forth.'];
        }

        return ['result' => $result, 'note' => $result === 'resumed' ? 'Resumed' : 'Were not paused'];
    }

    /**
     * The first attachment whose content is valid, non-empty base64.
     *
     * @return array{file_name: string, content_type: ?string, content_base64: string, bytes: int}|null
     */
    private function authorizationDocument(PmodWorkItem $workItem): ?array
    {
        foreach ($workItem->attachments as $attachment) {
            $content = $attachment['content_base64'] ?? null;
            if (!is_string($content) || $content === '') {
                continue;
            }

            $decoded = base64_decode($content, true);
            if ($decoded === false || $decoded === '') {
                continue;
            }

            return [
                'file_name'      => (string) ($attachment['file_name'] ?? 'Bank authorization.pdf'),
                'content_type'   => isset($attachment['content_type']) ? (string) $attachment['content_type'] : null,
                'content_base64' => $content,
                'bytes'          => strlen($decoded),
            ];
        }

        return null;
    }

    /**
     * What the result and notes may say about the authorization: never its content.
     *
     * @param array{file_name: string, content_type: ?string, bytes: int} $authorization
     * @return array{file_name: string, content_type: ?string, bytes: int}
     */
    private function describe(array $authorization): array
    {
        return [
            'file_name'    => $authorization['file_name'],
            'content_type' => $authorization['content_type'],
            'bytes'        => $authorization['bytes'],
        ];
    }

    /** @param array<string, mixed> $metadata */
    private function capture(PmodWorkItem $workItem, string $message, array $metadata): PmodResult
    {
        $this->gateway->createContactNote($workItem, implode("\n", [
            'PMOD Add Bank Account requires manual review.',
            'Reason: ' . $message,
            'Contact ID: ' . $workItem->contactId,
            'Requested By: ' . $workItem->requestedBy,
        ]));

        return new PmodResult(
            status:   'captured_for_manual_review',
            message:  $message,
            metadata: [...$metadata, 'action_type' => $workItem->actionType->value, 'contact_id' => $workItem->contactId],
        );
    }
}
