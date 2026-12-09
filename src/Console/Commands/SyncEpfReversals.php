<?php

declare(strict_types=1);

namespace Cmd\Reports\Console\Commands;

use Cmd\Reports\Services\DBConnector;
use Illuminate\Console\Command;
use PDO;
use RuntimeException;
use Throwable;

final class SyncEpfReversals extends Command
{
    protected $signature = 'sync:epf-reversals {--dry-run : Report changes without writing to Azure}';

    protected $description = 'Sync cleared LDR Earned Fee reversals from Snowflake to Azure';

    private const SOURCE = 'DP_LDR';

    private const SNOWFLAKE_SQL = <<<'SQL'
        SELECT TO_VARCHAR(ID) AS TRANSACTION_ID,
               'LLG-' || TO_VARCHAR(CONTACT_ID) AS LLG_ID, TRANS_TYPE, TO_VARCHAR(PAID_TO) AS PAID_TO,
               TO_VARCHAR(TO_DECIMAL(AMOUNT, 18, 2)) AS AMOUNT,
               TO_VARCHAR(DRAFT_DATE, 'YYYY-MM-DD') AS DRAFT_DATE,
               TO_VARCHAR(PROCESS_DATE, 'YYYY-MM-DD') AS PROCESS_DATE,
               TO_VARCHAR(CLEARED_DATE, 'YYYY-MM-DD') AS CLEARED_DATE,
               TO_VARCHAR(RETURNED_DATE, 'YYYY-MM-DD') AS RETURNED_DATE,
               MEMO, 'DP_LDR' AS SOURCE,
               IFF(ABS(AMOUNT - ROUND(AMOUNT, 2)) > 0.000000001, 1, 0) AS FRACTIONAL_CENTS
        FROM TRANSACTIONS
        WHERE CLEARED_DATE IS NOT NULL AND TRANS_TYPE = 'T' AND MEMO LIKE '%Earned Fee%'
        ORDER BY TRANS_TYPE, CLEARED_DATE, TRANSACTIONS.CONTACT_ID, ID
        SQL;

    private const PAYLOAD_COLUMNS = [
        'LLG_ID', 'TRANS_TYPE', 'PAID_TO', 'AMOUNT', 'DRAFT_DATE', 'PROCESS_DATE',
        'CLEARED_DATE', 'RETURNED_DATE', 'MEMO', 'SOURCE',
    ];

    private const JSON_COLUMNS = <<<'SQL'
        OPENJSON(CAST(? AS nvarchar(max))) WITH (
            PK int, TRANSACTION_ID nvarchar(38), LLG_ID nvarchar(50), TRANS_TYPE nvarchar(50),
            PAID_TO nvarchar(50), AMOUNT decimal(18,2), DRAFT_DATE date, PROCESS_DATE date,
            CLEARED_DATE date, RETURNED_DATE date, MEMO nvarchar(max), SOURCE nvarchar(50)
        )
        SQL;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $azure = null;
        try {
            $connector = DBConnector::fromEnvironment('ldr');
            $connector->initializeSqlServer();
            $azure = $connector->getSqlServerConnection();
            if (!$dryRun) {
                $azure->beginTransaction();
                $this->lock($azure);
            }

            $source = $this->sourceRows($connector);
            $hasTransactionId = (int) $azure->query(
                "SELECT CASE WHEN COL_LENGTH(N'dbo.TblEPFReversals', N'Transaction_ID') IS NULL THEN 0 ELSE 1 END"
            )->fetchColumn() === 1;
            $changes = self::planChanges($source, $this->azureRows($azure, $hasTransactionId));

            $this->line(sprintf(
                '%s%d source rows, %d to link, %d to update, %d to insert, %d missing from source and retained.',
                $dryRun ? '[DRY RUN] ' : '',
                count($source),
                $changes['links'],
                count($changes['updates']) - $changes['links'],
                count($changes['inserts']),
                $changes['missing'],
            ));
            if ($dryRun) {
                return self::SUCCESS;
            }

            if (!$hasTransactionId) {
                $azure->exec('ALTER TABLE dbo.TblEPFReversals ADD Transaction_ID nvarchar(38) NULL');
                $azure->exec('CREATE UNIQUE INDEX UX_TblEPFReversals_Source_Transaction_ID
                    ON dbo.TblEPFReversals ([Source], Transaction_ID) WHERE Transaction_ID IS NOT NULL');
            }
            $this->applyChanges($azure, $changes['updates'], $changes['inserts']);
            $verified = self::planChanges($source, $this->azureRows($azure, true));
            if ($verified['updates'] !== [] || $verified['inserts'] !== [] || $verified['missing'] !== $changes['missing']) {
                throw new RuntimeException('Azure did not reconcile to the Snowflake snapshot.');
            }
            $azure->commit();
            $this->info('EPF reversal sync applied and verified.');

            return self::SUCCESS;
        } catch (Throwable $error) {
            if ($azure instanceof PDO && $azure->inTransaction()) {
                $azure->rollBack();
            }
            $this->error('EPF reversal sync failed: ' . $error->getMessage());

            return self::FAILURE;
        }
    }

    private function lock(PDO $azure): void
    {
        $statement = $azure->query(<<<'SQL'
            SET NOCOUNT ON;
            DECLARE @status int;
            EXEC @status = sys.sp_getapplock @Resource = N'TblEPFReversals:DP_LDR',
                @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 0;
            SELECT @status;
            SQL);
        while ($statement->columnCount() === 0 && $statement->nextRowset()) {
            // SQL Server can return an empty result set before the lock status.
        }
        $result = $statement->fetchColumn();
        if ($result === false || (int) $result < 0) {
            throw new RuntimeException('Another LDR EPF reversal sync is running.');
        }
    }

