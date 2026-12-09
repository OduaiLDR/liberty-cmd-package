<?php

declare(strict_types=1);

namespace Cmd\Reports\Jobs;

use Cmd\Reports\Repositories\ProspectListExports;
use Cmd\Reports\Repositories\ProspectListRepository;
use Cmd\Reports\Services\ProspectCampaignCsv;
use Cmd\Reports\Services\ProspectListCsvFiles;
use Cmd\Reports\Services\ProspectListFields;
use Cmd\Reports\Services\ProspectListReport;
use Cmd\Reports\Services\ProspectListRuns;
use Cmd\Reports\Services\SmsExportQueue;
use Cmd\Reports\Services\TcpaLitigatorScrubber;
use Cmd\Reports\Services\TcpaScrubUnavailable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class BuildProspectList implements ShouldQueue
{
    use Dispatchable, Queueable;

    public const COUNT_TIMEOUT_SECONDS = 330;
    public const EXPORT_TIMEOUT_SECONDS = SmsExportQueue::JOB_TIMEOUT;

    /** An export stops reading this long before its time limit, to upload the rows made and mark them as sent. */
    public const EXPORT_FINISH_MARGIN_SECONDS = 900;

    /** A request that keeps reaching the time limit is made in at most this many parts. */
    public const MAX_PARTS = 20;

    /** @var array{key: string, id: string, run: array<string, mixed>, continuation: array{exported_before: string, part: int, continues: int, requested: int}}|null */
    private ?array $next = null;

    public int $tries = 1;
    public int $timeout;
    public bool $failOnTimeout = true;

    public function __construct(
        public string $key,
        public string $tenant,
        public string $actor,
        public string $id,
        public array $filters,
        public ?array $columns,
        public string $asOfDate,
        public ?int $rowLimit = null,
        public bool $requireTcpaScrub = false,
        public ?int $rowsPerFile = null,
        /**
         * Set on the later parts of a request that reached its time limit: the first part's stamp date (people marked
         * as sent on or after it are skipped), this part's number, the export it continues and the rows asked in all.
         *
         * @var array{exported_before: string, part: int, continues: int, requested: int}|null
         */
        public ?array $continuation = null,
    ) {
        $this->timeout = $columns === null ? self::COUNT_TIMEOUT_SECONDS : self::EXPORT_TIMEOUT_SECONDS;
        $this->onQueue(config('prospect-list-builder.queue', 'tu-export'));
    }

    public function handle(ProspectListRepository $prospects): void
    {
        $store = ProspectListRuns::store();
        $store->lock($this->key.':work', $this->timeout + 60)->get(function () use ($store, $prospects): void {
            $run = $store->get($this->key);
            if (! is_array($run) || $run['status'] !== 'pending') {
                return;
            }

            $asOf = Carbon::parse($this->asOfDate, 'America/Los_Angeles');
            if ($this->columns === null) {
                $store->put($this->key, [...$run, 'count_stage' => 'counting'], ProspectListRuns::RETENTION_SECONDS);
                $count = $prospects->count($this->filters, $asOf);
                $store->put($this->key, [...$run, 'count_stage' => 'summarizing', 'count' => $count], ProspectListRuns::RETENTION_SECONDS);
                $diagnostics = null;
                try {
                    $diagnostics = $prospects->diagnostics($this->filters, $asOf);
                } catch (QueryException $error) {
                    report($error);
                }
                $result = ['count' => $count, 'diagnostics' => $diagnostics, 'count_stage' => 'complete'];
            } elseif (config('prospect-list-builder.stamp_exports')) {
                $result = $store->lock('prospect-list:shared-export', $this->timeout + 60)
                    ->block(15, fn (): array => $this->export($prospects, $asOf, true, $run['campaign'] ?? null));
            } else {
                if (! empty($this->filters['fresh_mailed'])) {
                    throw new RuntimeException('Newest mailed exports require export history.');
                }
                if (isset($this->filters['suppression'])) {
                    throw new RuntimeException('Export suppression requires export history.');
                }
                $result = $this->export($prospects, $asOf, false, $run['campaign'] ?? null);
            }

            $store->put($this->key, [...$run, ...$result, 'status' => 'completed'], ProspectListRuns::RETENTION_SECONDS);
            // Queued only now, after the shared export lock is free, so the next part never waits on this one.
            $this->startNextPart($store);
        });
    }

    /** @return array{count: int, file_count: int, rows_per_file: int|null, export_summary: array{fields: list<array{id: string, label: string, present: int}>, states: array<string, int>, invalid_mobile?: int, no_mailer_id?: int, missing_mailer_id?: int, tcpa_scrub?: array{matched: int, invalid_phone: int, federal_dnc?: int, outside_area_codes?: int}, report: array<string, int|float|string|null>|null}} */
    private function export(ProspectListRepository $prospects, Carbon $asOf, bool $stamp, ?array $campaign): array
    {
        $columns = $this->columns ?? [];
        $scrubber = ($this->requireTcpaScrub ?? false) || TcpaLitigatorScrubber::required()
            ? app(TcpaLitigatorScrubber::class)
            : null;
        $queryColumns = $campaign === null ? $columns : ProspectCampaignCsv::PROSPECT_COLUMNS;
        // Every number is checked against our contacts, and screened when the scrub is on.
        if (! in_array('phone', $queryColumns, true)) {
            $queryColumns[] = 'phone';
        }
        $scrubSummary = ['matched' => 0, 'invalid_phone' => 0];
        $idStream = null;
        $count = 0;
        $invalidMobile = 0;
        $noMailerId = 0;
        $existingContacts = 0;
        $definitions = ProspectListFields::columns();
        $headers = $campaign === null ? array_map(ProspectListFields::csvHeader(...), $columns) : $columns;
        $campaignIndex = array_search('campaign_id', $columns, true);
        $rowsPerFile = $this->rowsPerFile ?? null;
        // Every file is written like the campaign file Sam sent (Dec 4, 2026): all values quoted, Windows line endings.
        $files = new ProspectListCsvFiles(
            Storage::disk(config('prospect-list-builder.disk')), $this->key, $headers, $rowsPerFile,
            mailerId: $campaign['mailer_id'] ?? null, campaignColumnIndex: $campaignIndex === false ? null : $campaignIndex,
            quoteAll: true,
        );
        $useExistingMailerIds = $campaign !== null && ! isset($campaign['mailer_id']);
        // A list with the External ID column gets an ID on every row, as the campaign file does (Monther, Dec 7, 2026:
        // the columns picked on the page make the file); a person without one is left out and the next one takes the place.
        $requireListedMailerId = $campaign === null && in_array('external_system_id', $columns, true);
        $mobileIndex = $campaign === null ? array_search('mobile_number', $columns, true) : false;
        $present = array_fill_keys($columns, 0);
        $states = [];
        $stateIndex = array_search($campaign === null ? 'state' : 'state_code', $columns, true);
        if ($stateIndex === false && $campaign === null) {
            $stateIndex = array_search('state_code', $columns, true);
        }
        // Jobs already queued before this change have no requested size.
        $target = $this->rowLimit ?? 10_000;
        // Rows left out (no mailer ID, no US mobile, screening) are replaced by the next people, up to this many in all:
        // every screened number costs a vendor credit, so a list where most rows drop cannot use up the credits.
        $readCap = $target + max(2_000, intdiv($target, 2));
        $maxScreened = $scrubber === null ? null : TcpaLitigatorScrubber::maxExportRows();
        if ($maxScreened !== null) {
            // The runner's limit on screened rows (vendor credits) holds for the replacements too.
            $readCap = max($target, min($readCap, $maxScreened));
        }
        $offered = 0;
        $history = $target <= ProspectListRepository::HISTORY_MAX_ROWS;
        $report = new ProspectListReport($history ? $prospects->latestTuFileDate() : null, now('America/Los_Angeles')->toDateString());
        // Why the export ended before its row count, when it did: the rows made until then are kept (Monther, Dec 8, 2026).
        $stoppedEarly = null;
        $readUntil = Carbon::now()->getTimestamp() + max(0, $this->timeout - self::EXPORT_FINISH_MARGIN_SECONDS);
        $stampedOn = now('America/Los_Angeles');
        try {
            if ($stamp && ($idStream = tmpfile()) === false) {
                throw new RuntimeException('Unable to track prospect list history.');
            }
            try {
                $prospects->eachBatch($this->filters, $queryColumns, $asOf, $target,
                    function (Collection $rows) use ($columns, $definitions, $stateIndex, $files, $idStream, $scrubber, $campaign, $useExistingMailerIds, $requireListedMailerId, $mobileIndex, $prospects, $readCap, $report, $readUntil, &$offered, &$scrubSummary, &$count, &$present, &$states, &$invalidMobile, &$noMailerId, &$existingContacts, &$stoppedEarly): int|false {
                        if ($offered >= $readCap) {
                            return false;
                        }
                        if (Carbon::now()->getTimestamp() >= $readUntil) {
                            $stoppedEarly = 'time_limit';

                            return false;
                        }
                        $rows = $rows->take($readCap - $offered)->values();
                        $offered += $rows->count();
                        $mailerIds = $useExistingMailerIds ? $prospects->existingMailerIds($rows->pluck('prospect_id')->all()) : [];
                        if ($useExistingMailerIds) {
                            // A campaign row needs the person's mailer ID (Monther, Dec 4, 2026: "all mailer ids"). A person without
                            // one is left out before screening and the next person takes the place.
                            $withId = $rows->filter(static fn (object $row): bool => trim((string) ($mailerIds[$row->prospect_id] ?? '')) !== '')->values();
                            $noMailerId += $rows->count() - $withId->count();
                            $rows = $withId;
                        } elseif ($requireListedMailerId) {
                            $withId = $rows->filter(static fn (object $row): bool => trim((string) ($row->external_system_id ?? '')) !== '')->values();
                            $noMailerId += $rows->count() - $withId->count();
                            $rows = $withId;
                        }
                        // A number that already belongs to a contact of any company is never sent (Sam, Dec 7, 2026). Checked before
                        // screening, so it costs no vendor credit; the next person takes the place.
                        $phones = $rows->map(static fn (object $row): ?string => ProspectListFields::usPhoneDigits($row->phone ?? null))->filter()->values()->all();
                        $known = $phones === [] ? [] : $prospects->existingContactPhones($phones);
                        if ($known !== []) {
                            $notKnown = $rows->filter(static fn (object $row): bool => ! isset($known[ProspectListFields::usPhoneDigits($row->phone ?? null) ?? '']))->values();
                            $existingContacts += $rows->count() - $notKnown->count();
                            $rows = $notKnown;
                        }
                        if ($scrubber !== null && $rows->isNotEmpty()) {
                            $scrubbed = $scrubber->filter($rows);
                            $rows = $scrubbed['rows'];
                            unset($scrubbed['rows']);
                            foreach ($scrubbed as $reason => $dropped) {
                                $scrubSummary[$reason] = ($scrubSummary[$reason] ?? 0) + $dropped;
                            }
                        }
                        $writtenIds = [];
                        foreach ($rows as $row) {
                            $cells = $campaign === null
                                ? array_map(static fn (string $field): mixed => ProspectListFields::csvCell($row, $field, $definitions[$field][3]), $columns)
                                : ProspectCampaignCsv::cells($row, $campaign, $mailerIds[$row->prospect_id] ?? null);
                            if ($cells !== null && $mobileIndex !== false && $cells[$mobileIndex] === null) {
                                // The Mobile Number column needs a usable US number, as the campaign file does.
                                $cells = null;
                            }
                            if ($cells === null) {
                                $invalidMobile++;
                                continue;
                            }
                            $report->add($row->first_seen ?? null, $row->last_seen ?? null);
                            foreach ($columns as $index => $field) {
                                if (trim((string) $cells[$index]) !== '') {
                                    $present[$field]++;
                                }
                            }
                            if ($stateIndex !== false) {
                                $state = strtoupper(trim((string) $cells[$stateIndex]));
                                if ($state === '') {
                                    $state = 'Blank';
                                } elseif (preg_match('/\A[A-Z]{2}\z/', $state) !== 1) {
                                    $state = 'Other';
                                }
                                $states[$state] = ($states[$state] ?? 0) + 1;
                            }
                            $files->write($cells, (int) $row->prospect_id);
                            $count++;
                            $writtenIds[] = $row->prospect_id;
                        }
                        if ($writtenIds !== [] && is_resource($idStream)) {
                            $this->writeRow($idStream, $writtenIds);
                        }
                        ProspectListExports::progress($this->key, $count);

                        return count($writtenIds);
                    }, $history, $this->continuation['exported_before'] ?? null);
            } catch (Throwable $error) {
                // Dec 8, 2026: a database timeout stopped a 100k file after 56 minutes and threw away 43,561 screened rows,
                // with their vendor credits. Rows already written stay: the file is finished with them and marked as stopped
                // early, and another file can be made for the rest. Nothing made yet, or any other error, still fails the export.
                if ($count === 0 || ! self::keepsRowsMade($error)) {
                    throw $error;
                }
                $stoppedEarly = $error instanceof TcpaScrubUnavailable ? 'tcpa_scrub' : 'database';
                // The class and code only: a database error message can carry the phone numbers of its query.
                Log::warning('Prospect list export stopped early; keeping the rows already made.', [
                    'export_key' => $this->key, 'rows' => $count, 'row_limit' => $target, 'reason' => $stoppedEarly,
                    'error' => $error::class, 'code' => $error->getCode(),
                ]);
            }
            $fileCount = $files->finish(allowEmpty: $scrubber === null && $campaign === null);

            if (is_resource($idStream) && $count > 0) {
                rewind($idStream);
                ProspectListExports::heartbeat($this->key);
                $prospects->stamp($this->idBatches($idStream), $stampedOn);
            }
        } catch (Throwable $error) {
            try {
                $files->discard();
            } catch (Throwable $cleanupError) {
                report($cleanupError);
            }
            throw $error;
        } finally {
            $files->close();
            if (is_resource($idStream)) {
                fclose($idStream);
            }
        }

        if ($campaignIndex !== false) {
            $present['campaign_id'] = $count;
        }
        $summary = [
            'fields' => array_map(static fn (string $id, string $label): array => [
                'id' => $id, 'label' => $label, 'present' => $present[$id],
            ], $columns, $headers),
            'states' => $states,
            'existing_contacts' => $existingContacts,
        ];
        if ($scrubber !== null) {
            $summary['tcpa_scrub'] = $scrubSummary;
        }
        if ($campaign !== null || $mobileIndex !== false) {
            $summary['invalid_mobile'] = $invalidMobile;
        }
        if ($useExistingMailerIds || $requireListedMailerId) {
            $summary['no_mailer_id'] = $noMailerId;
        }
        if (isset($present['external_system_id'])) {
            $summary['missing_mailer_id'] = $count - $present['external_system_id'];
        }
        $summary['report'] = $history ? $report->summary($summary['tcpa_scrub'] ?? null) : null;
        if ($stoppedEarly !== null) {
            $summary['stopped_early'] = ['reason' => $stoppedEarly, 'rows_asked' => $target];
        }
        if ($this->continuation !== null) {
            $summary['part'] = $this->continuation['part'];
            $summary['continues'] = $this->continuation['continues'];
        }

        Log::info('Prospect list exported.', [
            'id' => $this->id, 'tenant' => $this->tenant, 'actor' => $this->actor, 'export_key' => $this->key,
            'filter_keys' => array_keys($this->filters), 'field_filters' => array_keys($this->filters['fields'] ?? []),
            'columns' => $columns, 'row_limit' => $this->rowLimit ?? null, 'count' => $count,
            'tcpa_scrub' => $summary['tcpa_scrub'] ?? null,
            'invalid_mobile' => $summary['invalid_mobile'] ?? null,
            'no_mailer_id' => $summary['no_mailer_id'] ?? null,
            'existing_contacts' => $existingContacts,
            'rows_offered' => $offered,
            'report' => $summary['report'],
            'file_count' => $fileCount, 'rows_per_file' => $rowsPerFile,
            'stopped_early' => $stoppedEarly,
        ]);

        arsort($summary['states']);
        // A request that reached the time limit goes on in a new part with the rows still missing (Monther, Dec 8, 2026:
        // "dont stop even when put 500k file"). A stop on a database or screening failure is left for the user to decide.
        $this->next = $stoppedEarly === 'time_limit' && $count < $target
            ? $this->planNextPart($stamp, $target - $count, $stampedOn->toDateString(), $campaign)
            : null;
        if ($this->next === null) {
            ProspectListExports::complete($this->key, $count, $fileCount, $summary);
        } else {
            try {
                // One step for both rows, so no other file can start between the parts.
                [$exportId, $nextExportId] = ProspectListExports::completeAndContinue($this->key, $count, $fileCount, $summary,
                    $this->next['key'], $this->next['id'], $this->tenant, $this->actor, $this->filters, $columns, $target - $count, $rowsPerFile);
                $this->next['continuation']['continues'] = $exportId;
                $summary['continued_by'] = $nextExportId;
            } catch (Throwable $error) {
                // The step was undone; this part's file is finished either way, so it ends as stopped early.
                Log::warning('Prospect list export not continued: the next part could not take over.', [
                    'export_key' => $this->key, 'rows_left' => $target - $count, 'error' => $error::class,
                ]);
                $this->next = null;
                ProspectListExports::complete($this->key, $count, $fileCount, $summary);
            }
        }

        return ['count' => $count, 'file_count' => $fileCount, 'rows_per_file' => $rowsPerFile, 'export_summary' => $summary];
    }

    /**
     * The run and job of the next part, or null when the request ends here.
     *
     * @return array{key: string, id: string, run: array<string, mixed>, continuation: array{exported_before: string, part: int, continues: int, requested: int}}|null
     */
    private function planNextPart(bool $stamp, int $remaining, string $stampedOn, ?array $campaign): ?array
    {
        if (! $stamp) {
            // Without export history the people of this part would not be marked as sent, and the next part would repeat them.
            Log::info('Prospect list export not continued: export history is off.', ['export_key' => $this->key, 'rows_left' => $remaining]);

            return null;
        }
        $part = ($this->continuation['part'] ?? 1) + 1;
        if ($part > self::MAX_PARTS) {
            Log::warning('Prospect list export not continued: the request reached its last part.', [
                'export_key' => $this->key, 'parts' => self::MAX_PARTS, 'rows_left' => $remaining,
            ]);

            return null;
        }
        $id = strtolower((string) Str::uuid());

        return [
            'key' => ProspectListRuns::key($this->tenant, $this->actor, $id),
            'id' => $id,
            // The same shape the controller gives a new export.
            'run' => [
                'id' => $id,
                'kind' => 'export',
                'status' => 'pending',
                'count_stage' => null,
                'filter_hash' => ProspectListRuns::fingerprint($this->filters),
                'columns' => $this->columns,
                'row_limit' => $remaining,
                'rows_per_file' => $this->rowsPerFile,
                'campaign' => $campaign,
                'as_of' => $this->asOfDate,
                'continues_run' => $this->id,
            ],
            'continuation' => [
                // Every later part skips the people of all parts before it, also when the user chose no suppression.
                'exported_before' => $this->continuation['exported_before'] ?? $stampedOn,
                'part' => $part,
                'continues' => 0,
                'requested' => $this->continuation['requested'] ?? ($this->rowLimit ?? $remaining),
            ],
        ];
    }

    private function startNextPart(\Illuminate\Cache\Repository $store): void
    {
        if ($this->next === null) {
            return;
        }
        ['key' => $key, 'id' => $id, 'run' => $run, 'continuation' => $continuation] = $this->next;
        $this->next = null;
        try {
            $store->put($key, $run, ProspectListRuns::RETENTION_SECONDS);
            self::dispatch($key, $this->tenant, $this->actor, $id, $this->filters, $this->columns, $this->asOfDate,
                $run['row_limit'], $this->requireTcpaScrub, $this->rowsPerFile, $continuation);
            Log::info('Prospect list export continues in a new part.', [
                'export_key' => $this->key, 'next_export_key' => $key, 'part' => $continuation['part'], 'rows_left' => $run['row_limit'],
            ]);
        } catch (Throwable $error) {
            // This part's file is finished and kept; only the next part could not be queued, so it frees the page.
            ProspectListExports::fail($key, 'not_started');
            $store->forget($key);
            Log::error('Prospect list export could not start its next part.', [
                'export_key' => $this->key, 'next_export_key' => $key, 'error' => $error::class,
            ]);
        }
    }

    /** A database or screening vendor failure part way keeps the rows made; anything else is a real fault and fails. */
    private static function keepsRowsMade(Throwable $error): bool
    {
        return $error instanceof QueryException || $error instanceof \PDOException || $error instanceof TcpaScrubUnavailable;
    }

    /** @param resource $stream */
    private function idBatches($stream): iterable
    {
        while (($ids = fgetcsv($stream, escape: '')) !== false) {
            yield array_map(intval(...), $ids);
        }
    }

    /** @param resource $stream */
    private function writeRow($stream, array $row): void
    {
        if (fputcsv($stream, $row, escape: '') === false) {
            throw new RuntimeException('Unable to write the prospect list.');
        }
    }

    public function failed(?Throwable $error): void
    {
        if ($this->columns !== null) {
            ProspectListExports::fail($this->key, $error instanceof TcpaScrubUnavailable ? 'tcpa_scrub' : null);
        }
        $store = ProspectListRuns::store();
        $run = $store->get($this->key);
        if (is_array($run) && $run['status'] === 'pending') {
            $run['status'] = 'failed';
            if ($error instanceof TcpaScrubUnavailable) {
                $run['failure_reason'] = 'tcpa_scrub';
            }
            $store->put($this->key, $run, ProspectListRuns::RETENTION_SECONDS);
            if ($error instanceof TimeoutExceededException && $this->columns !== null) {
                $disk = Storage::disk(config('prospect-list-builder.disk'));
                $disk->deleteDirectory(ProspectListRuns::membershipDirectory($this->key));
                if (($this->rowsPerFile ?? null) === null) {
                    $disk->delete(ProspectListRuns::artifact($this->key));
                } else {
                    $disk->deleteDirectory(ProspectListRuns::artifactDirectory($this->key));
                }
            }
        }
    }
}
