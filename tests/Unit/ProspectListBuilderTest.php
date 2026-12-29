<?php

declare(strict_types=1);

use Cmd\Reports\Repositories\ProspectListRepository;
use Cmd\Reports\Repositories\ProspectListExportFiles;
use Cmd\Reports\Repositories\ProspectListExports;
use Cmd\Reports\Http\Controllers\ProspectListController;
use Cmd\Reports\Http\Middleware\ProspectListServiceAuth;
use Cmd\Reports\Http\Requests\ProspectListRequest;
use Cmd\Reports\Jobs\BuildProspectList;
use Cmd\Reports\Services\ProspectExportInspector;
use Cmd\Reports\Services\ProspectCampaignCsv;
use Cmd\Reports\Services\ProspectListCsvFiles;
use Cmd\Reports\Services\ProspectListFields;
use Cmd\Reports\Services\ProspectListRuns;
use Cmd\Reports\Services\TcpaLitigatorScrubber;
use Cmd\Reports\Services\TcpaScrubUnavailable;
use Illuminate\Config\Repository;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $container = new Application();
    $container->instance('config', new Repository(['prospect-list-builder' => ['dob_column' => 'DOB']]));
    Container::setInstance($container);
    $this->connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $container->instance('db', $this->connection);
    $this->previousFacadeApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication($container);
    Facade::clearResolvedInstance('db');

    $migration = require __DIR__.'/../../database/prospect-list-migrations/2026_11_25_104441_create_prospect_list_export_files_table.php';
    \Illuminate\Support\Facades\Schema::swap($this->connection->getSchemaBuilder());
    $migration->up();
    (require __DIR__.'/../../database/prospect-list-migrations/2026_12_07_000001_create_prospect_list_exports_table.php')->up();
    $this->connection->statement('CREATE TABLE TblPhoneNumbers (Phone TEXT)');

    $this->connection->statement('CREATE TABLE TblProspects (
        PK INTEGER PRIMARY KEY, Client TEXT, Address TEXT, Zip TEXT, Phone TEXT, Email TEXT, State TEXT, Creation_Date TEXT,
        Contacted INTEGER, Opt_Out INTEGER, Invalid_Phone INTEGER, Latest_Export_Date TEXT, Last_SMS_Date TEXT,
        Current_Debt INTEGER, Current_Debt_Source TEXT, Current_Debt_Source_PK INTEGER
    )');
    $this->connection->statement('CREATE TABLE TblTUData (
        PK INTEGER PRIMARY KEY, ncoaAddr_frstNme TEXT, ncoaAddr_lastNme TEXT, evtg04_finscore INTEGER, DOB TEXT,
        creditAsOfDate_creditAsOfDate TEXT, blto02_finscore INTEGER, blto02_v001name TEXT, derivedFields1_unsecdebtbalance NUMERIC,
        ncoaAddr_addrLine1Txt TEXT, SMS_Zip5 TEXT, Creation_Date TEXT
    )');
    $this->connection->table('TblTUData')->insert([
        'PK' => 90, 'ncoaAddr_frstNme' => 'Taylor', 'ncoaAddr_lastNme' => 'Example',
        'evtg04_finscore' => 650, 'DOB' => '1985-01-01', 'creditAsOfDate_creditAsOfDate' => '2026-11-12',
        'blto02_finscore' => 7300, 'blto02_v001name' => 'BC102S', 'derivedFields1_unsecdebtbalance' => 16000.25,
    ]);

    $eligible = [
        'Client' => 'Taylor Example', 'Phone' => '5551234567', 'Email' => 'taylor@example.test',
        'State' => 'CA', 'Creation_Date' => '2026-11-20', 'Contacted' => 0, 'Opt_Out' => 0, 'Invalid_Phone' => 0,
        'Latest_Export_Date' => null, 'Last_SMS_Date' => '2026-07-15', 'Current_Debt' => 20000,
        'Current_Debt_Source' => 'TblTUData', 'Current_Debt_Source_PK' => 90,
    ];
    $this->connection->table('TblProspects')->insert([
        ['PK' => 1, ...$eligible],
        [...$eligible, 'PK' => 2, 'Opt_Out' => 1],
        [...$eligible, 'PK' => 3, 'Contacted' => 1],
        [...$eligible, 'PK' => 4, 'Invalid_Phone' => 1],
        [...$eligible, 'PK' => 5, 'Latest_Export_Date' => '2026-11-15'],
        [...$eligible, 'PK' => 6, 'Last_SMS_Date' => '2026-11-15'],
        [...$eligible, 'PK' => 7, 'Current_Debt_Source' => 'TblMailers'],
        [...$eligible, 'PK' => 8, 'Email' => ''],
    ]);

    $this->prospects = new class($this->connection) extends ProspectListRepository {
        public function __construct(private SQLiteConnection $database) {}

        protected function connection(): ConnectionInterface
        {
            return $this->database;
        }
    };
});

afterEach(function (): void {
    Facade::clearResolvedInstance('db');
    Facade::clearResolvedInstance('db.schema');
    Facade::setFacadeApplication($this->previousFacadeApplication);
});

test('saved CSV inspection preserves values and applies typed filters', function (): void {
    $stream = fopen('php://temp', 'w+');
    $columns = ['state', 'full_name', 'debt', 'date_added'];
    $records = [
        ['State', 'Full Name', 'Debt', 'Date added'],
        ['CA', "First, Middle\nLast", '9007199254740992.0001', '2026-11-22 11:30:00'],
        ['ca', 'Second', '9007199254740992.0002', '2026-11-23 09:00:00'],
        ['', 'Third', '0', ''],
    ];
    foreach ($records as $row) {
        fputcsv($stream, $row, escape: '');
    }

    $inspector = new ProspectExportInspector();
    try {
        rewind($stream);
        $states = $inspector->inspect($stream, $columns, 0, 'text', ['operator' => 'equals', 'value' => 'ca'], 3);
        expect($states['scanned_rows'])->toBe(3)
            ->and($states['matching_rows'])->toBe(2)
            ->and($states['top_values'])->toBe([['value' => 'CA', 'count' => 2]])
            ->and($states['columns'])->toBe(array_map(static fn ($id, $label) => compact('id', 'label'), $columns, $records[0]))
            ->and($states['examples'][0])->toBe(['number' => 1, 'values' => $records[1]]);

        rewind($stream);
        $debt = $inspector->inspect($stream, $columns, 2, 'number', ['operator' => 'range', 'minimum' => '9007199254740992.0002'], 3);
        expect($debt['examples'])->toBe([['number' => 2, 'values' => $records[2]]]);

        rewind($stream);
        $date = $inspector->inspect($stream, $columns, 3, 'date', ['operator' => 'range', 'minimum' => '2026-11-22', 'maximum' => '2026-11-22'], 3);
        expect($date['examples'])->toBe([['number' => 1, 'values' => $records[1]]]);
    } finally {
        fclose($stream);
    }
});

test('saved CSV inspection reports a bounded preview and handles blank values', function (): void {
    $stream = fopen('php://temp', 'w+');
    fputcsv($stream, ['State'], escape: '');
    $fileRows = ProspectExportInspector::ROW_LIMIT + 2;
    for ($row = 0; $row < $fileRows; $row++) {
        fputcsv($stream, [$row < 6 ? '' : 'CA'], escape: '');
    }
    rewind($stream);

    try {
        $inspection = (new ProspectExportInspector())->inspect($stream, ['state'], 0, 'text', ['operator' => 'missing'], $fileRows);
        expect($inspection['file_rows'])->toBe($fileRows)
            ->and($inspection['scanned_rows'])->toBe(ProspectExportInspector::ROW_LIMIT)
            ->and($inspection['blank_rows'])->toBe(6)
            ->and($inspection['matching_rows'])->toBe(6)
            ->and($inspection['top_values'])->toBeEmpty()
            ->and($inspection['examples'])->toHaveCount(5)
            ->and($inspection['examples'][0])->toBe(['number' => 1, 'values' => ['']]);
    } finally {
        fclose($stream);
    }
});

test('count preview uses the export filters, row order, selected columns and formatted values', function (): void {
    $filters = ['states' => ['CA'], 'debt_min' => 10000, 'contact' => 'phone_email'];
    $date = Carbon::parse('2026-11-24');
    $columns = ['debt', 'state', 'last_name', 'phone'];
    $plannedRows = $this->prospects->count($filters, $date);
    $previewRows = $this->prospects->preview($filters, $columns, $date, 2);
    $exportedRows = [];
    $this->prospects->eachBatch($filters, $columns, $date, 2, function ($rows) use (&$exportedRows): void {
        $exportedRows = $rows->all();
    });

    $inspection = (new ProspectExportInspector())->preview($previewRows, $columns, 1, ['operator' => 'equals', 'value' => 'CA'], $plannedRows);
    expect($previewRows->all())->toEqual($exportedRows)
        ->and($inspection['file_rows'])->toBe(4)
        ->and($inspection['scanned_rows'])->toBe(2)
        ->and($inspection['matching_rows'])->toBe(2)
        ->and($inspection['examples'][0]['values'])->toBe(['20000', 'CA', 'Example', '5551234567'])
        ->and($this->connection->table('TblProspects')->where('PK', 1)->value('Latest_Export_Date'))->toBeNull();
});

test('count and export use the same eligibility, credit, age and recency filters', function (): void {
    $date = Carbon::parse('2026-11-24');
    $filters = [
        'states' => ['CA'], 'debt_min' => 10000, 'score_min' => 600, 'age_min' => 35, 'age_max' => 45,
        'date_from' => '2026-11-01', 'date_to' => '2026-11-20', 'contact' => 'phone_email', 'months_since_pull' => 3,
    ];

    $exported = [];
    $this->prospects->eachBatch($filters, ['phone', 'score', 'last_name'], $date, 1,
        function ($rows) use (&$exported): void {
            $exported = $rows->all();
        });

    expect($this->prospects->count($filters, $date))->toBe(1)
        ->and($exported)->toEqual([
            (object) ['prospect_id' => 1, 'name_fallback' => 'Taylor Example', 'phone' => '5551234567', 'score' => 650, 'last_name' => 'Example'],
        ]);
});

test('export honors a requested size above ten thousand across ordered batches', function (): void {
    $this->connection->statement('WITH RECURSIVE ids (id) AS (
        SELECT 100 UNION ALL SELECT id + 1 FROM ids WHERE id < 11000
    ) INSERT INTO TblProspects (PK, Client, Contacted, Opt_Out, Invalid_Phone)
        SELECT id, \'Preview\', 0, 0, 0 FROM ids');

    $ids = [];
    $this->prospects->eachBatch([], ['full_name'], Carbon::parse('2026-11-24'), 10_503,
        function ($rows) use (&$ids): void {
            array_push($ids, ...$rows->pluck('prospect_id')->all());
        });

    expect($ids)->toBe([1, 5, 6, 7, 8, ...range(100, 10597)]);
});

test('newest mailed pulls keep filters, cross page and date boundaries, and skip marked prospects', function (): void {
    $db = $this->connection;
    $db->statement('CREATE TABLE TblMarketing (Drop_Name TEXT, Send_Date TEXT)');
    $db->statement('CREATE TABLE TblMailers (PK INTEGER PRIMARY KEY, Client TEXT, Address TEXT, SMS_Zip5 TEXT, Drop_Name TEXT)');
    $db->table('TblMarketing')->insert([
        ['Drop_Name' => 'recent', 'Send_Date' => '2026-11-10'],
        ['Drop_Name' => 'recent', 'Send_Date' => '2026-11-10'],
        ['Drop_Name' => 'earlier', 'Send_Date' => '2026-09-15'],
        ['Drop_Name' => 'future', 'Send_Date' => '2026-12-01'],
    ]);
    $db->statement("WITH RECURSIVE ids (id) AS (
        SELECT 10 UNION ALL SELECT id + 1 FROM ids WHERE id < 2012
    ) INSERT INTO TblProspects (PK, Client, Address, Zip, State, Contacted, Opt_Out, Invalid_Phone, Current_Debt)
        SELECT id, 'Example ' || id, '1 Sample Way', '90210-1234', 'CA', 0, 0, 0, 20000 FROM ids");
    $db->statement("INSERT INTO TblMailers (Client, Address, SMS_Zip5, Drop_Name)
        SELECT Client, Address, '90210', 'recent' FROM TblProspects WHERE PK >= 10");
    $db->table('TblProspects')->whereIn('PK', [1, 5, 6, 7, 8])->update(['Address' => '1 Sample Way', 'Zip' => '90210']);
    $db->table('TblProspects')->where('PK', 7)->update(['Client' => 'Older match', 'Last_SMS_Date' => null]);
    $db->table('TblProspects')->where('PK', 8)->update(['Client' => 'Future match', 'Last_SMS_Date' => null]);
    $db->table('TblMailers')->insert([
        ['Client' => 'Taylor Example', 'Address' => '1 Sample Way', 'SMS_Zip5' => '90210', 'Drop_Name' => 'recent'],
        ['Client' => 'Example 10', 'Address' => '1 Sample Way', 'SMS_Zip5' => '90210', 'Drop_Name' => 'earlier'],
        ['Client' => 'Older match', 'Address' => '1 Sample Way', 'SMS_Zip5' => '90210', 'Drop_Name' => 'earlier'],
        ['Client' => 'Future match', 'Address' => '1 Sample Way', 'SMS_Zip5' => '90210', 'Drop_Name' => 'future'],
        ['Client' => 'Example 2010', 'Address' => '1 Sample Way', 'SMS_Zip5' => '90210', 'Drop_Name' => 'future'],
    ]);
    $db->table('TblProspects')->where('PK', 2012)->update(['State' => 'NV']);
    $db->table('TblProspects')->where('PK', 2011)->update(['Current_Debt' => 1000]);

    $date = Carbon::parse('2026-11-24');
    $filters = ['fresh_mailed' => true, 'states' => ['CA'], 'debt_min' => 10_000, 'months_since_pull' => 1];
    $columns = ['full_name'];
    $expected = [...range(10, 2010), 7];
    $exportIds = [];

    $nextDrop = Carbon::parse('2026-12-01');
    expect($this->prospects->preview($filters, $columns, $nextDrop, 2)->pluck('prospect_id')->all())->toBe([8, 2010]);
    expect($this->prospects->count($filters, $date))->toBe(count($expected))
        ->and($this->prospects->preview($filters, $columns, $date, 2)->pluck('prospect_id')->all())->toBe([10, 11])
        ->and($this->prospects->diagnostics($filters, $date)['states'])->toBe(['CA' => count($expected)]);

    $smallExport = [];
    $this->prospects->eachBatch($filters, $columns, $date, 2, function ($rows) use (&$smallExport): void {
        $smallExport = $rows->pluck('prospect_id')->all();
    });
    expect($smallExport)->toBe([10, 11]);

    $db->enableQueryLog();
    $this->prospects->eachBatch($filters, $columns, $date, count($expected), function ($rows) use (&$exportIds): void {
        array_push($exportIds, ...$rows->pluck('prospect_id')->all());
    });
    $queries = array_column($db->getQueryLog(), 'query');
    $db->disableQueryLog();

    expect($exportIds)->toBe($expected)
        ->and(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'TblMailers')))->toHaveCount(1)
        ->and(array_filter($queries, static fn (string $sql): bool => ! str_starts_with($sql, 'select ')))->toBe([]);

    $exportIds = [];
    $this->prospects->eachBatch($filters, $columns, $date, count($expected), function ($rows) use (&$exportIds, $db): void {
        array_push($exportIds, ...$rows->pluck('prospect_id')->all());
        $db->table('TblProspects')->where('PK', 2010)->update(['Last_SMS_Date' => '2026-11-24']);
    });
    expect($exportIds)->toBe([...range(10, 2009), 7]);
    $db->table('TblProspects')->where('PK', 2010)->update(['Last_SMS_Date' => null]);
    $this->prospects->stamp([range(10, 2009)], $date);
    expect($this->prospects->count($filters, $date))->toBe(2)
        ->and($this->prospects->preview($filters, $columns, $date, 2)->pluck('prospect_id')->all())->toBe([2010, 7]);

    $this->prospects->stamp([[2010]], $date);
    expect($this->prospects->count($filters, $date))->toBe(1)
        ->and($this->prospects->preview($filters, $columns, $date, 2)->pluck('prospect_id')->all())->toBe([7]);

    $db->table('TblMailers')->insert(['Client' => 'Older match', 'Address' => '1 Sample Way', 'SMS_Zip5' => '90210', 'Drop_Name' => 'recent']);
    expect($this->prospects->preview($filters, $columns, $date, 1)->first()->mailed_on)->toBe('2026-11-10');

    $db->table('TblMarketing')->where('Drop_Name', 'recent')->update(['Send_Date' => '2026-11-01']);
    expect($this->prospects->preview($filters, $columns, $date, 1)->first()->mailed_on)->toBe('2026-11-01');

    $db->table('TblMailers')->where('Client', 'Older match')->where('Drop_Name', 'recent')->update(['Address' => 'Corrected away']);
    expect($this->prospects->preview($filters, $columns, $date, 1)->first()->mailed_on)->toBe('2026-09-15');
});

test('lookback and suppression independently narrow the same records used by preview and export', function (): void {
    $base = ['Contacted' => 0, 'Opt_Out' => 0, 'Invalid_Phone' => 0, 'Current_Debt' => 100000];
    $this->connection->table('TblProspects')->insert([
        [...$base, 'PK' => 30, 'Creation_Date' => '2026-10-27', 'Latest_Export_Date' => null, 'Last_SMS_Date' => null],
        [...$base, 'PK' => 31, 'Creation_Date' => '2026-11-24', 'Latest_Export_Date' => '2026-10-12', 'Last_SMS_Date' => null],
        [...$base, 'PK' => 32, 'Creation_Date' => '2026-11-22', 'Latest_Export_Date' => '2026-10-13', 'Last_SMS_Date' => null],
        [...$base, 'PK' => 33, 'Creation_Date' => '2026-11-23', 'Latest_Export_Date' => null, 'Last_SMS_Date' => '2026-11-04'],
        [...$base, 'PK' => 34, 'Creation_Date' => '2026-10-26', 'Latest_Export_Date' => null, 'Last_SMS_Date' => null],
        [...$base, 'PK' => 35, 'Creation_Date' => '2026-11-25', 'Latest_Export_Date' => null, 'Last_SMS_Date' => null],
        [...$base, 'PK' => 36, 'Creation_Date' => null, 'Latest_Export_Date' => null, 'Last_SMS_Date' => null],
        [...$base, 'PK' => 37, 'Creation_Date' => '2026-11-24', 'Latest_Export_Date' => null, 'Last_SMS_Date' => null],
    ]);
    $asOf = Carbon::parse('2026-11-24');
    $filters = ['recent_first' => true, 'max_record_age_weeks' => 4, 'debt_min' => 100000];
    $weeks = $filters + ['suppression' => 'weeks', 'suppression_weeks' => 6];
    $never = $filters + ['suppression' => 'all_time'];
    expect($this->prospects->count($filters, $asOf))->toBe(5)
        ->and($this->prospects->count($weeks, $asOf))->toBe(3)
        ->and($this->prospects->count($never, $asOf))->toBe(2)
        ->and($this->prospects->preview($weeks, ['debt'], $asOf, 10)->pluck('prospect_id')->all())->toBe([31, 37, 30])
        ->and($this->prospects->preview($never, ['debt'], $asOf, 10)->pluck('prospect_id')->all())->toBe([37, 30])
        ->and(array_column($this->prospects->diagnostics($weeks, $asOf)['filters'], 'key'))->toContain('record_age', 'suppression');

    $ids = [];
    $this->prospects->eachBatch($weeks, ['debt'], $asOf, 10, static function ($rows) use (&$ids): void {
        array_push($ids, ...$rows->pluck('prospect_id')->all());
    });
    expect($ids)->toBe([31, 37, 30]);
});

test('newest records export paginates ties and missing dates without repeating prospects', function (): void {
    $this->connection->statement("WITH RECURSIVE ids (id) AS (
        SELECT 100 UNION ALL SELECT id + 1 FROM ids WHERE id < 4103
    ) INSERT INTO TblProspects (PK, Creation_Date, Contacted, Opt_Out, Invalid_Phone, Current_Debt)
        SELECT id, CASE WHEN id >= 2102 THEN '2026-11-24' WHEN id = 100 THEN '2026-11-20' END, 0, 0, 0, 100000 FROM ids");
    $ids = [];
    $filters = ['recent_first' => true, 'debt_min' => 100000];
    $this->prospects->eachBatch($filters, ['debt'], Carbon::parse('2026-11-24'), 4004, static function ($rows) use (&$ids): void {
        array_push($ids, ...$rows->pluck('prospect_id')->all());
    });
    expect($ids)->toBe([...range(2102, 4103), 100, ...range(101, 2101)]);
});

