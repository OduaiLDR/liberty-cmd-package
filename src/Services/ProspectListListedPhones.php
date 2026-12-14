<?php

declare(strict_types=1);

namespace Cmd\Reports\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Numbers the screening vendor found on the Federal DNC or the litigator list, remembered so later List Builder files
 * skip them without paying to screen them again. People left out on screening are never marked as sent, so the next file
 * with the same filters starts with them (Dec 14, 2026: a 25k file re-screened 37,500 of the numbers the 200k file had
 * dropped that morning, paid for all of them and wrote 0 rows). Leaving a listed number out is always safe; a number
 * found clean is never remembered, so it is screened fresh every time.
 */
final class ProspectListListedPhones
{
    public const TABLE = 'prospect_list_listed_phones';

    /** How many days a listed number is skipped; 0 when numbers are not remembered. */
    public static function days(): int
    {
        return max(0, (int) config('prospect-list-builder.remember_listed_days', 90));
    }

    /** Whether numbers are remembered: switched on and the table is there (an export runs without it, as before). */
    public static function enabled(): bool
    {
        if (self::days() === 0) {
            return false;
        }
        try {
            return Schema::hasTable(self::TABLE);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The numbers found listed within the last days() days before $today.
     *
     * @param list<string> $phones 10 digits
     * @return array<string, true>
     */
    public static function known(array $phones, Carbon $today): array
    {
        $since = $today->copy()->subDays(self::days())->toDateString();
        $known = [];
        foreach (array_chunk(array_values(array_unique($phones)), 1000) as $chunk) {
            foreach (DB::table(self::TABLE)->whereIn('phone', $chunk)->where('screened_on', '>=', $since)->pluck('phone') as $phone) {
                $known[(string) $phone] = true;
            }
        }

        return $known;
    }

    /**
     * Remembers the numbers the vendor found listed, as screened on $today.
     *
     * @param array<string, string> $listed 10 digits => federal_dnc or tcpa
     */
    public static function remember(array $listed, Carbon $today): void
    {
        $date = $today->toDateString();
        $rows = [];
        foreach ($listed as $phone => $reason) {
            $rows[] = ['phone' => (string) $phone, 'reason' => $reason, 'screened_on' => $date];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table(self::TABLE)->upsert($chunk, ['phone'], ['reason', 'screened_on']);
        }
    }
}
