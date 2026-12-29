<?php

return [
    'token' => env('PROSPECT_LIST_BUILDER_TOKEN'),
    'allowed_tenant_ids' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('PROSPECT_LIST_BUILDER_ALLOWED_TENANT_IDS', 'lendingtower'))),
        static fn (string $tenantId): bool => $tenantId !== '',
    )),
    'disk' => env('PROSPECT_LIST_BUILDER_DISK', 's3'),
    'dob_column' => env('PROSPECT_LIST_BUILDER_TU_DOB_COLUMN', 'dob'),
    'stamp_exports' => (bool) env('PROSPECT_LIST_BUILDER_STAMP_EXPORTS', false),
    // People first seen in the newest TU file go first in an export (Sam, Dec 4, 2026). Sam, Dec 14, 2026: "please remove
    // the prioritize net new criteria". Set to false to sort by the page's choice only; a file made in parts keeps the
    // choice of its first part.
    'net_new_first' => (bool) env('PROSPECT_LIST_BUILDER_NET_NEW_FIRST', true),
    // An export lists its people in order once and then reads them by PK, instead of sorting the whole prospects table
    // again for every 2,000 rows (Dec 14, 2026: 64 s a page, 81% of a 200k file's time). Set to false for the old read.
    'sorted_read' => (bool) env('PROSPECT_LIST_BUILDER_SORTED_READ', true),
    // Numbers the screening vendor found on the Federal DNC or the litigator list are skipped by later files for this
    // many days, without paying for them again (Dec 14, 2026: a 25k file paid 37,500 credits re-screening the numbers the
    // 200k file had just dropped, and wrote 0 rows). 0 = not remembered. Needs the prospect_list_listed_phones table.
    'remember_listed_days' => (int) env('PROSPECT_LIST_BUILDER_REMEMBER_LISTED_DAYS', 90),
    // Look up mailer IDs only for the people who pass screening (about a quarter of the read, for about 0.2% more vendor
    // credits). Off: a person without one is left out before screening (Monther, Dec 4, 2026).
    'mailer_id_after_screening' => (bool) env('PROSPECT_LIST_BUILDER_MAILER_ID_AFTER_SCREENING', false),
    // A file's personal loan amount is at most this many dollars (Sam, Dec 17, 2026: "we cap the personal loan amount
    // to $100k from now on"). 0 = no cap.
    'max_loan_amount' => (int) env('PROSPECT_LIST_BUILDER_MAX_LOAN_AMOUNT', 100000),
    // A file with more rows than this is made in steps of this many, each saved and marked as sent before the next one
    // starts, all in the same file. 0 = a step ends only at its time limit.
    'step_rows' => (int) env('PROSPECT_LIST_BUILDER_STEP_ROWS', 200000),
    'allow_exclusion_overrides' => (bool) env('PROSPECT_LIST_BUILDER_ALLOW_EXCLUSION_OVERRIDES', false),
    // Counts and exports are kept in their own cache table, so clearing the app cache on a deploy keeps them.
    'run_store' => env('PROSPECT_LIST_BUILDER_RUN_STORE', 'prospect-lists'),
    'tcpa_scrub' => [
        'enabled' => (bool) env('PROSPECT_LIST_BUILDER_TCPA_SCRUB_ENABLED', false),
        'username' => env('TCPA_LITIGATOR_API_USERNAME'),
        'password' => env('TCPA_LITIGATOR_API_PASSWORD'),
        // Federal DNC needs the company's own registry access (SAN) for each area code it calls.
        // Empty: off. "all": every area code. Otherwise the paid area codes, comma separated.
        'federal_dnc_area_codes' => env('PROSPECT_LIST_BUILDER_FEDERAL_DNC_AREA_CODES', ''),
        // Every screened number costs one vendor credit, so a screened export can ask for at most this many rows (200,000
        // until Dec 29, 2026). A file screens about two numbers for every row it writes.
        'max_export_rows' => (int) env('PROSPECT_LIST_BUILDER_TCPA_MAX_EXPORT_ROWS', 700000),
    ],
];