test('newest preview ranks before loading TU output and matches export ordering and overrides', function (): void {
    $filters = ['recent_first' => true, 'include_contacted' => true];
    $columns = ['full_name', 'score', 'first_name'];
    $asOf = Carbon::parse('2026-11-24');
    $export = [];
    $this->prospects->eachBatch($filters, $columns, $asOf, 6, static function ($rows) use (&$export): void {
        $export = $rows->all();
    });

    $preview = $this->prospects->preview($filters, $columns, $asOf, 6);
    expect($preview->all())->toEqual($export)
        ->and($preview->pluck('prospect_id')->all())->toContain(3)
        ->and($preview->first()->score)->toBe(650);
});

test('suppression weeks are required and accepted only in the weeks mode', function (array $filters, array $errors): void {
    $validator = new Factory(new Translator(new ArrayLoader(), 'en'));
    $request = ProspectListRequest::create('/', 'POST', [
        'id' => '219ac986-0235-704b-9343-1c8c2850a3a0',
        'filters' => $filters,
    ]);

    expect($validator->make($request->all(), $request->rules())->errors()->keys())->toBe($errors);
})->with([
    'weekly suppression' => [['suppression' => 'weeks', 'suppression_weeks' => 6], []],
    'no week count' => [['suppression' => 'weeks'], ['filters.suppression_weeks']],
    'invalid week count' => [['suppression' => 'weeks', 'suppression_weeks' => 0], ['filters.suppression_weeks']],
    'all time' => [['suppression' => 'all_time'], []],
    'all time with weeks' => [['suppression' => 'all_time', 'suppression_weeks' => 6], ['filters.suppression_weeks']],
    'lookback' => [['recent_first' => true, 'max_record_age_weeks' => 4], []],
    'invalid lookback' => [['max_record_age_weeks' => 521], ['filters.max_record_age_weeks']],
]);

test('export results reconcile with the headers and populated values actually written to each CSV', function (?int $rowsPerFile, array $partSizes): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => false]);
    $this->connection->table('TblProspects')->where('PK', 1)->update(['Address' => '10 Example Lane', 'Zip' => '90210-1234']);
    $this->connection->table('TblProspects')->where('PK', 7)->update(['State' => null]);
    $this->connection->table('TblProspects')->where('PK', 8)->update(['Current_Debt' => 0]);
    $this->connection->table('TblTUData')->where('PK', 90)->update(['blto02_v001name' => '=1+1']);
    $this->connection->statement('CREATE TABLE TblMailers (PK INTEGER PRIMARY KEY, Client TEXT, Address TEXT, SMS_Zip5 TEXT, External_ID TEXT, Drop_Name TEXT)');
    $this->connection->table('TblMailers')->insert([
        ['PK' => 90, 'Client' => 'Taylor Example', 'Address' => '1 Former Lane', 'SMS_Zip5' => '90210', 'External_ID' => '1234567890'],
        ['PK' => 91, 'Client' => 'Taylor Example', 'Address' => '10 Example Lane', 'SMS_Zip5' => '90210', 'External_ID' => '001234567890'],
    ]);

    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    try {
        $parts = [];
        $cache = new CacheRepository(new ArrayStore());
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('put')->times(count($partSizes))->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'))
            ->andReturnUsing(function (string $path, $stream) use (&$parts): bool {
            while (($record = fgetcsv($stream, escape: '')) !== false) {
                $parts[$path][] = $record;
            }

            return true;
        });
        $membership = [];
        $disk->shouldReceive('put')->times(count($partSizes))->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))
            ->andReturnUsing(function (string $path, $stream, array $options) use (&$membership): bool {
                expect($options['visibility'])->toBe('private');
                $membership[$path] = array_map(intval(...), explode("\n", trim(stream_get_contents($stream))));

                return true;
            });
        $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
        $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
        Storage::swap($storage);
        $cacheManager = Mockery::mock(\Illuminate\Cache\CacheManager::class);
        $cacheManager->shouldReceive('store')->with('prospect-lists')->andReturn($cache);
        Cache::swap($cacheManager);
        $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
        $logger->shouldReceive('info')->once()->with('Prospect list exported.', Mockery::on(
            static fn (array $context): bool => $context['filter_keys'] === ['fields']
                && $context['field_filters'] === ['full_name']
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'Taylor Example'),
        ));
        Log::swap($logger);

        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        $cache->put($key, ['status' => 'pending']);
        $filters = ['fields' => ['full_name' => ['operator' => 'equals', 'value' => 'Taylor Example']]];
        $columns = ['state', 'source', 'email', 'campaign_id', 'tu_blto02_v001name', 'debt', 'mobile_number', 'personal_loan_amount'];
        $date = Carbon::parse('2026-11-24');
        $plannedRows = $this->prospects->count($filters, $date);
        $preview = (new ProspectExportInspector())->preview($this->prospects->preview($filters, $columns, $date, 2), $columns, 7, ['operator' => 'all'], $plannedRows);
        expect($plannedRows)->toBe(5)
            ->and($preview['examples'][0]['values'])->toBe(['CA', 'mailers', 'taylor@example.test', '', "'=1+1", '20000', '(555) 123-4567', '17000'])
            ->and($this->connection->table('prospect_list_export_files')->count())->toBe(0);

        $job = new BuildProspectList($key, 'lendingtower', 'actor', 'export', $filters, $columns, '2026-11-24', 5, rowsPerFile: $rowsPerFile);
        $job->handle($this->prospects);

        $run = $cache->get($key);
        $headers = ['State', 'source', 'Email', 'campaign_id', 'BLTO02 V001 Name (BC102S)', 'Debt', 'mobile_number', 'personal_loan_amount'];
        $rows = [];
        $campaignIds = [];
        foreach ($partSizes as $index => $size) {
            $path = ProspectListRuns::artifact($key, $rowsPerFile === null ? null : $index + 1);
            expect($parts[$path][0])->toBe($headers)->and(count($parts[$path]) - 1)->toBe($size);
            $fileRows = array_slice($parts[$path], 1);
            $id = ProspectListExportFiles::find($key, $index + 1);
            expect($id)->toMatch('/\A[0-9]+\z/')->and(array_unique(array_column($fileRows, 3)))->toBe([$id]);
            $campaignIds[] = $id;
            array_push($rows, ...$fileRows);
        }
        expect(array_unique($campaignIds))->toBe($campaignIds)
            ->and(array_keys($membership))->toBe(array_map(
                static fn (string $campaignId): string => ProspectListRuns::membershipDirectory($key)."/$campaignId.ids",
                $campaignIds,
            ))
            ->and(array_values($membership))->toBe(array_chunk([1, 5, 6, 7, 8], $rowsPerFile ?? 5))
            ->and($rows[0][4])->toBe("'=1+1")
            ->and(array_column($rows, 1))->toBe(array_fill(0, 5, 'mailers'))
            ->and(array_column($rows, 6))->toBe(array_fill(0, 5, '(555) 123-4567'))
            ->and(array_column($rows, 7))->toBe(['17000', '17000', '17000', '20000', '17000'])
            ->and($this->connection->table('TblProspects')->where('PK', 1)->value('Latest_Export_Date'))->toBeNull()
            ->and($run['count'])->toBe(count($rows))
            ->and($run['file_count'])->toBe(count($partSizes))
            ->and($run['rows_per_file'])->toBe($rowsPerFile)
            ->and($run['export_summary'])->toBe([
                'fields' => [
                    ['id' => 'state', 'label' => 'State', 'present' => 4],
                    ['id' => 'source', 'label' => 'source', 'present' => 5],
                    ['id' => 'email', 'label' => 'Email', 'present' => 4],
                    ['id' => 'campaign_id', 'label' => 'campaign_id', 'present' => 5],
                    ['id' => 'tu_blto02_v001name', 'label' => 'BLTO02 V001 Name (BC102S)', 'present' => 4],
                    ['id' => 'debt', 'label' => 'Debt', 'present' => 5],
                    ['id' => 'mobile_number', 'label' => 'mobile_number', 'present' => 5],
                    ['id' => 'personal_loan_amount', 'label' => 'personal_loan_amount', 'present' => 5],
                ],
                'states' => ['CA' => 4, 'Blank' => 1],
                'existing_contacts' => 0,
                'invalid_mobile' => 0,
                // No TU row has an address or a date here, so no one is net new and there is no data age.
                'report' => [
                    'newest_tu_file' => null, 'net_new' => 0, 'non_net_new' => 5, 'no_tu_history' => 5,
                    'litigator_drop_offs' => null, 'dnc_drop_offs' => null, 'data_as_new_as' => null, 'data_as_old_as' => null,
                    'average_days_since_last_seen' => null, 'average_days_since_first_seen' => null,
                ],
            ]);
    } finally {
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
})->with([
    'single file' => [null, [5]],
    'last split file smaller' => [2, [2, 2, 1]],
    'exact split boundary' => [5, [5]],
]);

test('CSV parts stream three million rows with one million rows in each file', function (): void {
    $key = ProspectListRuns::key('lendingtower', 'actor', 'large-export');
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $published = [];
    $disk->shouldReceive('put')->times(3)->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'))
        ->andReturnUsing(function (string $path, $stream) use (&$published): bool {
        expect(fgetcsv($stream, escape: ''))->toBe(['State']);
        $rows = 0;
        while (! feof($stream)) {
            $rows += substr_count(fread($stream, 65_536), "\n");
        }
        $published[$path] = $rows;

        return true;
    });
    $disk->shouldReceive('put')->times(3)->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))->andReturn(true);
    $files = new ProspectListCsvFiles($disk, $key, ['State'], 1_000_000);
    try {
        for ($row = 0; $row < 3_000_000; $row++) {
            $files->write(['CA'], $row + 1);
        }
        expect($files->finish(false))->toBe(3)->and($published)->toBe([
            ProspectListRuns::artifact($key, 1) => 1_000_000,
            ProspectListRuns::artifact($key, 2) => 1_000_000,
            ProspectListRuns::artifact($key, 3) => 1_000_000,
        ]);
    } finally {
        $files->close();
        Mockery::close();
    }
});

test('personal loan amount rounds positive raw TU debt up by exactly one thousand-dollar increment', function (mixed $debt, ?string $amount): void {
    config(['prospect-list-builder.max_loan_amount' => 0]);
    expect(ProspectListFields::csvCell((object) ['personal_loan_amount' => $debt], 'personal_loan_amount', 'number'))->toBe($amount);
})->with([
    'below the boundary' => ['999.99', '1000'],
    'exact boundary' => ['1000.00', '1000'],
    'one cent above boundary' => ['1000.01', '2000'],
    'large exact decimal' => ['9007199254740000.01', '9007199254741000'],
    'missing' => [null, null],
    'zero debt' => ['0.00', null],
    'negative debt' => ['-0.01', null],
]);

test('personal loan amount is at most the cap, and without a TU debt it is the debt the Debt filter reads', function (mixed $debt, mixed $fallback, int $cap, ?string $amount): void {
    config(['prospect-list-builder.max_loan_amount' => $cap]);
    expect(ProspectListFields::csvCell((object) ['personal_loan_amount' => $debt, 'loan_fallback' => $fallback], 'personal_loan_amount', 'number'))->toBe($amount);
})->with([
    'TU debt under the cap' => ['15200.50', '99999', 100000, '16000'],
    'TU debt at the cap' => ['100000.00', null, 100000, '100000'],
    'TU debt a cent over the cap' => ['100000.01', null, 100000, '100000'],
    'TU debt far over the cap' => ['432000', null, 100000, '100000'],
    'no TU debt' => [null, '15500', 100000, '16000'],
    'zero TU debt' => ['0.00', '20000', 100000, '20000'],
    'no TU debt, over the cap' => [null, '250000', 100000, '100000'],
    'no debt at all' => [null, null, 100000, null],
    'no cap' => ['432000', null, 0, '432000'],
]);

test('a person whose debt came from a mailer gets that debt as the loan amount, and no amount is over the cap', function (bool $sortedRead): void {
    config([
        'prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true,
        'prospect-list-builder.net_new_first' => false, 'prospect-list-builder.sorted_read' => $sortedRead,
        'prospect-list-builder.tcpa_scrub' => ['enabled' => true, 'username' => 'fixture-user', 'password' => 'fixture-pass'],
    ]);
    $prospects = prospectsReadTwoAtATime($this->connection);
    ownTuRows($this->connection);
    $this->connection->table('TblProspects')->where('PK', 103)->update(['Current_Debt' => 23456, 'Current_Debt_Source' => 'TblMailers', 'Current_Debt_Source_PK' => 5]);
    $this->connection->table('TblTUData')->where('PK', 1105)->update(['derivedFields1_unsecdebtbalance' => 250000]);

    $made = runScreenedListJob($prospects, ['last_name', 'personal_loan_amount'], 4, ['5550010200', '5550010400'], 'loan-amounts', '2026-12-10');

    expect($made['csv'])->toBe('"last_name","personal_loan_amount"'."\r\n"
        .'"P101","16000"'."\r\n".'"P103","24000"'."\r\n".'"P105","100000"'."\r\n".'"P106","16000"'."\r\n");
})->with(['sorted read' => [true], 'page by page' => [false]]);

test('a failed part upload discards only files belonging to that export', function (bool $historyFails): void {
    $key = ProspectListRuns::key('lendingtower', 'actor', 'failed-export');
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('put')->with(ProspectListRuns::artifact($key, 1), Mockery::any(), Mockery::any())->once()->andReturn(true);
    $disk->shouldReceive('put')->with(ProspectListRuns::artifact($key, 2), Mockery::any(), Mockery::any())->once()->andReturn($historyFails);
    $historyUpload = $disk->shouldReceive('put')->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'));
    if ($historyFails) {
        $historyUpload->twice()->andReturn(true, false);
    } else {
        $historyUpload->once()->andReturn(true);
    }
    $disk->shouldReceive('deleteDirectory')->with(ProspectListRuns::artifactDirectory($key))->once()->andReturn(true);
    $disk->shouldReceive('deleteDirectory')->with(ProspectListRuns::membershipDirectory($key))->once()->andReturn(true);
    $files = new ProspectListCsvFiles($disk, $key, ['State'], 1);
    try {
        $files->write(['CA'], 1);
        $message = $historyFails ? 'Unable to store the campaign prospect IDs.' : 'Unable to store the prospect list.';
        expect(fn () => $files->write(['NY'], 2))->toThrow(RuntimeException::class, $message);
        $files->discard();
    } finally {
        $files->close();
        Mockery::close();
    }
})->with(['CSV upload fails' => false, 'membership upload fails' => true]);

test('campaign exports match the vendor layout and keep one campaign ID per downloaded file', function (?string $assignedMailerId): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true]);
    $this->connection->table('TblProspects')->where('PK', 1)->update([
        'Phone' => '+1 (202) 555-0101', 'Address' => '10 Example Lane', 'Zip' => '90210-1234',
    ]);
    $this->connection->table('TblProspects')->where('PK', 5)->update(['Phone' => 'not a phone', 'Latest_Export_Date' => null]);
    $this->connection->table('TblProspects')->where('PK', 7)->update([
        'Client' => 'Morgan Example', 'Phone' => '202.555.0107', 'Current_Debt_Source_PK' => 702,
    ]);
    $this->connection->table('TblProspects')->where('PK', 8)->update(['Address' => '20 Example Lane', 'Zip' => '90210']);
    $this->connection->statement('CREATE TABLE TblMailers (PK INTEGER PRIMARY KEY, Client TEXT, Address TEXT, SMS_Zip5 TEXT, External_ID TEXT, Drop_Name TEXT)');
    $this->connection->statement('CREATE TABLE TblMarketing (Drop_Name TEXT, Send_Date TEXT)');
    $this->connection->table('TblMarketing')->insert([
        ['Drop_Name' => 'Fall drop', 'Send_Date' => '2026-10-20 00:00:00.000'],
        ['Drop_Name' => 'Summer drop', 'Send_Date' => '2026-07-01 00:00:00.000'],
    ]);
    $this->connection->table('TblMailers')->insert([
        ['PK' => 701, 'Client' => 'Taylor Example', 'Address' => '10 Example Lane', 'SMS_Zip5' => '90210', 'External_ID' => '000042', 'Drop_Name' => 'Fall drop'],
        ['PK' => 702, 'Client' => 'Morgan Example', 'Address' => '1 Former Lane', 'SMS_Zip5' => '90210', 'External_ID' => 'Linked702', 'Drop_Name' => 'Fall drop'],
        // Mailed twice: the newer mailing's ID wins even though its row is older.
        ['PK' => 703, 'Client' => 'Taylor Example', 'Address' => '20 Example Lane', 'SMS_Zip5' => '90210', 'External_ID' => 'MailerA', 'Drop_Name' => 'Fall drop'],
        ['PK' => 704, 'Client' => 'Taylor Example', 'Address' => '20 Example Lane', 'SMS_Zip5' => '90210', 'External_ID' => 'MailerB', 'Drop_Name' => 'Summer drop'],
    ]);

    $id = '11111111-1111-4111-8111-111111111111';
    $key = ProspectListRuns::key('lendingtower', 'actor', $id);
    $filters = ['months_since_pull' => 1];
    $headers = [
        'campaign_id', 'first_name', 'last_name', 'country_code', 'state_code',
        'mobile_number', 'external_system_id', 'source', 'personal_loan_amount',
    ];
    $store = new CacheRepository(new ArrayStore());
    $campaign = ['source' => 'Direct Mail'];
    if ($assignedMailerId !== null) {
        $campaign['mailer_id'] = $assignedMailerId;
    }
    $store->put($key, [
        'id' => $id, 'kind' => 'export', 'status' => 'pending', 'columns' => $headers,
        'campaign' => $campaign,
    ]);
    $cache = Mockery::mock(\Illuminate\Cache\CacheManager::class);
    $cache->shouldReceive('store')->with('prospect-lists')->andReturn($store);
    Cache::swap($cache);
    $parts = [];
    $raw = [];
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('put')->times(2)->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'))
        ->andReturnUsing(function (string $path, $stream) use (&$parts, &$raw): bool {
        $raw[$path] = stream_get_contents($stream);
        rewind($stream);
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $parts[$path][] = $row;
        }

        return true;
    });
    $disk->shouldReceive('put')->times(2)->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))->andReturn(true);
    $disk->shouldReceive('exists')->andReturnUsing(static function (string $path) use (&$parts): bool {
        return isset($parts[$path]);
    });
    $disk->shouldReceive('temporaryUrl')->andReturnUsing(static fn ($path, $expires, $options) => $options['ResponseContentDisposition']);
    $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
    $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
    Storage::swap($storage);
    $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
    $logger->shouldReceive('info')->with('Prospect list exported.', Mockery::any())->once();
    $logger->shouldReceive('info')->with('Prospect campaign download requested.', Mockery::on(
        static fn (array $context): bool => $context['export_key'] === $key
            && $context['campaign_id'] === ProspectListExportFiles::find($key, $context['part'])
            && $context['tenant'] === 'lendingtower' && $context['actor'] === 'actor',
    ))->times(4);
    Log::swap($logger);
    $responses = Mockery::mock(ResponseFactory::class);
    $responses->shouldReceive('json')->andReturnUsing(static fn (array $response) => new JsonResponse($response));
    Container::getInstance()->instance(ResponseFactory::class, $responses);

    try {
        $job = new BuildProspectList($key, 'lendingtower', 'actor', $id, $filters, array_keys(ProspectCampaignCsv::COLUMNS), '2026-11-24', 4, rowsPerFile: 2);
        $job->handle($this->prospects);

        $firstId = ProspectListExportFiles::find($key, 1);
        $secondId = ProspectListExportFiles::find($key, 2);
        expect($firstId)->toMatch('/\A[0-9]+\z/')
            ->and($secondId)->toMatch('/\A[0-9]+\z/')->not->toBe($firstId)
            ->and(ProspectListExportFiles::reserve($key, 1, $assignedMailerId))->toBe($firstId)
            // Each person's TU debt rounded up to the next $1,000; Morgan's debt comes from a mailer, so the amount is that debt.
            ->and($parts[ProspectListRuns::artifact($key, 1)])->toBe([
                $headers,
                [$firstId, 'Taylor', 'Example', 'US', 'CA', '(202) 555-0101', $assignedMailerId ?? '000042', 'Direct Mail', '17000'],
                [$firstId, 'Morgan', 'Example', 'US', 'CA', '(202) 555-0107', $assignedMailerId ?? 'Linked702', 'Direct Mail', '20000'],
            ])
            ->and($parts[ProspectListRuns::artifact($key, 2)])->toBe([
                $headers,
                [$secondId, 'Taylor', 'Example', 'US', 'CA', '(555) 123-4567', $assignedMailerId ?? 'MailerA', 'Direct Mail', '17000'],
            ])
            // Byte for byte like the campaign file Sam sent: every value quoted, Windows line endings, no BOM.
            ->and($raw[ProspectListRuns::artifact($key, 2)])->toBe(
                '"campaign_id","first_name","last_name","country_code","state_code","mobile_number","external_system_id","source","personal_loan_amount"'."\r\n"
                .'"'.$secondId.'","Taylor","Example","US","CA","(555) 123-4567","'.($assignedMailerId ?? 'MailerA').'","Direct Mail","17000"'."\r\n",
            )
            // Without a phone or a mailing, person 5 is left out: for having no mailer ID when IDs are looked up, which
            // is checked first, and otherwise for having no US mobile number.
            ->and($store->get($key)['export_summary']['invalid_mobile'])->toBe($assignedMailerId === null ? 0 : 1)
            ->and($store->get($key)['export_summary']['no_mailer_id'] ?? null)->toBe($assignedMailerId === null ? 1 : null)
            ->and($store->get($key)['export_summary']['missing_mailer_id'])->toBe(0)
            ->and($this->connection->table('TblProspects')->where('PK', 5)->value('Latest_Export_Date'))->toBeNull()
            ->and($this->connection->table('TblProspects')->where('PK', 1)->value('Latest_Export_Date'))->not->toBeNull();

        $request = Request::create('/');
        $request->headers->set('X-Prospect-Tenant', 'lendingtower');
        $request->headers->set('X-Prospect-Actor', 'actor');
        $controller = new ProspectListController();
        foreach ([1 => $firstId, 2 => $secondId] as $part => $campaignId) {
            $response = ['url' => 'attachment; filename="CampaignLeads-'.$campaignId.'.csv"'];
            expect($controller->download($request, $id, (string) $part)->getData(true))->toBe($response)
                ->and($controller->download($request, $id, (string) $part)->getData(true))->toBe($response);
        }
        expect($this->connection->table('prospect_list_export_files')->count())->toBe(2);
    } finally {
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Mockery::close();
    }
})->with(['previously queued assigned ID' => ['Mailer007'], 'existing IDs' => [null]]);

