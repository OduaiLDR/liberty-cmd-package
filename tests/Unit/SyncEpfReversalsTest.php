<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit;

use Cmd\Reports\Console\Commands\SyncEpfReversals;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class SyncEpfReversalsTest extends TestCase
{
    public function test_links_seeded_rows_and_inserts_new_transactions_once(): void
    {
        $seeded = $this->reversal('4000000000');
        $new = $this->reversal('4000000001');
        $existing = ['PK' => 23] + array_replace($seeded, ['TRANSACTION_ID' => null]);
        $changes = $this->plan([$seeded, $new], [$existing]);

        self::assertSame(1, $changes['links']);
        self::assertSame([['PK' => 23] + $seeded], $changes['updates']);
        self::assertSame([$new], $changes['inserts']);
        self::assertSame(
            ['updates' => [], 'inserts' => [], 'links' => 0, 'missing' => 0],
            $this->plan([$seeded, $new], [['PK' => 23] + $seeded, ['PK' => 24] + $new]),
        );
    }

    public function test_updates_a_late_return_in_place_and_retains_missing_history(): void
    {
        $cleared = $this->reversal('1');
        $returned = array_replace($cleared, ['RETURNED_DATE' => '2026-12-09']);
        $changes = $this->plan([$returned], [['PK' => 7] + $cleared, ['PK' => 8] + $this->reversal('2')]);

        self::assertSame([['PK' => 7] + $returned], $changes['updates']);
        self::assertSame([], $changes['inserts']);
        self::assertSame(1, $changes['missing']);
    }

    public function test_refuses_to_guess_a_transaction_id_for_an_unmatched_seeded_row(): void
    {
        $existing = ['PK' => 7] + array_replace($this->reversal('1'), ['TRANSACTION_ID' => null, 'AMOUNT' => '-90.00']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A pre-existing reversal could not be matched');
        $this->plan([$this->reversal('1')], [$existing]);
    }

    private function plan(array $source, array $existing): array
    {
        return (new ReflectionMethod(SyncEpfReversals::class, 'planChanges'))->invoke(null, $source, $existing);
    }

    private function reversal(string $id): array
    {
        return [
            'TRANSACTION_ID' => $id,
            'LLG_ID' => 'LLG-123',
            'TRANS_TYPE' => 'T',
            'PAID_TO' => '12345',
            'AMOUNT' => '-50.00',
            'DRAFT_DATE' => null,
            'PROCESS_DATE' => '2026-12-02',
            'CLEARED_DATE' => '2026-12-05',
            'RETURNED_DATE' => null,
            'MEMO' => 'Earned Fee reversal',
            'SOURCE' => 'DP_LDR',
        ];
    }
}
