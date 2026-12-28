<?php

declare(strict_types=1);

namespace Cmd\Reports\Pmod\Actions;

use Cmd\Reports\Pmod\Contracts\PmodActionHandler;
use Cmd\Reports\Pmod\Contracts\PmodCreditorDirectory;
use Cmd\Reports\Pmod\Contracts\PmodExecutionGateway;
use Cmd\Reports\Pmod\Data\PmodResult;
use Cmd\Reports\Pmod\Data\PmodWorkItem;
use Cmd\Reports\Pmod\Enums\PmodActionType;
use Cmd\Reports\Pmod\Support\PmodBusinessDateResolver;
use Cmd\Reports\Pmod\Support\PmodCreditorStatement;

final class AddCreditorAndExtendProgramAction implements PmodActionHandler
{
    public function __construct(
        private readonly PmodExecutionGateway $gateway,
        private readonly bool $allowLiveDraftUpdates = false,
    ) {}

    public function actionType(): PmodActionType
    {
        return PmodActionType::ADD_CREDITOR_AND_EXTEND_PROGRAM;
    }

    public function handle(PmodWorkItem $workItem): PmodResult
    {
        $creditorChange = $workItem->creditorChange;
        $monthsToExtend = (int) ($workItem->normalizedPayload['months_to_extend'] ?? $workItem->creditorChange['months_to_extend'] ?? 0);
        $amount         = $workItem->amount;

        if (empty($creditorChange)) {
            return $this->capture($workItem, 'Add Creditor and Extend Program requires creditor information.', ['reason' => 'missing_creditor_info']);
        }

        if ($monthsToExtend <= 0 || $monthsToExtend > 60) {
            return $this->capture($workItem, 'Add Creditor and Extend Program requires months_to_extend between 1 and 60.', [
                'reason'          => 'invalid_months',
                'months_to_extend' => $monthsToExtend,
            ]);
        }

        if ($amount === null || (float) $amount <= 0) {
            return $this->capture($workItem, 'Add Creditor and Extend Program requires a valid payment amount.', [
                'reason' => 'missing_amount',
            ]);
        }


        // Resolve the creditor BEFORE the live-updates gate. Resolution is a
        // read-only catalogue lookup, so it is safe in dry run - and doing it
        // here is what makes a dry run worth running: the capture below reports
        // the creditor id it WOULD have used. With this after the gate, a dry run
        // exercised none of the resolution logic and proved nothing.
        //
        // The id consumers send cannot be trusted: measured 2026-08-31, only 1 of
        // 4 real payload creditor_ids existed in the catalogue. resolveCreditorId
        // validates a claimed id and falls back to matching the name, failing
        // closed rather than guessing.
        $creditorId = null;

        if ($this->gateway instanceof PmodCreditorDirectory) {
            $creditorId = $this->gateway->resolveCreditorId(
                $workItem->tenantId,
                isset($creditorChange['creditor_id']) ? (string) $creditorChange['creditor_id'] : null,
                (string) ($creditorChange['creditor_name'] ?? ''),
            );
        } else {
            $creditorId = $creditorChange['creditor_id'] ?? null;
        }

        if ($creditorId === null) {
            return $this->capture($workItem, 'Add Creditor and Extend Program could not determine the Forth creditor id.', [
                'reason'         => 'missing_creditor_id',
                'creditor_name'  => $creditorChange['creditor_name'] ?? null,
                'claimed_id'     => $creditorChange['creditor_id'] ?? null,
            ]);
        }

        if (!$this->allowLiveDraftUpdates || $workItem->dryRun) {
            return $this->capture($workItem, 'Add Creditor and Extend Program matched but live updates are disabled.', [
                'reason'      => $workItem->dryRun ? 'dry_run_only' : 'live_draft_updates_disabled',
                'creditor_id' => $creditorId,
                'would_send'  => ["months_to_extend" => $monthsToExtend, "amount" => $amount],
            ]);
        }

        // Forth's own field names, read off a live debt record 2026-08-28. The
        // port had used account_number / balance / original_amount, none of which
        // Forth recognises — the INSERT then failed on non-nullable columns and
        // returned 500 code 1048 ("Column cannot be null"). client_id is added by
        // the gateway. Minimum accepted set confirmed as
        // client_id + creditor + original_debt_amount + current_debt_amount.
        $debtResult = $this->gateway->createDebt($workItem, [
            'creditor'             => $creditorId,
            'original_debt_amount' => $creditorChange['balance'] ?? null,
            'current_debt_amount'  => $creditorChange['balance'] ?? null,
            'og_account_num'       => $creditorChange['account_number'] ?? null,
            // Forth defaults a created debt to enrolled=0, i.e. added to the
            // contact but NOT participating in the program. The VBA handled this
            // by ticking the include checkbox on Edit Debts after creating (the
            // col-13 "Yes" flag, see the working reference 4.4); without it we
            // would extend the payment schedule to cover a creditor that is not
            // actually in the plan. Verified 2026-08-31 that POST /debts accepts
            // enrolled on the create payload and it reads back as 1.
            'enrolled'             => '1',
        ]);

        $debtId = $debtResult['id'] ?? $debtResult['debt_id'] ?? null;

        // Step 2: generate extension drafts after the last existing draft
        $transactions = $this->gateway->getContactTransactions($workItem);
        $lastDate     = null;
        foreach ($transactions as $txn) {
            $d = $txn['process_date'] ?? '';
            // A cancelled draft keeps active = 1 in Forth (verified 2026-08-31), so
            // active alone is not enough - without the cancelled check this would
            // anchor the extension on a draft that is no longer going to be taken.
            if ($txn['type'] === 'D' && $txn['active'] === '1' && empty($txn['cancelled']) && ($lastDate === null || $d > $lastDate)) {
                $lastDate = $d;
            }
        }

        $extensionResults = [];
        $extensionErrors  = [];

        if ($lastDate !== null) {
            for ($i = 1; $i <= $monthsToExtend; $i++) {
                // Measured from the anchor each time, with clamped month
                // arithmetic. The old cursor did `modify('+1 month')` repeatedly,
                // which both overflows a 31st into the next month and then
                // COMPOUNDS that drift on every following iteration (§7.7).
                $processDate = PmodBusinessDateResolver::addMonths($lastDate, $i);
                try {
                    $extensionResults[] = $this->gateway->createDraft($workItem, [
                        'client_id'    => $workItem->contactId,
                        'amount'       => $amount,
                        'process_date' => $processDate,
                        'memo'         => sprintf('Add Creditor Extension - $%s by System Admin', number_format((float) $amount, 2)),
                    ]);
                } catch (\Throwable $e) {
                    $extensionErrors[] = ['date' => $processDate, 'error' => $e->getMessage()];
                }
            }
        }

        $statement = PmodCreditorStatement::file($this->gateway, $workItem, true);

        $noteLines = [
            'Add Creditor and Extend Program Request:',
            'Request Status: ' . (empty($extensionErrors) ? 'Successful' : 'Partial — see errors'),
            'Name: ' . ($workItem->normalizedPayload['name'] ?? 'Client'),
            'Customer Id: ' . $workItem->contactId,
            'Action: Add Creditor and Extend Program',
            'Creditor Name: ' . ($creditorChange['creditor_name'] ?? 'N/A'),
            'Account Number: ' . ($creditorChange['account_number'] ?? 'N/A'),
            'Balance: $' . number_format((float) ($creditorChange['balance'] ?? 0), 2),
            'Months Extended: ' . $monthsToExtend,
            'Drafts Created: ' . count($extensionResults),
            'Monthly Payment: $' . number_format((float) $amount, 2),
            $statement['line'],
            'User: ' . ($workItem->requestedBy ?? 'Client'),
        ];

        $this->gateway->createContactNote($workItem, implode("\n", array_filter($noteLines)));

        return new PmodResult(
            status:   match (true) {
                !empty($extensionErrors) => 'captured_for_manual_review',
                $statement['filed'] === false => 'partial_update',
                default => 'updated',
            },
            message:  sprintf('Add Creditor and Extend Program: debt created, %d draft(s) added for contact [%s].', count($extensionResults), $workItem->contactId),
            metadata: [
                'action_type'      => $workItem->actionType->value,
                'contact_id'       => $workItem->contactId,
                'debt_id'          => $debtId,
                'creditor_name'    => $creditorChange['creditor_name'] ?? null,
                'months_to_extend' => $monthsToExtend,
                'drafts_created'   => count($extensionResults),
                // The ids, not just the count. This action moves money, and
                // without them a run cannot be audited or undone - cleanup after
                // the first live test meant hunting for drafts by memo text.
                'draft_ids'        => array_values(array_filter(array_map(
                    static fn (array $r): ?string => self::extractDraftId($r),
                    $extensionResults,
                ))),
                'extension_errors' => $extensionErrors,
                ...$statement['metadata'],
                ...($statement['filed'] === false ? ['reason' => 'statement_not_filed'] : []),
            ],
        );
    }