test('TCPA screening runs before publishing the selected CSV columns and stamps only cleared rows', function (string $scenario): void {
    config([
        'prospect-list-builder.disk' => 'fixture',
        'prospect-list-builder.stamp_exports' => true,
        'prospect-list-builder.tcpa_scrub' => [
            'enabled' => false, 'username' => 'fixture-user', 'password' => 'fixture-pass',
            'federal_dnc_area_codes' => $scenario === 'federal dnc' ? 'all' : '',
        ],
    ]);
    $clears = in_array($scenario, ['successful', 'federal dnc'], true);
    $this->connection->table('TblProspects')->where('PK', 1)->update(['Phone' => '+1 (202) 555-0101']);
    $this->connection->table('TblProspects')->where('PK', 5)->update(['Phone' => '2025550102', 'Latest_Export_Date' => null]);
    $this->connection->table('TblProspects')->where('PK', 6)->update(['Phone' => 'not a phone']);
    $this->connection->table('TblProspects')->where('PK', 7)->update(['Phone' => '2025550101', 'Client' => 'Taylor Duplicate Phone']);
    // No one is left to take the place of a dropped row; replacing them is tested on its own.
    $this->connection->table('TblProspects')->where('PK', 8)->delete();

    $results = [['phone_number' => '2025550102', 'clean' => 0, 'is_bad_number' => true, 'status_array' => ['federal_dnc']]];
    if ($scenario !== 'incomplete') {
        $results[] = ['phone_number' => 2025550101, 'clean' => $scenario === 'no clears' ? '0' : '1'];
    }
    $endpoint = 'https://api.tcpalitigatorlist.com/scrub/phones/';
    $http = new HttpFactory();
    $http->preventStrayRequests()->fake([$endpoint => HttpFactory::response(['results' => $results])]);
    Container::getInstance()->instance(TcpaLitigatorScrubber::class, new TcpaLitigatorScrubber($http));

    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-11-24 12:00:00', 'America/Los_Angeles'));
    try {
        $csvRows = [];
        $cache = new CacheRepository(new ArrayStore());
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $put = $disk->shouldReceive('put')->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'));
        $disk->shouldReceive('put')->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))
            ->times($clears ? 1 : 0)->andReturn(true);
        if ($clears) {
            $put->once()->andReturnUsing(function (string $path, $stream) use (&$csvRows): bool {
                while (($row = fgetcsv($stream, escape: '')) !== false) {
                    $csvRows[] = $row;
                }

                return true;
            });
        } else {
            $put->never();
        }
        $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
        $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
        Storage::swap($storage);
        $cacheManager = Mockery::mock(\Illuminate\Cache\CacheManager::class);
        $cacheManager->shouldReceive('store')->with('prospect-lists')->andReturn($cache);
        Cache::swap($cacheManager);
        $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
        $logger->shouldReceive('info')->times($scenario === 'incomplete' ? 0 : 1);
        Log::swap($logger);

        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        $cache->put($key, ['status' => 'pending']);
        $job = new BuildProspectList($key, 'lendingtower', 'actor', 'export', [], ['full_name'], '2026-11-24', 4, requireTcpaScrub: true);
        if ($scenario === 'incomplete') {
            expect(fn () => $job->handle($this->prospects))->toThrow(TcpaScrubUnavailable::class, 'did not verify every number');
            $job->failed(new TcpaScrubUnavailable());
            expect($cache->get($key))->toMatchArray(['status' => 'failed', 'failure_reason' => 'tcpa_scrub']);
        } else {
            $job->handle($this->prospects);
            $run = $cache->get($key);
            expect($run['status'])->toBe('completed')
                ->and($run['count'])->toBe($clears ? 2 : 0)
                ->and($run['export_summary']['tcpa_scrub'])->toBe([
                    'matched' => $clears ? 1 : 3,
                    'invalid_phone' => 1,
                    ...($scenario === 'federal dnc' ? ['federal_dnc' => 1, 'outside_area_codes' => 0] : []),
                ]);
        }

        $http->assertSentCount(1);
        $http->assertSent(static fn ($request): bool => $request->url() === $endpoint
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('fixture-user:fixture-pass'))
            && $request->data() === [
                'phones' => '["2025550101","2025550102"]', 'type' => $scenario === 'federal dnc' ? '["tcpa","dnc_fed"]' : 'tcpa',
                'small_list' => 'true', 'sub_user' => 'list-builder',
            ]);
        expect($csvRows)->toBe($clears ? [['Full Name'], ['Taylor Example'], ['Taylor Duplicate Phone']] : [])
            ->and($this->connection->table('TblProspects')->whereNotNull('Latest_Export_Date')->orderBy('PK')->pluck('PK')->all())
            ->toBe($clears ? [1, 7] : []);
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
})->with(['successful', 'incomplete', 'no clears', 'federal dnc']);

test('Federal DNC screening sends only numbers in the paid area codes and counts why each row dropped', function (): void {
    config(['prospect-list-builder.tcpa_scrub' => [
        'username' => 'fixture-user', 'password' => 'fixture-pass', 'federal_dnc_area_codes' => '202, 310',
    ]]);
    $http = new HttpFactory();
    $http->preventStrayRequests()->fake(['https://api.tcpalitigatorlist.com/scrub/phones/' => HttpFactory::response(['results' => [
        ['phone_number' => '2025550101', 'clean' => 1],
        ['phone_number' => '2025550102', 'clean' => 0, 'is_bad_number' => true, 'status_array' => ['federal_dnc', 'tcpa']],
        ['phone_number' => '3105550103', 'clean' => 0, 'is_bad_number' => true, 'status_array' => ['tcpa']],
    ]])]);

    $result = (new TcpaLitigatorScrubber($http))->filter(collect([
        (object) ['phone' => '2025550101'], (object) ['phone' => '(202) 555-0102'], (object) ['phone' => '3105550103'],
        (object) ['phone' => '4155550104'], (object) ['phone' => 'not a phone'], (object) ['phone' => '202-555-0102'],
    ]));

    expect($result['rows']->keys()->all())->toBe([0])
        ->and(array_diff_key($result, ['rows' => true]))->toBe([
            'matched' => 3, 'invalid_phone' => 1, 'federal_dnc' => 2, 'outside_area_codes' => 1,
        ]);
    $http->assertSentCount(1);
    $http->assertSent(static fn ($request): bool => $request->data() === [
        'phones' => '["2025550101","2025550102","3105550103"]', 'type' => '["tcpa","dnc_fed"]',
        'small_list' => 'true', 'sub_user' => 'list-builder',
    ]);
});

test('Federal DNC area codes turn screening on by themselves and must be valid', function (): void {
    config(['prospect-list-builder.tcpa_scrub' => [
        'enabled' => false, 'username' => 'fixture-user', 'password' => 'fixture-pass', 'federal_dnc_area_codes' => 'ALL',
    ]]);
    expect(TcpaLitigatorScrubber::required())->toBeTrue()
        ->and(ProspectListFields::catalog())->toMatchArray(['tcpa_scrub' => true, 'federal_dnc_scrub' => true]);

    $http = new HttpFactory();
    $http->preventStrayRequests();
    foreach (['202,31', '202;310', 'true'] as $setting) {
        config(['prospect-list-builder.tcpa_scrub.federal_dnc_area_codes' => $setting]);
        expect(fn () => (new TcpaLitigatorScrubber($http))->filter(collect([(object) ['phone' => '2025550101']])))
            ->toThrow(TcpaScrubUnavailable::class, 'area code setting is invalid');
    }
    $http->assertNothingSent();

    config(['prospect-list-builder.tcpa_scrub.federal_dnc_area_codes' => ' ']);
    expect(TcpaLitigatorScrubber::required())->toBeFalse()
        ->and(ProspectListFields::catalog())->toMatchArray(['tcpa_scrub' => false, 'federal_dnc_scrub' => false]);
});

test('the TCPA scrub rejects ambiguous or unsuccessful vendor responses', function (array $body, int $status): void {
    config(['prospect-list-builder.tcpa_scrub' => ['username' => 'fixture-user', 'password' => 'fixture-pass']]);
    $http = new HttpFactory();
    $http->preventStrayRequests()->fake(['https://api.tcpalitigatorlist.com/scrub/phones/' => HttpFactory::response($body, $status)]);
    $scrubber = new TcpaLitigatorScrubber($http);

    expect(fn () => $scrubber->filter(collect([(object) ['phone' => '2025550101']])))->toThrow(TcpaScrubUnavailable::class);
})->with([
    'bad credentials' => [['error' => 'Rejected'], 401],
    'rate limited' => [[], 429],
    'insufficient credits' => [['error' => 'Insufficient credits'], 200],
    'queued' => [['status' => 'in_queue', 'job_key' => 'fixture-job'], 200],
    'unexpected phone' => [['results' => [['phone_number' => '2025550102', 'clean' => 1]]], 200],
    'unknown decision' => [['results' => [['phone_number' => '2025550101', 'clean' => 'unknown']]], 200],
    'conflicting decision' => [['results' => [['phone_number' => '2025550101', 'clean' => 1, 'is_bad_number' => true]]], 200],
    'duplicate decision' => [['results' => [
        ['phone_number' => '2025550101', 'clean' => 1], ['phone_number' => '2025550101', 'clean' => 0],
    ]], 200],
]);

test('the count breakdown distinguishes restrictive criteria from missing source data', function (): void {
    $date = Carbon::parse('2026-11-24');
    $filters = ['score_min' => 700, 'contact' => 'phone_email', 'age_min' => 35];

    expect($this->prospects->count($filters, $date))->toBe(0)
        ->and($this->prospects->diagnostics($filters, $date))->toBe([
            'sample_size' => 5,
            'filters' => [
                ['key' => 'score', 'label' => null, 'matching' => 0, 'missing' => 1],
                ['key' => 'age', 'label' => null, 'matching' => 4, 'missing' => 1],
                ['key' => 'contact', 'label' => null, 'matching' => 4, 'missing' => 1],
            ],
            'states' => [],
        ]);
});

test('the breakdown uses one query and reconciles matching and missing states', function (): void {
    $this->connection->table('TblProspects')->where('PK', 5)->update(['State' => 'TX']);
    $this->connection->table('TblProspects')->where('PK', 6)->update(['State' => 'ca']);
    $this->connection->table('TblProspects')->where('PK', 8)->update(['State' => null]);
    $this->connection->enableQueryLog();

    $breakdown = $this->prospects->diagnostics(['score_min' => 650], Carbon::parse('2026-11-24'));

    expect($this->connection->getQueryLog())->toHaveCount(1)
        ->and($breakdown['sample_size'])->toBe(5)
        ->and($breakdown['states'])->toBe(['CA' => 2, 'TX' => 1])
        ->and($breakdown['filters'])->toBe([
            ['key' => 'score', 'label' => null, 'matching' => 4, 'missing' => 1],
        ]);
});

test('count progress advances only after the corresponding work and keeps failed counts incomplete', function (bool $fails): void {
    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    try {
        $cache = new CacheRepository(new ArrayStore());
        $cacheManager = Mockery::mock(\Illuminate\Cache\CacheManager::class);
        $cacheManager->shouldReceive('store')->with('prospect-lists')->andReturn($cache);
        Cache::swap($cacheManager);

        $key = ProspectListRuns::key('lendingtower', 'actor', 'count');
        $cache->put($key, ['status' => 'pending', 'count_stage' => 'queued']);
        $repository = Mockery::mock(ProspectListRepository::class);
        $repository->shouldReceive('count')->once()->andReturnUsing(function () use ($cache, $key, $fails): int {
            expect($cache->get($key))->toBe(['status' => 'pending', 'count_stage' => 'counting']);
            if ($fails) {
                throw new RuntimeException('Database unavailable');
            }

            return 0;
        });
        $summary = ['sample_size' => 5, 'filters' => [], 'states' => []];
        if ($fails) {
            $repository->shouldNotReceive('diagnostics');
        } else {
            $repository->shouldReceive('diagnostics')->once()->andReturnUsing(function () use ($cache, $key, $summary): array {
                expect($cache->get($key))->toBe(['status' => 'pending', 'count_stage' => 'summarizing', 'count' => 0]);

                return $summary;
            });
        }

        $job = new BuildProspectList($key, 'lendingtower', 'actor', 'count', [], null, '2026-11-24');
        if ($fails) {
            expect(fn () => $job->handle($repository))->toThrow(RuntimeException::class, 'Database unavailable');
            $job->failed(new RuntimeException('Database unavailable'));
            expect($cache->get($key))->toBe(['status' => 'failed', 'count_stage' => 'counting']);
        } else {
            $job->handle($repository);
            expect($cache->get($key))->toBe(['status' => 'completed', 'count_stage' => 'complete', 'count' => 0, 'diagnostics' => $summary]);
        }
    } finally {
        Facade::clearResolvedInstance('cache');
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
})->with([false, true]);

test('workbook fields share the exported column definitions and their raw identifiers stay allowlisted', function (): void {
    $catalog = array_column(ProspectListFields::catalog()['columns'], null, 'id');

    expect($catalog)->toHaveCount(218)
        ->and($catalog['source']['csv_header'])->toBe('source')
        ->and($catalog['first_name']['csv_header'])->toBe('first_name')
        ->and($catalog['full_name']['csv_header'])->toBe('Full Name')
        ->and($catalog['mobile_number']['export_only'])->toBeTrue()
        ->and($catalog['personal_loan_amount']['type'])->toBe('number')
        ->and($catalog['campaign_id']['export_only'])->toBeTrue()
        ->and($catalog['score']['description'])->toBe('VantageScore 4.0')
        ->and($catalog['tu_blto02_v001val']['column'])->toBe('t.blto02_v001val')
        ->and($catalog['tu_blto02_v001val']['description'])->toBe('Value of BC102S')
        ->and(array_column($catalog, 'column'))->not->toContain('t.dob', 't.person_socialSecurityNumber')
        ->and(array_unique(array_column($catalog, 'label')))->toHaveCount(count($catalog));
});

test('typed field slices compose with standard filters and limit the data written in requested order', function (): void {
    $date = Carbon::parse('2026-11-24');
    $filters = ['states' => ['CA'], 'fields' => [
        'tu_blto02_finscore' => ['operator' => 'range', 'minimum' => '7300', 'maximum' => '8000'],
        'tu_blto02_v001name' => ['operator' => 'equals', 'value' => 'BC102S'],
        'credit_as_of' => ['operator' => 'range', 'minimum' => '2026-11-01'],
        'tu_derivedfields1_unsecdebtbalance' => ['operator' => 'present'],
    ]];
    $captured = [];
    $this->prospects->eachBatch($filters, ['tu_blto02_finscore', 'tu_derivedfields1_unsecdebtbalance'], $date, 2,
        function ($rows) use (&$captured): void { $captured = $rows->all(); });

    expect($this->prospects->count($filters, $date))->toBe(4)
        ->and($captured[0])->toEqual((object) ['prospect_id' => 1, 'tu_blto02_finscore' => 7300, 'tu_derivedfields1_unsecdebtbalance' => 16000.25])
        ->and($this->prospects->diagnostics($filters, $date)['states'])->toBe(['CA' => 4])
        ->and($this->prospects->count(['fields' => ['tu_blto02_finscore' => ['operator' => 'missing']]], $date))->toBe(1);
});

test('field slicing rejects unknown fields, mismatched operators and invalid ranges', function (): void {
    $validator = new Factory(new Translator(new ArrayLoader(), 'en'));
    $errors = function (array $fields) use ($validator): array {
        $request = ProspectListRequest::create('/', 'POST', ['id' => '219ac986-0235-704b-9343-1c8c2850a3a0', 'filters' => ['fields' => $fields]]);

        return $validator->make($request->all(), $request->rules())->errors()->keys();
    };

    expect($errors(['tu_blto02_finscore' => ['operator' => 'range', 'minimum' => '5000', 'maximum' => '6000']]))->toBe([])
        ->and($errors(['tu_dob' => ['operator' => 'present']]))->toContain('filters.fields')
        ->and($errors(['tu_blto02_finscore' => ['operator' => 'equals', 'value' => '7500']]))->toContain('filters.fields.tu_blto02_finscore.operator')
        ->and($errors(['tu_blto02_finscore' => ['operator' => 'range', 'minimum' => '6000', 'maximum' => '5000']]))->toContain('filters.fields.tu_blto02_finscore.maximum')
        ->and($errors(['credit_as_of' => ['operator' => 'range']]))->toContain('filters.fields.credit_as_of.minimum');
});

test('a count stays valid when the same field slices are sent in a different order', function (): void {
    expect(ProspectListRuns::fingerprint(['fields' => [
        'score' => ['operator' => 'range', 'minimum' => '650'], 'email' => ['operator' => 'present'],
    ]]))->toBe(ProspectListRuns::fingerprint(['fields' => [
        'email' => ['operator' => 'present'], 'score' => ['minimum' => '650', 'operator' => 'range'],
    ]]));
});

test('export part size is optional and must fit inside the row amount', function (): void {
    $validator = new Factory(new Translator(new ArrayLoader(), 'en'));
    $errors = static function (mixed $size) use ($validator): array {
        $request = ProspectListRequest::create('/', 'POST', [
            'id' => '219ac986-0235-704b-9343-1c8c2850a3a0', 'count_id' => '219ac986-0235-704b-9343-1c8c2850a3a1',
            'filters' => [], 'columns' => ['phone'], 'row_limit' => 3_000_000, 'rows_per_file' => $size,
        ]);
        $request->setRouteResolver(static fn () => (new \Illuminate\Routing\Route(['POST'], 'exports', []))->name('cmd.prospect-list.exports'));

        return $validator->make($request->all(), $request->rules())->errors()->keys();
    };

    expect($errors(null))->toBe([])
        ->and($errors(1_000_000))->toBe([])
        ->and($errors(3_000_001))->toBe(['rows_per_file'])
        ->and($errors(0))->toBe(['rows_per_file'])
        ->and($errors(1.5))->toBe(['rows_per_file']);
});

test('new campaign requests resolve external IDs without accepting an override', function (): void {
    $validator = new Factory(new Translator(new ArrayLoader(), 'en'));
    $errors = static function (array $campaign) use ($validator): array {
        $request = ProspectListRequest::create('/', 'POST', [
            'id' => '219ac986-0235-704b-9343-1c8c2850a3a0', 'count_id' => '219ac986-0235-704b-9343-1c8c2850a3a1',
            'filters' => [], 'campaign' => $campaign, 'row_limit' => 1,
        ]);
        $request->setRouteResolver(static fn () => (new \Illuminate\Routing\Route(['POST'], 'exports', []))->name('cmd.prospect-list.exports'));

        return $validator->make($request->all(), $request->rules())->errors()->keys();
    };

    expect($errors(['source' => 'Direct Mail']))->toBe([])
        ->and($errors(['source' => 'Direct Mail', 'mailer_id' => 'Mailer007']))->toBe(['campaign']);
});

test('stamping advances two history dates only for selected people and preserves newer dates', function (): void {
    $this->prospects->stamp([[1]], Carbon::parse('2026-11-10'));
    $this->prospects->stamp([[1]], Carbon::parse('2026-10-10'));

    $people = $this->connection->table('TblProspects')->whereIn('PK', [1, 2])->orderBy('PK')->get();
    expect($people[0]->Latest_Export_Date)->toBe('2026-11-10')
        ->and($people[0]->Last_SMS_Date)->toBe('2026-11-10')
        ->and($people[1]->Latest_Export_Date)->toBeNull()
        ->and($people[1]->Last_SMS_Date)->toBe('2026-07-15');
});

test('the artifact keys are scoped by actor and the export catalog excludes SSN and birth date', function (): void {
    expect(ProspectListRuns::key('lendingtower', '1', 'export'))->not->toBe(ProspectListRuns::key('lendingtower', '2', 'export'))
        ->and(array_keys(ProspectListFields::columns()))->not->toContain('ssn', 'dob')
        ->and(ProspectListRuns::fingerprint(['states' => ['CA', 'TX'], 'debt_min' => 10]))
        ->toBe(ProspectListRuns::fingerprint(['debt_min' => 10, 'states' => ['TX', 'CA']]));
});

test('the internal route accepts an authenticated user for a configured tenant', function (string $tenantId): void {
    config([
        'prospect-list-builder.token' => 'fixture-secret',
        'prospect-list-builder.allowed_tenant_ids' => ['lendingtower', '90148bb7-0a61-4599-a2bd-be10a4c1583f'],
    ]);
    $request = Request::create('/api/internal/prospect-lists/catalog', server: [
        'HTTP_AUTHORIZATION' => 'Bearer fixture-secret',
        'HTTP_X_PROSPECT_TENANT' => $tenantId,
        'HTTP_X_PROSPECT_ACTOR' => '019ac986-0235-704b-9343-1c8c2850a3a0',
    ]);

    $response = (new ProspectListServiceAuth())->handle($request, fn (): Response => new Response('ok'));

    expect($response->getStatusCode())->toBe(200);
})->with([
    'legacy tenant slug' => ['lendingtower'],
    'tenant UUID' => ['90148bb7-0a61-4599-a2bd-be10a4c1583f'],
]);

test('the internal route rejects unauthorized tenant requests', function (array $headers, int $status): void {
    config([
        'prospect-list-builder.token' => 'fixture-secret',
        'prospect-list-builder.allowed_tenant_ids' => ['90148bb7-0a61-4599-a2bd-be10a4c1583f'],
    ]);
    $request = Request::create('/api/internal/prospect-lists/catalog', server: [
        'HTTP_AUTHORIZATION' => 'Bearer fixture-secret',
        'HTTP_X_PROSPECT_TENANT' => '90148bb7-0a61-4599-a2bd-be10a4c1583f',
        'HTTP_X_PROSPECT_ACTOR' => '019ac986-0235-704b-9343-1c8c2850a3a0',
        ...$headers,
    ]);

    expect(fn () => (new ProspectListServiceAuth())->handle($request, fn (): Response => new Response('ok')))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe($status));
})->with([
    'tenant outside the allowlist' => [['HTTP_X_PROSPECT_TENANT' => 'lendingtower'], 403],
    'missing tenant' => [['HTTP_X_PROSPECT_TENANT' => ''], 403],
    'invalid actor' => [['HTTP_X_PROSPECT_ACTOR' => 'invalid'], 403],
    'invalid token' => [['HTTP_AUTHORIZATION' => 'Bearer invalid'], 401],
]);

