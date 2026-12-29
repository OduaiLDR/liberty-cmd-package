<?php

declare(strict_types=1);

namespace Cmd\Reports\Repositories;

use Cmd\Reports\Services\ProspectListFields;
use Cmd\Reports\Services\SmsPhoneNumbersSql;
use Cmd\Reports\Services\SmsReceivedDates;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SplTempFileObject;
use Throwable;

class ProspectListRepository extends SqlSrvRepository
{
    private const EXPORT_BATCH_SIZE = 2000;

    /**
     * The TU history (first and last TU file) is looked up for exports up to this size: about 2.5 ms a person. A larger
     * file has no report, so this is never below the most rows an export can ask for (prospect-list-builder.php).
     */
    public const HISTORY_MAX_ROWS = 700_000;

    /** How many people of the newest TU file are checked for net new before the rest of the list is used. */
    private const NET_NEW_WINDOW_MAX_ROWS = 300_000;

    /** A TU file can be imported a few days after its own date, so its people are looked for from a few days earlier. */
    private const NET_NEW_WINDOW_DAYS = 3;

    /** The most people one sorted list holds; a read that needs more lists the next ones after the last. */
    private const SORTED_LIST_MAX_ROWS = 1_000_000;

    /** Seconds to wait before each new try of an export read that timed out; after the last, the error stands. */
    private const TIMEOUT_RETRY_PAUSES = [30, 90];

    /**
     * Same match as the debt lookup (SmsCurrentDebtSql): TU rows at the person's address and zip (TU rows from before
     * Nov 3, 2026 keep a 4-digit zip when it starts with 0) whose first and last names fit the person's name.
     */
    private const TU_HISTORY_SQL = <<<'SQL'
SELECT x.PK AS prospect_id, s.first_seen, s.last_seen
FROM (SELECT DISTINCT TRY_CAST(j.[value] AS int) AS PK FROM OPENJSON(CAST(? AS nvarchar(max))) AS j) AS ids
JOIN dbo.TblProspects AS x ON x.PK = ids.PK
CROSS APPLY (SELECT CASE WHEN LEN(x.Zip) >= 5 THEN LEFT(x.Zip, 5) END AS Zip5) AS c
CROSS APPLY (
    SELECT MIN(u.Creation_Date) AS first_seen, MAX(u.Creation_Date) AS last_seen
    FROM (VALUES (c.Zip5), (CASE WHEN LEFT(c.Zip5, 1) = '0' THEN SUBSTRING(c.Zip5, 2, 4) END)) AS z (Zip)
    JOIN dbo.TblTUData AS u WITH (FORCESEEK(IX_TblTUData_SMS_Identity(ncoaAddr_addrLine1Txt, SMS_Zip5)))
      ON u.ncoaAddr_addrLine1Txt = x.Address AND u.SMS_Zip5 = z.Zip
    WHERE z.Zip IS NOT NULL AND x.Address <> ''
      AND u.ncoaAddr_frstNme <> '' AND u.ncoaAddr_lastNme <> ''
      AND LEFT(x.Client, LEN(u.ncoaAddr_frstNme) + 1) = u.ncoaAddr_frstNme + ' '
      AND RIGHT(x.Client, LEN(u.ncoaAddr_lastNme) + 1) = ' ' + u.ncoaAddr_lastNme
) AS s
WHERE s.first_seen IS NOT NULL
SQL;

    /** @var array<string, string|null> drop name (compared like SQL Server does) => latest send date (Y-m-d) */
    private array $dropSendDates = [];

    /** @var array{0: string|null}|null */
    private ?array $latestTuFile = null;

    /** Set only while a later part of a request is read: people marked as sent on or after this date are skipped. */
    private ?string $exportedBefore = null;

    /**
     * Set only while eachBatch() reads ({@see self::eachBatch()}): whether the rows carry the TU columns and the mailer
     * IDs, and which numbers to leave out before anything is read for them.
     *
     * @var array{tu_columns: bool, mailer_ids: bool, skip: (callable(list<string>): array<string, true>)|null}
     */
    private array $read = ['tu_columns' => true, 'mailer_ids' => true, 'skip' => null];

    /**
     * Where the last read stopped: the last people handed over and taken, in each of the two reads (the net new window,
     * then the whole list). A later part of the request goes on from it, so nobody an earlier part already handed
     * over is read and screened again (Dec 11, 2026: the second part of a 200,000-row file screened the 46,726 numbers
     * the first part had left out on the DNC and TCPA lists all over again, and paid for them again).
     *
     * @var array{phase: 'window'|'main', latest: string|null, window_last: array{record_date: string|null, prospect_id: int|string}|null, window_read: int, main_last: array{record_date?: string|null, prospect_id: int|string}|null}|null
     */
    private ?array $position = null;

    public function count(array $filters, Carbon $asOf): int
    {
        return $this->withQueryTimeout(240, fn (): int => $this->filtered($filters, $asOf)->count());
    }

    /**
     * Hands the export rows to $consume in order, never more than are still needed. $consume returns how many rows
     * it kept (the ones it left out are replaced by the next people), null when it kept them all, or false to stop.
     *
     * With $history every row carries first_seen and last_seen (its first and last TU file, Y-m-d or null), and the
     * people first seen in the newest TU file come first (Sam, Dec 4, 2026: "it needs to always prioritize net news
     * ... This is not a filter this is in the hard code") unless that is switched off ({@see self::netNewFirst()}).
     * Newest mailed pulls keep their own mail-date order.
     *
     * $exportedBefore (Y-m-d) is for the later parts of one request: anyone marked as sent on or after that date, as the
     * earlier parts' people are, is skipped even when the user chose no suppression. It is not a user filter.
     *
     * $resumeAt is where the part before stopped ({@see self::lastPosition()}): the read goes on from there.
     *
     * With $detailsAfter the rows come without what is looked up person by person: first_seen and last_seen (the people
     * of the net new window excepted, who have them already), the TU columns (names, loan amount and any other TU field)
     * and, when mailer IDs are looked up after screening ({@see self::mailerIdAfterScreening()}), the External ID. The
     * caller adds them with addDetails() to the rows it keeps, so the people left out on screening are not looked up
     * (Dec 14, 2026, the first file on the sorted read: the read by PK took 229 of its 503 s, mostly random reads in the
     * 90 GB TU table for the names, and the TU history 68 s, for everyone read while about half drop on screening).
     *
     * $skipPhones gets the 10-digit numbers of each page before its people are read and returns the ones to leave out
     * ({@see \Cmd\Reports\Services\ProspectListListedPhones}); they are not read, offered or counted.
     */
    public function eachBatch(array $filters, array $columns, Carbon $asOf, int $rowLimit, callable $consume, bool $history = false, ?string $exportedBefore = null, ?array $resumeAt = null, bool $detailsAfter = false, ?callable $skipPhones = null): void
    {
        $this->exportedBefore = $exportedBefore;
        $this->position = $resumeAt;
        $this->read = ['tu_columns' => ! $detailsAfter, 'mailer_ids' => ! ($detailsAfter && self::mailerIdAfterScreening()), 'skip' => $skipPhones];
        try {
            $this->readBatches($filters, $columns, $asOf, $rowLimit, $consume, $history, $resumeAt, $detailsAfter);
        } finally {
            $this->exportedBefore = null;
            $this->read = ['tu_columns' => true, 'mailer_ids' => true, 'skip' => null];
        }
    }

