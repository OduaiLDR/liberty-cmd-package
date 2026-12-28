<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Unit\Pmod\Actions;

use Cmd\Reports\Pmod\Actions\AddCreditorAndExtendProgramAction;
use Cmd\Reports\Pmod\Actions\AddCreditorAndIncreasePaymentAction;
use Cmd\Reports\Pmod\Actions\RemoveCreditorAndDecreasePaymentAction;
use Cmd\Reports\Pmod\Actions\RemoveCreditorAndDecreaseTermAction;
use Cmd\Reports\Pmod\Data\PmodResult;
use Cmd\Reports\Pmod\Enums\PmodActionType;
use Cmd\Reports\Tests\Support\FakePmodExecutionGateway;
use Cmd\Reports\Tests\TestCase;

/** The statement a client attaches to a creditor request, on all four creditor actions. */
final class CreditorStatementTest extends TestCase
{
    private const ACTIONS = [
        AddCreditorAndIncreasePaymentAction::class    => PmodActionType::ADD_CREDITOR_AND_INCREASE_PAYMENT,
        AddCreditorAndExtendProgramAction::class      => PmodActionType::ADD_CREDITOR_AND_EXTEND_PROGRAM,
        RemoveCreditorAndDecreasePaymentAction::class => PmodActionType::REMOVE_CREDITOR_AND_DECREASE_PAYMENT,
        RemoveCreditorAndDecreaseTermAction::class    => PmodActionType::REMOVE_CREDITOR_AND_DECREASE_TERM,
    ];

    /** @param array<string, mixed> $overrides */
    private function runAction(string $class, FakePmodExecutionGateway $gateway, array $overrides = [], bool $live = true): PmodResult
    {
        $gateway->debts = [['id' => '9', 'creditor' => ['company_name' => 'Chase Visa']]];
        $gateway->transactions = [
            ['transaction_id' => 'd1', 'type' => 'D', 'active' => '1', 'process_date' => '2030-06-01', 'amount' => '150.00'],
            ['transaction_id' => 'd2', 'type' => 'D', 'active' => '1', 'process_date' => '2030-07-01', 'amount' => '150.00'],
        ];

        return (new $class($gateway, $live))->handle($this->makeWorkItem($overrides + [
            'actionType'        => self::ACTIONS[$class],
            'creditorChange'    => ['creditor_id' => '1', 'creditor_name' => 'Chase Visa', 'account_number' => 'ACC-1', 'balance' => '900.00'],
            'amount'            => '25.00',
            'normalizedPayload' => ['months_to_extend' => 1, 'months_to_decrease' => 1],
            'attachments'       => [['file_name' => 'chase.pdf', 'content_type' => 'application/pdf', 'content_base64' => base64_encode('%PDF statement')]],
        ]));
    }

    public function test_files_the_statement_in_forth(): void
    {
        foreach (array_keys(self::ACTIONS) as $class) {
            $gateway = new FakePmodExecutionGateway();

            $result = $this->runAction($class, $gateway);

            self::assertSame('updated', $result->status, $class);
            self::assertCount(1, $gateway->documentUploads, $class);
            self::assertSame('20', $gateway->documentUploads[0]['doc_type']);
            self::assertSame('chase.pdf', $gateway->documentUploads[0]['file_name']);
            self::assertSame('filed', $result->metadata['statement']['result']);
            self::assertStringContainsString('Statement: Uploaded (chase.pdf)', $gateway->notes[0]['content']);
            self::assertStringNotContainsString(base64_encode('%PDF statement'), (string) json_encode($result->metadata));
        }
    }

    public function test_a_statement_that_cannot_be_filed_keeps_the_change_and_asks_for_a_person(): void
    {
        foreach (array_keys(self::ACTIONS) as $class) {
            $gateway = new FakePmodExecutionGateway();
            $gateway->uploadContactDocumentException = 'Forth is down';

            $result = $this->runAction($class, $gateway);

            self::assertSame('partial_update', $result->status, $class);
            self::assertSame('statement_not_filed', $result->metadata['reason']);
            self::assertCount(1, [...$gateway->debtCalls, ...$gateway->cancelDebtCalls], $class);
            self::assertStringContainsString('Statement: Received, our team still has to add it to the documents', $gateway->notes[0]['content']);
        }
    }

    public function test_a_file_that_cannot_be_read_asks_for_a_person_too(): void
    {
        $gateway = new FakePmodExecutionGateway();

        $result = $this->runAction(AddCreditorAndExtendProgramAction::class, $gateway, [
            'attachments' => [['file_name' => 'chase.pdf', 'content_type' => null, 'content_base64' => 'not base64 !!']],
        ]);

        self::assertSame('partial_update', $result->status);
        self::assertSame([], $gateway->documentUploads);
    }

    public function test_a_request_without_a_statement_is_unchanged(): void
    {
        foreach (array_keys(self::ACTIONS) as $class) {
            $gateway = new FakePmodExecutionGateway();

            $result = $this->runAction($class, $gateway, ['attachments' => []]);

            self::assertSame('updated', $result->status, $class);
            self::assertArrayNotHasKey('statement', $result->metadata);
            self::assertStringNotContainsString('Statement', $gateway->notes[0]['content']);
        }
    }

    public function test_files_the_statement_when_a_person_has_to_finish_the_request(): void
    {
        foreach (array_keys(self::ACTIONS) as $class) {
            $gateway = new FakePmodExecutionGateway();

            $result = $this->runAction($class, $gateway, ['creditorChange' => []]);

            self::assertSame('captured_for_manual_review', $result->status, $class);
            self::assertSame('missing_creditor_info', $result->metadata['reason']);
            self::assertCount(1, $gateway->documentUploads, $class);
            self::assertStringContainsString('Statement: Uploaded (chase.pdf)', $gateway->notes[0]['content']);
        }
    }

    public function test_uploads_nothing_when_the_action_is_not_live(): void
    {
        foreach (array_keys(self::ACTIONS) as $class) {
            foreach ([[['dryRun' => true], true], [[], false]] as [$overrides, $live]) {
                $gateway = new FakePmodExecutionGateway();

                $result = $this->runAction($class, $gateway, $overrides, $live);

                self::assertSame([], $gateway->documentUploads, $class);
                self::assertSame('not_live', $result->metadata['statement']['result']);
                self::assertSame('chase.pdf', $result->metadata['statement']['files'][0]['file_name']);
            }
        }
    }
}
