<?php

declare(strict_types=1);

namespace Cmd\Reports\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Cmd\Reports\Repositories\ProspectListRepository;

final class ProspectListFields
{
    public const TU_DEBT_COLUMN = 'derivedFields1_unsecdebtbalance';

    private const EXPORT_COLUMNS = [
        'source' => ['Source', null, null, 'text', null],
        'external_system_id' => ['External ID', null, null, 'text', null],
        'campaign_id' => ['Campaign', null, null, 'text', null],
        'personal_loan_amount' => ['Personal Loan Amount', 't.'.self::TU_DEBT_COLUMN, null, 'number', null],
        'country_code' => ['Country Code', null, null, 'text', null],
        'state_code' => ['State Code', 'p.State', null, 'text', null],
        'mobile_number' => ['Mobile Number', 'p.Phone', null, 'text', null],
    ];

    /**
     * The columns a new list starts with, in this order; the page can still add, remove and move them (Monther, Dec 7,
     * 2026). It is the campaign file's layout, so a file made with them is ready to send as it is.
     */
    public const DEFAULT_COLUMNS = [
        'campaign_id', 'first_name', 'last_name', 'country_code', 'state_code',
        'mobile_number', 'external_system_id', 'source', 'personal_loan_amount',
    ];

    /** @var array<string, array{string, string, string|null, string, string|null}> */
    private const COLUMNS = [
        'first_name' => ['First Name', 't.ncoaAddr_frstNme', 'NCOA_ADDR / FirstName', 'text', null],
        'last_name' => ['Last Name', 't.ncoaAddr_lastNme', 'NCOA_ADDR / LastName', 'text', null],
        'full_name' => ['Full Name', 'p.Client', null, 'text', null],
        'phone' => ['Phone', 'p.Phone', null, 'text', 'present'],
        'email' => ['Email', 'p.Email', null, 'text', 'present'],
        'address' => ['Address', 'p.Address', null, 'text', null],
        'city' => ['City', 'p.City', null, 'text', null],
        'state' => ['State', 'p.State', null, 'text', 'options'],
        'zip' => ['ZIP', 'p.Zip', null, 'text', null],
        'debt' => ['Debt', 'p.Current_Debt', null, 'number', 'range'],
        'tier' => ['Tier', 'p.Current_Tier', null, 'text', null],
        'date_added' => ['Date Added', 'p.Creation_Date', null, 'date', 'range'],
        'credit_as_of' => ['Credit As Of', 't.creditAsOfDate_creditAsOfDate', 'creditAsOfDate', 'date', null],
        'score' => ['Credit Score', 't.evtg04_finscore', 'EVTG04 / finscore', 'number', 'range'],
        'utilization' => ['Unsecured Utilization', 't.derivedFields_UnsecUtilization', 'Derived_Fields_1 / UnsecDebtUtilization', 'number', null],
    ];

    /** @return array<string, array{string, string|null, string|null, string, string|null}> */
    public static function columns(): array
    {
        static $columns;
        if ($columns !== null) {
            return $columns;
        }

        $columns = self::COLUMNS;
        $existingSources = array_flip(array_column($columns, 1));
        foreach (self::tuFields() as $column => [$label, $group, $output, , $type]) {
            if (! isset($existingSources['t.'.$column])) {
                $columns['tu_'.strtolower($column)] = [$label, 't.'.$column, "$group / $output", $type, null];
            }
        }

        return $columns += self::EXPORT_COLUMNS;
    }

    public static function filterColumns(): array
    {
        return array_diff_key(self::columns(), self::EXPORT_COLUMNS);
    }

    /** A column of the campaign layout keeps its campaign name in the file (first_name, not First Name), wherever it is. */
    public static function csvHeader(string $field): string
    {
        return isset(self::EXPORT_COLUMNS[$field]) || in_array($field, self::DEFAULT_COLUMNS, true) ? $field : self::columns()[$field][0];
    }

    /** @return array<string, array{string, string, string, string, string}> */
    private static function tuFields(): array
    {
        static $fields;

        return $fields ??= require __DIR__.'/../../config/prospect-list-tu-fields.php';
    }