test('Azure age filters bind date bounds and parse the TU text field', function (): void {
    $connection = new SqlServerConnection(new PDO('sqlite::memory:'), config: ['driver' => 'sqlsrv']);
    $prospects = new class($connection) extends ProspectListRepository {
        public function __construct(private SqlServerConnection $database) {}

        protected function connection(): ConnectionInterface
        {
            return $this->database;
        }

        protected function withQueryTimeout(int $seconds, callable $callback): mixed
        {
            return $callback();
        }
    };

    $queries = $connection->pretend(fn () => $prospects->count(['age_min' => 35, 'age_max' => 45], Carbon::parse('2026-11-24')));

    expect($queries[0]['query'])->toContain("TRY_CONVERT(date, NULLIF(LTRIM(RTRIM([t].[DOB])), ''), 23) BETWEEN '1980-11-25' AND '1991-11-24'")
        ->and(array_slice($queries[0]['bindings'], -2))->toBe(['1980-11-25', '1991-11-24']);

    $queries = $connection->pretend(function () use ($prospects): void {
        $date = Carbon::parse('2026-11-24');
        $prospects->count(['fields' => ['utilization' => ['operator' => 'range', 'maximum' => '100000']]], $date);
        $prospects->diagnostics(['fresh_mailed' => true], $date);
    });

    expect($queries[0]['query'])->toContain('[t].[derivedFields_UnsecUtilization] <= CAST(')
        ->toContain('AS decimal(28, 10))')
        ->and($queries[0]['bindings'])->toContain('100000')
        ->and($queries[1]['query'])->toContain('outer apply', '[mail_match].[found] is not null', 'OPTION (MAXDOP 1)')
        ->not->toContain('exists (');
});

test('a person mailed more than once gets the ID of the most recent mailing that already went out', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'America/Los_Angeles'));
    try {
        $db = $this->connection;
        $db->table('TblProspects')->whereIn('PK', [1, 5, 6, 8])->update(['Address' => '10 Example Lane', 'Zip' => '90210-1234']);
        $db->table('TblProspects')->where('PK', 5)->update(['Client' => 'Only Unsent']);
        $db->table('TblProspects')->where('PK', 6)->update(['Client' => 'No Dates']);
        $db->table('TblProspects')->where('PK', 8)->update(['Client' => 'One Id Twice']);
        $db->statement('CREATE TABLE TblMailers (PK INTEGER PRIMARY KEY, Client TEXT, Address TEXT, SMS_Zip5 TEXT, External_ID TEXT, Drop_Name TEXT)');
        $db->statement('CREATE TABLE TblMarketing (Drop_Name TEXT, Send_Date TEXT)');
        $db->table('TblMarketing')->insert([
            ['Drop_Name' => 'Spring', 'Send_Date' => '2026-04-01 00:00:00.000'],
            ['Drop_Name' => 'Autumn', 'Send_Date' => '2026-08-01 00:00:00.000'],
            ['Drop_Name' => 'Autumn', 'Send_Date' => '2026-09-01 00:00:00.000'],
            ['Drop_Name' => 'Next', 'Send_Date' => '2027-01-15 00:00:00.000'],
            ['Drop_Name' => 'Undated', 'Send_Date' => null],
        ]);
        $mailer = static fn (int $pk, string $client, string $id, ?string $drop): array => [
            'PK' => $pk, 'Client' => $client, 'Address' => '10 Example Lane', 'SMS_Zip5' => '90210', 'External_ID' => $id, 'Drop_Name' => $drop,
        ];
        $db->table('TblMailers')->insert([
            $mailer(1, 'Taylor Example', '1000000001', 'Spring'),
            $mailer(2, 'Taylor Example', '1000000002', 'Autumn'),
            $mailer(3, 'Taylor Example', '1000000003', 'Next'),
            $mailer(4, 'Taylor Example', '1000000004', 'Unknown drop'),
            $mailer(5, 'Taylor Example', '  ', 'Next'),
            $mailer(6, 'Only Unsent', '2000000001', 'Undated'),
            $mailer(7, 'Only Unsent', '2000000002', 'Next'),
            $mailer(8, 'No Dates', '3000000001', null),
            $mailer(9, 'No Dates', '3000000002', 'Unknown drop'),
            $mailer(10, 'One Id Twice', ' 4000000001 ', 'Spring'),
            $mailer(11, 'One Id Twice', '4000000001', 'Autumn'),
        ]);
        $db->enableQueryLog();

        $ids = $this->prospects->existingMailerIds([1, 5, 6, 8]);
        ksort($ids);
        $this->prospects->existingMailerIds([1]);
        $marketingQueries = array_filter($db->getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'TblMarketing'));

        // Sent mailings beat undated ones, which beat mailings still to go out; ties go to the newest mailer row.
        expect($ids)->toBe([1 => '1000000002', 5 => '2000000001', 6 => '3000000002', 8 => '4000000001'])
            ->and($marketingQueries)->toHaveCount(1);
    } finally {
        Carbon::setTestNow();
    }
});

test('a screened export cannot ask for more rows than the configured limit', function (): void {
    $validator = new Factory(new Translator(new ArrayLoader(), 'en'));
    $errors = static function (int $rows) use ($validator): array {
        $request = ProspectListRequest::create('/', 'POST', [
            'id' => '219ac986-0235-704b-9343-1c8c2850a3a0', 'count_id' => '219ac986-0235-704b-9343-1c8c2850a3a1',
            'filters' => [], 'columns' => ['phone'], 'row_limit' => $rows,
        ]);
        $request->setRouteResolver(static fn () => (new \Illuminate\Routing\Route(['POST'], 'exports', []))->name('cmd.prospect-list.exports'));

        return $validator->make($request->all(), $request->rules(), $request->messages())->errors()->get('row_limit');
    };

    config(['prospect-list-builder.tcpa_scrub' => ['enabled' => false, 'max_export_rows' => 10_000]]);
    expect($errors(10_001))->toBe([])
        ->and(TcpaLitigatorScrubber::maxExportRows())->toBeNull()
        ->and(ProspectListFields::catalog()['tcpa_max_export_rows'])->toBeNull();

    config(['prospect-list-builder.tcpa_scrub.enabled' => true]);
    expect($errors(10_000))->toBe([])
        ->and($errors(10_001))->toBe(['A screened export can include up to 10,000 rows. Enter a smaller row count.'])
        ->and(ProspectListFields::catalog()['tcpa_max_export_rows'])->toBe(10_000);

    config(['prospect-list-builder.tcpa_scrub.max_export_rows' => 0]);
    expect(TcpaLitigatorScrubber::maxExportRows())->toBe(700_000);

    // The largest file the runner allows by default still gets its report.
    $defaults = require __DIR__.'/../../config/prospect-list-builder.php';
    expect($defaults['tcpa_scrub']['max_export_rows'])->toBe(700_000)
        ->and($defaults['step_rows'])->toBe(200_000)
        ->and(ProspectListRepository::HISTORY_MAX_ROWS)->toBeGreaterThanOrEqual($defaults['tcpa_scrub']['max_export_rows']);
});

test('List Builder runs and locks keep their own tables, so clearing the app cache on a deploy leaves them', function (): void {
    $migration = require __DIR__.'/../../database/prospect-list-migrations/2026_12_02_000001_create_prospect_list_runs_table.php';
    $migration->up();
    $migration->up();
    $this->connection->statement('CREATE TABLE cache (key TEXT PRIMARY KEY, value TEXT, expiration INTEGER)');
    $appCache = new CacheRepository(new \Illuminate\Cache\DatabaseStore($this->connection, 'cache'));
    $settings = ProspectListRuns::storeConfig(['connection' => 'cache-connection', 'lock_connection' => null, 'table' => 'cache']);
    $runs = new CacheRepository(new \Illuminate\Cache\DatabaseStore($this->connection, $settings['table'], '', $settings['lock_table']));

    $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
    $runs->put($key, ['status' => 'pending'], ProspectListRuns::RETENTION_SECONDS);
    $appCache->put('other', 'value', 60);
    $lock = $runs->lock('prospect-list:shared-export', 60);
    expect($lock->get())->toBeTrue();

    // `optimize:clear` empties the app's default store.
    $appCache->flush();

    expect($settings)->toBe([
        'driver' => 'database', 'connection' => 'cache-connection', 'table' => 'prospect_list_runs',
        'lock_connection' => null, 'lock_table' => 'prospect_list_run_locks',
    ])
        ->and(ProspectListRuns::STORE)->toBe('prospect-lists')
        ->and($appCache->get('other'))->toBeNull()
        ->and($runs->get($key))->toBe(['status' => 'pending'])
        ->and($runs->lock('prospect-list:shared-export', 60)->get())->toBeFalse();
    $lock->release();
    expect($runs->lock('prospect-list:shared-export', 60)->get())->toBeTrue();
});

test('net new people from the newest TU file go first, dropped rows are replaced, and the file carries its report', function (): void {
    config([
        'prospect-list-builder.disk' => 'fixture',
        'prospect-list-builder.stamp_exports' => true,
        'prospect-list-builder.tcpa_scrub' => ['enabled' => true, 'username' => 'fixture-user', 'password' => 'fixture-pass', 'federal_dnc_area_codes' => 'all'],
    ]);
    $db = $this->connection;
    // SQL Server hands back numbers as text; so does this test, as the export must work with either.
    $db->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    $db->table('TblProspects')->delete();
    $db->table('TblTUData')->delete();
    $person = ['Email' => '', 'State' => 'CA', 'Contacted' => 0, 'Opt_Out' => 0, 'Invalid_Phone' => 0, 'Latest_Export_Date' => null,
        'Last_SMS_Date' => null, 'Current_Debt' => 20000, 'Current_Debt_Source' => 'TblTUData'];
    $people = [
        // PK => [name, address, zip, added, phone, TU row for the debt]
        101 => ['Ava North', '1 A St', '90001', '2026-12-01', '2025550101', 206],
        102 => ['Ben East', '2 B St', '90002', '2026-12-01', '2025550102', 207],
        103 => ['Cal West', '3 C St', '02134-0001', '2026-12-01', '2025550103', 208],
        104 => ['Dee South', '4 D St', '90004', '2026-12-01', '2025550104', 209],
        105 => ['Fay Old', '5 E St', '90005', '2026-11-01', '2025550105', 203],
        106 => ['Gus Mail', '6 F St', '90006', '2026-12-02', '2025550106', null],
        107 => ['Hal Late', '7 G St', '90007', '2026-10-01', '2025550107', 204],
    ];
    foreach ($people as $pk => [$name, $address, $zip, $added, $phone, $tuRow]) {
        $db->table('TblProspects')->insert([...$person, 'PK' => $pk, 'Client' => $name, 'Address' => $address, 'Zip' => $zip,
            'Creation_Date' => $added, 'Phone' => $phone, 'Current_Debt_Source_PK' => $tuRow]);
    }
    $tu = static fn (int $pk, string $first, string $last, string $address, string $zip, string $date): array => [
        'PK' => $pk, 'ncoaAddr_frstNme' => $first, 'ncoaAddr_lastNme' => $last, 'ncoaAddr_addrLine1Txt' => $address,
        'SMS_Zip5' => $zip, 'Creation_Date' => $date.' 00:00:00.000', 'derivedFields1_unsecdebtbalance' => 15000.5,
    ];
    $db->table('TblTUData')->insert([
        $tu(201, 'BEN', 'EAST', '2 B ST', '90002', '2026-10-15'),
        $tu(202, 'HAL', 'LATE', '7 G St', '90007', '2026-10-15'),
        // A TU row from before Nov 3 keeps a zip that starts with 0 as four digits.
        $tu(203, 'Cal', 'West', '3 C St', '2134', '2026-11-10'),
        $tu(203 + 100, 'Fay', 'Old', '5 E St', '90005', '2026-11-10'),
        $tu(204, 'Hal', 'Late', '7 G St', '90007', '2026-11-10'),
        $tu(206, 'Ava', 'North', '1 A St', '90001', '2026-12-01'),
        $tu(207, 'Ben', 'East', '2 B St', '90002', '2026-12-01'),
        $tu(208, 'Cal', 'West', '3 C St', '02134', '2026-12-01'),
        $tu(209, 'Dee', 'South', '4 D St', '90004', '2026-12-01'),
        // Someone else at Dee's address is not Dee's history.
        $tu(210, 'Eve', 'South', '4 D St', '90004', '2026-10-15'),
    ]);
    $db->statement('CREATE TABLE TblMailers (PK INTEGER PRIMARY KEY, Client TEXT, Address TEXT, SMS_Zip5 TEXT, External_ID TEXT, Drop_Name TEXT)');
    $db->statement('CREATE TABLE TblMarketing (Drop_Name TEXT, Send_Date TEXT)');
    $db->table('TblMarketing')->insert(['Drop_Name' => 'Fall drop', 'Send_Date' => '2026-10-20 00:00:00.000']);
    foreach ($people as $pk => [$name, $address, $zip]) {
        if ($pk !== 102) {
            $db->table('TblMailers')->insert(['PK' => 700 + $pk, 'Client' => $name, 'Address' => $address, 'SMS_Zip5' => substr($zip, 0, 5),
                'External_ID' => (string) (9_000_000_000 + $pk), 'Drop_Name' => 'Fall drop']);
        }
    }

    // Cal is on the litigator list, Fay on the Federal DNC list; everyone else is clean.
    $endpoint = 'https://api.tcpalitigatorlist.com/scrub/phones/';
    $screened = [];
    $http = new HttpFactory();
    $http->preventStrayRequests()->fake([$endpoint => static function ($request) use (&$screened) {
        $phones = json_decode($request->data()['phones'], true, flags: JSON_THROW_ON_ERROR);
        $screened[] = $phones;

        return HttpFactory::response(['results' => array_map(static fn (string $phone): array => match ($phone) {
            '2025550103' => ['phone_number' => $phone, 'clean' => 0, 'status_array' => ['tcpa']],
            '2025550105' => ['phone_number' => $phone, 'clean' => 0, 'status_array' => ['federal_dnc']],
            default => ['phone_number' => $phone, 'clean' => 1],
        }, $phones)]);
    }]);
    Container::getInstance()->instance(TcpaLitigatorScrubber::class, new TcpaLitigatorScrubber($http));

    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'America/Los_Angeles'));
    try {
        $raw = null;
        $store = new CacheRepository(new ArrayStore());
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'))
            ->andReturnUsing(function (string $path, $stream) use (&$raw): bool {
                $raw = stream_get_contents($stream);

                return true;
            });
        $disk->shouldReceive('put')->once()->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))->andReturn(true);
        $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
        $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
        Storage::swap($storage);
        $cache = Mockery::mock(\Illuminate\Cache\CacheManager::class);
        $cache->shouldReceive('store')->with('prospect-lists')->andReturn($store);
        Cache::swap($cache);
        $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
        $logger->shouldReceive('info')->once()->with('Prospect list exported.', Mockery::on(
            static fn (array $context): bool => $context['rows_offered'] === 7 && $context['no_mailer_id'] === 1
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'North'),
        ));
        Log::swap($logger);

        $id = '22222222-2222-4222-8222-222222222222';
        $key = ProspectListRuns::key('lendingtower', 'actor', $id);
        $store->put($key, ['id' => $id, 'kind' => 'export', 'status' => 'pending', 'campaign' => ['source' => 'mailers']]);
        // "Most recent records first" is off: net new people still come first.
        $job = new BuildProspectList($key, 'lendingtower', 'actor', $id, [], array_keys(ProspectCampaignCsv::COLUMNS), '2026-12-04', 4, requireTcpaScrub: true);
        $job->handle($this->prospects);

        $run = $store->get($key);
        $campaignId = ProspectListExportFiles::find($key, 1);
        $line = static fn (string $first, string $last, string $phone, int $pk, string $amount): string => '"'.$campaignId.'","'.$first.'","'.$last.'","US","CA","'
            .$phone.'","'.(9_000_000_000 + $pk).'","mailers","'.$amount.'"'."\r\n";
        expect($this->prospects->latestTuFileDate())->toBe('2026-12-01')
            // Ava and Dee were first seen in the newest file; Ben has no mailer ID, Cal and Fay drop at screening, and
            // Gus (no TU row) and Hal take their places so the file still has the four rows asked for.
            ->and($raw)->toBe('"campaign_id","first_name","last_name","country_code","state_code","mobile_number","external_system_id","source","personal_loan_amount"'."\r\n"
                .$line('Ava', 'North', '(202) 555-0101', 101, '16000')
                .$line('Dee', 'South', '(202) 555-0104', 104, '16000')
                .$line('Gus', 'Mail', '(202) 555-0106', 106, '20000')
                .$line('Hal', 'Late', '(202) 555-0107', 107, '16000'))
            ->and($screened)->toBe([['2025550101', '2025550104'], ['2025550103'], ['2025550105', '2025550106'], ['2025550107']])
            ->and($run['count'])->toBe(4)
            ->and($run['export_summary']['no_mailer_id'])->toBe(1)
            ->and($run['export_summary']['tcpa_scrub'])->toBe(['matched' => 2, 'invalid_phone' => 0, 'federal_dnc' => 1, 'outside_area_codes' => 0])
            ->and($run['export_summary']['report'])->toBe([
                'newest_tu_file' => '2026-12-01',
                'net_new' => 2,
                'non_net_new' => 2,
                'no_tu_history' => 1,
                'litigator_drop_offs' => 1,
                'dnc_drop_offs' => 1,
                'data_as_new_as' => '2026-12-01',
                'data_as_old_as' => '2026-11-10',
                // Hal only: last seen Nov 10 and first seen Oct 15, counted from Dec 4.
                'average_days_since_last_seen' => 24.0,
                'average_days_since_first_seen' => 50.0,
            ])
            ->and($db->table('TblProspects')->whereNotNull('Latest_Export_Date')->orderBy('PK')->pluck('PK')->map(static fn (mixed $pk): int => (int) $pk)->all())->toBe([101, 104, 106, 107])
            ->and($this->prospects->tuHistory([102, 103, 104, 105, 106]))->toBe([
                102 => ['2026-10-15', '2026-12-01'],
                103 => ['2026-11-10', '2026-12-01'],
                104 => ['2026-12-01', '2026-12-01'],
                105 => ['2026-11-10', '2026-11-10'],
            ]);
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
});