    /**
     * The draft id out of a createDraft() response, whatever shape it comes in.
     * ForthPay has been seen returning it flat and nested under `response`, and a
     * dry run returns a `dry_run_...` stub, so every key is tried before giving up.
     *
     * @param array<string, mixed> $response
     */
    private static function extractDraftId(array $response): ?string
    {
        foreach ([$response, $response['response'] ?? []] as $level) {
            if (! is_array($level)) {
                continue;
            }

            foreach (['draft_id', 'id', 'transaction_id'] as $key) {
                $value = $level[$key] ?? null;

                if (is_scalar($value) && trim((string) $value) !== '') {
                    return (string) $value;
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $metadata */
    private function capture(PmodWorkItem $workItem, string $message, array $metadata): PmodResult
    {
        // Filed here too, so the person finishing the request has it.
        $statement = PmodCreditorStatement::file($this->gateway, $workItem, $this->allowLiveDraftUpdates);

        $this->gateway->createContactNote($workItem, implode("\n", array_filter([
            'PMOD Add Creditor and Extend Program requires manual review.',
            'Reason: ' . $message,
            'Contact ID: ' . $workItem->contactId,
            'Requested By: ' . $workItem->requestedBy,
            $statement['line'],
        ])));

        return new PmodResult(
            status:   'captured_for_manual_review',
            message:  $message,
            metadata: [...$metadata, ...$statement['metadata'], 'action_type' => $workItem->actionType->value, 'contact_id' => $workItem->contactId],
        );
    }
}
