<?php

declare(strict_types=1);

namespace Cmd\Reports\Services;

use Cmd\Reports\Jobs\BuildProspectList;
use Cmd\Reports\Repositories\ProspectListExports;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Goes on with a file that stopped early, into the same file: the same history row, campaign ID and report.
 *
 * Dec 10, 2026: a 200,000-row file stopped at 53,283 rows when its second step failed (the S3 client closed the file
 * that step was writing). Monther: "can we make it continue". Each step of a request carries what the steps before
 * made; this rebuilds that from the history row, opens the row again and queues the next step as the last step
 * would have, so the rest of the rows go into the same file.
 */
final class ProspectListContinuation
{
    /**
     * What going on would do, or why it cannot.
     *
     * @return array{ok: false, reason: string}|array{ok: true, key: string, run_id: string, tenant: string, actor: string, filters: array<string, mixed>, columns: list<string>, as_of: string, requested: int, made: int, files: int, summary: array<string, mixed>, report: array<string, mixed>|null, stopped_reason: string}
     */
    public static function plan(string $campaignId): array
    {
        $file = DB::table('prospect_list_export_files')->where('id', $campaignId)->first();
        if ($file === null) {
            return ['ok' => false, 'reason' => 'No file has that campaign ID.'];
        }
        $row = ProspectListExports::forKey((string) $file->export_key);
        if ($row === null || $row->status !== ProspectListExports::COMPLETED) {
            return ['ok' => false, 'reason' => 'That file is not finished: only a finished file that stopped early can go on.'];
        }
        if ($row->rows_per_file !== null) {
            return ['ok' => false, 'reason' => 'That request was split into several files; only a one-file request can go on.'];
        }
        $summary = json_decode((string) $row->summary, true);
        $columns = json_decode((string) $row->columns, true);
        $filters = json_decode((string) $row->filters, true);
        if (! is_array($summary) || ! isset($summary['stopped_early']['reason']) || ! is_array($columns) || $columns === [] || ! is_array($filters)) {
            return ['ok' => false, 'reason' => 'That file did not stop early.'];
        }
        $requested = (int) $row->row_limit;
        $made = (int) $row->row_count;
        if ($made <= 0 || $made >= $requested) {
            return ['ok' => false, 'reason' => 'That file already has the rows asked for.'];
        }
        if (ProspectListExports::active() !== null) {
            return ['ok' => false, 'reason' => 'Another file is being made; wait until it is done.'];
        }
        // The first step stamped its people on the day the request started, in Los Angeles: later steps skip them.
        $startedOn = Carbon::parse((string) $row->started_at, 'UTC')->setTimezone('America/Los_Angeles')->toDateString();
        $stoppedReason = (string) $summary['stopped_early']['reason'];
        unset($summary['stopped_early']);

        return [
            'ok' => true,
            'key' => (string) $row->export_key,
            'run_id' => (string) $row->run_id,
            'tenant' => (string) $row->tenant,
            'actor' => (string) $row->actor,
            'filters' => $filters,
            'columns' => array_values($columns),
            'as_of' => $startedOn,
            'requested' => $requested,
            'made' => $made,
            'files' => (int) $row->file_count,
            'summary' => $summary,
            'report' => is_array($summary['report'] ?? null) ? self::reportState($summary['report'], $made, $startedOn) : null,
            'stopped_reason' => $stoppedReason,
        ];
    }

    /**
     * Opens the history row again and queues the next step. False when another file started being made meanwhile.
     *
     * @param array{ok: true, key: string, run_id: string, tenant: string, actor: string, filters: array<string, mixed>, columns: list<string>, as_of: string, requested: int, made: int, files: int, summary: array<string, mixed>, report: array<string, mixed>|null, stopped_reason: string} $plan
     */
    public static function start(array $plan): bool
    {
        if (! ProspectListExports::reopen($plan['key'])) {
            return false;
        }
        $store = ProspectListRuns::store();
        $previous = $store->get($plan['key']);
        $store->put($plan['key'], [
            'id' => $plan['run_id'],
            'kind' => 'export',
            'status' => 'pending',
            'count_stage' => null,
            'filter_hash' => ProspectListRuns::fingerprint($plan['filters']),
            'columns' => $plan['columns'],
            'row_limit' => $plan['requested'],
            'rows_per_file' => null,
            'campaign' => is_array($previous) ? ($previous['campaign'] ?? null) : null,
            'as_of' => $plan['as_of'],
        ], ProspectListRuns::RETENTION_SECONDS);
        try {
            BuildProspectList::dispatch($plan['key'], $plan['tenant'], $plan['actor'], $plan['run_id'], $plan['filters'], $plan['columns'],
                $plan['as_of'], $plan['requested'] - $plan['made'], TcpaLitigatorScrubber::required(), null, [
                    'exported_before' => $plan['as_of'],
                    'part' => 2,
                    'requested' => $plan['requested'],
                    'so_far' => ['rows' => $plan['made'], 'files' => $plan['files'], 'summary' => $plan['summary'], 'report' => $plan['report']],
                ]);
        } catch (Throwable $error) {
            // Put everything back as it was: the file stays finished with the rows it has.
            $summary = [...$plan['summary'], 'stopped_early' => ['reason' => $plan['stopped_reason'], 'rows_asked' => $plan['requested']]];
            ProspectListExports::complete($plan['key'], $plan['made'], $plan['files'], $summary);
            $store->put($plan['key'], [...$store->get($plan['key']), 'status' => 'completed', 'count' => $plan['made'], 'file_count' => $plan['files'],
                'rows_per_file' => null, 'export_summary' => $summary], ProspectListRuns::RETENTION_SECONDS);
            throw $error;
        }
        Log::info('Prospect list export goes on by hand from where it stopped.', [
            'export_key' => $plan['key'], 'rows_in_file' => $plan['made'], 'rows_left' => $plan['requested'] - $plan['made'],
            'stopped_reason' => $plan['stopped_reason'],
        ]);

        return true;
    }

    /**
     * The report's running counts, rebuilt from the report the file ended with. The two day sums come back from their
     * averages, which were rounded to a tenth of a day, so the averages of the whole file may move by that much.
     *
     * @param array<string, mixed> $report
     * @return array{latest_tu_file: string|null, today: string, rows: int, net_new: int, no_history: int, older: int, days_since_last_seen: int, days_since_first_seen: int, newest: string|null, oldest: string|null}
     */
    private static function reportState(array $report, int $rows, string $today): array
    {
        $netNew = (int) ($report['net_new'] ?? 0);
        $noHistory = (int) ($report['no_tu_history'] ?? 0);
        $older = max(0, $rows - $netNew - $noHistory);

        return [
            'latest_tu_file' => isset($report['newest_tu_file']) ? (string) $report['newest_tu_file'] : null,
            'today' => $today,
            'rows' => $rows,
            'net_new' => $netNew,
            'no_history' => $noHistory,
            'older' => $older,
            'days_since_last_seen' => (int) round((float) ($report['average_days_since_last_seen'] ?? 0) * $older),
            'days_since_first_seen' => (int) round((float) ($report['average_days_since_first_seen'] ?? 0) * $older),
            'newest' => isset($report['data_as_new_as']) ? (string) $report['data_as_new_as'] : null,
            'oldest' => isset($report['data_as_old_as']) ? (string) $report['data_as_old_as'] : null,
        ];
    }
}
