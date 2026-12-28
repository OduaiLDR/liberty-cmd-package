<?php

declare(strict_types=1);

namespace Cmd\Reports\Console\Commands\GenerateResumePayments;

/**
 * The Forth task that replaces the "Cancellation Audit" email (Rama 2026-12-01).
 *
 * When the Phase 5 cancel routes a client to manual review (scheduled settlement, positive balance
 * with EPF, or a partial settlement void), the Billing Department gets an
 * "NSF - Manual Review for Cancellation" task on the contact instead of an email to one person.
 *
 * Rules agreed with Rama 2026-12-01:
 *  - manual-review clients only (not every NSF-90 client);
 *  - assigned to the "Billing Department" user group, LDR and Progress Law;
 *  - skip when the contact already has an OPEN task of this type (other task types never block);
 *  - the email stops once Billing trusts the tasks (until then a copy goes to billing@ via TblReports).
 *
 * Pure (no I/O) so the rules are unit-tested; GenerateResumePayments::flagForBilling does the calls.
 */
final class BillingReviewTask
{
    public const TITLE = 'NSF - Manual Review for Cancellation';

    /**
     * Forth task type per tenant: the TASK_ITEMS id, sent as the API's `defined_task`.
     * "NSF - Manual Review for Cancellation", created by Rama 2026-12-01 (confirmed in Snowflake
     * TASK_ITEMS: LDR 50781, Progress Law 50782). Set a tenant to 0 to switch its task path off:
     * every manual-review client is then emailed instead.
     */
    public const TASK_TYPE_ID = ['ldr' => 50781, 'plaw' => 50782];

    /**
     * Forth user group "Billing Department" per tenant (USERS_GROUPS.ID). Read back from
     * GET tasks/{id} on existing Billing tasks as assigned_to {object: team, id} + team_id.
     */
    public const BILLING_TEAM_ID = ['ldr' => 26913, 'plaw' => 30180];

    /**
     * TblReports Report_Name for the email (rollout copy + failure fallback). Deliberately NOT
     * 'ResumePayments': the recap looks up that name too, so sharing it would mail the recap list.
     */
    public const REPORT_NAME = 'Cancellation Audit';

    /** Used only when TblReports has no rows for the company, so a failed task is never silent. */
    public const FALLBACK_EMAIL = [
        'ldr' => 'billing@libertydebtrelief.com',
        'plaw' => 'billing@progresslaw.com',
    ];

    public static function typeId(string $tenant): int
    {
        return self::TASK_TYPE_ID[strtolower($tenant)] ?? 0;
    }

    public static function teamId(string $tenant): int
    {
        $team = self::BILLING_TEAM_ID[strtolower($tenant)] ?? null;
        if ($team === null) {
            throw new \InvalidArgumentException("No Billing team configured for tenant: {$tenant}");
        }

        return $team;
    }

    public static function fallbackEmail(string $tenant): string
    {
        return self::FALLBACK_EMAIL[strtolower($tenant)] ?? self::FALLBACK_EMAIL['ldr'];
    }

