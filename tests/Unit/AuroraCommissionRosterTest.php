<?php

namespace Cmd\Reports\Tests\Unit;

use Aws\MockHandler;
use Aws\RDSDataService\RDSDataServiceClient;
use Aws\Result;
use Cmd\Reports\Services\CommissionRosterProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AuroraCommissionRosterTest extends TestCase
{
    private static function employee(string $name, bool $assigned, string $company): array
    {
        return ['employee_name' => $name, 'assigned' => $assigned, 'location' => 'Jordan', 'company' => $company];
    }

    public function test_reads_by_report_and_company_and_uses_metadata_from_the_assigned_employee(): void
    {
        $original = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);
        $container->instance('config', new Repository(['commission-roster' => [
            'cluster_arn' => 'arn:aws:rds:us-east-2:123456789012:cluster:fixture',
            'secret_arn' => 'arn:aws:secretsmanager:us-east-2:123456789012:secret:fixture',
            'database' => 'fixture',
        ]]));
        $mock = new MockHandler;
        $mock->append(new Result(['formattedRecords' => json_encode([
            self::employee('First Earner', false, 'Old company'),
            self::employee('First Earner', true, 'LDR'),
            self::employee('Other Earner', false, 'Progress Law'),
        ], JSON_THROW_ON_ERROR)]));
        $reader = new CommissionRosterProvider(new RDSDataServiceClient([
            'region' => 'us-east-2', 'version' => 'latest', 'credentials' => false, 'handler' => $mock,
        ]));
        try {
            $roster = $reader->read('retention', 'ldr', ['Other Earner']);
            self::assertSame(['First Earner'], $roster['agents']);
            self::assertSame('LDR', $roster['employees']['FIRST EARNER']['company']);
            self::assertSame('Progress Law', $roster['employees']['OTHER EARNER']['company']);
            $query = $mock->getLastCommand();
            self::assertSame('ExecuteStatement', $query->getName());
            self::assertSame(['retention', 'ldr', '["Other Earner"]'], array_column(array_column($query['parameters'], 'value'), 'stringValue'));
            self::assertStringContainsString("source IN (:company, 'both')", $query['sql']);
            self::assertStringContainsString('USING (legacy_employee_pk)', $query['sql']);
        } finally {
            Container::setInstance($original);
        }
    }

    public function test_an_empty_assignment_set_stays_empty_and_ambiguous_earner_metadata_is_omitted(): void
    {
        self::assertSame(['agents' => [], 'employees' => []], CommissionRosterProvider::fromRows([
            self::employee('Other Earner', false, 'LDR'), self::employee('Other Earner', false, 'Progress Law'),
        ]));
    }

    public function test_an_empty_activity_report_needs_no_directory_request(): void
    {
        self::assertSame([], (new CommissionRosterProvider)->directory());
    }

    public function test_ambiguous_assigned_names_stop_the_report(): void
    {
        $this->expectException(RuntimeException::class);
        CommissionRosterProvider::fromRows([
            self::employee('First Earner', true, 'LDR'), self::employee('FIRST  EARNER', true, 'LDR'),
        ]);
    }

    public function test_orphaned_assignment_stops_the_report(): void
    {
        $this->expectException(RuntimeException::class);
        CommissionRosterProvider::fromRows([['employee_name' => null, 'assigned' => true]]);
    }
}
