<?php

declare(strict_types=1);

namespace Cmd\Reports\Http\Controllers;

use Cmd\Reports\Http\Requests\ProspectListRequest;
use Cmd\Reports\Jobs\BuildProspectList;
use Cmd\Reports\Repositories\ProspectListExportFiles;
use Cmd\Reports\Repositories\ProspectListExports;
use Cmd\Reports\Repositories\ProspectListRepository;
use Cmd\Reports\Services\ProspectCampaignCsv;
use Cmd\Reports\Services\ProspectExportInspector;
use Cmd\Reports\Services\ProspectListFields;
use Cmd\Reports\Services\ProspectListRuns;
use Cmd\Reports\Services\TcpaLitigatorScrubber;
use Generator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToReadFile;
use Throwable;

final class ProspectListController
{
    public function catalog(): JsonResponse
    {
        return response()->json(ProspectListFields::catalog());
    }

    public function count(ProspectListRequest $request): JsonResponse
    {
        // A count while a file is being made would read the people that file is still stamping.
        if (ProspectListExports::active() !== null) {
            return $this->exportRunning();
        }

        return $this->submit($request, null, now('America/Los_Angeles')->toDateString());
    }

    public function export(ProspectListRequest $request): JsonResponse
    {
        if ($request->boolean('filters.fresh_mailed') && ! config('prospect-list-builder.stamp_exports')) {
            throw ValidationException::withMessages(['filters.fresh_mailed' => 'Enable export history on the runner to export newest mailed records.']);
        }
        if ($request->validated('filters.suppression') !== null && ! config('prospect-list-builder.stamp_exports')) {
            throw ValidationException::withMessages(['filters.suppression' => 'Export history must be enabled to use suppression.']);
        }

        $count = $this->find($request, $request->validated('count_id'));
        abort_unless($count['kind'] === 'count' && $count['status'] === 'completed'
            && $count['count'] > 0
            && $count['filter_hash'] === ProspectListRuns::fingerprint($request->validated('filters')),
            409, 'Count the current filters before creating a file.');

        $rowLimit = (int) $request->validated('row_limit');
        if ($rowLimit > $count['count']) {
            throw ValidationException::withMessages(['row_limit' => 'Enter a row count that does not exceed the number of matches.']);
        }

        $rowsPerFile = $request->validated('rows_per_file');
        $rowsPerFile = $rowsPerFile === null ? null : (int) $rowsPerFile;
        $campaign = $request->validated('campaign');
        $columns = $campaign === null ? $request->validated('columns') : array_keys(ProspectCampaignCsv::COLUMNS);

        $id = strtolower($request->validated('id'));
        $key = $this->key($request, $id);
        if (ProspectListRuns::store()->get($key) !== null) {
            // The same request again (a retry): answer with the file already being made.
            return $this->submit($request, $columns, $count['as_of'], $rowLimit, $rowsPerFile, $campaign);
        }
        if (! ProspectListExports::start($key, $id, (string) $request->header('X-Prospect-Tenant'), (string) $request->header('X-Prospect-Actor'),
            $request->validated('filters'), $columns, $rowLimit, $rowsPerFile)) {
            return $this->exportRunning();
        }
        try {
            return $this->submit($request, $columns, $count['as_of'], $rowLimit, $rowsPerFile, $campaign);
        } catch (Throwable $error) {
            ProspectListExports::forget($key);
            throw $error;
        }
    }

    /** The file being made right now, for any company; only its own company sees who made it and how far it is. */
    public function active(Request $request): JsonResponse
    {
        $export = ProspectListExports::active();
        if ($export === null) {
            return response()->json(['active' => null])->header('Cache-Control', 'no-store');
        }
        $active = $export->tenant === $request->header('X-Prospect-Tenant')
            ? ProspectListExports::present($export)
            : ['other_tenant' => true, 'status' => ProspectListExports::RUNNING];

        return response()->json(['active' => $active])->header('Cache-Control', 'no-store');
    }

