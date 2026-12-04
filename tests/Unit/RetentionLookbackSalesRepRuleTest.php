<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit;

use Cmd\Reports\Console\Commands\GenerateRetentionBonusCommission\BonusFormatter;
use Cmd\Reports\Console\Commands\GenerateRetentionBonusCommission\GenerateRetentionBonusCommission;
use Cmd\Reports\Services\DBConnector;
use Cmd\Reports\Services\PayrollReportArtifactArchive;
use Cmd\Reports\Services\PayrollRetentionLookbackWriter;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Rama, Nov 2026: a client saved under the "Sales Rep" placeholder is not charged back to Sales.
 * The Retention Commission on the row and every other client keep the existing formula.
 */
final class RetentionLookbackSalesRepRuleTest extends TestCase
{
    private const RUN_ID = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function test_placeholder_matches_any_case_and_spacing_but_no_other_name(): void
    {
        $matches = new ReflectionMethod(GenerateRetentionBonusCommission::class, 'isSalesRepPlaceholder');

        foreach (['Sales Rep', 'sales rep', 'SALES REP', ' Sales  Rep ', "Sales\tRep"] as $name) {
            self::assertTrue($matches->invoke(null, $name), "'{$name}' is the Sales Rep placeholder.");
        }
        // Rama named only "Sales Rep"; the other placeholders and real people keep the deduction.
        foreach (['', 'SalesRep', 'Sales Representative', 'John Sales Rep', 'Other CS Agent', 'Others', 'Other', 'Named Retention'] as $name) {
            self::assertFalse($matches->invoke(null, $name), "'{$name}' must keep the existing deduction.");
        }
    }