    private function sourceRows(DBConnector $connector): array
    {
        $result = $connector->queryReadOnly(self::SNOWFLAKE_SQL);
        $rows = $result['data'] ?? [];
        if (($result['success'] ?? true) !== true || $rows === []) {
            throw new RuntimeException('LDR Snowflake returned no qualifying reversal rows.');
        }
        foreach ($rows as &$row) {
            $row = array_change_key_case($row, CASE_UPPER);
            if (!preg_match('/^[0-9]{1,38}$/D', (string) ($row['TRANSACTION_ID'] ?? ''))
                || !preg_match('/^LLG-[0-9]{1,38}$/D', (string) ($row['LLG_ID'] ?? ''))
                || !preg_match('/^-?[0-9]{1,16}\.[0-9]{2}$/D', (string) ($row['AMOUNT'] ?? ''))
                || (string) ($row['FRACTIONAL_CENTS'] ?? '') !== '0'
                || ($row['CLEARED_DATE'] ?? null) === null
                || ($row['TRANS_TYPE'] ?? null) !== 'T'
                || ($row['SOURCE'] ?? null) !== self::SOURCE
                || !str_contains((string) ($row['MEMO'] ?? ''), 'Earned Fee')) {
                throw new RuntimeException('LDR Snowflake returned a reversal with invalid fields.');
            }
            unset($row['FRACTIONAL_CENTS']);
        }
        unset($row);

        return $rows;
    }

    private function azureRows(PDO $azure, bool $hasTransactionId): array
    {
        $transactionId = $hasTransactionId ? 'Transaction_ID' : 'CAST(NULL AS nvarchar(38))';
        $query = $azure->prepare(<<<SQL
            SELECT PK, {$transactionId} AS TRANSACTION_ID, LLG_ID, Trans_Type AS TRANS_TYPE, Paid_To AS PAID_TO,
                   CONVERT(varchar(32), Amount) AS AMOUNT,
                   CONVERT(char(10), Draft_Date, 23) AS DRAFT_DATE,
                   CONVERT(char(10), Process_Date, 23) AS PROCESS_DATE,
                   CONVERT(char(10), Cleared_Date, 23) AS CLEARED_DATE,
                   CONVERT(char(10), Returned_Date, 23) AS RETURNED_DATE, Memo AS MEMO, [Source] AS SOURCE
            FROM dbo.TblEPFReversals
            WHERE [Source] = ? AND Trans_Type = 'T'
            ORDER BY PK
            SQL);
        $query->execute([self::SOURCE]);

        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function planChanges(array $source, array $existing): array
    {
        $pending = [];
        foreach ($source as $row) {
            $id = $row['TRANSACTION_ID'];
            if (isset($pending[$id])) {
                throw new RuntimeException('Duplicate Snowflake reversal transaction ID.');
            }
            $pending[$id] = $row;
        }

        $updates = [];
        $unlinked = [];
        $missing = 0;
        foreach ($existing as $row) {
            $id = $row['TRANSACTION_ID'];
            if ($id === null) {
                $unlinked[] = $row;
            } elseif (!isset($pending[$id])) {
                $missing++;
            } else {
                if (self::payload($row) !== self::payload($pending[$id])) {
                    $updates[] = ['PK' => (int) $row['PK']] + $pending[$id];
                }
                unset($pending[$id]);
            }
        }

        $byPayload = [];
        foreach ($pending as $id => $row) {
            $byPayload[self::payload($row)][] = $id;
        }
        foreach ($unlinked as $row) {
            $key = self::payload($row);
            if (empty($byPayload[$key])) {
                throw new RuntimeException('A pre-existing reversal could not be matched to Snowflake. No changes were applied.');
            }
            $id = array_shift($byPayload[$key]);
            $updates[] = ['PK' => (int) $row['PK']] + $pending[$id];
            unset($pending[$id]);
        }

        return ['updates' => $updates, 'inserts' => array_values($pending), 'links' => count($unlinked), 'missing' => $missing];
    }

    private static function payload(array $row): string
    {
        return json_encode(array_map(static fn (string $column) => $row[$column], self::PAYLOAD_COLUMNS), JSON_THROW_ON_ERROR);
    }

    private function applyChanges(PDO $azure, array $updates, array $inserts): void
    {
        $json = self::JSON_COLUMNS;
        if ($updates !== []) {
            $query = $azure->prepare(<<<SQL
                UPDATE e SET Transaction_ID = s.TRANSACTION_ID, LLG_ID = s.LLG_ID, Paid_To = s.PAID_TO,
                    Amount = s.AMOUNT, Draft_Date = s.DRAFT_DATE, Process_Date = s.PROCESS_DATE,
                    Cleared_Date = s.CLEARED_DATE, Returned_Date = s.RETURNED_DATE, Memo = s.MEMO
                FROM dbo.TblEPFReversals e JOIN {$json} s ON s.PK = e.PK AND s.SOURCE = e.[Source] AND s.TRANS_TYPE = e.Trans_Type
                SQL);
            $query->execute([json_encode($updates, JSON_THROW_ON_ERROR)]);
        }
        if ($inserts !== []) {
            $query = $azure->prepare(<<<SQL
                INSERT dbo.TblEPFReversals (Transaction_ID, LLG_ID, Trans_Type, Paid_To, Amount,
                    Draft_Date, Process_Date, Cleared_Date, Returned_Date, Memo, [Source])
                SELECT TRANSACTION_ID, LLG_ID, TRANS_TYPE, PAID_TO, AMOUNT, DRAFT_DATE,
                    PROCESS_DATE, CLEARED_DATE, RETURNED_DATE, MEMO, SOURCE
                FROM {$json}
                SQL);
            $query->execute([json_encode($inserts, JSON_THROW_ON_ERROR)]);
        }
    }
}
