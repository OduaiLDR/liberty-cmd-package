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
        $rows = $this->query(<<<'SQL'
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
            SQL, [
            ['name' => 'kind', 'value' => ['stringValue' => $reportType]],
            ['name' => 'company', 'value' => ['stringValue' => $source]],
            ['name' => 'earners', 'value' => ['stringValue' => json_encode(array_values(array_unique($earners)), JSON_THROW_ON_ERROR)]],
        ]);
        return self::fromRows($rows);
    }

    /** Employee office metadata for activity reports; an ambiguous current name cannot select an office. */
    public function directory(array $names = [], array $locations = []): array
    {
        if ($names === [] && $locations === []) {
            return [];
        }
        $rows = $this->query(<<<'SQL'
            WITH ranked AS (
                SELECT btrim(employee_name) AS employee_name, location, company,
                    dense_rank() OVER (PARTITION BY lower(btrim(employee_name))
                        ORDER BY (term_date IS NULL) DESC, term_date DESC) AS priority
                FROM cmd_review.employees
                WHERE btrim(employee_name) <> '' AND (
                    CAST(:names AS jsonb) = '[]'::jsonb OR lower(btrim(employee_name)) IN
                    (SELECT lower(btrim(value)) FROM jsonb_array_elements_text(CAST(:names AS jsonb)))
                )
            )
            SELECT min(employee_name) AS employee_name, min(location) AS location, min(company) AS company
            FROM ranked WHERE priority = 1
            GROUP BY lower(employee_name) HAVING count(*) = 1 AND (
                CAST(:locations AS jsonb) = '[]'::jsonb OR lower(min(location)) IN
                (SELECT lower(value) FROM jsonb_array_elements_text(CAST(:locations AS jsonb)))
            )
            SQL, [
                ['name' => 'names', 'value' => ['stringValue' => json_encode(array_values(array_unique($names)), JSON_THROW_ON_ERROR)]],
                ['name' => 'locations', 'value' => ['stringValue' => json_encode(array_values(array_unique($locations)), JSON_THROW_ON_ERROR)]],
            ]);
        $directory = [];
        foreach ($rows as $row) {
            $directory[strtoupper(trim($row['employee_name']))] = $row;
        }
        return $directory;
    }

    private function query(string $sql, array $parameters): array
    {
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
            'sql' => $sql, 'parameters' => $parameters,
        ]);
        return json_decode($response['formattedRecords'], true, flags: JSON_THROW_ON_ERROR);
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
