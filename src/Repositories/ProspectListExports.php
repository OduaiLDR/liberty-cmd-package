<?php

declare(strict_types=1);

namespace Cmd\Reports\Repositories;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The List Builder's file history, and the guard that lets one file be made at a time.
 *
 * Monther, Dec 7, 2026: after a refresh the page lost the file being made, and nothing stopped a second one. Each export
 * is kept here from the moment it is asked for: the page shows the running one to everybody, Count and Export wait for
 * it, and every finished file stays listed with its report and a download.
 */
final class ProspectListExports
{
    public const RUNNING = 'running';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';

    private const SLOT = 'export';

    /**
     * A running export updates its row after every batch. One that has not done so for this long lost its worker
     * (a restart or a crash before the job could fail), so it no longer holds up the page.
     */
    public const STALE_AFTER_SECONDS = 1800;

    /** False when another file is being made. */
    public static function start(string $key, string $runId, string $tenant, string $actor, array $filters, array $columns, int $rowLimit, ?int $rowsPerFile): bool
    {
        self::releaseStale();
        try {
            self::table()->insert(self::runningRow($key, $runId, $tenant, $actor, $filters, $columns, $rowLimit, $rowsPerFile));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /** Undo start() when the job could not be queued. */
    public static function forget(string $key): void
    {
        self::table()->where('export_key', $key)->where('status', self::RUNNING)->delete();
    }

    public static function active(): ?object
    {
        self::releaseStale();

        return self::table()->where('active_slot', self::SLOT)->first();
    }

    public static function progress(string $key, int $rowsWritten): void
    {
        self::table()->where('export_key', $key)->where('status', self::RUNNING)
            ->update(['rows_written' => $rowsWritten, 'updated_at' => self::now()]);
    }

    public static function heartbeat(string $key): void
    {
        self::table()->where('export_key', $key)->where('status', self::RUNNING)->update(['updated_at' => self::now()]);
    }

    public static function complete(string $key, int $rowCount, int $fileCount, array $summary): void
    {
        unset($summary['fields']);
        $now = self::now();
        self::table()->where('export_key', $key)->update([
            'status' => self::COMPLETED,
            'active_slot' => null,
            'rows_written' => $rowCount,
            'row_count' => $rowCount,
            'file_count' => $fileCount,
            'summary' => json_encode($summary, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'finished_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Finishes one part of a request and starts the next in the same step, so no other file can start in between
     * (a request that reached its time limit goes on in parts). The finished part names the next one in its summary.
     *
     * @return array{0: int, 1: int} the finished and the new export id
     */
    public static function completeAndContinue(string $key, int $rowCount, int $fileCount, array $summary, string $nextKey, string $nextRunId,
        string $tenant, string $actor, array $filters, array $columns, int $rowLimit, ?int $rowsPerFile): array
    {
        return DB::transaction(static function () use ($key, $rowCount, $fileCount, $summary, $nextKey, $nextRunId, $tenant, $actor, $filters, $columns, $rowLimit, $rowsPerFile): array {
            self::complete($key, $rowCount, $fileCount, $summary);
            $exportId = (int) self::table()->where('export_key', $key)->value('id');
            $nextId = (int) self::table()->insertGetId(self::runningRow($nextKey, $nextRunId, $tenant, $actor, $filters, $columns, $rowLimit, $rowsPerFile));
            unset($summary['fields']);
            self::table()->where('export_key', $key)->update([
                'summary' => json_encode([...$summary, 'continued_by' => $nextId], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);

            return [$exportId, $nextId];
        });
    }

    public static function fail(string $key, ?string $reason): void
    {
        $now = self::now();
        self::table()->where('export_key', $key)->where('status', self::RUNNING)->update([
            'status' => self::FAILED,
            'active_slot' => null,
            'failure_reason' => $reason,
            'finished_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @return array{data: list<array<string, mixed>>, page: int, per_page: int, total: int} */
    public static function history(string $tenant, int $page, int $perPage): array
    {
        self::releaseStale();
        $query = self::table()->where('tenant', $tenant);
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->forPage($page, $perPage)->get();
        $parts = $rows->isEmpty() ? collect() : DB::table('prospect_list_export_files')
            ->whereIn('export_key', $rows->pluck('export_key')->all())
            ->orderBy('part_number')
            ->get(['id', 'export_key', 'part_number', 'row_count'])
            ->groupBy('export_key');

        return [
            'data' => $rows->map(static fn (object $row): array => self::present($row, $parts->get($row->export_key, collect())->all()))->values()->all(),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ];
    }

    public static function find(string $tenant, int $id): ?object
    {
        return self::table()->where('tenant', $tenant)->where('id', $id)->first();
    }

    /** @param list<object> $parts */
    public static function present(object $row, array $parts = []): array
    {
        $summary = $row->summary === null ? null : json_decode((string) $row->summary, true);
        $status = (string) $row->status;

        return [
            'id' => (int) $row->id,
            'run_id' => (string) $row->run_id,
            'actor' => (string) $row->actor,
            'status' => $status,
            'filters' => json_decode((string) $row->filters, true),
            'columns' => json_decode((string) $row->columns, true),
            'row_limit' => (int) $row->row_limit,
            'rows_per_file' => $row->rows_per_file === null ? null : (int) $row->rows_per_file,
            'rows_written' => (int) $row->rows_written,
            'row_count' => $row->row_count === null ? null : (int) $row->row_count,
            'file_count' => $row->file_count === null ? null : (int) $row->file_count,
            'summary' => is_array($summary) ? $summary : null,
            'failure_reason' => $row->failure_reason,
            'started_at' => self::time($row->started_at),
            'finished_at' => self::time($row->finished_at),
            // Only a finished file has parts to download; a part row exists from the moment its file was opened.
            'files' => $status === self::COMPLETED ? array_values(array_map(static fn (object $part): array => [
                'part' => (int) $part->part_number,
                'campaign_id' => (string) $part->id,
                'rows' => $part->row_count === null ? null : (int) $part->row_count,
            ], array_filter($parts, static fn (object $part): bool => $part->row_count !== null))) : [],
        ];
    }

    /** @return array<string, mixed> a new export that holds the one file at a time slot */
    private static function runningRow(string $key, string $runId, string $tenant, string $actor, array $filters, array $columns, int $rowLimit, ?int $rowsPerFile): array
    {
        $now = self::now();

        return [
            'export_key' => $key,
            'run_id' => strtolower($runId),
            'tenant' => $tenant,
            'actor' => $actor,
            'active_slot' => self::SLOT,
            'status' => self::RUNNING,
            'filters' => json_encode($filters, JSON_THROW_ON_ERROR),
            'columns' => json_encode(array_values($columns), JSON_THROW_ON_ERROR),
            'row_limit' => $rowLimit,
            'rows_per_file' => $rowsPerFile,
            'rows_written' => 0,
            'started_at' => $now,
            'updated_at' => $now,
        ];
    }

    private static function releaseStale(): void
    {
        $now = self::now();
        self::table()->where('active_slot', self::SLOT)
            ->where('updated_at', '<', $now->copy()->subSeconds(self::STALE_AFTER_SECONDS))
            ->update([
                'status' => self::FAILED,
                'active_slot' => null,
                'failure_reason' => 'stopped',
                'finished_at' => $now,
                'updated_at' => $now,
            ]);
    }

    /** Stored in UTC whatever the app's timezone, so the page can show each user's own time. */
    private static function now(): Carbon
    {
        return Carbon::now('UTC');
    }

    private static function time(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse((string) $value, 'UTC')->utc()->toIso8601ZuluString();
    }

    private static function table(): Builder
    {
        return DB::table('prospect_list_exports');
    }
}
