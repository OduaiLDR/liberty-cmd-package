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
        // Every screened number costs one vendor credit, so a screened export can ask for at most this many rows.
        'max_export_rows' => (int) env('PROSPECT_LIST_BUILDER_TCPA_MAX_EXPORT_ROWS', 200000),
    ],
];