test('the page default columns make a file ready to send: all quoted, an External ID and a usable mobile number on every row', function (): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true]);
    $this->connection->table('TblProspects')->where('PK', 1)->update([
        'Phone' => '+1 (202) 555-0101', 'Address' => '10 Example Lane', 'Zip' => '90210-1234',
    ]);
    // Person 5 has no mailing: left out for the missing External ID. Person 8 has one but no usable number.
    $this->connection->table('TblProspects')->where('PK', 5)->update(['Latest_Export_Date' => null]);
    $this->connection->table('TblProspects')->where('PK', 7)->update([
        'Client' => 'Morgan Example', 'Phone' => '202.555.0107', 'Current_Debt_Source_PK' => 702,
    ]);
    $this->connection->table('TblProspects')->where('PK', 8)->update(['Address' => '20 Example Lane', 'Zip' => '90210', 'Phone' => 'not a phone']);
    $this->connection->statement('CREATE TABLE TblMailers (PK INTEGER PRIMARY KEY, Client TEXT, Address TEXT, SMS_Zip5 TEXT, External_ID TEXT, Drop_Name TEXT)');
    $this->connection->statement('CREATE TABLE TblMarketing (Drop_Name TEXT, Send_Date TEXT)');
    $this->connection->table('TblMarketing')->insert(['Drop_Name' => 'Fall drop', 'Send_Date' => '2026-10-20 00:00:00.000']);
    $this->connection->table('TblMailers')->insert([
        ['PK' => 701, 'Client' => 'Taylor Example', 'Address' => '10 Example Lane', 'SMS_Zip5' => '90210', 'External_ID' => '000042', 'Drop_Name' => 'Fall drop'],
        ['PK' => 702, 'Client' => 'Morgan Example', 'Address' => '1 Former Lane', 'SMS_Zip5' => '90210', 'External_ID' => 'Linked702', 'Drop_Name' => 'Fall drop'],
        ['PK' => 703, 'Client' => 'Taylor Example', 'Address' => '20 Example Lane', 'SMS_Zip5' => '90210', 'External_ID' => 'MailerA', 'Drop_Name' => 'Fall drop'],
    ]);

    $id = '33333333-3333-4333-8333-333333333333';
    $key = ProspectListRuns::key('lendingtower', 'actor', $id);
    $store = new CacheRepository(new ArrayStore());
    $store->put($key, ['id' => $id, 'kind' => 'export', 'status' => 'pending', 'columns' => ProspectListFields::DEFAULT_COLUMNS]);
    $cache = Mockery::mock(\Illuminate\Cache\CacheManager::class);
    $cache->shouldReceive('store')->with('prospect-lists')->andReturn($store);
    Cache::swap($cache);
    $raw = null;
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'))
        ->andReturnUsing(function (string $path, $stream) use (&$raw): bool {
            $raw = stream_get_contents($stream);

            return true;
        });
    $disk->shouldReceive('put')->once()->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))->andReturn(true);
    $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
    $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
    Storage::swap($storage);
    $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
    $logger->shouldReceive('info')->with('Prospect list exported.', Mockery::any())->once();
    Log::swap($logger);

    try {
        expect(ProspectListFields::catalog())->toMatchArray([
            'default_columns' => ProspectListFields::DEFAULT_COLUMNS,
            'export_history' => true,
        ]);

        $job = new BuildProspectList($key, 'lendingtower', 'actor', $id, ['months_since_pull' => 1], ProspectListFields::DEFAULT_COLUMNS, '2026-11-24', 4);
        $job->handle($this->prospects);

        $campaignId = ProspectListExportFiles::find($key, 1);
        $summary = $store->get($key)['export_summary'];
        expect($raw)->toBe('"campaign_id","first_name","last_name","country_code","state_code","mobile_number","external_system_id","source","personal_loan_amount"'."\r\n"
                .'"'.$campaignId.'","Taylor","Example","US","CA","(202) 555-0101","000042","mailers","17000"'."\r\n"
                .'"'.$campaignId.'","Morgan","Example","US","CA","(202) 555-0107","Linked702","mailers","20000"'."\r\n")
            ->and($summary['no_mailer_id'])->toBe(1)
            ->and($summary['invalid_mobile'])->toBe(1)
            ->and($summary['missing_mailer_id'])->toBe(0)
            // Only the people in the file are marked as exported.
            ->and($this->connection->table('TblProspects')->whereNotNull('Latest_Export_Date')->orderBy('PK')->pluck('PK')->map(static fn (mixed $pk): int => (int) $pk)->all())->toBe([1, 7]);
    } finally {
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Mockery::close();
    }
});

test('one file is made at a time, its company sees it running, and every finished file stays listed and downloadable', function (): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => false]);
    $tenant = 'lendingtower';
    $id = '44444444-4444-4444-8444-444444444444';
    $key = ProspectListRuns::key($tenant, 'actor-one', $id);
    $store = new CacheRepository(new ArrayStore());
    $store->put($key, ['id' => $id, 'kind' => 'export', 'status' => 'pending', 'columns' => ['full_name']]);
    $cache = Mockery::mock(\Illuminate\Cache\CacheManager::class);
    $cache->shouldReceive('store')->with('prospect-lists')->andReturn($store);
    Cache::swap($cache);
    $stored = [];
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('put')->andReturnUsing(function (string $path, $stream) use (&$stored): bool {
        $stored[$path] = stream_get_contents($stream);

        return true;
    });
    $disk->shouldReceive('exists')->andReturnUsing(function (string $path) use (&$stored): bool {
        return isset($stored[$path]);
    });
    $disk->shouldReceive('temporaryUrl')->andReturnUsing(static fn ($path, $expires, $options) => $options['ResponseContentDisposition']);
    $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
    $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
    Storage::swap($storage);
    $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
    $logger->shouldReceive('info')->with('Prospect list exported.', Mockery::any())->once();
    $logger->shouldReceive('info')->with('Prospect campaign download requested.', Mockery::on(
        static fn (array $context): bool => $context['export_key'] === $key && $context['actor'] === 'actor-two',
    ))->once();
    Log::swap($logger);
    $responses = Mockery::mock(ResponseFactory::class);
    $responses->shouldReceive('json')->andReturnUsing(static fn (array $data, int $status = 200) => new JsonResponse($data, $status));
    Container::getInstance()->instance(ResponseFactory::class, $responses);
    $request = static function (string $tenantId, string $actor): Request {
        $request = Request::create('/');
        $request->headers->set('X-Prospect-Tenant', $tenantId);
        $request->headers->set('X-Prospect-Actor', $actor);

        return $request;
    };
    $controller = new ProspectListController();

    try {
        expect(ProspectListExports::start($key, $id, $tenant, 'actor-one', ['debt_min' => 10000], ['full_name'], 5, null))->toBeTrue()
            // Anyone else, from any company, waits for it.
            ->and(ProspectListExports::start('prospect-list:other', '55555555-5555-4555-8555-555555555555', 'othertenant', 'actor-three', [], ['phone'], 5, null))->toBeFalse();

        $count = $controller->count(ProspectListRequest::create('/', 'POST', []));
        $active = $controller->active($request($tenant, 'actor-two'))->getData(true)['active'];
        expect($count->getStatusCode())->toBe(409)
            ->and($count->getData(true)['reason'])->toBe('export_running')
            ->and($active['run_id'])->toBe($id)
            ->and($active['actor'])->toBe('actor-one')
            ->and($active['status'])->toBe('running')
            ->and($active['filters'])->toBe(['debt_min' => 10000])
            ->and($active['row_limit'])->toBe(5)
            ->and($controller->active($request('othertenant', 'actor-three'))->getData(true)['active'])->toBe(['other_tenant' => true, 'status' => 'running']);

        $job = new BuildProspectList($key, $tenant, 'actor-one', $id, [], ['full_name'], '2026-11-24', 5);
        $job->handle($this->prospects);

        $history = $controller->history($request($tenant, 'actor-two'))->getData(true);
        $campaignId = ProspectListExportFiles::find($key, 1);
        $entry = $history['data'][0];
        expect($controller->active($request($tenant, 'actor-two'))->getData(true)['active'])->toBeNull()
            ->and($history['total'])->toBe(1)
            ->and($entry['status'])->toBe('completed')
            ->and($entry['row_count'])->toBe(5)
            ->and($entry['rows_written'])->toBe(5)
            ->and($entry['files'])->toBe([['part' => 1, 'campaign_id' => $campaignId, 'rows' => 5]])
            ->and($entry['summary'])->not->toHaveKey('fields')
            ->and($entry['summary']['report']['non_net_new'])->toBe(5)
            ->and($entry['finished_at'])->toMatch('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/')
            ->and($controller->history($request('othertenant', 'actor-three'))->getData(true)['total'])->toBe(0)
            // Someone else in the same company downloads it again, under its campaign file name.
            ->and($controller->historyDownload($request($tenant, 'actor-two'), (string) $entry['id'])->getData(true))
            ->toBe(['url' => 'attachment; filename="CampaignLeads-'.$campaignId.'.csv"']);
        expect(fn () => $controller->historyDownload($request('othertenant', 'actor-three'), (string) $entry['id']))->toThrow(HttpException::class);

        // A failed file frees the page and stays listed as failed.
        $failedKey = ProspectListRuns::key($tenant, 'actor-one', '66666666-6666-4666-8666-666666666666');
        expect(ProspectListExports::start($failedKey, '66666666-6666-4666-8666-666666666666', $tenant, 'actor-one', [], ['phone'], 5, null))->toBeTrue();
        (new BuildProspectList($failedKey, $tenant, 'actor-one', '66666666-6666-4666-8666-666666666666', [], ['phone'], '2026-11-24', 5))
            ->failed(new TcpaScrubUnavailable('vendor down'));
        expect(ProspectListExports::active())->toBeNull()
            ->and($controller->history($request($tenant, 'actor-one'))->getData(true)['data'][0])->toMatchArray([
                'status' => 'failed', 'failure_reason' => 'tcpa_scrub', 'files' => [],
            ]);

        // One whose worker stopped without a word stops holding the page after half an hour.
        $staleKey = ProspectListRuns::key($tenant, 'actor-one', '77777777-7777-4777-8777-777777777777');
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'UTC'));
        expect(ProspectListExports::start($staleKey, '77777777-7777-4777-8777-777777777777', $tenant, 'actor-one', [], ['phone'], 5, null))->toBeTrue();
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:29:00', 'UTC'));
        expect(ProspectListExports::active())->not->toBeNull();
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:31:00', 'UTC'));
        expect(ProspectListExports::active())->toBeNull()
            ->and(ProspectListExports::find($tenant, 3)->failure_reason)->toBe('stopped');
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Mockery::close();
    }
});

test('a number that already belongs to a contact of any company is left out before screening, in either stored form', function (): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => false]);
    $this->connection->table('TblProspects')->where('PK', 1)->update(['Phone' => '2025550101']);
    $this->connection->table('TblProspects')->where('PK', 7)->update(['Phone' => '2025550107']);
    // Person 7's number is stored with its leading 1; persons 5, 6 and 8 share the other number.
    $this->connection->table('TblPhoneNumbers')->insert([['Phone' => '12025550107'], ['Phone' => '5551234567']]);

    $key = ProspectListRuns::key('lendingtower', 'actor', 'contacts');
    $store = new CacheRepository(new ArrayStore());
    $store->put($key, ['status' => 'pending']);
    $cache = Mockery::mock(\Illuminate\Cache\CacheManager::class);
    $cache->shouldReceive('store')->with('prospect-lists')->andReturn($store);
    Cache::swap($cache);
    $raw = null;
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'))
        ->andReturnUsing(function (string $path, $stream) use (&$raw): bool {
            $raw = stream_get_contents($stream);

            return true;
        });
    $disk->shouldReceive('put')->once()->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))->andReturn(true);
    $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
    $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
    Storage::swap($storage);
    $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
    $logger->shouldReceive('info')->once()->with('Prospect list exported.', Mockery::on(
        static fn (array $context): bool => $context['existing_contacts'] === 4 && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), '2025550'),
    ));
    Log::swap($logger);

    try {
        expect($this->prospects->existingContactPhones(['2025550107', '2025550101', '5551234567']))
            ->toBe(['2025550107' => true, '5551234567' => true]);

        (new BuildProspectList($key, 'lendingtower', 'actor', 'contacts', [], ['full_name', 'phone'], '2026-11-24', 5))->handle($this->prospects);

        expect($raw)->toBe('"Full Name","Phone"'."\r\n".'"Taylor Example","2025550101"'."\r\n")
            ->and($store->get($key)['count'])->toBe(1)
            ->and($store->get($key)['export_summary']['existing_contacts'])->toBe(4);
    } finally {
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Mockery::close();
    }
});

test('an export read that times out is read again after a pause, and any other error is not', function (): void {
    $logger = Mockery::spy(\Psr\Log\LoggerInterface::class);
    Log::swap($logger);
    $prospects = new class($this->connection) extends ProspectListRepository {
        /** @var list<int> */
        public array $pauses = [];

        public function __construct(private SQLiteConnection $database) {}

        protected function connection(): ConnectionInterface
        {
            return $this->database;
        }

        protected function pauseBeforeRetry(int $seconds): void
        {
            $this->pauses[] = $seconds;
        }

        public function read(callable $read): mixed
        {
            return $this->retryTimedOut($read);
        }
    };
    // As the driver reports it (Dec 8, 2026), once on its own and once wrapped by another error.
    $timeouts = [
        static fn (): Throwable => new PDOException('SQLSTATE[HYT00]: [Microsoft][ODBC Driver 18 for SQL Server]Query timeout expired'),
        static fn (): Throwable => new RuntimeException('The read failed.', 0, new PDOException('SQLSTATE[HYT00]: Query timeout expired')),
    ];

    try {
        foreach ($timeouts as $timeout) {
            $calls = 0;
            expect($prospects->read(function () use (&$calls, $timeout): string {
                if (++$calls === 1) {
                    throw $timeout();
                }

                return 'rows';
            }))->toBe('rows')->and($calls)->toBe(2);
        }
        expect($prospects->pauses)->toBe([30, 30]);

        $calls = 0;
        $otherError = function () use (&$calls): never {
            $calls++;
            throw new RuntimeException('Invalid column name.');
        };
        expect(fn () => $prospects->read($otherError))->toThrow(RuntimeException::class, 'Invalid column name.');
        expect($calls)->toBe(1)->and($prospects->pauses)->toBe([30, 30]);

        $calls = 0;
        $alwaysTimesOut = function () use (&$calls, $timeouts): never {
            $calls++;
            throw $timeouts[0]();
        };
        expect(fn () => $prospects->read($alwaysTimesOut))->toThrow(PDOException::class, 'Query timeout expired');
        expect($calls)->toBe(3)->and($prospects->pauses)->toBe([30, 30, 30, 90]);
        $logger->shouldHaveReceived('warning')->times(4);
    } finally {
        Facade::clearResolvedInstance('log');
        Mockery::close();
    }
});

test('an export that stops on a database timeout keeps and marks the rows it already made', function (string $scenario): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true, 'prospect-list-builder.tcpa_scrub' => ['enabled' => false]]);
    // Hands the first two people to the export, then the database stops answering (or stops before anyone).
    $prospects = new class($this->connection, $scenario) extends ProspectListRepository {
        public function __construct(private SQLiteConnection $database, private string $scenario) {}

        protected function connection(): ConnectionInterface
        {
            return $this->database;
        }

        public function eachBatch(array $filters, array $columns, Carbon $asOf, int $rowLimit, callable $consume, bool $history = false, ?string $exportedBefore = null, ?array $resumeAt = null, bool $detailsAfter = false, ?callable $skipPhones = null): void
        {
            parent::eachBatch($filters, $columns, $asOf, $rowLimit, function (Collection $rows) use ($consume): int|false|null {
                if ($this->scenario === 'after two rows') {
                    $consume($rows->take(2)->values());
                }
                throw new PDOException('SQLSTATE[HYT00]: [Microsoft][ODBC Driver 18 for SQL Server]Query timeout expired');
            }, $history, $exportedBefore, $resumeAt, $detailsAfter, $skipPhones);
        }
    };

    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'America/Los_Angeles'));
    try {
        $csvRows = [];
        $cache = new CacheRepository(new ArrayStore());
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $keeps = $scenario === 'after two rows';
        $disk->shouldReceive('put')->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'))
            ->times($keeps ? 1 : 0)->andReturnUsing(function (string $path, $stream) use (&$csvRows): bool {
                while (($row = fgetcsv($stream, escape: '')) !== false) {
                    $csvRows[] = $row;
                }

                return true;
            });
        $disk->shouldReceive('put')->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))->times($keeps ? 1 : 0)->andReturn(true);
        $disk->shouldReceive('delete', 'deleteDirectory')->andReturn(true);
        $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
        $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
        Storage::swap($storage);
        $cacheManager = Mockery::mock(\Illuminate\Cache\CacheManager::class);
        $cacheManager->shouldReceive('store')->with('prospect-lists')->andReturn($cache);
        Cache::swap($cacheManager);
        $logger = Mockery::spy(\Psr\Log\LoggerInterface::class);
        Log::swap($logger);

        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        $cache->put($key, ['status' => 'pending']);
        $job = new BuildProspectList($key, 'lendingtower', 'actor', 'export', [], ['full_name'], '2026-12-08', 4);
        if (! $keeps) {
            expect(fn () => $job->handle($prospects))->toThrow(PDOException::class, 'Query timeout expired');
            expect($this->connection->table('TblProspects')->where('Latest_Export_Date', '2026-12-08')->count())->toBe(0);
            $logger->shouldNotHaveReceived('warning');

            return;
        }

        $job->handle($prospects);
        $run = $cache->get($key);
        expect($run['status'])->toBe('completed')
            ->and($run['count'])->toBe(2)
            ->and($run['export_summary']['stopped_early'])->toBe(['reason' => 'database', 'rows_asked' => 4])
            ->and($csvRows)->toHaveCount(3)
            ->and($csvRows[0])->toBe(['Full Name'])
            // Only the two people in the file are marked as sent, so the next file starts with the people after them.
            ->and($this->connection->table('TblProspects')->where('Latest_Export_Date', '2026-12-08')->count())->toBe(2);
        $logger->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context['reason'] === 'database'
            && $context['rows'] === 2 && $context['error'] === PDOException::class && ! str_contains(json_encode($context), 'SQLSTATE'));
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
})->with(['after two rows', 'before any row']);

test('an export stops reading before its time limit and keeps what it has', function (): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => false, 'prospect-list-builder.tcpa_scrub' => ['enabled' => false]]);
    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    try {
        $cache = new CacheRepository(new ArrayStore());
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('put')->andReturn(true);
        $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
        $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
        Storage::swap($storage);
        $cacheManager = Mockery::mock(\Illuminate\Cache\CacheManager::class);
        $cacheManager->shouldReceive('store')->with('prospect-lists')->andReturn($cache);
        Cache::swap($cacheManager);
        Log::swap(Mockery::spy(\Psr\Log\LoggerInterface::class));

        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        $cache->put($key, ['status' => 'pending']);
        $job = new BuildProspectList($key, 'lendingtower', 'actor', 'export', [], ['full_name'], '2026-12-08', 4);
        // A job with no time left past the finishing margin reads nothing more.
        $job->timeout = BuildProspectList::EXPORT_FINISH_MARGIN_SECONDS;
        $job->handle($this->prospects);

        expect($cache->get($key))->toMatchArray(['status' => 'completed', 'count' => 0])
            ->and($cache->get($key)['export_summary']['stopped_early'])->toBe(['reason' => 'time_limit', 'rows_asked' => 4]);
    } finally {
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
});

/**
 * A repository that hands the export two people, then moves the clock past the export's time limit (or stops the
 * database), as a long file does. It records the skip date each read was given.
 */
