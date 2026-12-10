<?php

declare(strict_types=1);

namespace Cmd\Reports\Services;

use Carbon\CarbonImmutable;

/**
 * The short report that goes with every export file (Sam, Dec 4, 2026): net news, non net news, litigator and DNC
 * drop offs, how new and how old the data is, and for the non net news the average age since they were last and
 * first seen. "Seen" means in a TU file: net new = first seen in the newest TU file.
 */
final class ProspectListReport
{
    private int $rows = 0;
    private int $netNew = 0;
    private int $noHistory = 0;
    private int $older = 0;
    private int $daysSinceLastSeen = 0;
    private int $daysSinceFirstSeen = 0;
    private ?string $newest = null;
    private ?string $oldest = null;

    /** @param string|null $latestTuFile the newest TU file's date (Y-m-d) */
    public function __construct(private ?string $latestTuFile, private string $today) {}

    /**
     * Everything counted so far, so a file made in several steps gets one report (Monther, Dec 10, 2026: "the report
     * one report for this file"). The next step goes on from it with {@see self::fromState()}.
     *
     * @return array{latest_tu_file: string|null, today: string, rows: int, net_new: int, no_history: int, older: int, days_since_last_seen: int, days_since_first_seen: int, newest: string|null, oldest: string|null}
     */
    public function state(): array
    {
        return [
            'latest_tu_file' => $this->latestTuFile,
            'today' => $this->today,
            'rows' => $this->rows,
            'net_new' => $this->netNew,
            'no_history' => $this->noHistory,
            'older' => $this->older,
            'days_since_last_seen' => $this->daysSinceLastSeen,
            'days_since_first_seen' => $this->daysSinceFirstSeen,
            'newest' => $this->newest,
            'oldest' => $this->oldest,
        ];
    }

    /** @param array{latest_tu_file: string|null, today: string, rows: int, net_new: int, no_history: int, older: int, days_since_last_seen: int, days_since_first_seen: int, newest: string|null, oldest: string|null} $state */
    public static function fromState(array $state): self
    {
        $report = new self($state['latest_tu_file'], $state['today']);
        $report->rows = $state['rows'];
        $report->netNew = $state['net_new'];
        $report->noHistory = $state['no_history'];
        $report->older = $state['older'];
        $report->daysSinceLastSeen = $state['days_since_last_seen'];
        $report->daysSinceFirstSeen = $state['days_since_first_seen'];
        $report->newest = $state['newest'];
        $report->oldest = $state['oldest'];

        return $report;
    }

    /** One row written to the file, with its first and last TU file dates (Y-m-d) or null without a TU row. */
    public function add(?string $firstSeen, ?string $lastSeen): void
    {
        $this->rows++;
        if ($firstSeen === null || $lastSeen === null) {
            $this->noHistory++;

            return;
        }
        $this->newest = $this->newest === null ? $lastSeen : max($this->newest, $lastSeen);
        $this->oldest = $this->oldest === null ? $lastSeen : min($this->oldest, $lastSeen);
        if ($this->latestTuFile !== null && $firstSeen >= $this->latestTuFile) {
            $this->netNew++;

            return;
        }
        $this->older++;
        $this->daysSinceLastSeen += $this->daysAgo($lastSeen);
        $this->daysSinceFirstSeen += $this->daysAgo($firstSeen);
    }

    /**
     * @param array{matched: int, invalid_phone: int, federal_dnc?: int}|null $scrub null when the export was not screened
     * @return array<string, int|float|string|null>
     */
    public function summary(?array $scrub): array
    {
        $federalDnc = $scrub['federal_dnc'] ?? null;

        return [
            'newest_tu_file' => $this->latestTuFile,
            'net_new' => $this->netNew,
            'non_net_new' => $this->rows - $this->netNew,
            'no_tu_history' => $this->noHistory,
            // The vendor answers one decision a number: a number on both lists counts as a DNC drop off.
            'litigator_drop_offs' => $scrub === null ? null : $scrub['matched'] - ($federalDnc ?? 0),
            'dnc_drop_offs' => $federalDnc,
            'data_as_new_as' => $this->newest,
            'data_as_old_as' => $this->oldest,
            'average_days_since_last_seen' => $this->older > 0 ? round($this->daysSinceLastSeen / $this->older, 1) : null,
            'average_days_since_first_seen' => $this->older > 0 ? round($this->daysSinceFirstSeen / $this->older, 1) : null,
        ];
    }

    private function daysAgo(string $date): int
    {
        return max(0, (int) CarbonImmutable::parse($date)->diffInDays(CarbonImmutable::parse($this->today), false));
    }
}
