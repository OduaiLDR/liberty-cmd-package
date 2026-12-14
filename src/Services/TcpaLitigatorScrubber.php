<?php

declare(strict_types=1);

namespace Cmd\Reports\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Collection;

final class TcpaLitigatorScrubber
{
    private const ENDPOINT = 'https://api.tcpalitigatorlist.com/scrub/phones/';

    private int $nextRequestAt = 0;

    /** @var array<string, string> the numbers the last filter() found listed: 10 digits => federal_dnc or tcpa */
    private array $listed = [];

    public function __construct(private Factory $http) {}

    /**
     * The numbers the vendor found on the Federal DNC or the litigator list in the last filter() call (10 digits =>
     * federal_dnc or tcpa), for {@see ProspectListListedPhones}.
     *
     * @return array<string, string>
     */
    public function listedInLastBatch(): array
    {
        return $this->listed;
    }

    /** Exports are screened when the litigator scrub is on or Federal DNC area codes are set. */
    public static function required(): bool
    {
        return (bool) config('prospect-list-builder.tcpa_scrub.enabled') || self::federalDncConfigured();
    }

    public static function federalDncConfigured(): bool
    {
        return trim((string) config('prospect-list-builder.tcpa_scrub.federal_dnc_area_codes', '')) !== '';
    }

    /** The most rows one screened export may ask for, or null when exports are not screened. */
    public static function maxExportRows(): ?int
    {
        if (! self::required()) {
            return null;
        }
        $limit = (int) config('prospect-list-builder.tcpa_scrub.max_export_rows', 200_000);

        return $limit > 0 ? $limit : 200_000;
    }

    /** @return array{rows: Collection, matched: int, invalid_phone: int, federal_dnc?: int, outside_area_codes?: int} */
    public function filter(Collection $rows): array
    {
        $areaCodes = self::federalDncAreaCodes();
        $phonesByRow = $rows->map(static fn (object $row): ?string => ProspectListFields::usPhoneDigits($row->phone));
        // A number in an area code without registry access cannot be checked against the Federal DNC, so it is left out.
        $outsideByRow = $phonesByRow->map(static fn (?string $phone): bool => $phone !== null && is_array($areaCodes)
            && ! isset($areaCodes[substr($phone, 0, 3)]));
        $phones = $phonesByRow->reject(static fn (?string $phone, int $index): bool => $phone === null || $outsideByRow[$index])
            ->uniqueStrict()->values()->all();
        $this->listed = [];
        $decisions = $phones === [] ? [] : $this->decisions($phones, $areaCodes !== null);
        foreach ($decisions as $phone => $decision) {
            if (! $decision['clean']) {
                $this->listed[(string) $phone] = $decision['federal_dnc'] ? 'federal_dnc' : 'tcpa';
            }
        }

        $screened = static fn (?string $phone, int $index): bool => $phone !== null && ! $outsideByRow[$index];
        $eligible = $rows->filter(static fn (object $row, int $index): bool => $screened($phonesByRow[$index], $index)
            && $decisions[$phonesByRow[$index]]['clean']);
        $invalid = $phonesByRow->filter(static fn (?string $phone): bool => $phone === null)->count();
        $outside = $outsideByRow->filter()->count();

        $result = ['rows' => $eligible, 'matched' => $rows->count() - $eligible->count() - $invalid - $outside, 'invalid_phone' => $invalid];
        if ($areaCodes !== null) {
            $result['federal_dnc'] = $phonesByRow->filter(static fn (?string $phone, int $index): bool => $screened($phone, $index)
                && $decisions[$phone]['federal_dnc'])->count();
            $result['outside_area_codes'] = $outside;
        }

        return $result;
    }

    /** @return array<string, true>|true|null null while Federal DNC screening is off, true for every area code */
    private static function federalDncAreaCodes(): array|true|null
    {
        $setting = strtolower(trim((string) config('prospect-list-builder.tcpa_scrub.federal_dnc_area_codes', '')));
        if ($setting === '') {
            return null;
        }
        if ($setting === 'all') {
            return true;
        }

        $areaCodes = array_map(trim(...), explode(',', $setting));
        foreach ($areaCodes as $areaCode) {
            if (preg_match('/\A[2-9][0-9]{2}\z/', $areaCode) !== 1) {
                throw new TcpaScrubUnavailable('The Federal DNC area code setting is invalid.');
            }
        }

        return array_fill_keys($areaCodes, true);
    }

    /** @param list<string> $phones @return array<string, array{clean: bool, federal_dnc: bool}> */
    private function decisions(array $phones, bool $federalDnc): array
    {
        $username = config('prospect-list-builder.tcpa_scrub.username');
        $password = config('prospect-list-builder.tcpa_scrub.password');
        if (! is_string($username) || trim($username) === '' || ! is_string($password) || trim($password) === '' || count($phones) > 3_000) {
            throw new TcpaScrubUnavailable('TCPA scrub credentials or batch size are invalid.');
        }

        // The public API allows five bulk requests per second. Space requests within this export.
        $remaining = $this->nextRequestAt - hrtime(true);
        if ($remaining > 0) {
            usleep((int) ceil($remaining / 1_000));
        }
        $this->nextRequestAt = hrtime(true) + 200_000_000;

        try {
            $response = $this->http->asForm()->acceptJson()->withBasicAuth($username, $password)
                ->withoutRedirecting()->connectTimeout(3)->timeout(25)->post(self::ENDPOINT, [
                    'phones' => json_encode($phones, JSON_THROW_ON_ERROR),
                    'type' => $federalDnc ? json_encode(['tcpa', 'dnc_fed'], JSON_THROW_ON_ERROR) : 'tcpa',
                    'small_list' => 'true',
                    'sub_user' => 'list-builder',
                ]);
        } catch (ConnectionException) {
            throw new TcpaScrubUnavailable('The TCPA scrub provider could not be reached.');
        }

        $results = $response->json('results');
        if (! $response->successful() || $response->json('error') !== null || ! is_array($results)) {
            throw new TcpaScrubUnavailable('The TCPA scrub provider rejected the batch.');
        }

        $expected = array_fill_keys($phones, true);
        $decisions = [];
        foreach ($results as $result) {
            $phone = is_array($result) ? ProspectListFields::usPhoneDigits($result['phone_number'] ?? null) : null;
            $clean = is_array($result) ? ($result['clean'] ?? null) : null;
            if ($phone === null || ! isset($expected[$phone]) || isset($decisions[$phone]) ||
                ! in_array($clean, [0, '0', false, 1, '1', true], true)) {
                throw new TcpaScrubUnavailable('The TCPA scrub provider returned an invalid decision.');
            }

            $isClean = in_array($clean, [1, '1', true], true);
            if ($isClean && in_array($result['is_bad_number'] ?? false, [1, '1', true, 'true'], true)) {
                throw new TcpaScrubUnavailable('The TCPA scrub provider returned conflicting decisions.');
            }
            $lists = $result['status_array'] ?? [];
            $decisions[$phone] = [
                'clean' => $isClean,
                'federal_dnc' => ! $isClean && is_array($lists) && in_array('federal_dnc', $lists, true),
            ];
        }
        if (count($decisions) !== count($expected)) {
            throw new TcpaScrubUnavailable('The TCPA scrub provider did not verify every number.');
        }

        return $decisions;
    }
}