function prospectsThatRunOutOfTime(SQLiteConnection $connection, string $stop): ProspectListRepository
{
    return new class($connection, $stop) extends ProspectListRepository {
        /** @var list<string|null> */
        public array $skipDates = [];

        /** @var list<array<string, mixed>|null> */
        public array $resumes = [];

        public function __construct(private SQLiteConnection $database, private string $stop) {}

        protected function connection(): ConnectionInterface
        {
            return $this->database;
        }

        public function eachBatch(array $filters, array $columns, Carbon $asOf, int $rowLimit, callable $consume, bool $history = false, ?string $exportedBefore = null, ?array $resumeAt = null, bool $detailsAfter = false, ?callable $skipPhones = null): void
        {
            $this->skipDates[] = $exportedBefore;
            $this->resumes[] = $resumeAt;
            parent::eachBatch($filters, $columns, $asOf, $rowLimit, function (Collection $rows) use ($consume): int|false|null {
                $consume($rows->take(2)->values());
                if ($this->stop === 'database') {
                    throw new PDOException('SQLSTATE[HYT00]: [Microsoft][ODBC Driver 18 for SQL Server]Query timeout expired');
                }
                Carbon::setTestNow(Carbon::now()->addSeconds(BuildProspectList::EXPORT_TIMEOUT_SECONDS));

                return $consume($rows->slice(2)->values());
            }, $history, $exportedBefore, $resumeAt, $detailsAfter, $skipPhones);
        }
    };
}

/** Disk, run store and log for an export job; returns the run store and the log spy. */
function exportJobFixtures(): array
{
    $cache = new CacheRepository(new ArrayStore());
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('put')->andReturn(true);
    $disk->shouldReceive('delete', 'deleteDirectory')->andReturn(true);
    $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
    $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
    Storage::swap($storage);
    $cacheManager = Mockery::mock(\Illuminate\Cache\CacheManager::class);
    $cacheManager->shouldReceive('store')->with('prospect-lists')->andReturn($cache);
    Cache::swap($cacheManager);
    $logger = Mockery::spy(\Psr\Log\LoggerInterface::class);
    Log::swap($logger);

    return [$cache, $logger];
}

/**
 * A disk kept in memory that stores, reads and deletes files the way the export's real disk does, so a test can read
 * the file a request made in several steps. It refuses copy and move: on S3 those first read the object's ACL, which
 * the runner's key may not be allowed to do, so the export must never need them.
 *
 * @param array<string, string> $files
 * @param array<string, int> $cutReads paths whose download comes back this many bytes short
 */
function memoryDisk(array &$files, array &$cutReads): \Illuminate\Filesystem\FilesystemAdapter
{
    $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
    $disk->shouldReceive('put')->andReturnUsing(function (string $path, mixed $contents) use (&$files): bool {
        $files[$path] = is_resource($contents) ? stream_get_contents($contents) : (string) $contents;
        // The S3 client closes a stream it uploaded once it lets go of it, at a time PHP's garbage collector picks
        // (Dec 10, 2026: a step's working file closed under it and its first row failed). Closed here at once, the
        // worst case, so no code may use a stream after handing it to put.
        if (is_resource($contents)) {
            fclose($contents);
        }

        return true;
    });
    $disk->shouldReceive('readStream')->andReturnUsing(function (string $path) use (&$files, &$cutReads) {
        if (! isset($files[$path])) {
            return null;
        }
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, substr($files[$path], 0, strlen($files[$path]) - ($cutReads[$path] ?? 0)));
        rewind($stream);

        return $stream;
    });
    $disk->shouldReceive('size')->andReturnUsing(function (string $path) use (&$files): int {
        return strlen($files[$path]);
    });
    $disk->shouldReceive('exists')->andReturnUsing(function (string $path) use (&$files): bool {
        return isset($files[$path]);
    });
    $disk->shouldNotReceive('copy', 'move');
    $disk->shouldReceive('delete')->andReturnUsing(function (mixed $paths) use (&$files): bool {
        foreach ((array) $paths as $path) {
            unset($files[$path]);
        }

        return true;
    });
    $disk->shouldReceive('deleteDirectory')->andReturnUsing(function (string $directory) use (&$files): bool {
        foreach (array_keys($files) as $path) {
            if (str_starts_with($path, $directory.'/')) {
                unset($files[$path]);
            }
        }

        return true;
    });

    return $disk;
}

/**
 * Disk (in memory), run store, log and a dispatcher that keeps the queued steps, for a request made in several steps.
 *
 * @param array<string, string> $files
 * @param list<BuildProspectList> $dispatched
 * @param array<string, int> $cutReads
 * @return array{0: CacheRepository, 1: \Mockery\MockInterface}
 */
function stepJobFixtures(array &$files, array &$dispatched, array &$cutReads = []): array
{
    $cache = new CacheRepository(new ArrayStore());
    $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
    $storage->shouldReceive('disk')->with('fixture')->andReturn(memoryDisk($files, $cutReads));
    Storage::swap($storage);
    $cacheManager = Mockery::mock(\Illuminate\Cache\CacheManager::class);
    $cacheManager->shouldReceive('store')->with('prospect-lists')->andReturn($cache);
    Cache::swap($cacheManager);
    $logger = Mockery::spy(\Psr\Log\LoggerInterface::class);
    Log::swap($logger);
    $dispatcher = Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->andReturnUsing(function (object $job) use (&$dispatched): void {
        $dispatched[] = $job;
    });
    Container::getInstance()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);

    return [$cache, $logger];
}

/** @return list<list<string>> the CSV rows of a stored file, header first */
function storedCsv(string $contents): array
{
    return array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\r\n", rtrim($contents, "\r\n")));
}

test('a file that reaches its time limit goes on into the same file, with one history row, one campaign ID and one report', function (?int $rowsPerFile): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true, 'prospect-list-builder.tcpa_scrub' => ['enabled' => false]]);
    $prospects = prospectsThatRunOutOfTime($this->connection, 'time limit');
    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'America/Los_Angeles'));
    try {
        $files = [];
        $dispatched = [];
        [$cache, $logger] = stepJobFixtures($files, $dispatched);

        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        $columns = ['campaign_id', 'full_name'];
        expect(ProspectListExports::start($key, 'export', 'lendingtower', 'actor', [], $columns, 4, $rowsPerFile))->toBeTrue();
        $run = ['id' => 'export', 'kind' => 'export', 'status' => 'pending', 'campaign' => null];
        $cache->put($key, $run);
        (new BuildProspectList($key, 'lendingtower', 'actor', 'export', [], $columns, '2026-12-08', 4, rowsPerFile: $rowsPerFile))->handle($prospects);

        // After the first step the request is still being made: the same run, the same history row, nothing to download yet.
        $rows = $this->connection->table('prospect_list_exports')->get();
        expect($cache->get($key))->toBe($run)
            ->and($rows)->toHaveCount(1)
            ->and([$rows[0]->status, $rows[0]->active_slot, (int) $rows[0]->rows_written, (int) $rows[0]->row_limit])->toBe(['running', 'export', 2, 4])
            // The row keeps the first step's totals to end with, but the page sees no report or download until the end.
            ->and([(int) $rows[0]->row_count, json_decode($rows[0]->summary, true)['stopped_early']])->toBe([2, ['reason' => 'time_limit', 'rows_asked' => 4]])
            ->and(ProspectListExports::history('lendingtower', 1, 25)['data'][0])->toMatchArray(['status' => 'running', 'rows_written' => 2, 'row_count' => null, 'summary' => null, 'files' => []])
            ->and(ProspectListExports::active()?->run_id)->toBe('export')
            ->and($this->connection->table('TblProspects')->where('Latest_Export_Date', '2026-12-08')->count())->toBe(2);

        // The next step is the same export: same key and run, only the rows still missing, and what the first step made.
        expect($dispatched)->toHaveCount(1);
        $next = $dispatched[0];
        expect($next)->toBeInstanceOf(BuildProspectList::class)
            ->and([$next->key, $next->id, $next->rowLimit, $next->rowsPerFile])->toBe([$key, 'export', 2, $rowsPerFile])
            ->and($next->continuation)->toMatchArray(['exported_before' => '2026-12-08', 'part' => 2, 'requested' => 4])
            ->and($next->continuation['so_far'])->toMatchArray(['rows' => 2, 'files' => $rowsPerFile === null ? 1 : 2])
            ->and($next->continuation['so_far']['report']['rows'])->toBe(2)
            ->and($next->continuation)->toHaveKey('position')
            ->and($next->continuation['so_far']['summary'])->not->toHaveKey('stopped_early');
        $logger->shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $message === 'Prospect list export goes on in its next step.'
            && $context['step'] === 2 && $context['rows_in_file'] === 2 && $context['rows_left'] === 2)->once();
        $campaignId = ProspectListExportFiles::find($key, 1);

        // The next step adds its rows to the same file and finishes the request. Had the first step dropped three numbers
        // on the screening lists (two of them on the DNC list), the one report still counts them.
        $next->continuation['so_far']['summary']['tcpa_scrub'] = ['matched' => 3, 'invalid_phone' => 0, 'federal_dnc' => 2];
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'America/Los_Angeles'));
        $next->handle($this->prospects);

        $finished = $cache->get($key);
        $rows = $this->connection->table('prospect_list_exports')->get();
        $summary = json_decode($rows[0]->summary, true);
        expect($dispatched)->toHaveCount(1)
            ->and($finished['status'])->toBe('completed')
            ->and($finished['count'])->toBe(4)
            ->and($finished['export_summary'])->not->toHaveKey('stopped_early')
            ->and($finished['export_summary']['fields'])->toBe([
                ['id' => 'campaign_id', 'label' => 'campaign_id', 'present' => 4], ['id' => 'full_name', 'label' => 'Full Name', 'present' => 4],
            ])
            ->and($rows)->toHaveCount(1)
            ->and([$rows[0]->status, $rows[0]->active_slot, (int) $rows[0]->row_count, (int) $rows[0]->rows_written])->toBe(['completed', null, 4, 4])
            ->and(ProspectListExports::active())->toBeNull()
            // One report for the whole file.
            ->and($summary['report']['net_new'] + $summary['report']['non_net_new'])->toBe(4)
            ->and([$summary['report']['litigator_drop_offs'], $summary['report']['dnc_drop_offs']])->toBe([1, 2])
            ->and($this->connection->table('TblProspects')->where('Latest_Export_Date', '2026-12-08')->count())->toBe(4);

        $history = ProspectListExports::history('lendingtower', 1, 25)['data'];
        if ($rowsPerFile === null) {
            // One file: one header, the rows of both steps, one campaign ID and one list of the people in it.
            $csv = storedCsv($files[ProspectListRuns::artifact($key)]);
            $membership = explode("\n", trim($files[ProspectListRuns::membershipDirectory($key).'/'.$campaignId.'.ids']));
            expect($history)->toHaveCount(1)
                ->and($history[0]['files'])->toBe([['part' => 1, 'campaign_id' => $campaignId, 'rows' => 4]])
                ->and($csv)->toHaveCount(5)
                ->and($csv[0])->toBe(['campaign_id', 'Full Name'])
                ->and(array_column(array_slice($csv, 1), 0))->toBe([$campaignId, $campaignId, $campaignId, $campaignId])
                ->and($membership)->toHaveCount(4)
                ->and(array_unique($membership))->toHaveCount(4)
                ->and($this->connection->table('prospect_list_export_files')->count())->toBe(1);
        } else {
            // A split file goes on in new parts; the parts the first step made stay as they were.
            expect(array_column($history[0]['files'], 'part'))->toBe([1, 2, 3, 4])
                ->and(array_column($history[0]['files'], 'rows'))->toBe([1, 1, 1, 1])
                ->and(array_unique(array_column($history[0]['files'], 'campaign_id')))->toHaveCount(4)
                ->and(ProspectListExportFiles::find($key, 1))->toBe($campaignId);
            foreach ($history[0]['files'] as $part) {
                $csv = storedCsv($files[ProspectListRuns::artifact($key, $part['part'])]);
                expect($csv)->toHaveCount(2)
                    ->and($csv[1][0])->toBe($part['campaign_id']);
            }
        }
        // No backup copy is left behind.
        expect(array_filter(array_keys($files), static fn (string $path): bool => str_ends_with($path, ProspectListCsvFiles::BACKUP_SUFFIX)))->toBe([]);
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
})->with(['one file' => [null], 'split into files of one row' => [1]]);

test('a later step that fails leaves the file as the steps before made it and ends the request with their rows', function (string $failure): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true, 'prospect-list-builder.tcpa_scrub' => ['enabled' => false]]);
    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'America/Los_Angeles'));
    try {
        $files = [];
        $dispatched = [];
        $cutReads = [];
        [$cache, $logger] = stepJobFixtures($files, $dispatched, $cutReads);
        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        ProspectListExports::start($key, 'export', 'lendingtower', 'actor', [], ['full_name'], 4, null);
        $cache->put($key, ['id' => 'export', 'kind' => 'export', 'status' => 'pending', 'campaign' => null]);
        (new BuildProspectList($key, 'lendingtower', 'actor', 'export', [], ['full_name'], '2026-12-08', 4))
            ->handle(prospectsThatRunOutOfTime($this->connection, 'time limit'));
        $firstStep = $files[ProspectListRuns::artifact($key)];
        $campaignId = ProspectListExportFiles::find($key, 1);
        $next = $dispatched[0];

        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'America/Los_Angeles'));
        if ($failure === 'marking as sent fails') {
            // The step stores the longer file, then cannot mark its people as sent: the step is undone.
            $failing = new class($this->connection) extends ProspectListRepository {
                public function __construct(private SQLiteConnection $database) {}

                protected function connection(): ConnectionInterface
                {
                    return $this->database;
                }

                public function stamp(iterable $prospectIdBatches, Carbon $asOf): void
                {
                    throw new RuntimeException('stamp failed');
                }
            };
            $error = null;
            try {
                $next->handle($failing);
            } catch (RuntimeException $caught) {
                $error = $caught;
            }
            expect($error?->getMessage())->toBe('stamp failed');
        } elseif ($failure === 'the file is not read in full') {
            // The download of the file so far comes back short: adding to it would lose rows already marked as sent.
            $cutReads[ProspectListRuns::artifact($key)] = 10;
            $error = null;
            try {
                $next->handle($this->prospects);
            } catch (RuntimeException $caught) {
                $error = $caught;
            }
            expect($error?->getMessage())->toContain('not read in full');
            $cutReads = [];
        } else {
            // The worker stopped the step after it stored the longer file: only its backup tells what the steps before made.
            $path = ProspectListRuns::artifact($key);
            $files[$path.ProspectListCsvFiles::BACKUP_SUFFIX] = $files[$path];
            $files[$path] .= "\"Someone Else\"\r\n";
            ProspectListExportFiles::recordRows($key, 1, 3);
            $error = new \Illuminate\Queue\TimeoutExceededException('timed out');
        }
        $next->failed($error);

        $rows = $this->connection->table('prospect_list_exports')->get();
        $summary = json_decode($rows[0]->summary, true);
        expect($files[ProspectListRuns::artifact($key)])->toBe($firstStep)
            ->and(array_filter(array_keys($files), static fn (string $path): bool => str_ends_with($path, ProspectListCsvFiles::BACKUP_SUFFIX)))->toBe([])
            ->and($rows)->toHaveCount(1)
            ->and([$rows[0]->status, $rows[0]->active_slot, (int) $rows[0]->row_count])->toBe(['completed', null, 2])
            ->and($summary['stopped_early'])->toBe(['reason' => $failure === 'the worker stops the step' ? 'time_limit' : 'error', 'rows_asked' => 4])
            ->and($summary['report']['net_new'] + $summary['report']['non_net_new'])->toBe(2)
            ->and(ProspectListExports::history('lendingtower', 1, 25)['data'][0]['files'])->toBe([['part' => 1, 'campaign_id' => $campaignId, 'rows' => 2]])
            ->and($cache->get($key))->toMatchArray(['status' => 'completed', 'count' => 2, 'file_count' => 1])
            ->and(ProspectListExports::active())->toBeNull();
        $logger->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context = []): bool => str_contains($message, 'keeps the rows of the steps before')
            && $context['rows'] === 2)->once();
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
})->with(['marking as sent fails', 'the file is not read in full', 'the worker stops the step']);

test('a next step that waits too long in the queue ends the file with the rows of the steps before, never as failed', function (): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true, 'prospect-list-builder.tcpa_scrub' => ['enabled' => false]]);
    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'America/Los_Angeles'));
    try {
        $files = [];
        $dispatched = [];
        [$cache] = stepJobFixtures($files, $dispatched);
        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        ProspectListExports::start($key, 'export', 'lendingtower', 'actor', [], ['full_name'], 4, null);
        $cache->put($key, ['id' => 'export', 'kind' => 'export', 'status' => 'pending', 'campaign' => null]);
        (new BuildProspectList($key, 'lendingtower', 'actor', 'export', [], ['full_name'], '2026-12-08', 4))
            ->handle(prospectsThatRunOutOfTime($this->connection, 'time limit'));
        $firstStep = $files[ProspectListRuns::artifact($key)];
        $campaignId = ProspectListExportFiles::find($key, 1);
        $stepEnded = Carbon::now('UTC');

        // Behind an SMS job on the same queue for longer than the usual half hour, it still counts as being made.
        Carbon::setTestNow($stepEnded->copy()->addSeconds(ProspectListExports::STALE_AFTER_SECONDS + 60));
        expect(ProspectListExports::active()?->status)->toBe('running');

        // Past the longest wait it ends with the first step's rows, downloadable, instead of failing.
        Carbon::setTestNow($stepEnded->copy()->addSeconds(ProspectListExports::STEP_WAIT_SECONDS + 60));
        expect(ProspectListExports::active())->toBeNull();
        $entry = ProspectListExports::history('lendingtower', 1, 25)['data'][0];
        expect($entry)->toMatchArray(['status' => 'completed', 'row_count' => 2, 'files' => [['part' => 1, 'campaign_id' => $campaignId, 'rows' => 2]]])
            ->and($entry['summary']['stopped_early'])->toBe(['reason' => 'time_limit', 'rows_asked' => 4]);

        // When the step finally runs, it adds nothing and the run ends as the row did.
        $dispatched[0]->handle($this->prospects);
        expect($files[ProspectListRuns::artifact($key)])->toBe($firstStep)
            ->and($dispatched)->toHaveCount(1)
            ->and($cache->get($key))->toMatchArray(['status' => 'completed', 'count' => 2, 'file_count' => 1])
            ->and($cache->get($key)['export_summary']['stopped_early'])->toBe(['reason' => 'time_limit', 'rows_asked' => 4])
            ->and($this->connection->table('TblProspects')->where('Latest_Export_Date', '2026-12-08')->count())->toBe(2);
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
});

test('an export does not go on after a database stop, without export history, or past its last part', function (string $scenario): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => $scenario !== 'history off',
        'prospect-list-builder.tcpa_scrub' => ['enabled' => false]]);
    $prospects = prospectsThatRunOutOfTime($this->connection, $scenario === 'database' ? 'database' : 'time limit');
    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'America/Los_Angeles'));
    try {
        [$cache, $logger] = exportJobFixtures();
        $dispatcher = Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $dispatcher->shouldNotReceive('dispatch');
        Container::getInstance()->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);

        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        ProspectListExports::start($key, 'export', 'lendingtower', 'actor', [], ['full_name'], 4, null);
        $cache->put($key, ['id' => 'export', 'status' => 'pending', 'campaign' => null]);
        $continuation = $scenario === 'last part' ? ['exported_before' => '2026-12-07', 'part' => BuildProspectList::MAX_PARTS, 'requested' => 100] : null;
        (new BuildProspectList($key, 'lendingtower', 'actor', 'export', [], ['full_name'], '2026-12-08', 4, continuation: $continuation))->handle($prospects);

        $summary = $cache->get($key)['export_summary'];
        expect($cache->get($key)['status'])->toBe('completed')
            ->and($summary['stopped_early']['reason'])->toBe($scenario === 'database' ? 'database' : 'time_limit')
            ->and($summary)->not->toHaveKey('continued_by')
            ->and(ProspectListExports::active())->toBeNull()
            ->and($prospects->skipDates)->toBe([$scenario === 'last part' ? '2026-12-07' : null]);
        match ($scenario) {
            'history off' => $logger->shouldHaveReceived('info')->withArgs(static fn (string $message): bool => str_contains($message, 'export history is off'))->once(),
            'last part' => $logger->shouldHaveReceived('warning')->withArgs(static fn (string $message): bool => str_contains($message, 'reached its last part'))->once(),
            default => null,
        };
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
})->with(['database', 'history off', 'last part']);

test('a later part of a request skips people marked as sent since its first part, and only that read', function (): void {
    $read = function (?string $exportedBefore): array {
        $seen = [];
        $this->prospects->eachBatch([], ['full_name'], Carbon::parse('2026-12-08'), 100, function (Collection $rows) use (&$seen): ?int {
            foreach ($rows as $row) {
                $seen[] = (int) $row->prospect_id;
            }

            return null;
        }, false, $exportedBefore);
        sort($seen);

        return $seen;
    };
    $everyone = $read(null);
    expect(count($everyone))->toBeGreaterThanOrEqual(2);
    $this->connection->table('TblProspects')->where('PK', $everyone[0])->update(['Latest_Export_Date' => '2026-12-08']);
    $this->connection->table('TblProspects')->where('PK', $everyone[1])->update(['Latest_Export_Date' => '2026-12-07']);

    expect($read('2026-12-08'))->toBe(array_values(array_slice($everyone, 1)))
        // The skip date is not kept for the next read.
        ->and($read(null))->toBe($everyone);
});