    /**
     * Adds to the rows what eachBatch() with $detailsAfter left out, where a row does not carry it yet: the TU columns
     * of $columns (from the person's TU row, as the read's join does), the External ID when $columns has it, and with
     * $history first_seen and last_seen.
     */
    public function addDetails(Collection $rows, array $columns, bool $history): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }
        $tuColumns = self::tuColumns($columns);
        $missingTu = $tuColumns === [] ? new Collection() : $rows->reject(static fn (object $row): bool => property_exists($row, (string) array_key_first($tuColumns)));
        if ($missingTu->isNotEmpty()) {
            $fromTu = static fn (object $row): bool => strcasecmp((string) ($row->loan_source ?? ''), 'TblTUData') === 0 && is_numeric($row->loan_source_pk ?? null);
            $tuPks = $missingTu->filter($fromTu)->map(static fn (object $row): int => (int) $row->loan_source_pk)->unique()->values()->all();
            $tuRows = $tuPks === [] ? [] : $this->tuRows($tuPks, array_values(array_unique($tuColumns)));
            foreach ($missingTu as $row) {
                $tuRow = $fromTu($row) ? ($tuRows[(int) $row->loan_source_pk] ?? null) : null;
                foreach ($tuColumns as $column => $tuColumn) {
                    $row->{$column} = $tuRow?->{$tuColumn} ?? null;
                }
            }
        }
        if (in_array('external_system_id', $columns, true)) {
            $missingIds = $rows->reject(static fn (object $row): bool => property_exists($row, 'external_system_id'));
            if ($missingIds->isNotEmpty()) {
                $mailerIds = $this->existingMailerIds($missingIds->pluck('prospect_id')->all());
                foreach ($missingIds as $row) {
                    $row->external_system_id = isset($mailerIds[$row->prospect_id]) ? trim($mailerIds[$row->prospect_id]) : null;
                }
            }
        }
        if ($history) {
            $missing = $rows->reject(static fn (object $row): bool => property_exists($row, 'first_seen'))->values();
            if ($missing->isNotEmpty()) {
                $this->withTuHistory($missing);
            }
        }

        return $rows;
    }

    /**
     * The TU columns of an export (row property => TblTUData column): the TU fields asked for, and the loan amount.
     *
     * @return array<string, string>
     */
    private static function tuColumns(array $columns): array
    {
        $definitions = ProspectListFields::columns();
        $tu = [];
        foreach ($columns as $column) {
            $source = $column === 'personal_loan_amount' ? 't.'.ProspectListFields::TU_DEBT_COLUMN : ($definitions[$column][1] ?? null);
            if (is_string($source) && str_starts_with($source, 't.')) {
                $tu[$column] = substr($source, 2);
            }
        }

        return $tu;
    }

    /**
     * These TU rows (by PK) with these columns, keyed by PK.
     *
     * @param list<int> $tuPks
     * @param list<string> $tuColumns
     * @return array<int, object>
     */
    protected function tuRows(array $tuPks, array $tuColumns): array
    {
        $query = $this->table('TblTUData', 't')->select(['t.PK', ...array_map(static fn (string $column): string => 't.'.$column, $tuColumns)]);
        $database = $query->getConnection();
        if ($database->getDriverName() === 'sqlsrv') {
            // One plan for every page: the PKs go in as one JSON value, and each TU row is read straight by its PK.
            $query->from(new Expression($query->getGrammar()->wrapTable('TblTUData').' AS [t] WITH (FORCESEEK)'))
                ->joinSub($database->query()->fromRaw('OPENJSON(CAST(? AS nvarchar(max))) AS j', [json_encode($tuPks, JSON_THROW_ON_ERROR)])
                    ->selectRaw('DISTINCT TRY_CAST(j.[value] AS int) AS PK'), 'ids', 'ids.PK', '=', 't.PK');
        } else {
            $query->whereIntegerInRaw('t.PK', $tuPks);
        }
        $rows = [];
        foreach ($this->retryTimedOut(static fn (): Collection => $query->get()) as $row) {
            $rows[(int) $row->PK] = $row;
        }

        return $rows;
    }

    /**
     * Where the last eachBatch() stopped, for the next part of the request: the last people handed over and taken,
     * never people handed over when $consume said stop. Null when nothing was taken and there was nowhere to go on from.
     *
     * @return array{phase: 'window'|'main', latest: string|null, window_last: array{record_date: string|null, prospect_id: int|string}|null, window_read: int, main_last: array{record_date?: string|null, prospect_id: int|string}|null}|null
     */
    public function lastPosition(): ?array
    {
        return $this->position;
    }

    /**
     * A position just after this person in the whole-list read, for a later part whose part before saved none (it ran
     * before positions were saved): it goes on after the last person written to the file. Correct, as everybody before
     * that person in the list was handed over already; the net new people an earlier window read left out may come
     * round once more. Null when the person is gone.
     *
     * @return array{phase: 'main', latest: null, window_last: null, window_read: int, main_last: array{record_date?: string|null, prospect_id: int}}|null
     */
    public function positionAfter(int $prospectId, array $filters): ?array
    {
        $person = $this->table('TblProspects')->where('PK', $prospectId)->first(['PK', 'Creation_Date']);
        if ($person === null) {
            return null;
        }

        return [
            'phase' => 'main',
            'latest' => null,
            'window_last' => null,
            'window_read' => 0,
            'main_last' => empty($filters['recent_first'])
                ? ['prospect_id' => $prospectId]
                : ['record_date' => $person->Creation_Date, 'prospect_id' => $prospectId],
        ];
    }

    /**
     * Whether a new export puts the people first seen in the newest TU file first. Sam, Dec 14, 2026: "please remove the
     * prioritize net new criteria"; the runner setting PROSPECT_LIST_BUILDER_NET_NEW_FIRST=false turns it off.
     */
    public static function netNewFirst(): bool
    {
        return (bool) config('prospect-list-builder.net_new_first', true);
    }

    /**
     * Whether an export lists its people once, in order, and then reads them by PK. Dec 14, 2026 (Query Store, the 200k
     * file running that day): each 2,000-row page sorted the whole list again, scanning the 39.9M-row prospects index for
     * the names, 64 s a page and 81% of the file's time. PROSPECT_LIST_BUILDER_SORTED_READ=false goes back to that read.
     */
    public static function sortedRead(): bool
    {
        return (bool) config('prospect-list-builder.sorted_read', true);
    }

    /**
     * Whether an export looks up mailer IDs only for the people who pass screening. Monther, Dec 4, 2026: a person
     * without one is left out before screening, so no vendor credit is paid for them (about 0.2% of the people read).
     * Dec 14, 2026: the lookup took 116 of the first sorted file's 503 s, for everyone read. Off unless the runner sets
     * PROSPECT_LIST_BUILDER_MAILER_ID_AFTER_SCREENING=true.
     */
    public static function mailerIdAfterScreening(): bool
    {
        return (bool) config('prospect-list-builder.mailer_id_after_screening', false);
    }

    /** The rows whose number the read's skip ({@see self::eachBatch()}) does not leave out. */
    private function withoutSkipped(Collection $rows): Collection
    {
        $skip = $this->read['skip'];
        if ($skip === null || $rows->isEmpty()) {
            return $rows;
        }
        $phones = $rows->map(static fn (object $row): ?string => ProspectListFields::usPhoneDigits($row->phone ?? null))->filter()->unique()->values()->all();
        $skipped = $phones === [] ? [] : $skip($phones);

        return $skipped === [] ? $rows : $rows->reject(static fn (object $row): bool => isset($skipped[ProspectListFields::usPhoneDigits($row->phone ?? null) ?? '']))->values();
    }

    /** Rows read at a time; tests make it small to stop part way. */
    protected function exportBatchSize(): int
    {
        return self::EXPORT_BATCH_SIZE;
    }

    /** How many people one sorted list holds for a read of this many rows; tests make it small to list in several goes. */
    protected function sortedListSize(int $rowLimit): int
    {
        // Rows left out (screening, no mailer ID, contacts) are replaced by the next people: about two read a row written.
        return max($this->exportBatchSize(), min(self::SORTED_LIST_MAX_ROWS, 2 * $rowLimit + $this->exportBatchSize()));
    }

    private function readBatches(array $filters, array $columns, Carbon $asOf, int $rowLimit, callable $consume, bool $history, ?array $resumeAt = null, bool $detailsAfter = false): void
    {
        $this->withQueryTimeout(240, function () use ($filters, $columns, $asOf, $rowLimit, $consume, $history, $resumeAt, $detailsAfter): void {
            if (! empty($filters['fresh_mailed'])) {
                // Newest mailed pulls rank by mail date: they keep no position, and a later part reads them from the start.
                $this->position = null;
                $this->eachFreshBatch($filters, $columns, $asOf, $rowLimit,
                    fn (Collection $rows): mixed => $consume($history && ! $detailsAfter ? $this->withTuHistory($this->withoutSkipped($rows)) : $this->withoutSkipped($rows)));

                return;
            }

            $batchSize = $this->exportBatchSize();
            $remaining = $rowLimit;
            $prepare = $history && ! $detailsAfter ? $this->withTuHistory(...) : null;
            $offered = [];
            // A later part keeps the first part's choice, whatever the setting says now: its position names the newest TU
            // file only when net new people came first. It keeps that file too, so net new means the same in every part.
            $netNewFirst = $resumeAt === null ? self::netNewFirst() : ($resumeAt['latest'] ?? null) !== null;
            $latest = $history && $netNewFirst ? ($resumeAt['latest'] ?? $this->latestTuFileDate()) : null;
            $windowFrom = $latest === null ? null : Carbon::parse($latest)->subDays(self::NET_NEW_WINDOW_DAYS)->toDateString();
            // The window read of the parts before handed over its net new people up to this row; they are not offered again.
            $earlierWindow = $latest === null ? null : ($resumeAt['window_last'] ?? null);
            $windowLast = $earlierWindow;
            $windowRead = (int) ($resumeAt['window_read'] ?? 0);
            if ($latest !== null && ($resumeAt['phase'] ?? 'window') === 'window' && $remaining > 0 && $windowRead < self::NET_NEW_WINDOW_MAX_ROWS) {
                $window = $this->exportQuery($filters, $columns, $asOf)->where('p.Creation_Date', '>=', $windowFrom);
                $windowPeople = $this->filtered($filters, $asOf)->where('p.Creation_Date', '>=', $windowFrom);
                $pages = $this->pages($window, $windowPeople, $filters, $columns, ['recent_first' => true],
                    $windowLast === null ? null : (object) $windowLast, static fn (): int => $batchSize, self::NET_NEW_WINDOW_MAX_ROWS);
                foreach ($pages as [$page, $pageLast, $more]) {
                    $rows = $this->withTuHistory($page);
                    $windowRead += $rows->count();
                    $netNew = $rows->filter(static fn (object $row): bool => $row->first_seen !== null && $row->first_seen >= $latest)->values();
                    foreach ($netNew as $row) {
                        $offered[$row->prospect_id] = true;
                    }
                    $taken = function (object $row) use (&$windowLast, $latest, $windowRead): void {
                        $windowLast = self::positionKey($row, true);
                        $this->position = ['phase' => 'window', 'latest' => $latest, 'window_last' => $windowLast, 'window_read' => $windowRead, 'main_last' => null];
                    };
                    if ($netNew->isNotEmpty() && ! $this->offer($netNew, $remaining, $consume, null, $taken)) {
                        return;
                    }
                    // The whole page is done: a next part reads on after it.
                    $taken($pageLast);
                    if (! $more || $remaining <= 0 || $windowRead >= self::NET_NEW_WINDOW_MAX_ROWS) {
                        break;
                    }
                }
            }

            $recentFirst = ! empty($filters['recent_first']);
            $query = $this->exportQuery($filters, $columns, $asOf);
            if ($earlierWindow !== null) {
                $query->addSelect('p.Creation_Date as listed_on');
            }
            $mainLast = ($resumeAt['phase'] ?? null) === 'main' ? ($resumeAt['main_last'] ?? null) : null;
            $taken = function (object $row) use (&$windowLast, &$windowRead, $latest, $recentFirst): void {
                $this->position = ['phase' => 'main', 'latest' => $latest, 'window_last' => $windowLast, 'window_read' => $windowRead,
                    'main_last' => self::positionKey($row, $recentFirst)];
            };
            if ($remaining <= 0) {
                return;
            }
            // Net new people already handed over are skipped, so read whole pages past them.
            $pageSize = static function () use (&$offered, &$remaining, $earlierWindow, $batchSize): int {
                return $offered === [] && $earlierWindow === null ? min($batchSize, $remaining) : $batchSize;
            };
            $pages = $this->pages($query, $this->filtered($filters, $asOf), $filters, $columns, $filters,
                $mainLast === null ? null : (object) $mainLast, $pageSize, $this->sortedListSize($rowLimit));
            foreach ($pages as [$rows, $pageLast, $more]) {
                $rest = $offered === [] ? $rows : $rows->reject(static fn (object $row): bool => isset($offered[$row->prospect_id]))->values();
                if ($earlierWindow !== null) {
                    $rest = $this->withoutEarlierNetNew($rest, (object) $earlierWindow, (string) $windowFrom, (string) $latest);
                }
                if (($rest->isNotEmpty() && ! $this->offer($rest, $remaining, $consume, $prepare, $taken)) || ! $more) {
                    return;
                }
                $taken($pageLast);
                if ($remaining <= 0) {
                    return;
                }
            }
        });
    }

    /**
     * The pages of one read, in the file's order: each page's rows, its last person (where the page after it starts)
     * and whether more may follow.
     *
     * With the sorted read ({@see self::sortedRead()}) the people are listed once in order, up to $listSize at a time,
     * and each page is then read straight by PK with every filter checked again, so someone changed since the list was
     * made (marked as sent, opted out) is left out. A page can then come back with fewer rows than it asked for, or none,
     * while more follow. Without it every page is its own ordered query on the whole list.
     *
     * @param Builder $query the export rows (exportQuery), without order
     * @param Builder $people the same people (filtered), for the list
     * @param array{recent_first?: mixed} $order
     * @param callable(): int $pageSize
     * @return \Generator<int, array{0: Collection, 1: object, 2: bool}>
     */
    private function pages(Builder $query, Builder $people, array $filters, array $columns, array $order, ?object $after, callable $pageSize, int $listSize): \Generator
    {
        if (! self::sortedRead()) {
            while (true) {
                $size = $pageSize();
                $rows = $this->readExportPage($this->orderRecordPage(clone $query, $order, $size, $after), $filters, $columns);
                if ($rows->isEmpty()) {
                    return;
                }
                $after = $rows->last();
                $more = $rows->count() >= $size;
                yield [$this->withoutSkipped($rows), $after, $more];
                if (! $more) {
                    return;
                }
            }
        }

        $byDate = ! empty($order['recent_first']);
        if ($byDate) {
            // A position of the read is the person's date and PK, as in the read without the list.
            $query = (clone $query)->addSelect('p.Creation_Date as record_date');
        }
        $listSize = max(1, $listSize);
        while (true) {
            [$list, $listed] = $this->listInOrder(clone $people, $filters, $order, $after, $listSize);
            if ($listed === 0) {
                return;
            }
            $lastList = $listed < $listSize;
            $list->rewind();
            for ($read = 0; $read < $listed;) {
                $size = max(1, $pageSize());
                $keys = [];
                while (count($keys) < $size && $read < $listed && is_array($entry = $list->fgetcsv(escape: '')) && $entry !== [null]) {
                    $keys[] = $entry;
                    $read++;
                }
                if ($keys === []) {
                    throw new RuntimeException('The prospect list order could not be read back.');
                }
                $last = $keys[array_key_last($keys)];
                $after = (object) ($byDate
                    ? ['record_date' => $last[1] === '' ? null : $last[1], 'prospect_id' => (int) $last[0]]
                    : ['prospect_id' => (int) $last[0]]);
                $keys = $this->withoutSkippedKeys($keys);
                $rows = $keys === [] ? new Collection() : $this->rowsInListOrder(clone $query, array_map(static fn (array $key): int => (int) $key[0], $keys), $filters, $columns);
                yield [$rows, $after, ! $lastList || $read < $listed];
            }
            if ($lastList) {
                return;
            }
        }
    }

    /**
     * The next $size people of the read after $after, in its order: one query on the prospects table's own columns
     * (the List Builder count index holds them all), stored in a temp file.
     *
     * @return array{0: SplTempFileObject, 1: int} the list (PK, date) and how many it holds
     */
    private function listInOrder(Builder $people, array $filters, array $order, ?object $after, int $size): array
    {
        // With a skip the list holds the numbers too (the columnstore has them), so a skipped person is never read.
        $ranked = $this->orderRecordPage($people->select($this->read['skip'] === null ? ['p.PK as prospect_id'] : ['p.PK as prospect_id', 'p.Phone as phone']), $order, $size, $after);
        $database = $ranked->getConnection();
        $sql = $ranked->toSql();
        if ($database->getDriverName() === 'sqlsrv' && isset($filters['date_from'])) {
            // As readExportPage: a small TOP can select a PK scan through older rows before reaching a recent date range.
            $sql .= " OPTION (USE HINT('DISABLE_OPTIMIZER_ROWGOAL'))";
        }

        return $this->retryTimedOut(function () use ($database, $sql, $ranked): array {
            $list = new SplTempFileObject();
            $listed = 0;
            // Read to the end before the next query: production connections disable MARS.
            foreach ($database->cursor($sql, $ranked->getBindings()) as $row) {
                if ($list->fputcsv([(int) $row->prospect_id, $row->record_date ?? null, $row->phone ?? null], escape: '') === false) {
                    throw new RuntimeException('Unable to store the prospect list order.');
                }
                $listed++;
            }

            return [$list, $listed];
        });
    }

    /**
     * The list entries (PK, date, number) whose number the read's skip does not leave out.
     *
     * @param list<array<int, string|null>> $keys
     * @return list<array<int, string|null>>
     */
    private function withoutSkippedKeys(array $keys): array
    {
        $skip = $this->read['skip'];
        if ($skip === null) {
            return $keys;
        }
        $digits = array_map(static fn (array $key): ?string => ProspectListFields::usPhoneDigits($key[2] ?? null), $keys);
        $phones = array_values(array_unique(array_filter($digits, static fn (?string $phone): bool => $phone !== null)));
        $skipped = $phones === [] ? [] : $skip($phones);
        if ($skipped === []) {
            return $keys;
        }

        return array_values(array_filter($keys, static fn (array $key, int $index): bool => ! isset($skipped[$digits[$index] ?? '']), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * The export rows of these people that still pass every filter, in the order given.
     *
     * @param list<int> $prospectIds
     */
    private function rowsInListOrder(Builder $query, array $prospectIds, array $filters, array $columns): Collection
    {
        $database = $query->getConnection();
        if ($database->getDriverName() === 'sqlsrv') {
            // One plan for every page: the PKs go in as one JSON value, and each person is read straight by PK.
            $query->from(new Expression($query->getGrammar()->wrapTable('TblProspects').' AS [p] WITH (FORCESEEK)'))
                ->joinSub($database->query()->fromRaw('OPENJSON(CAST(? AS nvarchar(max))) AS j', [json_encode($prospectIds, JSON_THROW_ON_ERROR)])
                    ->selectRaw('DISTINCT TRY_CAST(j.[value] AS int) AS PK'), 'ids', 'ids.PK', '=', 'p.PK');
        } else {
            $query->whereIntegerInRaw('p.PK', $prospectIds);
        }
        $found = [];
        foreach ($this->readExportPage($query, $filters, $columns) as $row) {
            $found[(int) $row->prospect_id] = $row;
        }
        $rows = [];
        foreach ($prospectIds as $prospectId) {
            if (isset($found[$prospectId])) {
                $rows[] = $found[$prospectId];
            }
        }

        return new Collection($rows);
    }

    /**
     * Leaves out the net new people the window read of the parts before already handed over: in the net new window
     * and at or before its last row, in its order (newest first, then by PK). The others go on.
     */
    private function withoutEarlierNetNew(Collection $rows, object $windowLast, string $windowFrom, string $latest): Collection
    {
        $lastDate = (string) $windowLast->record_date;
        $lastId = (int) $windowLast->prospect_id;
        $read = $rows->filter(static function (object $row) use ($windowFrom, $lastDate, $lastId): bool {
            $listedOn = $row->listed_on === null ? null : (string) $row->listed_on;
            if ($listedOn === null || $listedOn < $windowFrom) {
                return false;
            }

            return $listedOn > $lastDate || ($listedOn === $lastDate && (int) $row->prospect_id <= $lastId);
        });
        if ($read->isEmpty()) {
            return $rows;
        }
        $history = $this->tuHistory($read->map(static fn (object $row): int => (int) $row->prospect_id)->values()->all());
        $handedOver = [];
        foreach ($read as $row) {
            $firstSeen = $history[(int) $row->prospect_id][0] ?? null;
            if ($firstSeen !== null && $firstSeen >= $latest) {
                $handedOver[(int) $row->prospect_id] = true;
            }
        }

        return $handedOver === [] ? $rows : $rows->reject(static fn (object $row): bool => isset($handedOver[(int) $row->prospect_id]))->values();
    }

    /** @return array{record_date?: string|null, prospect_id: int|string} what the page after this row starts from */
    private static function positionKey(object $row, bool $byDate): array
    {
        return $byDate
            ? ['record_date' => $row->record_date === null ? null : (string) $row->record_date, 'prospect_id' => $row->prospect_id]
            : ['prospect_id' => $row->prospect_id];
    }

    /**
     * @param (callable(Collection): Collection)|null $prepare runs on each part just before it is handed over
     * @return bool whether more rows are wanted
     */
    private function offer(Collection $rows, int &$remaining, callable $consume, ?callable $prepare = null, ?callable $taken = null): bool
    {
        $rows = $rows->values();
        for ($offset = 0; $offset < $rows->count() && $remaining > 0;) {
            $part = $rows->slice($offset, $remaining)->values();
            $offset += $part->count();
            $kept = $consume($prepare === null ? $part : $prepare($part));
            if ($kept === false) {
                return false;
            }
            // The part was taken (written or left out): a next part of the request starts after it.
            if ($taken !== null) {
                $taken($part->last());
            }
            $remaining -= is_int($kept) ? $kept : $part->count();
        }

        return $remaining > 0;
    }

    /**
     * Runs an export read again when SQL Server stops waiting for it. The TU pipeline writes whole TU batches at once,
     * and a read queued behind that can pass its time limit although the same read takes seconds a minute later
     * (Dec 8, 2026: the TU lookup timed out twice while the pipeline was publishing and submitting, which stopped a 100k
     * file after 56 minutes and a 40k file after 20, with their screening credits spent). Any other error is not retried.
     *
     * @template TResult
     * @param callable(): TResult $read
     * @return TResult
     */
    protected function retryTimedOut(callable $read): mixed
    {
        foreach (self::TIMEOUT_RETRY_PAUSES as $attempt => $seconds) {
            try {
                return $read();
            } catch (Throwable $error) {
                if (! self::timedOut($error)) {
                    throw $error;
                }
                Log::warning('Prospect list read timed out; reading again.', ['attempt' => $attempt + 1, 'pause_seconds' => $seconds]);
                $this->pauseBeforeRetry($seconds);
            }
        }

        return $read();
    }

    /** The wait before a read is tried again; tests replace it. */
    protected function pauseBeforeRetry(int $seconds): void
    {
        sleep($seconds);
    }

    private static function timedOut(Throwable $error): bool
    {
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            if (str_contains($message, 'HYT00') || str_contains($message, 'Query timeout expired')) {
                return true;
            }
        }

        return false;
    }

    /** The date of the newest TU file (Y-m-d): the newest Creation_Date among the last TU rows written. */
    public function latestTuFileDate(): ?string
    {
        if ($this->latestTuFile === null) {
            $dates = $this->table('TblTUData')->orderByDesc('PK')->limit(1000)->pluck('Creation_Date')
                ->map(SmsReceivedDates::text(...))->filter();
            $this->latestTuFile = [$dates->max()];
        }

        return $this->latestTuFile[0];
    }

    /** Sets first_seen and last_seen (Y-m-d, or null without a TU row) on each row. */
    private function withTuHistory(Collection $rows): Collection
    {
        // SQL Server returns the IDs as text. (Not map(intval(...)): map passes the key, which intval takes as the base.)
        $history = $this->tuHistory($rows->pluck('prospect_id')->map(static fn (mixed $id): int => (int) $id)->all());
        foreach ($rows as $row) {
            [$row->first_seen, $row->last_seen] = $history[(int) $row->prospect_id] ?? [null, null];
        }

        return $rows;
    }

    /**
     * The first and last TU file each person was in (Y-m-d). People without a TU row are left out.
     *
     * @param list<int> $prospectIds
     * @return array<int, array{0: string, 1: string}>
     */
    public function tuHistory(array $prospectIds): array
    {
        if ($prospectIds === []) {
            return [];
        }
        $database = $this->connection();
        $rows = $database->getDriverName() === 'sqlsrv'
            ? $this->retryTimedOut(fn (): array => $database->select(self::TU_HISTORY_SQL, [json_encode(array_values(array_unique($prospectIds)), JSON_THROW_ON_ERROR)]))
            : $this->matchTuHistory($prospectIds);
        $history = [];
        foreach ($rows as $row) {
            $first = SmsReceivedDates::text($row->first_seen);
            $last = SmsReceivedDates::text($row->last_seen);
            if ($first !== null && $last !== null) {
                $history[(int) $row->prospect_id] = [$first, $last];
            }
        }

        return $history;
    }

    /** TU_HISTORY_SQL's match for databases other than SQL Server (the tests' SQLite). */
    private function matchTuHistory(array $prospectIds): array
    {
        $people = $this->table('TblProspects')->whereIntegerInRaw('PK', $prospectIds)->get(['PK', 'Client', 'Address', 'Zip']);
        $addresses = $people->pluck('Address')->filter(static fn (mixed $address): bool => trim((string) $address) !== '')
            ->map(static fn (mixed $address): string => strtoupper((string) $address))->unique()->values()->all();
        // SQL Server compares text without case; so does this.
        $tuRows = $addresses === [] ? new Collection() : $this->table('TblTUData')
            ->whereIn($this->connection()->raw('UPPER(ncoaAddr_addrLine1Txt)'), $addresses)
            ->get(['ncoaAddr_addrLine1Txt as address', 'SMS_Zip5 as zip', 'ncoaAddr_frstNme as first_name', 'ncoaAddr_lastNme as last_name', 'Creation_Date as created']);
        $byAddress = $tuRows->groupBy(static fn (object $row): string => strtoupper((string) $row->address));
        $matches = [];
        foreach ($people as $person) {
            $zip = (string) $person->Zip;
            if (strlen($zip) < 5 || trim((string) $person->Address) === '') {
                continue;
            }
            $zips = [substr($zip, 0, 5)];
            if ($zip[0] === '0') {
                $zips[] = substr($zip, 1, 4);
            }
            $client = strtoupper((string) $person->Client);
            $dates = [];
            foreach ($byAddress->get(strtoupper((string) $person->Address), []) as $row) {
                $first = strtoupper((string) $row->first_name);
                $last = strtoupper((string) $row->last_name);
                if ($first !== '' && $last !== '' && in_array((string) $row->zip, $zips, true)
                    && str_starts_with($client, $first.' ') && str_ends_with($client, ' '.$last)) {
                    $dates[] = (string) $row->created;
                }
            }
            if ($dates !== []) {
                $matches[] = (object) ['prospect_id' => $person->PK, 'first_seen' => min($dates), 'last_seen' => max($dates)];
            }
        }

        return $matches;
    }

    public function preview(array $filters, array $columns, Carbon $asOf, int $rowLimit): Collection
    {
        return $this->withQueryTimeout(8, function () use ($filters, $columns, $asOf, $rowLimit): Collection {
            if (empty($filters['fresh_mailed']) && ! empty($filters['recent_first']) && $this->projectsTuFields($columns)) {
                $page = $this->rankedRecordPreview($filters, $columns, $asOf, $rowLimit);
            } else {
                $query = $this->exportQuery($filters, $columns, $asOf);
                $page = empty($filters['fresh_mailed'])
                    ? $this->orderRecordPage($query, $filters, $rowLimit)
                    : $this->rankByMailDate($query, $asOf, $rowLimit);
            }

            return $this->readExportPage($page, $filters, $columns);
        });
    }

    private function projectsTuFields(array $columns): bool
    {
        $definitions = ProspectListFields::columns();
        foreach ($columns as $column) {
            if ($column !== 'personal_loan_amount' && str_starts_with($definitions[$column][1] ?? '', 't.')) {
                return true;
            }
        }

        return false;
    }

    private function rankedRecordPreview(array $filters, array $columns, Carbon $asOf, int $rowLimit): Builder
    {
        // Sort the IDs before loading TU fields that are only used in the output.
        $ranked = $this->orderRecordPage(
            $this->filtered($filters, $asOf)->select('p.PK as prospect_id'), $filters, $rowLimit,
        );
        $eligibilityOverrides = array_intersect_key($filters, array_flip(['include_opted_out', 'include_bad_phone', 'include_contacted']));

        return $this->exportQuery($eligibilityOverrides, $columns, $asOf)
            ->joinSub($ranked, 'ranked', static fn (JoinClause $join) => $join->on('ranked.prospect_id', '=', 'p.PK'))
            ->addSelect('ranked.record_date')->orderByDesc('ranked.record_date')->orderBy('p.PK');
    }

    private function orderRecordPage(Builder $query, array $filters, int $size, ?object $lastRow = null): Builder
    {
        if (empty($filters['recent_first'])) {
            return $query->forPageAfterId($size, $lastRow?->prospect_id, 'p.PK');
        }

        if ($lastRow !== null) {
            if ($lastRow->record_date === null) {
                $query->whereNull('p.Creation_Date')->where('p.PK', '>', $lastRow->prospect_id);
            } else {
                $query->where(static function (Builder $page) use ($lastRow): void {
                    $page->where('p.Creation_Date', '<', $lastRow->record_date)
                        ->orWhereNull('p.Creation_Date')
                        ->orWhere(static fn (Builder $sameDate) => $sameDate->where('p.Creation_Date', $lastRow->record_date)
                            ->where('p.PK', '>', $lastRow->prospect_id));
                });
            }
        }

        return $query->addSelect('p.Creation_Date as record_date')->orderByDesc('p.Creation_Date')->orderBy('p.PK')->limit($size);
    }

    private function eachFreshBatch(array $filters, array $columns, Carbon $asOf, int $rowLimit, callable $consume): void
    {
        if ($rowLimit <= 0) {
            return;
        }
        if ($rowLimit <= self::EXPORT_BATCH_SIZE) {
            $query = $this->rankByMailDate($this->exportQuery($filters, $columns, $asOf), $asOf, $rowLimit);
            $rows = $this->readExportPage($query, $filters, $columns);
            if ($rows->isNotEmpty()) {
                $consume($rows);
            }

            return;
        }

        $candidates = $this->filtered($filters, $asOf)->select('p.PK as prospect_id');
        $ranked = $this->rankByMailDate($candidates, $asOf, $rowLimit);
        // Close the SQL cursor before fetching CSV columns. Production connections disable MARS.
        $rankedIds = new SplTempFileObject();
        foreach ($ranked->cursor() as $row) {
            if ($rankedIds->fputcsv([$row->prospect_id, $row->mailed_on], escape: '') === false) {
                throw new RuntimeException('Unable to store the ranked prospect IDs.');
            }
        }
        $rankedIds->rewind();

        $eligibleRows = $this->exportQuery($filters, $columns, $asOf, matchMail: false);
        while (! $rankedIds->eof()) {
            $dates = [];
            while (count($dates) < self::EXPORT_BATCH_SIZE && ($entry = $rankedIds->fgetcsv(escape: '')) !== false && $entry[0] !== null) {
                $dates[(int) $entry[0]] = $entry[1];
            }
            if ($dates === []) {
                return;
            }

            // Recheck eligibility and suppression in case another workflow updated a prospect.
            $page = (clone $eligibleRows)->whereIntegerInRaw('p.PK', array_keys($dates));
            $rows = $this->readExportPage($page, [], $columns)->keyBy('prospect_id');
            $orderedRows = new Collection();
            foreach ($dates as $id => $mailedOn) {
                if ($row = $rows->get($id)) {
                    $row->mailed_on = $mailedOn;
                    $orderedRows->push($row);
                }
            }
            if ($orderedRows->isNotEmpty() && $consume($orderedRows) === false) {
                return;
            }
        }
    }

    /**
     * The numbers, as 10 digits, that already belong to a contact of any company we sync (TblPhoneNumbers, Phone1-4).
     *
     * Sam, Dec 7, 2026: a Progress Law client got a text from a List Builder file. Files relied on TblProspects.Contacted,
     * which a separate job sets now and then; the SMS and mail drop exports check every number live, and so does this.
     *
     * @param list<string> $phones 10-digit numbers
     * @return array<string, true>
     */
    public function existingContactPhones(array $phones): array
    {
        $contacted = [];
        foreach (array_chunk(array_values(array_unique($phones)), 900) as $chunk) {
            $lookups = [];
            // Strings, not numbers: SQL Server would turn the IN list into int and overflow on 11 digits.
            foreach ($chunk as $phone) {
                $lookups[] = (string) $phone;
                $lookups[] = '1'.$phone;
            }
            $contactRows = config('sms-exports.wide_phone_contacts_enabled', false)
                ? $this->connection()->query()->fromRaw(SmsPhoneNumbersSql::from('contact_numbers', '', true))
                : $this->table('TblPhoneNumbers');
            foreach ($contactRows->whereIn('Phone', $lookups)->pluck('Phone') as $phone) {
                $phone = (string) $phone;
                $contacted[strlen($phone) === 11 ? substr($phone, 1) : $phone] = true;
            }
        }

        return $contacted;
    }

    /**
     * @param list<int> $prospectIds
     * @return array<int, string>
     */
    public function existingMailerIds(array $prospectIds): array
    {
        if ($prospectIds === []) {
            return [];
        }

        $linked = $this->table('TblProspects', 'p')
            ->join('TblMailers as m', 'm.PK', '=', 'p.Current_Debt_Source_PK')
            ->whereIntegerInRaw('p.PK', $prospectIds)
            ->where('p.Current_Debt_Source', 'TblMailers')
            ->whereRaw("NULLIF(TRIM(m.External_ID), '') IS NOT NULL")
            ->pluck('m.External_ID', 'p.PK')->all();

        $unlinkedProspectIds = array_diff($prospectIds, array_keys($linked));
        if ($unlinkedProspectIds === []) {
            return $linked;
        }

        // A person mailed more than once has one ID per mailing; the ID of the most recent mailing that went out is used.
        $mailings = $this->table('TblProspects', 'p')
            ->join('TblMailers as m', static function (JoinClause $join): void {
                $join->on('m.Client', '=', 'p.Client')->on('m.Address', '=', 'p.Address')
                    ->whereRaw('m.SMS_Zip5 = SUBSTRING(p.Zip, 1, 5)');
            })
            ->whereIntegerInRaw('p.PK', $unlinkedProspectIds)
            ->where('p.Client', '<>', '')
            ->where('p.Address', '<>', '')
            ->where('p.Zip', 'like', '_____%')
            ->whereRaw("NULLIF(TRIM(m.External_ID), '') IS NOT NULL")
            ->get(['p.PK as prospect_id', 'm.PK as mailer_pk', 'm.External_ID as external_id', 'm.Drop_Name as drop_name']);

        $sendDates = $this->dropSendDates($mailings->pluck('drop_name')->all());
        $today = now('America/Los_Angeles')->toDateString();
        $matched = [];
        $bestRank = [];
        foreach ($mailings as $mailing) {
            $sendDate = $sendDates[self::dropKey($mailing->drop_name)] ?? null;
            // Sent mailings first (newest first), then mailings without a date, then ones still to be sent.
            $rank = [$sendDate === null ? 1 : ($sendDate > $today ? 2 : 0), $sendDate ?? '', (int) $mailing->mailer_pk];
            $prospectId = (int) $mailing->prospect_id;
            $current = $bestRank[$prospectId] ?? null;
            if ($current === null || $rank[0] < $current[0]
                || ($rank[0] === $current[0] && ($rank[1] > $current[1] || ($rank[1] === $current[1] && $rank[2] > $current[2])))) {
                $bestRank[$prospectId] = $rank;
                $matched[$prospectId] = trim((string) $mailing->external_id);
            }
        }

        return $linked + $matched;
    }

    /**
     * @param list<mixed> $dropNames
     * @return array<string, string|null>
     */
    private function dropSendDates(array $dropNames): array
    {
        $missing = [];
        foreach ($dropNames as $dropName) {
            $key = self::dropKey($dropName);
            if ($key !== '' && ! array_key_exists($key, $this->dropSendDates)) {
                $missing[$key] = trim((string) $dropName);
                $this->dropSendDates[$key] = null;
            }
        }
        foreach (array_chunk(array_values($missing), 500) as $chunk) {
            $rows = $this->table('TblMarketing')->whereIn('Drop_Name', $chunk)
                ->groupBy('Drop_Name')->selectRaw('Drop_Name, MAX(Send_Date) AS Send_Date')->get();
            foreach ($rows as $row) {
                $sendDate = $row->Send_Date === null ? null : substr((string) $row->Send_Date, 0, 10);
                if ($sendDate === null || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $sendDate) !== 1) {
                    continue;
                }
                $key = self::dropKey($row->Drop_Name);
                $this->dropSendDates[$key] = max($this->dropSendDates[$key] ?? '', $sendDate);
            }
        }

        return $this->dropSendDates;
    }

    private static function dropKey(mixed $dropName): string
    {
        return strtolower(rtrim((string) $dropName));
    }

    private function exportQuery(array $filters, array $columns, Carbon $asOf, bool $matchMail = true): Builder
    {
        $fields = ['p.PK as prospect_id'];
        if (array_intersect($columns, ['first_name', 'last_name']) !== []) {
            $fields[] = 'p.Client as name_fallback';
        }
        $needsTu = false;
        $tuLink = false;
        $definitions = ProspectListFields::columns();
        foreach ($columns as $column) {
            if ($column === 'personal_loan_amount') {
                $tuLink = true;
                // For a person whose debt is not from TU (a mailer), or whose TU row has none.
                $fields[] = 'p.Current_Debt as loan_fallback';
                continue;
            }
            $source = $definitions[$column][1];
            if ($source === null) {
                continue;
            }
            if (! $this->read['tu_columns'] && str_starts_with($source, 't.')) {
                // Read later for the people kept (addDetails), through the person's TU link.
                $tuLink = true;
                continue;
            }
            $fields[] = "$source as $column";
            $needsTu = $needsTu || str_starts_with($source, 't.');
        }
        if ($tuLink) {
            $fields[] = 'p.Current_Debt_Source as loan_source';
            $fields[] = 'p.Current_Debt_Source_PK as loan_source_pk';
        }

        return $this->filtered($filters, $asOf, $needsTu, $matchMail)->select($fields);
    }

    private function rankByMailDate(Builder $query, Carbon $asOf, int $rowLimit): Builder
    {
        $query->selectSub($this->mailingHistory($asOf)->selectRaw('MAX(d.Send_Date)'), 'mailed_on');

        return $this->connection()->query()->fromSub($query, 'ranked_prospects')
            ->orderByDesc('mailed_on')->orderBy('prospect_id')->limit($rowLimit);
    }

    private function readExportPage(Builder $query, array $filters, array $columns): Collection
    {
        $database = $query->getConnection();
        if ($database->getDriverName() === 'sqlsrv' && isset($filters['date_from'])) {
            // A small TOP can select a PK scan through older rows before reaching a recent date range.
            $sql = $query->toSql()." OPTION (USE HINT('DISABLE_OPTIMIZER_ROWGOAL'))";
            $rows = new Collection($this->retryTimedOut(fn (): array => $database->select($sql, $query->getBindings())));
        } else {
            $rows = $this->retryTimedOut(fn (): Collection => $query->get());
        }

        // A read with details after screening leaves these to addDetails() for the people kept.
        if ($this->read['mailer_ids'] && in_array('external_system_id', $columns, true)) {
            $mailerIds = $this->existingMailerIds($rows->pluck('prospect_id')->all());
            foreach ($rows as $row) {
                $row->external_system_id = isset($mailerIds[$row->prospect_id]) ? trim($mailerIds[$row->prospect_id]) : null;
            }
        }
        if ($this->read['tu_columns'] && in_array('personal_loan_amount', $columns, true)) {
            // Resolve this projection after paging to avoid joining all qualifying prospects to TU.
            $sourceKeys = $rows->where('loan_source', 'TblTUData')->pluck('loan_source_pk')->filter()->unique()->all();
            $debtAmounts = $sourceKeys === [] ? [] : $this->table('TblTUData')->whereIntegerInRaw('PK', $sourceKeys)
                ->pluck(ProspectListFields::TU_DEBT_COLUMN, 'PK')->all();
            foreach ($rows as $row) {
                $row->personal_loan_amount = $row->loan_source === 'TblTUData' ? ($debtAmounts[$row->loan_source_pk] ?? null) : null;
            }
        }

        return $rows;
    }

    /** Call after the private artifact is written and while holding the runner's prospect export lock. */
    public function stamp(iterable $prospectIdBatches, Carbon $asOf): void
    {
        $date = $asOf->toDateString();
        $this->connection()->transaction(function () use ($prospectIdBatches, $date): void {
            foreach ($prospectIdBatches as $ids) {
                foreach (['Latest_Export_Date', 'Last_SMS_Date'] as $column) {
                    $this->table('TblProspects')->whereIntegerInRaw('PK', $ids)
                        ->where(fn (Builder $dates) => $dates->whereNull($column)->orWhere($column, '<', $date))
                        ->update([$column => $date]);
                }
            }
        });
    }

    private function filtered(array $filters, Carbon $asOf, bool $needsTu = false, bool $matchMail = true): Builder
    {
        $query = $this->table('TblProspects', 'p');

        $this->applyEligibility($query, $filters, $needsTu);
        $this->applyFilters($query, $filters, $asOf, $matchMail);
        if ($this->exportedBefore !== null) {
            $query->where(fn (Builder $dates) => $dates->whereNull('p.Latest_Export_Date')->orWhere('p.Latest_Export_Date', '<', $this->exportedBefore));
        }

        return $query;
    }

    private function applyEligibility(Builder $query, array $filters, bool $needsTu = false): void
    {
        foreach (array_intersect_key(ProspectListFields::filterColumns(), $filters['fields'] ?? []) as $definition) {
            $needsTu = $needsTu || str_starts_with($definition[1], 't.');
        }
        if ($needsTu || array_intersect(['age_min', 'age_max', 'score_min', 'score_max'], array_keys($filters)) !== []) {
            $query->leftJoin('TblTUData as t', static function (JoinClause $join): void {
                $join->on('t.PK', '=', 'p.Current_Debt_Source_PK')->where('p.Current_Debt_Source', 'TblTUData');
            });
        }

        foreach (['include_opted_out' => 'Opt_Out', 'include_bad_phone' => 'Invalid_Phone', 'include_contacted' => 'Contacted'] as $flag => $column) {
            if (empty($filters[$flag])) {
                $query->where("p.$column", 0);
            }
        }
    }

    private function applyFilters(Builder $query, array $filters, Carbon $asOf, bool $matchMail = true, bool $mailMatchJoined = false): void
    {
        if (! empty($filters['states'])) {
            $query->whereIn('p.State', $filters['states']);
        }
        foreach (['debt' => 'p.Current_Debt', 'score' => 't.evtg04_finscore'] as $field => $column) {
            if (isset($filters[$field.'_min'])) {
                $query->where($column, '>=', $filters[$field.'_min']);
            }
            if (isset($filters[$field.'_max'])) {
                $query->where($column, '<=', $filters[$field.'_max']);
            }
        }
        if (isset($filters['date_from'])) {
            $query->where('p.Creation_Date', '>=', $filters['date_from']);
        }
        if (isset($filters['date_to'])) {
            $query->where('p.Creation_Date', '<', Carbon::parse($filters['date_to'])->addDay()->toDateString());
        }
        if (isset($filters['max_record_age_weeks'])) {
            $query->where('p.Creation_Date', '>=', $asOf->copy()->subWeeks((int) $filters['max_record_age_weeks'])->toDateString())
                ->where('p.Creation_Date', '<', $asOf->copy()->addDay()->toDateString());
        }
        $birthDate = $this->birthDateExpression($query);
        if ($birthDate !== null && (isset($filters['age_min']) || isset($filters['age_max']))) {
            $bounds = [
                $asOf->copy()->subYearsNoOverflow((int) ($filters['age_max'] ?? 120) + 1)->addDay()->toDateString(),
                $asOf->copy()->subYearsNoOverflow((int) ($filters['age_min'] ?? 0))->toDateString(),
            ];
            $query->whereRaw("$birthDate BETWEEN ? AND ?", $bounds);
        }
        if (isset($filters['contact'])) {
            $query->whereNotNull('p.Phone')->where('p.Phone', '<>', '');
            if ($filters['contact'] === 'phone_email') {
                $query->whereNotNull('p.Email')->where('p.Email', '<>', '');
            }
        }
        if (! empty($filters['fresh_mailed'])) {
            $query->whereNull('p.Latest_Export_Date')->whereNull('p.Last_SMS_Date');
            if ($mailMatchJoined) {
                $query->whereNotNull('mail_match.found');
            } elseif ($matchMail) {
                $query->whereExists($this->mailingHistory($asOf));
            }
        } elseif (isset($filters['suppression'])) {
            $cutoff = $filters['suppression'] === 'weeks'
                ? $asOf->copy()->subWeeks((int) $filters['suppression_weeks'])->toDateString()
                : null;
            foreach (['Latest_Export_Date', 'Last_SMS_Date'] as $column) {
                if ($cutoff === null) {
                    $query->whereNull("p.$column");
                } else {
                    $query->where(static fn (Builder $dates) => $dates->whereNull("p.$column")->orWhere("p.$column", '<', $cutoff));
                }
            }
        } elseif (isset($filters['months_since_pull'])) {
            $cutoff = $asOf->copy()->subMonthsNoOverflow((int) $filters['months_since_pull'])->toDateString();
            foreach (['Latest_Export_Date', 'Last_SMS_Date'] as $column) {
                $query->where(fn (Builder $dates) => $dates->whereNull("p.$column")->orWhere("p.$column", '<', $cutoff));
            }
        }

        $definitions = ProspectListFields::filterColumns();
        foreach ($filters['fields'] ?? [] as $id => $selection) {
            [, $column] = $definitions[$id];
            match ($selection['operator']) {
                'present' => $query->whereRaw('NOT '.$this->missingCondition($query, $definitions[$id])),
                'missing' => $query->whereRaw($this->missingCondition($query, $definitions[$id])),
                'equals' => $query->where($column, '=', $selection['value']),
                'range' => $this->applyFieldRange($query, $definitions[$id], $selection),
            };
        }
    }

    private function applyFieldRange(Builder $query, array $definition, array $selection): void
    {
        $column = $definition[1];
        $wideDecimal = $definition[3] === 'number' && $query->getConnection()->getDriverName() === 'sqlsrv';
        foreach (['minimum' => '>=', 'maximum' => '<='] as $bound => $operator) {
            if (! isset($selection[$bound])) {
                continue;
            }

            if ($wideDecimal) {
                // The API accepts wider bounds than some TU decimal columns can hold.
                $query->whereRaw($query->getGrammar()->wrap($column)." $operator CAST(? AS decimal(28, 10))", [$selection[$bound]]);
            } else {
                $query->where($column, $operator, $selection[$bound]);
            }
        }
    }

    private function mailingHistory(Carbon $asOf): Builder
    {
        return $this->table('TblMailers', 'm')
            ->join('TblMarketing as d', 'd.Drop_Name', '=', 'm.Drop_Name')
            ->whereColumn('m.Client', 'p.Client')
            ->whereColumn('m.Address', 'p.Address')
            ->where('m.Client', '<>', '')
            ->where('m.Address', '<>', '')
            ->whereRaw('m.SMS_Zip5 = SUBSTRING(p.Zip, 1, 5)')
            ->where('d.Send_Date', '<=', $asOf->toDateString());
    }

    /** @param array{string, string, string|null, string, string|null} $definition */
    private function missingCondition(Builder $query, array $definition): string
    {
        $column = $query->getGrammar()->wrap($definition[1]);

        return $definition[3] === 'text' ? "($column IS NULL OR LTRIM(RTRIM($column)) = '')" : "($column IS NULL)";
    }

    /** @return array{sample_size: int, filters: list<array{key: string, label: string|null, matching: int, missing: int|null}>, states: array<string, int>} */
    public function diagnostics(array $filters, Carbon $asOf): array
    {
        $groups = [
            'states' => ['states'], 'debt' => ['debt_min', 'debt_max'], 'score' => ['score_min', 'score_max'],
            'age' => ['age_min', 'age_max'], 'date_added' => ['date_from', 'date_to'],
            'record_age' => ['max_record_age_weeks'], 'contact' => ['contact'],
            'last_pull' => empty($filters['fresh_mailed']) && ! isset($filters['suppression']) ? ['months_since_pull'] : [],
            'suppression' => empty($filters['fresh_mailed']) ? ['suppression', 'suppression_weeks'] : [],
            'fresh_mailed' => ['fresh_mailed'],
        ];
        $sample = $this->table('TblProspects')->orderByDesc('PK')->limit(2500);
        $query = $this->connection()->query()->fromSub($sample, 'p')->select('p.State')
            ->selectRaw('COUNT(*) as sample_size')->groupBy('p.State');
        $this->applyEligibility($query, $filters);
        $mailMatchJoined = ! empty($filters['fresh_mailed']) && $this->connection()->getDriverName() === 'sqlsrv';
        if ($mailMatchJoined) {
            // SQL Server cannot aggregate a CASE expression that contains EXISTS.
            $query->leftJoinLateral($this->mailingHistory($asOf)->selectRaw('1 as found')->limit(1), 'mail_match');
        }
        $combinedCriteria = $query->newQuery();
        $this->applyFilters($combinedCriteria, $filters, $asOf, mailMatchJoined: $mailMatchJoined);
        $combinedCondition = substr($combinedCriteria->getGrammar()->compileWheres($combinedCriteria), strlen('where '));
        $query->selectRaw($combinedCondition === '' ? 'COUNT(*) as records' : "COUNT(CASE WHEN $combinedCondition THEN 1 END) as records",
            $combinedCriteria->getBindings());

        $selections = [];
        foreach ($groups as $group => $keys) {
            $selection = array_intersect_key($filters, array_flip($keys));
            if ($selection !== [] && ($group !== 'fresh_mailed' || ! empty($selection['fresh_mailed']))) {
                $selections[$group] = $selection;
            }
        }
        foreach ($filters['fields'] ?? [] as $id => $selection) {
            $selections['field_'.$id] = ['fields' => [$id => $selection]];
        }

        $active = [];
        foreach ($selections as $group => $selection) {
            $criterion = $query->newQuery();
            $this->applyFilters($criterion, $selection, $asOf, mailMatchJoined: $mailMatchJoined);
            $condition = substr($criterion->getGrammar()->compileWheres($criterion), strlen('where '));
            $query->selectRaw("COUNT(CASE WHEN $condition THEN 1 END) as [{$group}_matching]", $criterion->getBindings());

            $missing = match ($group) {
                'states' => "p.State IS NULL OR p.State = ''",
                'debt' => 'p.Current_Debt IS NULL',
                'score' => 't.evtg04_finscore IS NULL',
                'age' => $this->birthDateExpression($query).' IS NULL',
                'date_added', 'record_age' => 'p.Creation_Date IS NULL',
                'contact' => ($selection['contact'] === 'phone_email')
                    ? "p.Phone IS NULL OR p.Phone = '' OR p.Email IS NULL OR p.Email = ''"
                    : "p.Phone IS NULL OR p.Phone = ''",
                default => null,
            };
            $label = null;
            if (isset($selection['fields'])) {
                $id = array_key_first($selection['fields']);
                $definition = ProspectListFields::filterColumns()[$id];
                $operator = $selection['fields'][$id]['operator'];
                $label = $definition[0].match ($operator) {
                    'present' => ' · has data', 'missing' => ' · is missing', 'range' => ' · in range', 'equals' => ' · exact value',
                };
                $missing = $operator === 'missing' ? null : $this->missingCondition($query, $definition);
            }
            if ($missing !== null) {
                $query->selectRaw("COUNT(CASE WHEN $missing THEN 1 END) as [{$group}_missing]");
            }
            $active[$group] = ['label' => $label, 'has_missing' => $missing !== null];
        }

        $results = $this->withQueryTimeout(10, fn () => $mailMatchJoined
            ? new Collection($query->getConnection()->select($query->toSql().' OPTION (MAXDOP 1)', $query->getBindings()))
            : $query->get());
        $states = [];
        foreach ($results as $row) {
            $state = strtoupper(trim((string) $row->State));
            if ((int) $row->records > 0 && preg_match('/\A[A-Z]{2}\z/', $state) === 1) {
                $states[$state] = ($states[$state] ?? 0) + (int) $row->records;
            }
        }
        arsort($states);

        return [
            'sample_size' => (int) $results->sum('sample_size'),
            'filters' => array_map(static fn (string $group, array $details): array => [
                'key' => $group,
                'label' => $details['label'],
                'matching' => (int) $results->sum($group.'_matching'),
                'missing' => $details['has_missing'] ? (int) $results->sum($group.'_missing') : null,
            ], array_keys($active), array_values($active)),
            'states' => $states,
        ];
    }

    private function birthDateExpression(Builder $query): ?string
    {
        $birthDate = ProspectListFields::birthDateColumn();
        if ($birthDate === null) {
            return null;
        }

        $column = $query->getGrammar()->wrap($birthDate);

        // Azure stores TU birth dates as ISO text. Invalid or missing values cannot match.
        return $query->getConnection()->getDriverName() === 'sqlsrv'
            ? "TRY_CONVERT(date, NULLIF(LTRIM(RTRIM($column)), ''), 23)"
            : $column;
    }
}