    public static function birthDateColumn(): ?string
    {
        $column = config('prospect-list-builder.dob_column');

        return is_string($column) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $column) === 1
            ? 't.'.$column
            : null;
    }

    public static function csvCell(object $row, string $field, string $type): mixed
    {
        if ($field === 'source') {
            return 'mailers';
        }
        if ($field === 'campaign_id') {
            return null;
        }
        if ($field === 'country_code') {
            return 'US';
        }
        $value = $row->{$field};
        if ($field === 'state_code') {
            $state = strtoupper(trim((string) $value));

            return preg_match('/\A[A-Z]{2}\z/', $state) === 1 ? $state : '';
        }
        if ($field === 'mobile_number') {
            // Null when there is no usable US number: the export leaves that person out.
            $phone = self::usPhoneDigits($value);

            return $phone === null ? null : sprintf('(%s) %s-%s', substr($phone, 0, 3), substr($phone, 3, 3), substr($phone, 6));
        }
        if ($field === 'personal_loan_amount') {
            $debt = is_numeric($value) ? BigDecimal::of((string) $value) : null;
            if (! $debt?->isPositive()) {
                // Not from TU: the person's debt as the Debt filter reads it (Sam, Dec 17, 2026: "plenty on this file
                // with no personal loan amount").
                $fallback = $row->loan_fallback ?? null;
                $debt = is_numeric($fallback) ? BigDecimal::of((string) $fallback) : null;
            }
            if (! $debt?->isPositive()) {
                return null;
            }
            $amount = $debt->dividedBy(1000, 0, RoundingMode::Ceiling)->multipliedBy(1000);
            $cap = (int) config('prospect-list-builder.max_loan_amount', 100000);

            return (string) ($cap > 0 && $amount->isGreaterThan($cap) ? BigDecimal::of($cap) : $amount);
        }
        if (in_array($field, ['first_name', 'last_name'], true) && trim((string) $value) === '') {
            $names = preg_split('/\s+/', trim((string) $row->name_fallback), 2);
            $value = $names[$field === 'first_name' ? 0 : 1] ?? '';
        }

        return $type === 'text' && is_string($value) ? self::escapeCsvText($value) : $value;
    }

    public static function escapeCsvText(string $value): string
    {
        return preg_match('/\A(?:[\t\r\n]|\s*[=+@-])/u', $value) === 1 ? "'".$value : $value;
    }

    public static function usPhoneDigits(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = trim((string) $value, ' ');
        if (preg_match('/\A\+?[0-9(). -]+\z/', $value) !== 1) {
            return null;
        }
        $digits = str_replace(['+', '(', ')', '.', ' ', '-'], '', $value);
        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            return substr($digits, 1);
        }

        return strlen($digits) === 10 && ! str_starts_with($value, '+') ? $digits : null;
    }

    public static function catalog(): array
    {
        $columns = [];
        $tuFields = self::tuFields();
        foreach (self::columns() as $id => [$label, $column, $tuName, $type, $filter]) {
            if (isset(self::EXPORT_COLUMNS[$id])) {
                $columns[] = [
                    'id' => $id, 'label' => $label, 'column' => $column ?? $id, 'tuName' => null, 'type' => $type,
                    'filter' => null, 'group' => 'Campaign details', 'description' => null,
                    'csv_header' => $id, 'export_only' => true,
                ];
                continue;
            }
            $tuField = str_starts_with($column, 't.') ? $tuFields[substr($column, 2)] ?? null : null;
            $group = $tuField[1] ?? 'Prospect details';
            $description = $tuField[3] ?? null;
            if ($tuField !== null) {
                $tuName = "$group / {$tuField[2]}";
            }
            // The page shows each column under the name it gets in the file.
            $columns[] = [...compact('id', 'label', 'column', 'tuName', 'type', 'filter', 'group', 'description'), 'csv_header' => self::csvHeader($id)];
        }

        return [
            'columns' => $columns,
            'campaign_columns' => ProspectCampaignCsv::catalog(),
            'default_columns' => self::DEFAULT_COLUMNS,
            // Files are kept with their report and can be downloaded again; one file is made at a time.
            'export_history' => true,
            // The campaign file is ready to send as it is: each person's loan amount, a mailer ID on every row, all quoted.
            'campaign_file' => true,
            // Every export carries the short report (net news, drop offs, data age).
            'export_report' => true,
            // Whether a new file puts the net new people first (runner setting, on unless switched off).
            'net_new_first' => ProspectListRepository::netNewFirst(),
            'age_filter' => self::birthDateColumn() !== null,
            'fresh_mailed_filter' => true,
            'record_recency_filters' => true,
            'export_suppression' => (bool) config('prospect-list-builder.stamp_exports'),
            'exclusion_overrides' => config('prospect-list-builder.allow_exclusion_overrides', false),
            'tcpa_scrub' => TcpaLitigatorScrubber::required(),
            'federal_dnc_scrub' => TcpaLitigatorScrubber::federalDncConfigured(),
            'tcpa_max_export_rows' => TcpaLitigatorScrubber::maxExportRows(),
            'data_source' => config('prospect-list-builder.data_source'),
        ];
    }
}