test('a file that stopped early goes on by hand into the same file, with one history row, one campaign ID and one report', function (): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true, 'prospect-list-builder.tcpa_scrub' => ['enabled' => false]]);
    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'America/Los_Angeles'));
    try {
        $files = [];
        $dispatched = [];
        [$cache, $logger] = stepJobFixtures($files, $dispatched);
        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        $columns = ['campaign_id', 'full_name'];
        ProspectListExports::start($key, 'export', 'lendingtower', 'actor', [], $columns, 4, null);
        $cache->put($key, ['id' => 'export', 'kind' => 'export', 'status' => 'pending', 'campaign' => null]);
        (new BuildProspectList($key, 'lendingtower', 'actor', 'export', [], $columns, '2026-12-08', 4))
            ->handle(prospectsThatRunOutOfTime($this->connection, 'time limit'));
        $campaignId = ProspectListExportFiles::find($key, 1);
        // Dec 10, 2026: the second step failed on its first row (the S3 client had closed the file it was writing).
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'America/Los_Angeles'));
        $dispatched[0]->failed(new TypeError('fwrite(): supplied resource is not a valid stream resource'));
        $stopped = $this->connection->table('prospect_list_exports')->first();
        expect([$stopped->status, (int) $stopped->row_count, json_decode($stopped->summary, true)['stopped_early']])
            ->toBe(['completed', 2, ['reason' => 'error', 'rows_asked' => 4]]);

        expect(\Cmd\Reports\Services\ProspectListContinuation::plan('999'))->toBe(['ok' => false, 'reason' => 'No file has that campaign ID.']);
        $plan = \Cmd\Reports\Services\ProspectListContinuation::plan($campaignId);
        expect($plan)->toMatchArray(['ok' => true, 'key' => $key, 'run_id' => 'export', 'columns' => $columns, 'as_of' => '2026-12-08',
            'requested' => 4, 'made' => 2, 'files' => 1, 'stopped_reason' => 'error'])
            ->and($plan['summary'])->not->toHaveKey('stopped_early')
            ->and($plan['report'])->toMatchArray(['rows' => 2, 'today' => '2026-12-08'])
            // Looking changes nothing.
            ->and($this->connection->table('prospect_list_exports')->value('status'))->toBe('completed')
            ->and($dispatched)->toHaveCount(1);

        // Another file being made holds it back.
        $other = ProspectListRuns::key('lendingtower', 'actor', 'other');
        ProspectListExports::start($other, 'other', 'lendingtower', 'actor', [], ['full_name'], 10, null);
        expect(\Cmd\Reports\Services\ProspectListContinuation::plan($campaignId))->toBe(['ok' => false, 'reason' => 'Another file is being made; wait until it is done.'])
            ->and(\Cmd\Reports\Services\ProspectListContinuation::start($plan))->toBeFalse()
            ->and($dispatched)->toHaveCount(1);
        ProspectListExports::forget($other);

        expect(\Cmd\Reports\Services\ProspectListContinuation::start($plan))->toBeTrue();
        $running = $this->connection->table('prospect_list_exports')->where('export_key', $key)->first();
        expect([$running->status, $running->active_slot, $running->finished_at])->toBe(['running', 'export', null])
            ->and(ProspectListExports::history('lendingtower', 1, 25)['data'][0])->toMatchArray(['status' => 'running', 'row_count' => null, 'files' => []])
            ->and($cache->get($key))->toMatchArray(['id' => 'export', 'status' => 'pending', 'row_limit' => 4, 'campaign' => null, 'as_of' => '2026-12-08'])
            ->and($dispatched)->toHaveCount(2);
        $next = $dispatched[1];
        expect([$next->key, $next->id, $next->rowLimit, $next->rowsPerFile, $next->columns])->toBe([$key, 'export', 2, null, $columns])
            ->and($next->continuation)->toMatchArray(['exported_before' => '2026-12-08', 'part' => 2, 'requested' => 4])
            ->and($next->continuation['so_far'])->toMatchArray(['rows' => 2, 'files' => 1]);

        // The step adds the rest to the same file and ends the request as one file with one report.
        $next->handle($this->prospects);
        // Continued by hand, the step has no saved position: it goes on after the last person written to the file.
        $logger->shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $message === 'Prospect list export step goes on after the last person in its file.'
            && $context['found'] === true)->once();
        $finished = $this->connection->table('prospect_list_exports')->where('export_key', $key)->first();
        $summary = json_decode($finished->summary, true);
        $csv = storedCsv($files[ProspectListRuns::artifact($key)]);
        $membership = explode("\n", trim($files[ProspectListRuns::membershipDirectory($key).'/'.$campaignId.'.ids']));
        expect([$finished->status, $finished->active_slot, (int) $finished->row_count])->toBe(['completed', null, 4])
            ->and($summary)->not->toHaveKey('stopped_early')
            ->and($summary['report']['net_new'] + $summary['report']['non_net_new'])->toBe(4)
            ->and($cache->get($key))->toMatchArray(['status' => 'completed', 'count' => 4])
            ->and($csv)->toHaveCount(5)
            ->and(array_unique(array_column(array_slice($csv, 1), 0)))->toBe([$campaignId])
            ->and(array_unique($membership))->toHaveCount(4)
            ->and($this->connection->table('prospect_list_export_files')->where('export_key', $key)->count())->toBe(1)
            ->and($this->connection->table('TblProspects')->where('Latest_Export_Date', '2026-12-08')->count())->toBe(4)
            ->and(array_filter(array_keys($files), static fn (string $path): bool => str_ends_with($path, ProspectListCsvFiles::BACKUP_SUFFIX)))->toBe([])
            ->and(\Cmd\Reports\Services\ProspectListContinuation::plan($campaignId))->toBe(['ok' => false, 'reason' => 'That file did not stop early.']);
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
});

test('the continue command only shows what it would do unless confirmed, and refuses an unknown file', function (): void {
    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00', 'America/Los_Angeles'));
    try {
        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        ProspectListExports::start($key, 'export', 'lendingtower', 'actor', [], ['full_name'], 10, null);
        $campaignId = ProspectListExportFiles::reserve($key, 1, null);
        ProspectListExports::complete($key, 4, 1, ['fields' => [], 'states' => [], 'stopped_early' => ['reason' => 'error', 'rows_asked' => 10]]);
        $run = function (array $input): array {
            $command = new \Cmd\Reports\Console\Commands\ContinueProspectList();
            $command->setLaravel(Container::getInstance());
            $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
            $code = $tester->execute($input);

            return [$code, $tester->getDisplay()];
        };

        [$code, $output] = $run(['campaign' => $campaignId]);
        expect($code)->toBe(0)
            ->and($output)->toContain('4 of 10 rows made, stopped early (error); 6 rows to go, from the people not sent since 2026-12-08')
            ->and($output)->toContain('Dry run: nothing changed.')
            ->and($this->connection->table('prospect_list_exports')->value('status'))->toBe('completed');

        [$code, $output] = $run(['campaign' => '999']);
        expect($code)->toBe(1)->and($output)->toContain('No file has that campaign ID.');
    } finally {
        Carbon::setTestNow();
        Facade::setFacadeApplication($previousApplication);
    }
});

/**
 * Six people in the net new window of the newest TU file (2026-12-08), the odd ones net new, and four older ones, plus
 * the list the tests start with; read two at a time so a part can stop part way through each read.
 */
function prospectsReadTwoAtATime(SQLiteConnection $connection, ?int $listSize = null): ProspectListRepository
{
    $person = static fn (int $pk, string $createdAt, bool $netNew): array => [$connection->table('TblProspects')->insert([
        'PK' => $pk, 'Client' => "Ann P{$pk}", 'Address' => "{$pk} Main St", 'Zip' => '90001', 'Phone' => '55500'.$pk.'00',
        'Email' => "p{$pk}@example.test", 'State' => 'CA', 'Creation_Date' => $createdAt, 'Contacted' => 0, 'Opt_Out' => 0,
        'Invalid_Phone' => 0, 'Latest_Export_Date' => null, 'Last_SMS_Date' => '2026-07-15', 'Current_Debt' => 20000,
        'Current_Debt_Source' => 'TblTUData', 'Current_Debt_Source_PK' => 90,
    ]), $connection->table('TblTUData')->insert([
        'PK' => 1000 + $pk, 'ncoaAddr_frstNme' => 'Ann', 'ncoaAddr_lastNme' => "P{$pk}", 'ncoaAddr_addrLine1Txt' => "{$pk} Main St",
        'SMS_Zip5' => '90001', 'Creation_Date' => $netNew ? '2026-12-08' : '2026-10-01',
    ])];
    foreach (range(101, 106) as $index => $pk) {
        $person($pk, sprintf('2026-12-07 %02d:00:00', 20 - $index), $pk % 2 === 1);
    }
    foreach (range(107, 110) as $index => $pk) {
        $person($pk, sprintf('2026-11-25 %02d:00:00', 20 - $index), false);
    }

    return new class($connection, $listSize) extends ProspectListRepository {
        /** @var list<list<int>> the people each TU history lookup asked for */
        public array $historyAsked = [];

        public function __construct(private SQLiteConnection $database, private ?int $listSize) {}

        protected function connection(): ConnectionInterface
        {
            return $this->database;
        }

        protected function exportBatchSize(): int
        {
            return 2;
        }

        protected function sortedListSize(int $rowLimit): int
        {
            return $this->listSize ?? parent::sortedListSize($rowLimit);
        }

        public function tuHistory(array $prospectIds): array
        {
            $this->historyAsked[] = array_map(intval(...), $prospectIds);

            return parent::tuHistory($prospectIds);
        }
    };
}

/**
 * Reads the whole list in parts that each take $parts handovers and stop, every part going on from where the one before
 * stopped; each handover is left out (as a number on the DNC list is), so the read goes on to the end.
 *
 * @return array{0: list<int>, 1: list<list<int>>} the people handed over in order, and per part
 */
function readInParts(ProspectListRepository $prospects, ?int $parts, ?array $from = null, array $filters = ['recent_first' => true]): array
{
    $handed = [];
    $perPart = [];
    $position = $from;
    for ($part = 0; $part < 50; $part++) {
        $seen = [];
        $calls = 0;
        $prospects->eachBatch($filters, ['full_name'], Carbon::parse('2026-12-10'), 100,
            function (Collection $rows) use (&$seen, &$calls, $parts): int|false {
                if ($parts !== null && $calls >= $parts) {
                    return false;
                }
                $calls++;
                foreach ($rows as $row) {
                    $seen[] = (int) $row->prospect_id;
                }

                return 0;
            }, true, null, $position);
        $position = $prospects->lastPosition();
        if ($seen === []) {
            break;
        }
        $handed = [...$handed, ...$seen];
        $perPart[] = $seen;
        if ($parts === null) {
            break;
        }
    }

    return [$handed, $perPart];
}

test('a later part reads on where the part before stopped, so nobody is read and screened twice and nobody is missed', function (int $parts): void {
    $prospects = prospectsReadTwoAtATime($this->connection);
    [$everyone] = readInParts($prospects, null);
    // Net new people first, then the rest of the list newest first.
    expect(array_slice($everyone, 0, 3))->toBe([101, 103, 105])
        ->and(array_slice($everyone, 3, 7))->toBe([102, 104, 106, 107, 108, 109, 110])
        ->and(count($everyone))->toBe(count(array_unique($everyone)));

    [$handed, $perPart] = readInParts($prospects, $parts);
    expect($handed)->toBe($everyone)
        ->and(count($perPart))->toBeGreaterThan(2);
})->with(['one handover a part' => [1], 'two handovers a part' => [2], 'three handovers a part' => [3]]);

test('a part whose part before saved no position goes on after the last person written, missing nobody', function (): void {
    $prospects = prospectsReadTwoAtATime($this->connection);
    [$everyone] = readInParts($prospects, null);
    // As 1000000013 on Dec 11, 2026: the parts before ran without positions and wrote last someone from the whole-list read.
    $lastWritten = 106;
    $position = $prospects->positionAfter($lastWritten, ['recent_first' => true]);
    expect($position)->toMatchArray(['phase' => 'main', 'window_last' => null, 'main_last' => ['record_date' => '2026-12-07 15:00:00', 'prospect_id' => 106]])
        ->and($prospects->positionAfter(999_999, ['recent_first' => true]))->toBeNull()
        ->and($prospects->positionAfter(106, [])['main_last'])->toBe(['prospect_id' => 106]);

    [$handed] = readInParts($prospects, 1, $position);
    expect($handed)->toBe(array_slice($everyone, array_search($lastWritten, $everyone, true) + 1));
});

test('with net new first switched off a file goes newest first only, and a file made in parts keeps the order of its first part', function (): void {
    $prospects = prospectsReadTwoAtATime($this->connection);
    [$netNewFirst] = readInParts($prospects, null);
    expect(ProspectListFields::catalog()['net_new_first'])->toBeTrue()
        ->and(array_slice($netNewFirst, 0, 3))->toBe([101, 103, 105]);

    // Sam, Dec 14, 2026: "please remove the prioritize net new criteria". The page's order only: newest first.
    config(['prospect-list-builder.net_new_first' => false]);
    [$newestFirst] = readInParts($prospects, null);
    // The people the tests start with are older and come last either way.
    expect($newestFirst)->toBe([...range(101, 110), ...array_slice($netNewFirst, 10)])
        ->and(count($netNewFirst))->toBeGreaterThan(10)
        ->and(ProspectListFields::catalog()['net_new_first'])->toBeFalse()
        ->and(readInParts($prospects, 1)[0])->toBe($newestFirst)
        ->and(readInParts($prospects, 3)[0])->toBe($newestFirst);

    // The first part hands over one batch and stops; the parts after it go on with the switch the other way.
    $firstPart = static function () use ($prospects): array {
        $seen = [];
        $prospects->eachBatch(['recent_first' => true], ['full_name'], Carbon::parse('2026-12-10'), 100,
            static function (Collection $rows) use (&$seen): int|false {
                if ($seen !== []) {
                    return false;
                }
                foreach ($rows as $row) {
                    $seen[] = (int) $row->prospect_id;
                }

                return 0;
            }, true);

        return [$seen, $prospects->lastPosition()];
    };
    [$started, $position] = $firstPart();
    config(['prospect-list-builder.net_new_first' => true]);
    expect([...$started, ...readInParts($prospects, 2, $position)[0]])->toBe($newestFirst);

    [$started, $position] = $firstPart();
    config(['prospect-list-builder.net_new_first' => false]);
    expect([...$started, ...readInParts($prospects, 2, $position)[0]])->toBe($netNewFirst);
});

test('the sorted read lists the people once and reads them by PK, in the same order as page by page, over several lists and parts', function (bool $netNewFirst, bool $recentFirst): void {
    config(['prospect-list-builder.net_new_first' => $netNewFirst]);
    $filters = $recentFirst ? ['recent_first' => true] : [];
    // Lists of 3 people, read 2 at a time: a list ends inside a page and the read needs many lists.
    $prospects = prospectsReadTwoAtATime($this->connection, 3);
    config(['prospect-list-builder.sorted_read' => false]);
    [$pageByPage] = readInParts($prospects, null, null, $filters);
    config(['prospect-list-builder.sorted_read' => true]);
    [$sorted] = readInParts($prospects, null, null, $filters);
    expect(ProspectListRepository::sortedRead())->toBeTrue()
        ->and($sorted)->toBe($pageByPage)
        ->and(count($sorted))->toBe(15)
        ->and(count(array_unique($sorted)))->toBe(15);
    foreach ([1, 2, 3] as $handoversAPart) {
        expect(readInParts($prospects, $handoversAPart, null, $filters)[0])->toBe($pageByPage);
    }

    // With the list size an export uses, the prospects table is sorted once a read (the net new window is a read of its
    // own), not once a page: Dec 14, 2026, each sort of a 200k file's pages took 64 s.
    $sorts = function (bool $sortedRead) use ($filters): int {
        config(['prospect-list-builder.sorted_read' => $sortedRead]);
        $this->connection->enableQueryLog();
        $this->connection->flushQueryLog();
        readInParts(prospectsReadTwoAtATime($this->connection), null, null, $filters);
        $sorted = array_filter($this->connection->getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'from "TblProspects" as "p"')
            && str_contains($query['query'], 'order by'));
        $this->connection->disableQueryLog();

        return count($sorted);
    };
    $this->connection->table('TblProspects')->where('PK', '>', 100)->delete();
    $this->connection->table('TblTUData')->where('PK', '>', 1000)->delete();
    expect($sorts(true))->toBe($netNewFirst ? 2 : 1);
    $this->connection->table('TblProspects')->where('PK', '>', 100)->delete();
    $this->connection->table('TblTUData')->where('PK', '>', 1000)->delete();
    expect($sorts(false))->toBeGreaterThan(5);
})->with([
    'net new first, newest first' => [true, true],
    'newest first' => [false, true],
    'net new first, by record number' => [true, false],
    'by record number' => [false, false],
]);

test('a person changed after the list was made is left out, as page by page', function (bool $sortedRead): void {
    config(['prospect-list-builder.sorted_read' => $sortedRead, 'prospect-list-builder.net_new_first' => false]);
    $db = $this->connection;
    $prospects = prospectsReadTwoAtATime($db);
    $seen = [];
    $prospects->eachBatch(['recent_first' => true, 'suppression' => 'weeks', 'suppression_weeks' => 2], ['full_name'], Carbon::parse('2026-12-10'), 100,
        static function (Collection $rows) use ($db, &$seen): int {
            if ($seen === []) {
                // While this file is made, another one marks 104 as sent and 106 opts out.
                $db->table('TblProspects')->where('PK', 104)->update(['Latest_Export_Date' => '2026-12-10']);
                $db->table('TblProspects')->where('PK', 106)->update(['Opt_Out' => 1]);
            }
            foreach ($rows as $row) {
                $seen[] = (int) $row->prospect_id;
            }

            return 0;
        });

    expect($seen)->toBe([101, 102, 103, 105, 107, 108, 109, 110, 1, 5, 6, 7, 8]);
})->with(['sorted read' => [true], 'page by page' => [false]]);

test('the TU history for the report is looked up only for the people who pass screening, and the log says where the time went', function (bool $sortedRead): void {
    config([
        'prospect-list-builder.disk' => 'fixture',
        'prospect-list-builder.stamp_exports' => true,
        'prospect-list-builder.net_new_first' => false,
        'prospect-list-builder.sorted_read' => $sortedRead,
        'prospect-list-builder.tcpa_scrub' => ['enabled' => true, 'username' => 'fixture-user', 'password' => 'fixture-pass'],
    ]);
    $prospects = prospectsReadTwoAtATime($this->connection);
    // 102 and 104 are on the litigator list; everyone else is clean.
    $endpoint = 'https://api.tcpalitigatorlist.com/scrub/phones/';
    $screened = [];
    $http = new HttpFactory();
    $http->preventStrayRequests()->fake([$endpoint => static function ($request) use (&$screened) {
        $phones = json_decode($request->data()['phones'], true, flags: JSON_THROW_ON_ERROR);
        $screened[] = $phones;

        return HttpFactory::response(['results' => array_map(static fn (string $phone): array => in_array($phone, ['5550010200', '5550010400'], true)
            ? ['phone_number' => $phone, 'clean' => 0, 'status_array' => ['tcpa']]
            : ['phone_number' => $phone, 'clean' => 1], $phones)]);
    }]);
    Container::getInstance()->instance(TcpaLitigatorScrubber::class, new TcpaLitigatorScrubber($http));

    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'America/Los_Angeles'));
    try {
        $raw = null;
        $cache = new CacheRepository(new ArrayStore());
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'))
            ->andReturnUsing(function (string $path, $stream) use (&$raw): bool {
                $raw = stream_get_contents($stream);

                return true;
            });
        $disk->shouldReceive('put')->once()->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))->andReturn(true);
        $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
        $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
        Storage::swap($storage);
        $cacheManager = Mockery::mock(\Illuminate\Cache\CacheManager::class);
        $cacheManager->shouldReceive('store')->with('prospect-lists')->andReturn($cache);
        Cache::swap($cacheManager);
        $logged = null;
        $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
        $logger->shouldReceive('info')->once()->with('Prospect list exported.', Mockery::on(static function (array $context) use (&$logged): bool {
            $logged = $context;

            return true;
        }));
        Log::swap($logger);

        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        $cache->put($key, ['status' => 'pending']);
        (new BuildProspectList($key, 'lendingtower', 'actor', 'export', ['recent_first' => true], ['full_name'], '2026-12-10', 4, requireTcpaScrub: true))
            ->handle($prospects);

        $run = $cache->get($key);
        expect($screened)->toBe([['5550010100', '5550010200'], ['5550010300', '5550010400'], ['5550010500', '5550010600']])
            ->and($raw)->toBe("\"Full Name\"\r\n\"Ann P101\"\r\n\"Ann P103\"\r\n\"Ann P105\"\r\n\"Ann P106\"\r\n")
            // Never 102 or 104: they dropped on screening, and the report only counts the rows written.
            ->and($prospects->historyAsked)->toBe([[101], [103], [105, 106]])
            ->and($run['count'])->toBe(4)
            ->and($run['export_summary']['tcpa_scrub'])->toBe(['matched' => 2, 'invalid_phone' => 0])
            ->and($run['export_summary']['report'])->toMatchArray(['newest_tu_file' => '2026-12-08', 'net_new' => 3, 'non_net_new' => 1, 'litigator_drop_offs' => 2])
            ->and(array_keys($logged['seconds']))->toBe(['total', 'reading', 'mailer_ids', 'contacts', 'screening', 'tu_details', 'writing', 'upload', 'marking_sent'])
            ->and(array_filter($logged['seconds'], static fn (mixed $spent): bool => ! is_float($spent) || $spent < 0))->toBe([]);
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
})->with(['sorted read' => [true], 'page by page' => [false]]);

