<?php

namespace Cmd\Reports\Tests\Unit;

use Cmd\Reports\Console\Commands\GenerateLendingTowerInvoices\GenerateLendingTowerInvoices;
use Cmd\Reports\Console\Commands\GenerateLendingTowerInvoices\InvoiceBackupWorkbook;
use Cmd\Reports\Console\Commands\GenerateLendingTowerInvoices\ProgressLawLeadQuery;
use Cmd\Reports\Console\Commands\GenerateLendingTowerInvoices\UsStateClassification;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class GenerateLendingTowerInvoicesTest extends TestCase
{
    private function invoke(string $method, array $args): mixed
    {
        return (new ReflectionMethod(GenerateLendingTowerInvoices::class, $method))
            ->invoke(new GenerateLendingTowerInvoices(), ...$args);
    }

    public function test_first_qualifying_event_wins_across_months_and_status_ids(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Execute the production SQL with SQLite equivalents for Snowflake scalar functions.
        $db->sqliteCreateFunction('CONVERT_TIMEZONE', static fn ($tz, $stamp) =>
            (new \DateTimeImmutable($stamp))->setTimezone(new \DateTimeZone($tz))->format('Y-m-d H:i:s'), 2);
        $db->sqliteCreateFunction('TO_CHAR', static fn ($value, $format) => $value, 2);
        $db->sqliteCreateFunction('CONCAT', static fn (...$parts) => implode('', $parts));
        $db->exec('CREATE TABLE CONTACTS (ID INTEGER, FIRSTNAME TEXT, LASTNAME TEXT, STATE TEXT, DEL INTEGER, ISCOAPP INTEGER, LEADSTATUS INTEGER)');
        $db->exec('CREATE TABLE CONTACTS_STATUS (ID INTEGER, CONTACT_ID INTEGER, STATUS_ID INTEGER, STAMP TEXT)');
        $db->exec('CREATE TABLE CONTACTS_LEAD_STATUS (ID INTEGER, TITLE TEXT)');
        $status = $db->prepare('INSERT INTO CONTACTS_LEAD_STATUS VALUES (?, ?)');
        $statusIds = [1 => 293539, 2 => 293285, 3 => 293531, 4 => 293533, 5 => 293527];
        foreach ([1 => 'Contract Sent', 2 => 'Submitted', 3 => 'Rejected (Pitched DS)',
            4 => 'Rejected (Not Interested DS)', 5 => 'Rejected (Partial DS)', 6 => 'Submitted',
            7 => 'ProLaw Enrolled', 8 => 'New Lead', 9 => 'Dropped', 10 => 'NSF', 11 => 'Duplicate Lead'] as $id => $title) {
            $status->execute([$statusIds[$id] ?? $id, $title]);
        }
        $contact = $db->prepare('INSERT INTO CONTACTS VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach (range(1, 14) as $id) {
            $contact->execute([$id, $id === 10 ? '' : 'Test', 'Client', $id === 5 ? 'CA' : 'CO',
                $id === 6 ? 1 : 0, $id === 7 ? 1 : 0, [1 => 7, 10 => 11, 13 => 9, 14 => 10][$id] ?? 8]);
        }
        $history = [
            [1, 1, 8, '2026-07-01 12:00:00+00:00'],
            [2, 1, 1, '2026-08-03 12:00:00+00:00'], [3, 1, 2, '2026-08-10 12:00:00+00:00'],
            [4, 2, 2, '2026-07-31 12:00:00+00:00'], [5, 2, 1, '2026-08-10 12:00:00+00:00'],
            [6, 3, 1, '2026-08-01 06:59:59+00:00'], // July in LA: excluded.
            [7, 4, 1, '2026-08-01 07:00:00+00:00'], // Exact August lower bound.
            [8, 5, 1, '2026-08-03 12:00:00+00:00'],
            [9, 6, 1, '2026-08-03 12:00:00+00:00'], [10, 7, 1, '2026-08-03 12:00:00+00:00'],
            [11, 8, 8, '2026-08-03 12:00:00+00:00'], // Nonqualifying only.
            [13, 9, 2, '2026-08-03 12:00:00+00:00'], [12, 9, 1, '2026-08-03 12:00:00+00:00'], // Tied stamps.
            [14, 10, 5, '2026-08-03 12:00:00+00:00'], // Blank name/current duplicate still follows requested rule.
            [15, 11, 2, '2026-09-01 06:59:59+00:00'], // Last August second in LA.
            [16, 12, 1, '2026-09-01 07:00:00+00:00'], // Exclusive upper bound.
            [17, 13, 3, '2026-08-03 12:00:00+00:00'],
            [18, 14, 4, '2026-08-03 12:00:00+00:00'],
            [19, 8, 6, '2026-08-03 12:00:00+00:00'], // Same title, unapproved ID: must not qualify.
        ];
        $insert = $db->prepare('INSERT INTO CONTACTS_STATUS VALUES (?, ?, ?, ?)');
        foreach ($history as $row) {
            $row[2] = $statusIds[$row[2]] ?? $row[2];
            $insert->execute($row);
        }
        $sql = str_replace('::TIMESTAMP_NTZ', '', ProgressLawLeadQuery::sql('2026-08-01', '2026-09-01', ['CO']));
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $byId = array_column($rows, null, 'CONTACT_ID');
        $ids = array_keys($byId);
        sort($ids);
        self::assertSame([1, 4, 9, 10, 11, 13, 14], $ids);
        self::assertCount(7, $rows);
        self::assertSame('Contract Sent', $byId[9]['BILLABLE_STATUS']);
        self::assertSame('ProLaw Enrolled', $byId[1]['CURRENT_STATUS']);
        self::assertSame('Dropped', $byId[13]['CURRENT_STATUS']);
        self::assertSame('NSF', $byId[14]['CURRENT_STATUS']);
        self::assertSame('2026-08-01 00:00:00', $byId[4]['STATUS_LOCAL']);
        $september = $db->query(str_replace('::TIMESTAMP_NTZ', '', ProgressLawLeadQuery::sql('2026-09-01', '2026-10-01', ['CO'])))->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([12], array_column($september, 'CONTACT_ID'));
    }

    public function test_duplicate_contact_fails_instead_of_double_billing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->invoke('summarizeEnrollments', [[['LLG_ID' => '123', 'Program' => 'LDR'], ['LLG_ID' => '123', 'Program' => 'Progress Law']]]);
    }

    public function test_status_ids_use_lending_tower_source_and_previous_month_default(): void
    {
        self::assertSame('lt', ProgressLawLeadQuery::SOURCE);
        self::assertSame([293539, 293533, 293527, 293531, 293285], array_keys(ProgressLawLeadQuery::STATUSES));
        $sql = ProgressLawLeadQuery::sql('2026-08-01', '2026-09-01', ['CO']);
        self::assertStringContainsString('s.STATUS_ID IN (293539, 293533, 293527, 293531, 293285)', $sql);
        self::assertStringNotContainsString('cls.TITLE IN', $sql);
        $previous = (new \DateTimeImmutable('first day of this month', new \DateTimeZone('America/Los_Angeles')))->modify('-1 month');
        self::assertSame([$previous->format('Y-m-01'), $previous->modify('first day of next month')->format('Y-m-01'), $previous->format('F Y')], $this->invoke('resolvePeriod', ['']));
    }

    public function test_state_migration_seeds_all_states_and_reads_updated_classification(): void
    {
        $originalContainer = Container::getInstance();
        $originalFacade = Facade::getFacadeApplication();
        $container = new Container();
        $capsule = new Manager($container);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $container->instance('db', $capsule->getDatabaseManager());
        $container->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        Container::setInstance($container);
        try {
            $migration = require dirname(__DIR__, 2) . '/database/lending-tower-migrations/2026_09_29_000001_create_us_state_classifications_table.php';
            $migration->up();
            $db = $capsule->getConnection();
            self::assertSame(50, $db->table(UsStateClassification::TABLE)->count());
            self::assertSame(24, $db->table(UsStateClassification::TABLE)->whereNull('classification')->count());
            self::assertSame(['CO', 'CT', 'DE', 'GA', 'HI', 'IA', 'ID', 'IL', 'KS', 'LA', 'ME', 'MI', 'MN', 'MT', 'ND', 'NE', 'NH', 'NJ', 'NV', 'OH', 'SC', 'VA', 'VT', 'WA', 'WI', 'WY'], UsStateClassification::progressLawStates());
            $db->table(UsStateClassification::TABLE)->where('state_code', 'CO')->update(['classification' => 'Excluded']);
            self::assertNotContains('CO', UsStateClassification::progressLawStates());
            $db->table(UsStateClassification::TABLE)->update(['classification' => 'Open']);
            try {
                UsStateClassification::progressLawStates();
                self::fail('An empty PLAW classification must not generate a silent zero invoice.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('No PLAW states', $e->getMessage());
            }
            $migration->down();
            self::assertFalse($db->getSchemaBuilder()->hasTable(UsStateClassification::TABLE));
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($originalFacade);
            Container::setInstance($originalContainer);
        }
    }

    public function test_combined_invoice_lists_both_programs_at_seven_percent(): void
    {
        self::assertSame(['LDR'], $this->invoke('resolveCompanies', ['all']));
        self::assertSame([], $this->invoke('resolveCompanies', ['PLAW']));
        $invoices = $this->invoke('summarizeEnrollments', [[
            ['LLG_ID' => '001234567890123456', 'Program' => 'LDR', 'Client' => '=Literal Client',
                'First_Payment_Date' => '2026-10-31', 'First_Payment_Cleared_Date' => '2026-11-03', 'Debt_Basis' => '1000.50'],
            ['LLG_ID' => '0002', 'Program' => 'Progress Law', 'Client' => 'Other Client',
                'First_Payment_Date' => '2026-10-01', 'First_Payment_Cleared_Date' => '2026-10-02', 'Debt_Basis' => '2000.00'],
        ]]);
        self::assertSame(7004, $invoices['LDR']['total_cents']);
        self::assertSame(14000, $invoices['PLAW']['total_cents']);
        $period = $this->invoke('periodDetails', ['2026-10-01', '2026-11-01']);
        $document = $this->invoke('enrollmentDocument', [$invoices, $period, null, true]);
        self::assertSame('November 1, 2026', $document['issue_date']);
        self::assertSame('Liberty Debt Relief', $document['bill_to']['name']);
        self::assertSame(['LDR enrollment fee', 'Progress Law enrollment fee'], array_column($document['lines'], 'description'));
        self::assertSame(['7%', '7%'], array_column($document['lines'], 'rate'));
        self::assertSame(['$70.04', '$140.00'], array_column($document['lines'], 'amount'));
        self::assertSame('$210.04', $document['total_due']);
        self::assertSame([], $document['totals']);
        self::assertSame('LT-LDR-2026-10-R1', $document['number']);
        self::assertSame($this->invoke('enrollmentDocument', [$invoices, $period, $document['number'], false]), $document);

        $bytes = $this->invoke('enrollmentBackup', [$invoices, $period, 'LT-LDR-2026-10-R1']);
        $path = tempnam(sys_get_temp_dir(), 'lt-test-');
        try {
            file_put_contents($path, $bytes);
            $book = IOFactory::load($path);
            self::assertSame(['Enrollments'], $book->getSheetNames());
            $sheet = $book->getActiveSheet();
            self::assertSame('001234567890123456', $sheet->getCell('A5')->getValue());
            self::assertSame('=Literal Client', $sheet->getCell('B5')->getValue());
            self::assertSame('s', $sheet->getCell('B5')->getDataType());
            self::assertSame('First Payment Process Date', $sheet->getCell('C4')->getValue());
            self::assertSame('2026-10-31', $sheet->getCell('C5')->getValue());
            self::assertSame('First Payment Cleared Date', $sheet->getCell('D4')->getValue());
            self::assertSame('2026-11-03', $sheet->getCell('D5')->getValue());
            self::assertSame('Enrolled Debt', $sheet->getCell('E4')->getValue());
            self::assertEquals(3000.50, $sheet->getCell('E7')->getCalculatedValue());
            self::assertSame('LDR', $sheet->getCell('F5')->getValue());
            self::assertSame('Progress Law', $sheet->getCell('F6')->getValue());
            self::assertSame(19.0, $sheet->getColumnDimension('A')->getWidth());
            self::assertSame('A4:F6', $sheet->getAutoFilter()->getRange());
            self::assertSame('A5', $sheet->getFreezePane());
            $this->assertHiddenGridlines($path, 1);
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_process_date_selects_the_month_only_for_enrollments_that_have_cleared(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE TblEnrollment (LLG_ID TEXT, Client TEXT, Enrollment_Plan TEXT,
            First_Payment_Date TEXT, First_Payment_Cleared_Date TEXT, Cancel_Date TEXT, Sold_Debt DECIMAL, Debt_Amount DECIMAL)');
        $db->exec('CREATE TABLE TblContactsLDR (LLG_ID TEXT)');
        $db->exec('CREATE TABLE TblContactsPLAW (LLG_ID TEXT)');
        $db->exec("INSERT INTO TblContactsLDR VALUES ('1'), ('2'), ('3'), ('5')");
        $db->exec("INSERT INTO TblContactsPLAW VALUES ('4'), ('6'), ('7')");
        $db->exec("INSERT INTO TblEnrollment VALUES
            ('1', 'Before', '', '2026-10-31', '2026-11-02', NULL, 100, 200),
            ('2', 'First day', '', '2026-11-01', '2026-11-04', '2026-11-05', 100, 200),
            ('3', 'Pending', '', '2026-11-14', NULL, NULL, 100, 200),
            ('4', 'Late clearance', '', '2026-11-30', '2026-12-02', NULL, NULL, 200),
            ('5', 'After', '', '2026-12-01', '2026-12-03', NULL, 100, 200),
            ('6', 'Missing process date', '', NULL, '2026-11-28', NULL, 100, 200),
            ('7', 'October attempt later cleared', '', '2026-10-15', '2026-11-20', NULL, 100, 200)");
        $sql = (new \ReflectionClass(GenerateLendingTowerInvoices::class))->getConstant('BILLABLE_ENROLLMENTS_SQL');
        $sql = preg_replace('/CONVERT\(char\(10\), (e\.First_Payment_(?:Cleared_)?Date), 23\)/', 'date($1)', $sql);
        $query = $db->prepare($sql);
        $query->execute(['2026-11-01', '2026-12-01']);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(['2', '4'], array_column($rows, 'LLG_ID'));
        self::assertSame(['LDR', 'Progress Law'], array_column($rows, 'Program'));
        self::assertSame(['2026-11-01', '2026-11-30'], array_column($rows, 'First_Payment_Date'));
        self::assertSame(['2026-11-04', '2026-12-02'], array_column($rows, 'First_Payment_Cleared_Date'));
        self::assertSame([200, 200], array_map('intval', array_column($rows, 'Debt_Basis')));
        $query->execute(['2026-10-01', '2026-11-01']);
        self::assertSame(['7', '1'], array_column($query->fetchAll(PDO::FETCH_ASSOC), 'LLG_ID'));
    }

    public function test_empty_backup_remains_a_valid_workbook(): void
    {
        $book = new InvoiceBackupWorkbook();
        $book->addSheet('Leads', 'No billable leads', '0 leads', ['Contact ID', 'Client'], []);
        self::assertStringStartsWith('PK', $book->toBytes());
    }

    private function assertHiddenGridlines(string $path, int $sheetNumber): void
    {
        // PhpSpreadsheet 1.x's reader treats printOptions.gridLinesSet=true as screen gridlines.
        // Check the saved Excel settings directly instead of that unrelated reader behavior.
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $xml = simplexml_load_string($zip->getFromName("xl/worksheets/sheet{$sheetNumber}.xml"));
        self::assertSame('false', (string) $xml->sheetViews->sheetView['showGridLines']);
        self::assertSame('false', (string) $xml->printOptions['gridLines']);
        $zip->close();
    }
}
