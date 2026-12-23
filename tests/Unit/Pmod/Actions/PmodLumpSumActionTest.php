<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit\Pmod\Actions;

use Cmd\Reports\Pmod\Actions\PmodLumpSumAction;
use Cmd\Reports\Pmod\Data\PmodResult;
use Cmd\Reports\Pmod\Enums\PmodActionType;
use Cmd\Reports\Tests\Support\FakePmodExecutionGateway;
use Cmd\Reports\Tests\TestCase;

final class PmodLumpSumActionTest extends TestCase
{
    private function handle(FakePmodExecutionGateway $gateway): PmodResult
    {
        return (new PmodLumpSumAction($gateway, allowLiveDraftUpdates: true))->handle($this->makeWorkItem([
            'actionType' => PmodActionType::PMOD_LUMP_SUM,
            'settlementIds' => ['set-8', 'set-9'],
            'totalAmount' => '500.00',
            'targetDates' => ['2026-06-15'],
        ]));
    }

    public function test_creates_the_draft_and_voids_the_settlements(): void
    {
        $gateway = new FakePmodExecutionGateway();

        self::assertSame('updated', $this->handle($gateway)->status);
        self::assertStringContainsString('Settlements Voided: 2', $gateway->notes[0]['content']);
        self::assertStringNotContainsString('could not be voided', $gateway->notes[0]['content']);
    }

    public function test_a_settlement_that_fails_to_void_is_reported(): void
    {
        $gateway = new FakePmodExecutionGateway();
        $gateway->failingVoids = ['set-9'];

        self::assertSame('partial_update', $this->handle($gateway)->status);
        self::assertStringContainsString('Settlements Voided: 1', $gateway->notes[0]['content']);
        self::assertStringContainsString('Settlement set-9 could not be voided', $gateway->notes[0]['content']);
    }
}