test('one step may read enough people to fill a screened file where about half the numbers drop, and no more', function (): void {
    // Sam's 200k file: about 47% of the numbers drop on the Federal DNC (Dec 10, 2026), so it reads about 380,000 people.
    expect(BuildProspectList::readCap(200_000, 200_000))->toBe(500_000)
        ->and(BuildProspectList::readCap(200_000, 200_000))->toBeGreaterThan(intdiv(200_000 * 100, 53))
        // A later part with the rows still missing.
        ->and(BuildProspectList::readCap(146_717, 200_000))->toBe(366_792)
        // The screened-row limit raised for a 500k file.
        ->and(BuildProspectList::readCap(500_000, 500_000))->toBe(1_250_000)
        // A small file still gets 2,000 people to replace the rows left out.
        ->and(BuildProspectList::readCap(4, 200_000))->toBe(2_004)
        // Never more than 2.5 people a row of the screened-row limit, and never fewer than the rows asked.
        ->and(BuildProspectList::readCap(9_000, 10_000))->toBe(22_500)
        ->and(BuildProspectList::readCap(200_000, 10_000))->toBe(200_000)
        ->and(BuildProspectList::readCap(10_000, null))->toBe(25_000);
});

/**
 * Makes one screened file with every step it needs, one after the other as the queue runs them.
 *
 * @param list<string> $listed the numbers the vendor finds listed
 * @return array{steps: list<int>, files: array<string, string>, screened: list<string>, run: array<string, mixed>, key: string} the rows in the file after each step, the stored files, the numbers sent to the vendor, the finished run
 */
function makeFileInSteps(ProspectListRepository $prospects, int $rows, ?int $rowsPerFile, array $listed): array
{
    $screened = [];
    $http = new HttpFactory();
    $http->preventStrayRequests()->fake(['https://api.tcpalitigatorlist.com/scrub/phones/' => static function ($request) use (&$screened, $listed) {
        $phones = json_decode($request->data()['phones'], true, flags: JSON_THROW_ON_ERROR);
        $screened = [...$screened, ...$phones];

        return HttpFactory::response(['results' => array_map(static fn (string $phone): array => in_array($phone, $listed, true)
            ? ['phone_number' => $phone, 'clean' => 0, 'status_array' => ['federal_dnc']]
            : ['phone_number' => $phone, 'clean' => 1], $phones)]);
    }]);
    Container::getInstance()->instance(TcpaLitigatorScrubber::class, new TcpaLitigatorScrubber($http));
    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'America/Los_Angeles'));
    try {
        $files = [];
        $dispatched = [];
        [$cache] = stepJobFixtures($files, $dispatched);
        $key = ProspectListRuns::key('lendingtower', 'actor', 'export');
        $columns = ['campaign_id', 'phone'];
        ProspectListExports::start($key, 'export', 'lendingtower', 'actor', ['recent_first' => true], $columns, $rows, $rowsPerFile);
        $cache->put($key, ['id' => 'export', 'kind' => 'export', 'status' => 'pending', 'campaign' => null]);
        $dispatched[] = new BuildProspectList($key, 'lendingtower', 'actor', 'export', ['recent_first' => true], $columns, '2026-12-10', $rows, true, $rowsPerFile);
        $steps = [];
        for ($step = 0; isset($dispatched[$step]) && $step < 30; $step++) {
            $dispatched[$step]->handle($prospects);
            $steps[] = (int) ProspectListExports::forKey($key)->rows_written;
        }

        return ['steps' => $steps, 'files' => $files, 'screened' => $screened, 'run' => $cache->get($key), 'key' => $key];
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
}

test('a large file is made in steps of a set number of rows, with the same people as in one step and no number screened twice', function (bool $netNewFirst, ?int $rowsPerFile, array $steps, array $partRows): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true, 'prospect-list-builder.net_new_first' => $netNewFirst,
        'prospect-list-builder.step_rows' => 3,
        'prospect-list-builder.tcpa_scrub' => ['enabled' => true, 'username' => 'user', 'password' => 'secret', 'federal_dnc_area_codes' => 'all']]);
    // Two of the ten people drop on the DNC list; one more person takes the place of one of them.
    $listed = ['5550010400', '5550010800'];
    $made = makeFileInSteps(prospectsReadTwoAtATime($this->connection), 9, $rowsPerFile, $listed);

    // The same file made in one step, for the people and their order.
    $this->connection->table('TblProspects')->update(['Latest_Export_Date' => null, 'Last_SMS_Date' => null]);
    $this->connection->table('TblProspects')->where('PK', '>', 100)->delete();
    $this->connection->table('TblTUData')->where('PK', '>', 1000)->delete();
    foreach (['prospect_list_exports', 'prospect_list_export_files'] as $table) {
        $this->connection->table($table)->delete();
    }
    config(['prospect-list-builder.step_rows' => 0]);
    $whole = makeFileInSteps(prospectsReadTwoAtATime($this->connection), 9, null, $listed);
    $phones = static fn (string $csv): array => array_column(array_slice(storedCsv($csv), 1), 1);
    $wholePhones = $phones($whole['files'][ProspectListRuns::artifact($whole['key'])]);
    expect($whole['steps'])->toBe([9])->and($wholePhones)->toHaveCount(9);

    $parts = $rowsPerFile === null
        ? [$made['files'][ProspectListRuns::artifact($made['key'])]]
        : array_map(static fn (int $part): string => $made['files'][ProspectListRuns::artifact($made['key'], $part)], range(1, count($partRows)));
    $report = $made['run']['export_summary']['report'];
    expect($made['steps'])->toBe($steps)
        ->and(array_map(static fn (string $csv): int => count($phones($csv)), $parts))->toBe($partRows)
        ->and(array_merge(...array_map($phones, $parts)))->toBe($wholePhones)
        ->and($made['screened'])->toBe(array_values(array_unique($made['screened'])))
        ->and($made['screened'])->toEqualCanonicalizing($whole['screened'])
        ->and($made['run'])->toMatchArray(['status' => 'completed', 'count' => 9, 'file_count' => count($partRows)])
        ->and($made['run']['export_summary'])->not->toHaveKey('stopped_early')
        // One report for the whole file, the same as when it is made in one step.
        ->and($report)->toBe($whole['run']['export_summary']['report'])
        ->and([$report['net_new'] + $report['non_net_new'], $report['dnc_drop_offs']])->toBe([9, 2]);
})->with(['net new first' => [true], 'newest first, as live' => [false]])->with([
    'one file' => [null, [3, 6, 9], [9]],
    'files smaller than a step' => [2, [2, 4, 6, 8, 9], [2, 2, 2, 2, 1]],
    'files larger than a step' => [4, [4, 8, 9], [4, 4, 1]],
]);

test('a file is not cut into steps when no next step can follow it', function (): void {
    config(['prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => false, 'prospect-list-builder.step_rows' => 3,
        'prospect-list-builder.tcpa_scrub' => ['enabled' => true, 'username' => 'user', 'password' => 'secret']]);
    $made = makeFileInSteps(prospectsReadTwoAtATime($this->connection), 9, null, []);
    expect($made['steps'])->toBe([9])
        ->and($made['run'])->toMatchArray(['status' => 'completed', 'count' => 9])
        ->and($made['run']['export_summary'])->not->toHaveKey('stopped_early');
});

/**
 * Runs one export job on the people of prospectsReadTwoAtATime() with screening on; the vendor finds $listed listed.
 * Returns the CSV, the numbers sent to the vendor, the run and the "Prospect list exported." log context.
 *
 * @param list<string> $listed
 * @param array<string, mixed>|null $campaign
 * @return array{csv: string|null, screened: list<list<string>>, run: array<string, mixed>, logged: array<string, mixed>}
 */
function runScreenedListJob(ProspectListRepository $prospects, array $columns, int $rows, array $listed, string $id, string $today, array $filters = ['recent_first' => true], ?array $campaign = null): array
{
    $endpoint = 'https://api.tcpalitigatorlist.com/scrub/phones/';
    $screened = [];
    $http = new HttpFactory();
    $http->preventStrayRequests()->fake([$endpoint => static function ($request) use (&$screened, $listed) {
        $phones = json_decode($request->data()['phones'], true, flags: JSON_THROW_ON_ERROR);
        $screened[] = $phones;

        return HttpFactory::response(['results' => array_map(static fn (string $phone): array => in_array($phone, $listed, true)
            ? ['phone_number' => $phone, 'clean' => 0, 'status_array' => ['tcpa']]
            : ['phone_number' => $phone, 'clean' => 1], $phones)]);
    }]);
    Container::getInstance()->instance(TcpaLitigatorScrubber::class, new TcpaLitigatorScrubber($http));

    $previousApplication = Facade::getFacadeApplication();
    Facade::setFacadeApplication(Container::getInstance());
    Carbon::setTestNow(Carbon::parse($today.' 12:00:00', 'America/Los_Angeles'));
    try {
        $csv = null;
        $cache = new CacheRepository(new ArrayStore());
        $disk = Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $disk->shouldReceive('put')->withArgs(static fn (string $path): bool => str_ends_with($path, '.csv'))
            ->andReturnUsing(function (string $path, $stream) use (&$csv): bool {
                $csv = stream_get_contents($stream);

                return true;
            });
        $disk->shouldReceive('put')->withArgs(static fn (string $path): bool => str_ends_with($path, '.ids'))->andReturn(true);
        $storage = Mockery::mock(\Illuminate\Filesystem\FilesystemManager::class);
        $storage->shouldReceive('disk')->with('fixture')->andReturn($disk);
        Storage::swap($storage);
        $cacheManager = Mockery::mock(\Illuminate\Cache\CacheManager::class);
        $cacheManager->shouldReceive('store')->with('prospect-lists')->andReturn($cache);
        Cache::swap($cacheManager);
        $logged = [];
        $logger = Mockery::mock(\Psr\Log\LoggerInterface::class);
        $logger->shouldReceive('info')->once()->with('Prospect list exported.', Mockery::on(static function (array $context) use (&$logged): bool {
            $logged = $context;

            return true;
        }));
        Log::swap($logger);

        $key = ProspectListRuns::key('lendingtower', 'actor', $id);
        $cache->put($key, ['status' => 'pending', ...($campaign === null ? [] : ['campaign' => $campaign])]);
        (new BuildProspectList($key, 'lendingtower', 'actor', $id, $filters, $columns, $today, $rows, requireTcpaScrub: true))->handle($prospects);

        return ['csv' => $csv, 'screened' => $screened, 'run' => $cache->get($key), 'logged' => $logged];
    } finally {
        Carbon::setTestNow();
        foreach (['cache', 'filesystem', 'log'] as $accessor) {
            Facade::clearResolvedInstance($accessor);
        }
        Facade::setFacadeApplication($previousApplication);
        Mockery::close();
    }
}

/** Gives each of the people 101 to 110 their own TU row (1101 to 1110) with a debt, as live people have. */
function ownTuRows(SQLiteConnection $db): void
{
    foreach (range(101, 110) as $pk) {
        $db->table('TblProspects')->where('PK', $pk)->update(['Current_Debt_Source_PK' => 1000 + $pk]);
        $db->table('TblTUData')->where('PK', 1000 + $pk)->update(['derivedFields1_unsecdebtbalance' => 15000.5 + $pk]);
    }
}

test('names and the loan amount are read from TU only for the people who pass screening, and the file is the same', function (bool $sortedRead): void {
    config([
        'prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true,
        'prospect-list-builder.net_new_first' => false, 'prospect-list-builder.sorted_read' => $sortedRead,
        'prospect-list-builder.tcpa_scrub' => ['enabled' => true, 'username' => 'fixture-user', 'password' => 'fixture-pass'],
    ]);
    $prospects = new class($this->connection) extends ProspectListRepository {
        /** @var list<list<int>> */
        public array $tuAsked = [];

        public function __construct(private SQLiteConnection $database) {}

        protected function connection(): ConnectionInterface
        {
            return $this->database;
        }

        protected function exportBatchSize(): int
        {
            return 2;
        }

        protected function tuRows(array $tuPks, array $tuColumns): array
        {
            $this->tuAsked[] = $tuPks;

            return parent::tuRows($tuPks, $tuColumns);
        }
    };
    prospectsReadTwoAtATime($this->connection);
    ownTuRows($this->connection);

    $made = runScreenedListJob($prospects, ['first_name', 'last_name', 'personal_loan_amount', 'mobile_number'], 4, ['5550010200', '5550010400'], 'tu-after', '2026-12-10');

    // Never 1102 or 1104: 102 and 104 dropped on screening.
    expect($prospects->tuAsked)->toBe([[1101], [1103], [1105, 1106]])
        ->and($made['screened'])->toBe([['5550010100', '5550010200'], ['5550010300', '5550010400'], ['5550010500', '5550010600']])
        ->and($made['csv'])->toBe('"first_name","last_name","personal_loan_amount","mobile_number"'."\r\n"
            .'"Ann","P101","16000","(555) 001-0100"'."\r\n".'"Ann","P103","16000","(555) 001-0300"'."\r\n"
            .'"Ann","P105","16000","(555) 001-0500"'."\r\n".'"Ann","P106","16000","(555) 001-0600"'."\r\n")
        ->and($made['run']['count'])->toBe(4);
})->with(['sorted read' => [true], 'page by page' => [false]]);

test('numbers found listed are remembered, and a later file leaves them out before reading or screening them until they are too old', function (bool $sortedRead): void {
    config([
        'prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true,
        'prospect-list-builder.net_new_first' => false, 'prospect-list-builder.sorted_read' => $sortedRead,
        'prospect-list-builder.remember_listed_days' => 90,
        'prospect-list-builder.tcpa_scrub' => ['enabled' => true, 'username' => 'fixture-user', 'password' => 'fixture-pass', 'federal_dnc_area_codes' => 'all'],
    ]);
    (require __DIR__.'/../../database/prospect-list-migrations/2026_12_14_000001_create_prospect_list_listed_phones_table.php')->up();
    $db = $this->connection;
    $prospects = prospectsReadTwoAtATime($db);
    // Files skip the people the files before them marked as sent, as Sam's do.
    $filters = ['recent_first' => true, 'suppression' => 'weeks', 'suppression_weeks' => 2];

    // The first file: 102 and 104 are listed, and are remembered.
    $first = runScreenedListJob($prospects, ['full_name', 'phone'], 3, ['5550010200', '5550010400'], 'first', '2026-12-10', $filters);
    expect($first['screened'])->toBe([['5550010100', '5550010200'], ['5550010300', '5550010400'], ['5550010500']])
        ->and($db->table('prospect_list_listed_phones')->orderBy('phone')->get()->map(static fn (object $row): array => (array) $row)->all())->toBe([
            ['phone' => '5550010200', 'reason' => 'tcpa', 'screened_on' => '2026-12-10'],
            ['phone' => '5550010400', 'reason' => 'tcpa', 'screened_on' => '2026-12-10'],
        ])
        ->and($first['run']['export_summary']['known_listed'])->toBe(0);

    // The next file starts with 102 and 104 (never marked as sent): they are left out without a credit and not counted
    // as read, so the file reads on to the next people.
    $next = runScreenedListJob($prospects, ['full_name', 'phone'], 2, [], 'next', '2026-12-11', $filters);
    expect($next['screened'])->toBe([['5550010600', '5550010700']])
        ->and($next['csv'])->toBe("\"Full Name\",\"Phone\"\r\n\"Ann P106\",\"5550010600\"\r\n\"Ann P107\",\"5550010700\"\r\n")
        ->and($next['run']['export_summary']['known_listed'])->toBe(2)
        ->and($next['logged']['known_listed'])->toBe(2)
        ->and($next['logged']['rows_offered'])->toBe(2);

    // 91 days later they are screened again (and found clean this time).
    config(['prospect-list-builder.remember_listed_days' => 90]);
    $later = runScreenedListJob($prospects, ['full_name', 'phone'], 2, [], 'later', '2027-03-12', $filters);
    expect($later['screened'][0])->toBe(['5550010100', '5550010200'])
        ->and($later['run']['export_summary']['known_listed'])->toBe(0);

    // Switched off, nothing is skipped or remembered.
    $db->table('prospect_list_listed_phones')->delete();
    $db->table('TblProspects')->where('PK', '>', 100)->update(['Latest_Export_Date' => null, 'Last_SMS_Date' => '2026-07-15']);
    config(['prospect-list-builder.remember_listed_days' => 0]);
    $off = runScreenedListJob($prospects, ['full_name', 'phone'], 2, ['5550010100'], 'off', '2027-03-13', $filters);
    expect($off['screened'][0])->toBe(['5550010100', '5550010200'])
        ->and($db->table('prospect_list_listed_phones')->count())->toBe(0)
        ->and($off['run']['export_summary'])->not->toHaveKey('known_listed');
})->with(['sorted read' => [true], 'page by page' => [false]]);

test('with mailer IDs looked up after screening the file is the same, a person without one is screened and then left out', function (bool $after): void {
    config([
        'prospect-list-builder.disk' => 'fixture', 'prospect-list-builder.stamp_exports' => true,
        'prospect-list-builder.net_new_first' => false, 'prospect-list-builder.mailer_id_after_screening' => $after,
        'prospect-list-builder.tcpa_scrub' => ['enabled' => true, 'username' => 'fixture-user', 'password' => 'fixture-pass'],
    ]);
    $db = $this->connection;
    $prospects = prospectsReadTwoAtATime($db);
    ownTuRows($db);
    $db->statement('CREATE TABLE TblMailers (PK INTEGER PRIMARY KEY, Client TEXT, Address TEXT, SMS_Zip5 TEXT, External_ID TEXT, Drop_Name TEXT)');
    $db->statement('CREATE TABLE TblMarketing (Drop_Name TEXT, Send_Date TEXT)');
    $db->table('TblMarketing')->insert(['Drop_Name' => 'Fall drop', 'Send_Date' => '2026-10-20 00:00:00.000']);
    // 103 has no mailer ID.
    foreach ([101, 102, 104, 105, 106, 107] as $pk) {
        $db->table('TblMailers')->insert(['PK' => 700 + $pk, 'Client' => "Ann P{$pk}", 'Address' => "{$pk} Main St", 'SMS_Zip5' => '90001',
            'External_ID' => (string) (9_000_000_000 + $pk), 'Drop_Name' => 'Fall drop']);
    }

    foreach (['campaign file' => null, 'page columns' => ['first_name', 'last_name', 'mobile_number', 'external_system_id']] as $kind => $columns) {
        $db->table('TblProspects')->where('PK', '>', 100)->update(['Latest_Export_Date' => null, 'Last_SMS_Date' => '2026-07-15']);
        $made = $columns === null
            ? runScreenedListJob($prospects, array_keys(ProspectCampaignCsv::COLUMNS), 3, ['5550010200'], "mailer-$kind", '2026-12-10', campaign: ['source' => 'mailers'])
            : runScreenedListJob($prospects, $columns, 3, ['5550010200'], "mailer-$kind", '2026-12-10');
        $lines = array_values(array_filter(explode("\r\n", (string) $made['csv'])));
        // Only when it is looked up after screening is 103 sent to the vendor (one credit); the rows written are the same.
        expect($made['screened'])->toBe($after
                ? [['5550010100', '5550010200'], ['5550010300', '5550010400'], ['5550010500']]
                : [['5550010100', '5550010200'], ['5550010400'], ['5550010500']])
            ->and($made['run']['export_summary']['no_mailer_id'])->toBe(1)
            ->and(count($lines))->toBe(4)
            ->and(implode('|', $lines))->toContain('9000000101')->toContain('9000000104')->toContain('9000000105')
            ->and(implode('|', $lines))->not->toContain('P103')->not->toContain('P102');
    }
})->with(['before screening (Dec 4 rule)' => [false], 'after screening' => [true]]);