    public function test_actual_command_charges_nothing_for_sales_rep_and_keeps_every_other_amount(): void
    {
        $root = sys_get_temp_dir() . '/lookback-sales-rep-test-' . bin2hex(random_bytes(8));
        mkdir($root . '/app', 0700, true);
        $previous = Container::getInstance();
        $previousLog = Log::getFacadeRoot();
        $app = new class($root) extends Container {
            public function __construct(private string $root) {}
            public function storagePath(string $path = ''): string { return $this->root . ($path === '' ? '' : '/' . $path); }
            public function runningUnitTests(): bool { return true; }
        };
        Container::setInstance($app);
        $reader = $this->createStub(\Cmd\Reports\Services\CommissionRosterProvider::class);
        $reader->method('read')->willReturn(['agents' => ['Named Retention'], 'employees' => [
            'NAMED RETENTION' => ['location' => 'Jordan', 'company' => 'Liberty Debt Relief'],
        ]]);
        $app->instance(\Cmd\Reports\Services\CommissionRosterProvider::class, $reader);
        Log::swap(new NullLogger);
        $old = [];
        foreach (['PAYROLL_LOOKBACK_QUERY_ONLY', 'PAYROLL_CAPTURE_CUSTOMER_SERVICE_CONTEXT', 'PAYROLL_COMMISSION_RUN_ID'] as $key) $old[$key] = getenv($key);
        putenv('PAYROLL_LOOKBACK_QUERY_ONLY=1');
        putenv('PAYROLL_CAPTURE_CUSTOMER_SERVICE_CONTEXT=1');
        putenv('PAYROLL_COMMISSION_RUN_ID=' . self::RUN_ID);

        $sql = new SalesRepRuleConnector;
        $command = new class($sql) extends GenerateRetentionBonusCommission {
            public function __construct(private DBConnector $sql) { parent::__construct(); }
            protected function initSnowflake(string $source): DBConnector { return $this->sql; }
            protected function initSqlServer(string $source): DBConnector { return $this->sql; }
            protected function fetchBase(DBConnector $sf, array $cfg, string $end): array
            {
                $row = static fn (string $id, string $retentionAgent): array => [
                    'ID' => $id, 'CLIENT' => 'Synthetic Client', 'RETENTION_AGENT' => $retentionAgent, 'ENROLLED_DEBT' => 10000,
                ];

                return $cfg['custom_agent'] === 742096
                    ? [$row('101', 'Sales Rep'), $row('102', 'Named Retention'), $row('103', 'Sales Rep')]
                    : [$row('201', ' SALES  REP '), $row('202', 'Named Retention')];
            }
            protected function fetchReconsiderationDates(DBConnector $sf, int $statusId, string $idList, string $end): array
            {
                return array_fill_keys(SalesRepRuleConnector::CLIENTS, '2098-01-01');
            }
            protected function fetchRetainedDates(DBConnector $sf, string $idList): array
            {
                return array_fill_keys(SalesRepRuleConnector::CLIENTS, ['2098-01-02']);
            }
        };
        $command->setLaravel($app);

        try {
            $output = new BufferedOutput;
            $code = $command->run(new ArrayInput(['source' => 'both', 'period' => '2098-01-01', '--no-email' => true], $command->getDefinition()), $output);
            self::assertSame(0, $code, $output->fetch());

            // Debt 10,000 at a 1% rate: Retention Commission 50.00, full takeback 100.00.
            // LLG-102 has 6 violation points, so its existing deduction is min(40.00, 50.00).
            // LLG-103 is a Sales Rep save with no commission rate: the existing default-rate rule
            // still leaves it blank (not zero) and pays the 0.38% default commission of 19.00.
            $blank = 'default_rate_no_deduction';
            $expected = [
                'ldr' => ['rows' => [['LLG-101', 0, null], ['LLG-102', 40, null], ['LLG-103', null, $blank]], 'salesRepCommission' => 69],
                'plaw' => ['rows' => [['LLG-201', 0, null], ['LLG-202', 50, null]], 'salesRepCommission' => 50],
            ];
            $archive = new PayrollReportArtifactArchive;
            foreach ($expected as $source => $want) {
                $context = $archive->read('lookback_' . $source, '2098-01-01', self::RUN_ID)['context'];
                $manifest = $context['salesDeductions'];
                // The runner validates the archived manifest again before Sales payroll applies it.
                PayrollRetentionLookbackWriter::validateManifest($manifest);
                self::assertCount(count($want['rows']), $manifest['rows']);

                foreach ($want['rows'] as $index => [$cid, $deduction, $reason]) {
                    $row = $manifest['rows'][$index];
                    self::assertSame($cid, $row['CID']);
                    self::assertSame($reason, $row['Exclusion_Reason'], $cid);
                    if ($deduction === null) {
                        self::assertNull($row['Agent_Deduction'], "{$cid} keeps the default-rate blank.");
                    } else {
                        self::assertNotNull($row['Agent_Deduction'], "{$cid} is an amount, not a blank: the client stays in the feed.");
                        self::assertEquals($deduction, $row['Agent_Deduction'], $cid);
                    }
                    // Only a real charge binds a Sales employee.
                    self::assertSame($deduction > 0 ? 701 : null, $row['Employee_PK'], $cid);
                }
                self::assertSame(2, $manifest['deductionRowCount']);
                self::assertSame(count($want['rows']) - 2, $manifest['exclusionRowCount']);

                // Rama asked only about the claw back: the Retention Commission is unchanged.
                $commission = array_column($context['commissionResults']['rows'], 'amount', 'agentKey');
                self::assertEquals($want['salesRepCommission'], $commission['sales rep']);
                self::assertEquals(50, $commission['named retention']);
            }
            foreach ($sql->statements as $statement) self::assertMatchesRegularExpression('/^\s*SELECT\b/i', $statement);
        } finally {
            foreach ($old as $key => $value) $value === false ? putenv($key) : putenv($key . '=' . $value);
            Container::setInstance($previous);
            $previousLog === null ? Log::clearResolvedInstance('log') : Log::swap($previousLog);
            self::removeTree($root);
        }
    }

