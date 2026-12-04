<?php

namespace Cmd\Reports\Services;

use Aws\RDSDataService\RDSDataServiceClient;
use InvalidArgumentException;
use RuntimeException;

class CommissionRosterProvider
{
    public function __construct(private readonly ?RDSDataServiceClient $client = null) {}

    /** Read assignments and employee metadata in one Aurora snapshot, including earners outside the roster. */
    public function read(string $reportType, string $source, array $earners = []): array
    {
        if (!in_array($reportType, ['retention', 'nsf'], true) || !in_array($source, ['ldr', 'plaw'], true)) {
            throw new InvalidArgumentException('Invalid payroll roster scope.');
        }
        $cluster = config('commission-roster.cluster_arn');
        $secret = config('commission-roster.secret_arn');
        $database = config('commission-roster.database');
        if (!$cluster || !$secret || !$database) {
            throw new RuntimeException('The Aurora payroll roster connection is not configured.');
        }
        $client = $this->client ?? new RDSDataServiceClient(['version' => 'latest', 'region' => config('commission-roster.region')]);
        $response = $client->executeStatement([
            'resourceArn' => $cluster, 'secretArn' => $secret, 'database' => $database,
            'formatRecordsAs' => 'JSON',
            'sql' => <<<'SQL'
                WITH assignments AS (
                    SELECT legacy_employee_pk FROM cmd_review.payroll_review_rosters
                    WHERE active AND report_kind = :kind AND source IN (:company, 'both')
                )
                SELECT e.employee_name, e.location, e.company, a.legacy_employee_pk IS NOT NULL AS assigned
                FROM cmd_review.employees e FULL JOIN assignments a USING (legacy_employee_pk)
                WHERE a.legacy_employee_pk IS NOT NULL OR (
                    e.term_date IS NULL AND lower(btrim(e.employee_name)) IN
                    (SELECT lower(btrim(value)) FROM jsonb_array_elements_text(CAST(:earners AS jsonb)))
                )
                ORDER BY e.employee_name, e.legacy_employee_pk
                SQL,
            'parameters' => [
                ['name' => 'kind', 'value' => ['stringValue' => $reportType]],
                ['name' => 'company', 'value' => ['stringValue' => $source]],
                ['name' => 'earners', 'value' => ['stringValue' => json_encode(array_values(array_unique($earners)), JSON_THROW_ON_ERROR)]],
            ],
        ]);
        return self::fromRows(json_decode($response['formattedRecords'], true, flags: JSON_THROW_ON_ERROR));
    }

    public static function fromRows(array $rows): array
    {
        $members = $employees = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['employee_name'] ?? ''));
            $key = self::nameKey($name);
            if ($key === '') {
                throw new RuntimeException('A payroll roster assignment is missing its Aurora employee.');
            }
            $employees[$key][] = $row;
            if ($row['assigned']) {
                if (isset($members[$key])) {
                    throw new RuntimeException("Multiple Aurora assignments have the same payroll report name: {$name}.");
                }
                $members[$key] = $row;
            }
        }
        $directory = [];
        foreach ($employees as $key => $matches) {
            // A report assignment supplies an exact employee ID. Off-roster metadata must be unambiguous.
            $row = $members[$key] ?? (count($matches) === 1 ? $matches[0] : null);
            if ($row !== null) {
                $directory[strtoupper(trim($row['employee_name']))] = [
                    'location' => (string) $row['location'], 'company' => (string) $row['company'],
                ];
            }
        }
        return ['agents' => array_map('trim', array_column($members, 'employee_name')), 'employees' => $directory];
    }

    public static function isOnRoster(array $roster, string $name): bool
    {
        $key = self::nameKey($name);
        foreach ($roster as $member) {
            if ($key !== '' && $key === self::nameKey($member)) {
                return true;
            }
        }
        return false;
    }

    private static function nameKey(string $name): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
    }
}