    /** Every file this company made on the page, newest first. */
    public function history(Request $request): JsonResponse
    {
        $page = filter_var($request->query('page', '1'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        $perPage = filter_var($request->query('per_page', '10'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
        if ($page === false || $perPage === false) {
            throw ValidationException::withMessages(['page' => 'Choose a valid page.']);
        }

        return response()->json(ProspectListExports::history((string) $request->header('X-Prospect-Tenant'), $page, $perPage))
            ->header('Cache-Control', 'no-store');
    }

    /** A file from the history, for anyone of the company that made it, as long as the file is still stored. */
    public function historyDownload(Request $request, string $export, ?string $part = null): JsonResponse
    {
        $row = ProspectListExports::find((string) $request->header('X-Prospect-Tenant'), (int) $export);
        abort_unless($row !== null && $row->status === ProspectListExports::COMPLETED, 404);

        return $this->temporaryDownload($request, (string) $row->export_key, (int) $row->file_count, $row->rows_per_file !== null, $part, (string) $row->run_id);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json($this->publicState($this->find($request, $id)));
    }

    public function download(Request $request, string $id, ?string $part = null): JsonResponse
    {
        $run = $this->find($request, $id);
        abort_unless($run['kind'] === 'export' && $run['status'] === 'completed', 404);
        $fileCount = $run['file_count'] ?? (isset($run['export_summary']['tcpa_scrub']) && $run['count'] === 0 ? 0 : 1);

        return $this->temporaryDownload($request, $this->key($request, $id), $fileCount, isset($run['rows_per_file']), $part, (string) $run['id']);
    }

    private function temporaryDownload(Request $request, string $key, int $fileCount, bool $split, ?string $part, string $runId): JsonResponse
    {
        $partNumber = $part === null ? 1 : filter_var($part, FILTER_VALIDATE_INT);
        abort_unless($partNumber !== false && $partNumber >= 1 && $partNumber <= $fileCount, 404);

        $path = ProspectListRuns::artifact($key, $split ? $partNumber : null);
        $disk = Storage::disk(config('prospect-list-builder.disk'));
        abort_unless($disk->exists($path), 404);
        $campaignId = ProspectListExportFiles::find($key, $partNumber);
        // Monther, Dec 7, 2026: files are named like CampaignLeads-1000000005.csv.
        $fileName = $campaignId === null
            ? 'prospect-list-'.$runId.($split ? '-part-'.$partNumber : '').'.csv'
            : 'CampaignLeads-'.$campaignId.'.csv';

        Log::info('Prospect campaign download requested.', [
            'campaign_id' => $campaignId,
            'export_key' => $key,
            'part' => $partNumber,
            'tenant' => $request->header('X-Prospect-Tenant'),
            'actor' => $request->header('X-Prospect-Actor'),
        ]);

        return response()->json([
            'url' => $disk->temporaryUrl($path, now()->addMinutes(5), [
                'ResponseContentDisposition' => 'attachment; filename="'.$fileName.'"',
            ]),
        ])->header('Cache-Control', 'no-store');
    }

    public function inspect(ProspectListRequest $request, string $id, ProspectExportInspector $inspector, ProspectListRepository $prospects): JsonResponse
    {
        $run = $this->find($request, $id);
        abort_unless($run['status'] === 'completed', 404);
        $countPreview = $run['kind'] === 'count';
        $columns = $countPreview ? $request->validated('columns') : $run['columns'];
        abort_unless(is_array($columns), 404);
        $field = $request->validated('field');
        $position = array_search($field, $columns, true);
        if ($position === false) {
            throw ValidationException::withMessages(['field' => 'Choose a column selected for this CSV.']);
        }

        $filter = $request->validated('filter');
        if ($countPreview) {
            $filters = $request->validated('filters');
            abort_unless($run['count'] > 0 && $run['filter_hash'] === ProspectListRuns::fingerprint($filters),
                409, 'Count the current filters before previewing your rows.');
            $plannedRows = min($run['count'], (int) $request->validated('row_limit', $run['count']));
            $previewRows = $prospects->preview($filters, $columns, Carbon::parse($run['as_of']), min(ProspectExportInspector::PREVIEW_ROW_LIMIT, $plannedRows));
            $inspection = $inspector->preview($previewRows, $columns, $position, $filter, $plannedRows);
        } else {
            $type = ProspectCampaignCsv::COLUMNS[$field] ?? ProspectListFields::columns()[$field][3];
            $streams = $this->savedFiles($this->key($request, $id), $run);
            $inspection = $inspector->inspectFiles($streams, $columns, $position, $type, $filter, (int) $run['count']);
        }

        return response()->json($inspection, headers: ['Cache-Control' => 'private, no-store'], options: JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function savedFiles(string $key, array $run): Generator
    {
        $disk = Storage::disk(config('prospect-list-builder.disk'));
        $fileCount = $run['file_count'] ?? 1;
        abort_if($fileCount === 0, 404);
        for ($part = 1; $part <= $fileCount; $part++) {
            $path = ProspectListRuns::artifact($key, isset($run['rows_per_file']) ? $part : null);
            try {
                $stream = $disk->readStream($path);
            } catch (UnableToReadFile) {
                abort(404);
            }
            abort_unless(is_resource($stream), 404);
            try {
                yield $stream;
            } finally {
                fclose($stream);
            }
        }
    }

    private function submit(ProspectListRequest $request, ?array $columns, string $asOfDate, ?int $rowLimit = null, ?int $rowsPerFile = null, ?array $campaign = null): JsonResponse
    {
        $connection = config('queue.default');
        $timeout = $columns === null ? BuildProspectList::COUNT_TIMEOUT_SECONDS : BuildProspectList::EXPORT_TIMEOUT_SECONDS;
        abort_unless($connection === 'database'
            && (int) config('queue.connections.database.retry_after') > $timeout,
            503, 'Prospect list queue is unavailable.');

        $id = strtolower($request->validated('id'));
        $filters = $request->validated('filters');
        $key = $this->key($request, $id);
        $store = ProspectListRuns::store();
        $run = [
            'id' => $id,
            'kind' => $columns === null ? 'count' : 'export',
            'status' => 'pending',
            'count_stage' => $columns === null ? 'queued' : null,
            'filter_hash' => ProspectListRuns::fingerprint($filters),
            'columns' => $columns,
            'row_limit' => $rowLimit,
            'rows_per_file' => $rowsPerFile,
            'campaign' => $campaign,
            'as_of' => $asOfDate,
        ];

        if ($store->add($key, $run, ProspectListRuns::RETENTION_SECONDS)) {
            try {
                BuildProspectList::dispatch(
                    $key,
                    $request->header('X-Prospect-Tenant'),
                    $request->header('X-Prospect-Actor'),
                    $id,
                    $filters,
                    $columns,
                    $asOfDate,
                    $rowLimit,
                    $columns !== null && TcpaLitigatorScrubber::required(),
                    $rowsPerFile,
                );
            } catch (Throwable $error) {
                $store->forget($key);
                throw $error;
            }
        } else {
            $existing = $this->find($request, $id);
            abort_unless($existing['filter_hash'] === $run['filter_hash']
                && $existing['columns'] === $columns && ($existing['row_limit'] ?? null) === $rowLimit
                && ($existing['rows_per_file'] ?? null) === $rowsPerFile
                && ($existing['campaign'] ?? null) === $campaign
                && $existing['kind'] === $run['kind'], 409);
            $run = $existing;
        }

        return response()->json($this->publicState($run), 202);
    }

    private function exportRunning(): JsonResponse
    {
        return response()->json([
            'message' => 'A file is being made. Try again when it is ready.',
            'reason' => 'export_running',
        ], 409);
    }

    private function key(Request $request, string $id): string
    {
        return ProspectListRuns::key($request->header('X-Prospect-Tenant'), $request->header('X-Prospect-Actor'), $id);
    }

    private function find(Request $request, string $id): array
    {
        $run = ProspectListRuns::store()->get($this->key($request, $id));
        abort_unless(is_array($run), 404);

        return $run;
    }

    private function publicState(array $run): array
    {
        return [
            'id' => $run['id'],
            'kind' => $run['kind'],
            'status' => $run['status'],
            'count' => $run['count'] ?? null,
            'count_stage' => $run['count_stage'] ?? null,
            'diagnostics' => $run['diagnostics'] ?? null,
            'export_summary' => $run['export_summary'] ?? null,
            'failure_reason' => $run['failure_reason'] ?? null,
            'file_count' => $run['file_count'] ?? null,
            'rows_per_file' => $run['rows_per_file'] ?? null,
        ];
    }
}
