<?php

return [
    'cluster_arn' => env('PAYROLL_ROSTER_AURORA_CLUSTER_ARN'),
    'secret_arn' => env('PAYROLL_ROSTER_AURORA_READER_SECRET_ARN'),
    'database' => env('PAYROLL_ROSTER_AURORA_DATABASE'),
    'region' => env('PAYROLL_ROSTER_AURORA_REGION', env('AWS_DEFAULT_REGION', 'us-east-2')),
];