    public function test_workbook_shows_zero_for_sales_rep_and_keeps_blank_and_charged_cells(): void
    {
        $directory = sys_get_temp_dir() . '/lookback-sales-rep-workbook-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);
        $previousLog = Log::getFacadeRoot();
        Log::swap(new NullLogger);
        $row = static fn (string $id, string $retentionAgent, float|string $deduction): array => [
            'ID' => $id, 'CLIENT' => 'Synthetic Client', 'RETENTION_AGENT' => $retentionAgent, 'ENROLLED_DEBT' => 10000,
            'AGENT' => 'Alice Sales', 'COMMISSION_RATE' => 1, 'VIOLATIONS' => 0, 'PAYMENTS' => 3,
            'RETENTION_COMMISSION' => 50.0, 'AGENT_DEDUCTION' => $deduction,
        ];

        try {
            $file = (new BonusFormatter)->buildWorkbook(
                [$row('101', 'Sales Rep', 0.0), $row('102', 'Named Retention', 50.0), $row('103', 'Named Retention', '')],
                'LDR', '2098-01-01', '2098-01-31', [], null, 'ldr', null, [], $directory
            );
            self::assertIsArray($file, 'The Lookback workbook must still be built.');
            $book = IOFactory::load($file['path']);
            try {
                $sheet = $book->getSheetByName('Retention Data');
                self::assertNotNull($sheet);
                self::assertSame('Agent Deduction', $sheet->getCell('Q1')->getValue());

                self::assertSame('Sales Rep', $sheet->getCell('C2')->getValue(), 'The client stays on the sheet.');
                self::assertEquals(50, $sheet->getCell('P2')->getValue());
                self::assertIsNumeric($sheet->getCell('Q2')->getValue(), 'Sales Rep shows a zero amount, not a blank cell.');
                self::assertEquals(0, $sheet->getCell('Q2')->getValue());

                self::assertEquals(50, $sheet->getCell('Q3')->getValue());
                self::assertContains($sheet->getCell('Q4')->getValue(), [null, ''], 'The default-rate blank is unchanged.');
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            $previousLog === null ? Log::clearResolvedInstance('log') : Log::swap($previousLog);
            self::removeTree($directory);
        }
    }

    public function test_feed_accepts_a_zero_sales_rep_row_without_a_sales_employee_lookup(): void
    {
        $sql = new SalesRepRuleConnector;
        $prepared = PayrollRetentionLookbackWriter::prepare($sql, 'ldr', '2098-01-01', self::RUN_ID, [
            ['ID' => '101', 'RETENTION_AGENT' => 'Sales Rep', 'AGENT' => 'Alice Sales', 'AGENT_DEDUCTION' => 0.0],
        ]);

        PayrollRetentionLookbackWriter::validateManifest($prepared);
        self::assertSame(0.0, $prepared['rows'][0]['Agent_Deduction']);
        self::assertNull($prepared['rows'][0]['Exclusion_Reason']);
        self::assertNull($prepared['rows'][0]['Employee_PK']);
        self::assertSame(1, $prepared['deductionRowCount']);
        self::assertSame(0, $prepared['exclusionRowCount']);
        foreach ($sql->statements as $statement) {
            self::assertStringNotContainsString('TblEmployees', $statement, 'A zero amount charges nobody.');
        }
    }

    private static function removeTree(string $root): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                @chmod($file->getPathname(), 0600);
                unlink($file->getPathname());
            }
        }
        rmdir($root);
    }
}

/** Synthetic sources only: every SQL Server call must be a read. */
final class SalesRepRuleConnector extends DBConnector
{
    public const CLIENTS = ['101', '102', '103', '201', '202'];

    /** @var list<string> */
    public array $statements = [];

    public function __construct() {}

    public function querySqlServer(string $sql, array $params = []): array
    {
        $this->statements[] = $sql;
        if (!preg_match('/^\s*SELECT\b/i', $sql)) throw new \LogicException('The Sales Rep rule test attempted a write.');
        $data = match (true) {
            str_starts_with($sql, 'SELECT LLG_ID, First_Payment') => array_map(static fn (string $id): array => [
                // Client 103 has no commission rate, so the command applies its default-rate rule.
                'LLG_ID' => 'LLG-' . $id, 'first_payment_cleared_date' => '2097-10-05', 'agent' => 'Alice Sales', 'commission_rate' => $id === '103' ? 0 : 1,
            ], self::CLIENTS),
            str_starts_with($sql, 'SELECT CID') => [['CID' => '102', 'pts' => 6]],
            str_starts_with($sql, 'SELECT LLG_ID, Agent') => array_map(static fn ($id): array => ['LLG_ID' => $id, 'Agent' => 'Alice Sales'], $params),
            str_starts_with($sql, 'SELECT PK, Employee_Name') => [['PK' => 701, 'Employee_Name' => 'Alice Sales']],
            default => [],
        };

        return ['success' => true, 'data' => $data];
    }

    public function query(string $sql, array $bindings = [], ?int $timeoutSeconds = null): array
    {
        if (!str_contains($sql, 'FROM TRANSACTIONS')) throw new \LogicException('Unexpected source query.');
        $data = [];
        foreach (self::CLIENTS as $id) {
            foreach (['2097-10-05', '2097-11-05', '2097-12-05'] as $date) $data[] = ['CONTACT_ID' => $id, 'CLEARED_DATE' => $date];
        }

        return ['success' => true, 'data' => $data];
    }
}
