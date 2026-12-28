<?php

declare(strict_types=1);

namespace Cmd\Reports\Pmod\Services;

use Cmd\Reports\Console\Commands\GenerateResumePayments\BillingReviewTask;
use Cmd\Reports\Pmod\Contracts\PmodExecutionGateway;
use Cmd\Reports\Pmod\Contracts\PmodTaskGateway;
use Cmd\Reports\Pmod\Data\PmodResult;
use Cmd\Reports\Pmod\Data\PmodWorkItem;
use Cmd\Reports\Pmod\Support\PmodBusinessDateResolver;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Forth task for a client request a person has to finish. When the team completes the task,
 * cmd-runner's pmod:close-finished-tasks marks the request as completed for the client.
 */
final class PmodReviewTaskService
{
    /** Forth's "Payment Modification Manual Review" task type (TASK_ITEMS id), which goes to Billing. */
    private const TASK_TYPE_ID = ['ldr' => 50114, 'plaw' => 50115];

    public function __construct(
        private readonly PmodExecutionGateway $gateway,
        private readonly ?bool $enabled = null,
    ) {
    }

    /** The new task's id, or null when no task is needed or it could not be created. Never throws. */
    public function create(PmodWorkItem $workItem, PmodResult $result): ?string
    {
        $typeId = self::TASK_TYPE_ID[$workItem->tenantId] ?? null;

        if (! ($this->enabled ?? (bool) config('services.pmod.review_tasks', false))
            || ! $this->gateway instanceof PmodTaskGateway
            || $typeId === null
            || $workItem->dryRun
            || ! ctype_digit($workItem->contactId)
            // The same two results the client sees as "in review".
            || ! in_array($result->status, ['captured_for_manual_review', 'partial_update'], true)) {
            return null;
        }

        try {
            $team = BillingReviewTask::teamId($workItem->tenantId);
            $today = (new \DateTimeImmutable('now', new \DateTimeZone('America/Los_Angeles')))->format('Y-m-d');

            return $this->gateway->createTask($workItem->tenantId, [
                'contact_id' => (int) $workItem->contactId,
                'defined_task' => $typeId,
                'title' => 'Payment Modification Manual Review - ' . $this->actionLabel($workItem),
                'task_due_date' => PmodBusinessDateResolver::nextBusinessDay($today),
                'task_note' => $this->note($workItem, $result),
                'assigned_to' => ['object' => 'team', 'id' => $team],
                'team_id' => $team,
            ]);
        } catch (Throwable $e) {
            Log::error('PMOD review task could not be created.', [
                'idempotency_key' => $workItem->idempotencyKey,
                'contact_id' => $workItem->contactId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** Forth shows the note as one paragraph, so every part is a full sentence. */
    private function note(PmodWorkItem $workItem, PmodResult $result): string
    {
        $reason = str_replace('_', ' ', trim((string) ($result->metadata['reason'] ?? '')));

        return implode("\n", array_filter([
            'A client request has to be finished by hand: ' . $this->actionLabel($workItem) . '.',
            $result->status === 'partial_update' ? 'Only part of it was changed automatically.' : '',
            $reason !== '' ? 'Reason: ' . $reason . '.' : '',
            'The details are in the note added to this contact at the same time.',
            'Complete this task only after the change is made in Forth, because the client then sees the request as completed.',
            'If it cannot be done, contact the client and leave this task open.',
            'If another team should do it, reassign this task.',
        ]));
    }

    private function actionLabel(PmodWorkItem $workItem): string
    {
        return ucwords(str_replace('_', ' ', $workItem->actionType->value));
    }
}
