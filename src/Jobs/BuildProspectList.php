<?php

declare(strict_types=1);

namespace Cmd\Reports\Jobs;

use Cmd\Reports\Repositories\ProspectListExports;
use Cmd\Reports\Repositories\ProspectListRepository;
use Cmd\Reports\Services\ProspectCampaignCsv;
use Cmd\Reports\Services\ProspectListCsvFiles;
use Cmd\Reports\Services\ProspectListFields;
use Cmd\Reports\Services\ProspectListListedPhones;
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
use RuntimeException;
use Throwable;

final class BuildProspectList implements ShouldQueue
{
    use Dispatchable, Queueable;

    public const COUNT_TIMEOUT_SECONDS = 330;
    public const EXPORT_TIMEOUT_SECONDS = SmsExportQueue::JOB_TIMEOUT;

    /** An export stops reading this long before its time limit, to upload the rows made and mark them as sent. */
    public const EXPORT_FINISH_MARGIN_SECONDS = 900;

    /** A request that keeps reaching the time limit is made in at most this many steps, all into the same file. */
    public const MAX_PARTS = 20;

    /**
     * The next step of this request, with the result to finish it with when that step cannot be queued.
     *
     * @var array{row_limit: int, continuation: array<string, mixed>, fallback: array<string, mixed>}|null
     */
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
         * Set on the later steps of a request that reached its time limit. Every step works on the same export (its
         * key, history row, file and campaign ID), so the page shows one file with one report (Monther, Dec 10, 2026:
         * "make sure when make the 200k to show one file in the history and the report one report for this file").
         * Holds the first step's stamp date (people marked as sent on or after it are skipped), this step's number,
         * the rows asked in all and what the steps before made: rows, files, the summary and the report counts.
         *
         * @var array{exported_before: string, part: int, requested: int, so_far?: array{rows: int, files: int, summary: array<string, mixed>, report: array<string, mixed>|null}}|null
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
            $before = $this->continuation['so_far'] ?? null;
            if ($this->columns !== null && $before !== null) {
                if (! ProspectListExports::isRunning($this->key)) {
                    // The request ended while this step waited in the queue (it waited too long): it keeps what the steps
                    // before made, and this step does nothing.
                    $store->put($this->key, [...$run, ...$this->stepsBeforeResult($before, 'time_limit'), 'status' => 'completed'], ProspectListRuns::RETENTION_SECONDS);

                    return;
                }
                ProspectListExports::heartbeat($this->key);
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

            // A request that goes on stays pending under the same key until its last step; this refreshes its time to live.
            $store->put($this->key, $this->next === null ? [...$run, ...$result, 'status' => 'completed'] : $run, ProspectListRuns::RETENTION_SECONDS);
        });
        // Queued only now, after this step's locks are free, so the next step never finds them held.
        $this->startNextStep($store);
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
        // A later step goes on from what the steps before made, so the file and its report cover the whole request.
        $before = $this->continuation['so_far'] ?? null;
        $beforeSummary = $before['summary'] ?? [];
        $rowsBefore = $before['rows'] ?? 0;
        $scrubSummary = $beforeSummary['tcpa_scrub'] ?? ['matched' => 0, 'invalid_phone' => 0];
        $idStream = null;
        // The rows this step made; the file holds $rowsBefore more.
        $count = 0;
        $invalidMobile = $beforeSummary['invalid_mobile'] ?? 0;
        $noMailerId = $beforeSummary['no_mailer_id'] ?? 0;
        $existingContacts = $beforeSummary['existing_contacts'] ?? 0;
        $definitions = ProspectListFields::columns();
        $headers = $campaign === null ? array_map(ProspectListFields::csvHeader(...), $columns) : $columns;
        $campaignIndex = array_search('campaign_id', $columns, true);
        $rowsPerFile = $this->rowsPerFile ?? null;
        // Every file is written like the campaign file Sam sent (Dec 4, 2026): all values quoted, Windows line endings.
        $files = new ProspectListCsvFiles(
            Storage::disk(config('prospect-list-builder.disk')), $this->key, $headers, $rowsPerFile,
            mailerId: $campaign['mailer_id'] ?? null, campaignColumnIndex: $campaignIndex === false ? null : $campaignIndex,
            quoteAll: true, resume: $before === null ? null : ['files' => $before['files'], 'rows' => $before['rows']],
        );
        $useExistingMailerIds = $campaign !== null && ! isset($campaign['mailer_id']);
        // A list with the External ID column gets an ID on every row, as the campaign file does (Monther, Dec 7, 2026:
        // the columns picked on the page make the file); a person without one is left out and the next one takes the place.
        $requireListedMailerId = $campaign === null && in_array('external_system_id', $columns, true);
        $mobileIndex = $campaign === null ? array_search('mobile_number', $columns, true) : false;
        $present = array_fill_keys($columns, 0);
        foreach ($beforeSummary['fields'] ?? [] as $field) {
            if (array_key_exists($field['id'], $present)) {
                $present[$field['id']] = $field['present'];
            }
        }
        $states = $beforeSummary['states'] ?? [];
        $stateIndex = array_search($campaign === null ? 'state' : 'state_code', $columns, true);
        if ($stateIndex === false && $campaign === null) {
            $stateIndex = array_search('state_code', $columns, true);
        }
        // Jobs already queued before this change have no requested size.
        $target = $this->rowLimit ?? 10_000;
        $stepRows = $this->stepRows($target, $stamp);
        $readCap = self::readCap($target, $scrubber === null ? null : TcpaLitigatorScrubber::maxExportRows());
        $offered = 0;
        // Every step of one request reads in the same order: by the rows asked in all, not by what is still missing.
        $requested = $this->continuation['requested'] ?? $target;
        $history = $requested <= ProspectListRepository::HISTORY_MAX_ROWS;
        $report = isset($before['report'])
            ? ProspectListReport::fromState($before['report'])
            : new ProspectListReport($history ? $prospects->latestTuFileDate() : null, now('America/Los_Angeles')->toDateString());
        // Why the export ended before its row count, when it did: the rows made until then are kept (Monther, Dec 8, 2026).
        $stoppedEarly = null;
        $readUntil = Carbon::now()->getTimestamp() + max(0, $this->timeout - self::EXPORT_FINISH_MARGIN_SECONDS);
        $stampedOn = now('America/Los_Angeles');
        // A later part goes on where the part before stopped reading, so nobody it read is read and screened again.
        $resumeAt = $before === null ? null : ($this->continuation['position'] ?? $this->positionAfterFile($prospects, $before));
        // Numbers the vendor found listed are remembered, and a number found listed lately is left out before anything is
        // read for it, without a credit ({@see ProspectListListedPhones}).
        $listedMemory = $scrubber !== null && ProspectListListedPhones::enabled();
        $knownListed = $beforeSummary['known_listed'] ?? 0;
        $skipPhones = $listedMemory ? static function (array $phones) use ($stampedOn, &$knownListed): array {
            $known = ProspectListListedPhones::known($phones, $stampedOn);
            $knownListed += count($known);

            return $known;
        } : null;
        $mailerAfter = ProspectListRepository::mailerIdAfterScreening();
        $mailerIds = [];
        // Where this step's time went, in seconds, for the log (Dec 14, 2026: a 200k file took 5 h 45 min).
        $seconds = ['mailer_ids' => 0.0, 'contacts' => 0.0, 'screening' => 0.0, 'tu_details' => 0.0, 'writing' => 0.0];
        $started = hrtime(true);
        $since = static fn (int $start): float => (hrtime(true) - $start) / 1e9;
        // A campaign row needs the person's mailer ID (Monther, Dec 4, 2026: "all mailer ids"), and so does a list with the
        // External ID column; a person without one is left out and the next person takes the place.
        $withMailerIds = static function (Collection $rows) use ($prospects, $useExistingMailerIds, $requireListedMailerId, $since, &$mailerIds, &$noMailerId, &$seconds): Collection {
            $start = hrtime(true);
            $mailerIds = $useExistingMailerIds ? $prospects->existingMailerIds($rows->pluck('prospect_id')->all()) : [];
            $seconds['mailer_ids'] += $since($start);
            if ($useExistingMailerIds) {
                $withId = $rows->filter(static fn (object $row): bool => trim((string) ($mailerIds[$row->prospect_id] ?? '')) !== '')->values();
            } elseif ($requireListedMailerId) {
                $withId = $rows->filter(static fn (object $row): bool => trim((string) ($row->external_system_id ?? '')) !== '')->values();
            } else {
                return $rows;
            }
            $noMailerId += $rows->count() - $withId->count();

            return $withId;
        };
        try {
            if ($stamp && ($idStream = tmpfile()) === false) {
                throw new RuntimeException('Unable to track prospect list history.');
            }
            try {
                $prospects->eachBatch($this->filters, $queryColumns, $asOf, $stepRows,
                    function (Collection $rows) use ($columns, $queryColumns, $definitions, $stateIndex, $files, $idStream, $scrubber, $campaign, $mobileIndex, $prospects, $readCap, $report, $readUntil, $rowsBefore, $history, $since, $withMailerIds, $mailerAfter, $listedMemory, $stampedOn, &$mailerIds, &$seconds, &$offered, &$scrubSummary, &$count, &$present, &$states, &$invalidMobile, &$existingContacts, &$stoppedEarly): int|false {
                        if ($offered >= $readCap) {
                            return false;
                        }
                        if (Carbon::now()->getTimestamp() >= $readUntil) {
                            $stoppedEarly = 'time_limit';

                            return false;
                        }
                        $rows = $rows->take($readCap - $offered)->values();
                        $offered += $rows->count();
                        if (! $mailerAfter) {
                            // Left out before screening, so no credit is paid for them (Monther, Dec 4, 2026).
                            $rows = $withMailerIds($rows);
                        }
                        // A number that already belongs to a contact of any company is never sent (Sam, Dec 7, 2026). Checked before
                        // screening, so it costs no vendor credit; the next person takes the place.
                        $start = hrtime(true);
                        $phones = $rows->map(static fn (object $row): ?string => ProspectListFields::usPhoneDigits($row->phone ?? null))->filter()->values()->all();
                        $known = $phones === [] ? [] : $prospects->existingContactPhones($phones);
                        if ($known !== []) {
                            $notKnown = $rows->filter(static fn (object $row): bool => ! isset($known[ProspectListFields::usPhoneDigits($row->phone ?? null) ?? '']))->values();
                            $existingContacts += $rows->count() - $notKnown->count();
                            $rows = $notKnown;
                        }
                        $seconds['contacts'] += $since($start);
                        if ($scrubber !== null && $rows->isNotEmpty()) {
                            $start = hrtime(true);
                            $scrubbed = $scrubber->filter($rows);
                            $seconds['screening'] += $since($start);
                            $rows = $scrubbed['rows'];
                            unset($scrubbed['rows']);
                            foreach ($scrubbed as $reason => $dropped) {
                                $scrubSummary[$reason] = ($scrubSummary[$reason] ?? 0) + $dropped;
                            }
                            if ($listedMemory) {
                                ProspectListListedPhones::remember($scrubber->listedInLastBatch(), $stampedOn);
                            }
                        }
                        if ($rows->isNotEmpty()) {
                            // Names, loan amount and the TU history (for the report) are read only for the people still in.
                            $start = hrtime(true);
                            $rows = $prospects->addDetails($rows->values(), $queryColumns, $history);
                            $seconds['tu_details'] += $since($start);
                        }
                        if ($mailerAfter) {
                            $rows = $withMailerIds($rows);
                        }
                        $start = hrtime(true);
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
                        ProspectListExports::progress($this->key, $rowsBefore + $count);
                        $seconds['writing'] += $since($start);

                        return count($writtenIds);
                    }, $history, $this->continuation['exported_before'] ?? null, $resumeAt, detailsAfter: true, skipPhones: $skipPhones);
            } catch (Throwable $error) {
                // Dec 8, 2026: a database timeout stopped a 100k file after 56 minutes and threw away 43,561 screened rows,
                // with their vendor credits. Rows already written stay: the file is finished with them and marked as stopped
                // early, and another file can be made for the rest. Nothing made yet, or any other error, still fails the export.
                if ($rowsBefore + $count === 0 || ! self::keepsRowsMade($error)) {
                    throw $error;
                }
                $stoppedEarly = $error instanceof TcpaScrubUnavailable ? 'tcpa_scrub' : 'database';
                // The class and code only: a database error message can carry the phone numbers of its query.
                Log::warning('Prospect list export stopped early; keeping the rows already made.', [
                    'export_key' => $this->key, 'rows' => $rowsBefore + $count, 'row_limit' => $requested, 'reason' => $stoppedEarly,
                    'error' => $error::class, 'code' => $error->getCode(),
                ]);
            }
            if ($stoppedEarly === null && $count >= $stepRows && $count < $target) {
                // The step made all its rows and the file needs more: from here on it is a step that reached its time limit.
                $stoppedEarly = 'time_limit';
            }
            $read = $since($started);
            $start = hrtime(true);
            $fileCount = $files->finish(allowEmpty: $scrubber === null && $campaign === null);
            $seconds['upload'] = $since($start);

            $start = hrtime(true);
            if (is_resource($idStream) && $count > 0) {
                rewind($idStream);
                ProspectListExports::heartbeat($this->key);
                $prospects->stamp($this->idBatches($idStream), $stampedOn);
            }
            $seconds['marking_sent'] = $since($start);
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

        // Everything below counts the whole file: the steps before and this one.
        $total = $rowsBefore + $count;
        if ($campaignIndex !== false) {
            $present['campaign_id'] = $total;
        }
        $summary = [
            'fields' => array_map(static fn (string $id, string $label): array => [
                'id' => $id, 'label' => $label, 'present' => $present[$id],
            ], $columns, $headers),
            'states' => $states,
            'existing_contacts' => $existingContacts,
        ];
        if ($listedMemory || $knownListed > 0) {
            // People left out without screening: their number was found listed lately (no credit paid).
            $summary['known_listed'] = $knownListed;
        }
        if ($scrubber !== null || isset($beforeSummary['tcpa_scrub'])) {
            $summary['tcpa_scrub'] = $scrubSummary;
        }
        if ($campaign !== null || $mobileIndex !== false) {
            $summary['invalid_mobile'] = $invalidMobile;
        }
        if ($useExistingMailerIds || $requireListedMailerId) {
            $summary['no_mailer_id'] = $noMailerId;
        }
        if (isset($present['external_system_id'])) {
            $summary['missing_mailer_id'] = $total - $present['external_system_id'];
        }
        $summary['report'] = $history ? $report->summary($summary['tcpa_scrub'] ?? null) : null;

        Log::info('Prospect list exported.', [
            'id' => $this->id, 'tenant' => $this->tenant, 'actor' => $this->actor, 'export_key' => $this->key,
            'filter_keys' => array_keys($this->filters), 'field_filters' => array_keys($this->filters['fields'] ?? []),
            'columns' => $columns, 'row_limit' => $this->rowLimit ?? null, 'count' => $count,
            'step' => $this->continuation['part'] ?? 1, 'rows_in_file' => $total,
            'tcpa_scrub' => $summary['tcpa_scrub'] ?? null,
            'invalid_mobile' => $summary['invalid_mobile'] ?? null,
            'no_mailer_id' => $summary['no_mailer_id'] ?? null,
            'existing_contacts' => $existingContacts,
            'known_listed' => $knownListed,
            'rows_offered' => $offered,
            'report' => $summary['report'],
            'file_count' => $fileCount, 'rows_per_file' => $rowsPerFile,
            'stopped_early' => $stoppedEarly,
            // Reading the people from the database is what is left of the read once the checks are taken out.
            'seconds' => ['total' => round($since($started), 1),
                'reading' => round($read - $seconds['mailer_ids'] - $seconds['contacts'] - $seconds['screening'] - $seconds['tu_details'] - $seconds['writing'], 1),
                ...array_map(static fn (float $spent): float => round($spent, 1), $seconds)],
        ]);

        arsort($summary['states']);
        $result = ['count' => $total, 'file_count' => $fileCount, 'rows_per_file' => $rowsPerFile, 'export_summary' => $summary];
        $stopped = $result;
        if ($stoppedEarly !== null) {
            $stopped['export_summary']['stopped_early'] = ['reason' => $stoppedEarly, 'rows_asked' => $requested];
        }
        // A request that reached the time limit goes on in a next step with the rows still missing (Monther, Dec 8, 2026:
        // "dont stop even when put 500k file"), into the same file. A stop on a database or screening failure is left for
        // the user to decide.
        $this->next = $stoppedEarly === 'time_limit' && $count < $target
            ? $this->planNextStep($stamp, $target - $count, $stampedOn->toDateString(), $requested, [
                'rows' => $total, 'files' => $fileCount, 'summary' => $summary, 'report' => $history ? $report->state() : null,
            ], $prospects->lastPosition())
            : null;
        if ($this->next === null) {
            ProspectListExports::complete($this->key, $total, $fileCount, $stopped['export_summary']);
        } else {
            // The row keeps running with this step's totals, to end with if the next step never comes.
            ProspectListExports::checkpoint($this->key, $total, $fileCount, $stopped['export_summary']);
            // Used only when the next step cannot be queued: then the request ends here with what it has.
            $this->next['fallback'] = $stopped;
        }
        try {
            $files->commit();
        } catch (Throwable $cleanupError) {
            // Only a backup copy is left behind; the file itself is complete.
            report($cleanupError);
        }

        return $stopped;
    }

    /**
     * How many people one step may read for $target rows. Rows left out (no mailer ID, no US mobile, screening) are
     * replaced by the next people, up to this many in all: every screened number costs a vendor credit, so a list where
     * most rows drop cannot use up the credits. The runner's limit on screened rows ($maxScreened, vendor credits) holds
     * for the replacements too, at the same rate.
     *
     * About 47% of the numbers drop on the Federal DNC (Dec 10, 2026: 46,653 of 100,209), so a file reads about 1.9
     * people a row: a step may read 2.5 a row. Until Dec 14, 2026 it was 1.5 a row and at most $maxScreened (200,000)
     * people, which a 200k file only got past because each 1 h 42 min step started its own count; once a step reads
     * fast (the sorted read), one step reaches the cap and a 200k file would end near 106,000 rows.
     */
    public static function readCap(int $target, ?int $maxScreened): int
    {
        $cap = $target + max(2_000, intdiv($target * 3, 2));

        return $maxScreened === null ? $cap : max($target, min($cap, intdiv($maxScreened * 5, 2)));
    }

    /**
     * How many of the $missing rows this step makes. A large file is made in steps of the same size as the largest file
     * made in one go before (200,000 rows, Dec 17, 2026): the people of a step are marked as sent in one transaction, and
     * when that or the upload fails only this step's rows and their vendor credits are lost, not the whole file's. A
     * split file's step ends where one of its files is full, so every file but the last has the rows asked for.
     */
    private function stepRows(int $missing, bool $stamp): int
    {
        $step = (int) config('prospect-list-builder.step_rows', 200_000);
        // Without export history no next step can follow, and a newest mailed pull reads its list from the start in every step.
        if ($step <= 0 || ! $stamp || ! empty($this->filters['fresh_mailed'])) {
            return $missing;
        }
        $rowsPerFile = $this->rowsPerFile ?? null;
        if ($rowsPerFile !== null) {
            $step = max(1, intdiv($step, $rowsPerFile)) * $rowsPerFile;
        }

        return min($missing, $step);
    }

    /**
     * The next step of this request, or null when the request ends here.
     *
     * @param array{rows: int, files: int, summary: array<string, mixed>, report: array<string, mixed>|null} $soFar
     * @param array<string, mixed>|null $position where this step stopped reading ({@see ProspectListRepository::lastPosition()})
     * @return array{row_limit: int, continuation: array<string, mixed>, fallback: array<string, mixed>}|null
     */
    private function planNextStep(bool $stamp, int $remaining, string $stampedOn, int $requested, array $soFar, ?array $position = null): ?array
    {
        if (! $stamp) {
            // Without export history the people of this step would not be marked as sent, and the next step would repeat them.
            Log::info('Prospect list export not continued: export history is off.', ['export_key' => $this->key, 'rows_left' => $remaining]);

            return null;
        }
        $step = ($this->continuation['part'] ?? 1) + 1;
        if ($step > self::MAX_PARTS) {
            Log::warning('Prospect list export not continued: the request reached its last part.', [
                'export_key' => $this->key, 'parts' => self::MAX_PARTS, 'rows_left' => $remaining,
            ]);

            return null;
        }

        return [
            'row_limit' => $remaining,
            'continuation' => [
                // Every later step skips the people of all steps before it, also when the user chose no suppression.
                'exported_before' => $this->continuation['exported_before'] ?? $stampedOn,
                'part' => $step,
                'requested' => $requested,
                'so_far' => $soFar,
                // The next step reads on from here instead of from the start.
                'position' => $position,
            ],
            'fallback' => [],
        ];
    }

    /**
     * Where to go on from when the step before saved no position (it ran before positions were saved, or the file is
     * continued by hand): just after the last person written to the file. Null when that cannot be found; the step then
     * reads from the start, which is still right but screens again the people the steps before left out.
     *
     * @param array{rows: int, files: int} $before
     * @return array<string, mixed>|null
     */
    private function positionAfterFile(ProspectListRepository $prospects, array $before): ?array
    {
        try {
            $last = ProspectListCsvFiles::lastProspectId(Storage::disk(config('prospect-list-builder.disk')), $this->key, (int) $before['files']);
            $position = $last === null ? null : $prospects->positionAfter($last, $this->filters);
        } catch (Throwable $error) {
            report($error);
            $position = null;
        }
        Log::info('Prospect list export step goes on after the last person in its file.', ['export_key' => $this->key, 'found' => $position !== null]);

        return $position;
    }

    /** Queues the next step under the same key, run and history row, so the page keeps showing one file. */
    private function startNextStep(\Illuminate\Cache\Repository $store): void
    {
        if ($this->next === null) {
            return;
        }
        ['row_limit' => $rowsLeft, 'continuation' => $continuation, 'fallback' => $fallback] = $this->next;
        $this->next = null;
        try {
            self::dispatch($this->key, $this->tenant, $this->actor, $this->id, $this->filters, $this->columns, $this->asOfDate,
                $rowsLeft, $this->requireTcpaScrub, $this->rowsPerFile, $continuation);
            ProspectListExports::heartbeat($this->key);
            Log::info('Prospect list export goes on in its next step.', [
                'export_key' => $this->key, 'step' => $continuation['part'], 'rows_in_file' => $continuation['so_far']['rows'], 'rows_left' => $rowsLeft,
            ]);
        } catch (Throwable $error) {
            // The file is finished with the rows made so far and the request ends with them; it frees the page.
            ProspectListExports::complete($this->key, $fallback['count'], $fallback['file_count'], $fallback['export_summary']);
            $run = $store->get($this->key);
            $store->put($this->key, [...(is_array($run) ? $run : []), ...$fallback, 'status' => 'completed'], ProspectListRuns::RETENTION_SECONDS);
            Log::error('Prospect list export could not start its next step.', [
                'export_key' => $this->key, 'step' => $continuation['part'], 'error' => $error::class,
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
        $before = $this->continuation['so_far'] ?? null;
        if ($this->columns !== null && $before !== null) {
            // A later step never deletes the file: it holds the rows of the steps before.
            $this->endWithStepsBefore($before, $error);

            return;
        }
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

    /**
     * A later step failed. The steps before already screened their rows and marked them as sent, so the request ends
     * with them, stopped early, instead of failing as a whole. Which file it ends with follows the export row: while
     * the row still holds the totals of the steps before, the file goes back to what they made; once this step saved
     * its own totals, the file is already this step's and only the leftover backup goes.
     *
     * @param array{rows: int, files: int, summary: array<string, mixed>, report: array<string, mixed>|null} $before
     */
    private function endWithStepsBefore(array $before, ?Throwable $error): void
    {
        $reason = match (true) {
            $error instanceof TcpaScrubUnavailable => 'tcpa_scrub',
            $error instanceof TimeoutExceededException => 'time_limit',
            $error instanceof QueryException, $error instanceof \PDOException => 'database',
            default => 'error',
        };
        $row = ProspectListExports::forKey($this->key);
        $stepSaved = $row !== null && $row->row_count !== null && (int) $row->row_count !== $before['rows'];
        $disk = Storage::disk(config('prospect-list-builder.disk'));
        try {
            if ($stepSaved) {
                ProspectListCsvFiles::dropBackups($disk, $this->key);
            } else {
                ProspectListCsvFiles::restoreStep($disk, $this->key, $this->rowsPerFile ?? null, ['files' => $before['files'], 'rows' => $before['rows']]);
            }
        } catch (Throwable $restoreError) {
            report($restoreError);
        }
        if ($stepSaved) {
            $savedSummary = json_decode((string) $row->summary, true);
            $result = ['count' => (int) $row->row_count, 'file_count' => (int) $row->file_count, 'rows_per_file' => $this->rowsPerFile ?? null,
                'export_summary' => is_array($savedSummary) ? $savedSummary : null];
        } else {
            $result = $this->stepsBeforeResult($before, $reason);
        }
        ProspectListExports::completeIfRunning($this->key, $result['count'], $result['file_count'], $result['export_summary'] ?? []);
        $store = ProspectListRuns::store();
        $run = $store->get($this->key);
        if (is_array($run) && $run['status'] === 'pending') {
            $store->put($this->key, [...$run, ...$result, 'status' => 'completed'], ProspectListRuns::RETENTION_SECONDS);
        }
        Log::warning('Prospect list export step failed; the file keeps the rows of the steps before.', [
            'export_key' => $this->key, 'step' => $this->continuation['part'] ?? null, 'rows' => $result['count'],
            'reason' => $reason, 'error' => $error === null ? null : $error::class,
        ]);
    }

    /**
     * The request as the steps before this one left it, ended early for the given reason.
     *
     * @param array{rows: int, files: int, summary: array<string, mixed>, report: array<string, mixed>|null} $before
     * @return array{count: int, file_count: int, rows_per_file: int|null, export_summary: array<string, mixed>}
     */
    private function stepsBeforeResult(array $before, string $reason): array
    {
        return [
            'count' => $before['rows'],
            'file_count' => $before['files'],
            'rows_per_file' => $this->rowsPerFile ?? null,
            'export_summary' => [...$before['summary'], 'stopped_early' => ['reason' => $reason, 'rows_asked' => $this->continuation['requested'] ?? $before['rows']]],
        ];
    }
}