    /**
     * True when $tasks (the `response.results` list of GET contacts/{id}/tasks) holds an OPEN task
     * of $typeId. Only this task type blocks a new one (Rama 2026-12-01).
     *
     * @param list<mixed> $tasks
     */
    public static function hasOpenTask(array $tasks, int $typeId): bool
    {
        if ($typeId <= 0) {
            return false;
        }

        foreach ($tasks as $task) {
            if (!is_array($task) || (string) ($task['defined_task'] ?? '') !== (string) $typeId) {
                continue;
            }
            if (!self::isCompleted($task)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What to do for a manual-review client, given GET contacts/{id}/tasks.
     *
     * Forth returns only the contact's OLDEST 100 tasks and ignores page/limit/per_page/perPage
     * (verified 2026-12-01: 152 tasks gave 100 back with count "152"). A newer open task (the one
     * we created last week, say) can therefore be missing from the list. When the list is cut off,
     * $openElsewhere decides: the Snowflake TASKS check, returning true/false, or null if it failed.
     *
     * Returns 'open' (skip), 'create', or 'unknown' (can't tell: don't create, email instead,
     * because a duplicate task every weekday is worse than one email).
     *
     * @param array{tasks: list<mixed>, total: int}|null $list null when the Forth call failed
     * @param callable(): ?bool $openElsewhere only called when the list is cut off
     */
    public static function decide(?array $list, int $typeId, callable $openElsewhere): string
    {
        if ($list === null || $typeId <= 0) {
            return 'unknown';
        }
        if (self::hasOpenTask($list['tasks'], $typeId)) {
            return 'open';
        }
        if ($list['total'] <= count($list['tasks'])) {
            return 'create';
        }

        $open = $openElsewhere();

        return $open === null ? 'unknown' : ($open ? 'open' : 'create');
    }

    /**
     * Forth marks a completed task with task_completed "1" and a task_completed_by user; an open one
     * has "0" and null (they agreed on every live row checked 2026-12-01). task_status is "0" for
     * every task, so it is NOT used.
     *
     * @param array<string, mixed> $task
     */
    public static function isCompleted(array $task): bool
    {
        $by = $task['task_completed_by'] ?? null;
        if (is_array($by)) {
            $id = trim((string) ($by['id'] ?? ''));
            if ($id !== '' && $id !== '0') {
                return true;
            }
        }

        return in_array(strtolower(trim((string) ($task['task_completed'] ?? ''))), ['1', 'true', 'yes'], true);
    }

    /**
     * POST /tasks body. $typeId overrides TASK_TYPE_ID (--probe-task-type uses it to test a new
     * type before its id is in code).
     *
     * Assignment, from live LDR tests 2026-12-01: on CREATE, Forth hands a team task to one member of
     * the team in turn (round robin): the two test tasks went to two Billing Department members, and
     * team_id came back "0". To leave a task on the whole team instead, a later PUT tasks/{id} with
     * BOTH a lowercase `"object": "team"` AND team_id does it. Lowercase without team_id clears the
     * assignee.
     *
     * @return array<string, mixed>
     */
    public static function payload(
        string $tenant,
        string $contactId,
        string $dueDate,
        string $note,
        bool $urgent = false,
        ?int $typeId = null,
    ): array {
        $typeId ??= self::typeId($tenant);
        if ($typeId <= 0) {
            throw new \LogicException("Task type for {$tenant} is not configured (BillingReviewTask::TASK_TYPE_ID).");
        }
        if (!ctype_digit($contactId)) {
            throw new \InvalidArgumentException('Contact id must be numeric.');
        }
        if (\DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate) === false) {
            throw new \InvalidArgumentException('Due date must be Y-m-d.');
        }

        $team = self::teamId($tenant);

        return [
            'contact_id' => (int) $contactId,
            'defined_task' => $typeId,
            'title' => ($urgent ? 'URGENT - ' : '') . self::TITLE,
            'task_due_date' => $dueDate,
            'task_note' => $note,
            'assigned_to' => ['object' => 'team', 'id' => $team],
            'team_id' => $team,
        ];
    }

    /** Task note / email body text: what to do, why, and the numbers the old email never had. */
    public static function note(string $reason, float $balance, float $epf, float $settlements, bool $urgent = false): string
    {
        $lead = $urgent
            ? 'URGENT: a settlement void stopped partway. The client was NOT dropped or refunded. Reconcile the settlements and finish the cancel by hand.'
            : 'Client is due to be cancelled for NSF but needs a manual review first.';

        return $lead . "\n"
            . 'Reason: ' . self::plainReason($reason) . "\n"
            // Forth shows the note as one paragraph (line breaks are dropped), so every line ends
            // in a period to keep it readable either way.
            . sprintf(
                'Balance: $%s | EPF: $%s | Scheduled settlements: $%s.',
                number_format($balance, 2),
                number_format($epf, 2),
                number_format($settlements, 2),
            ) . "\n"
            . 'Created automatically by the resume-payments run. Complete this task once the file is handled.';
    }

    /** DppSeleniumService::cancelProgram's manual_audit messages, in words Billing uses. */
    public static function plainReason(string $reason): string
    {
        $r = trim($reason);

        return match (true) {
            str_contains($r, 'EPF_UNVERIFIED') => 'Positive balance with EPF. Verify and refund before cancelling.',
            str_starts_with($r, 'pending settlements') => 'Scheduled settlement still pending. Void or resolve it before cancelling.',
            str_starts_with($r, 'balance >= scheduled settlements') => 'Balance covers the scheduled settlements. Check them before cancelling.',
            $r === '' => 'Manual review required.',
            default => $r,
        };
    }
}
