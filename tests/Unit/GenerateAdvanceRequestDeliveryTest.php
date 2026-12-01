<?php

namespace Cmd\Reports\Tests\Unit;

use Cmd\Reports\Console\Commands\GenerateAdvanceRequest;
use Illuminate\Console\OutputStyle;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class GenerateAdvanceRequestDeliveryTest extends TestCase
{
    public function test_command_exposes_only_the_safe_verification_override(): void
    {
        $command = new GenerateAdvanceRequest();
        $definition = $command->getDefinition();

        self::assertTrue($definition->hasOption('month'));
        self::assertTrue($definition->hasOption('advance-month'));
        self::assertTrue($definition->hasOption('invoice-date'));
        self::assertTrue($definition->hasOption('dry-run'));
        self::assertTrue($definition->hasOption('send-to-me'));
        self::assertFalse($definition->hasOption('review'));
        self::assertFalse($definition->hasOption('sample'));
        self::assertTrue($definition->hasOption('company'));
        self::assertSame('all', $definition->getOption('company')->getDefault());
        self::assertFalse($definition->hasOption('allocation'));
        self::assertFalse($definition->hasOption('send-live'));

        $reflection = new ReflectionClass($command);
        self::assertSame(
            'oduai@libertydebtrelief.com',
            $reflection->getReflectionConstant('VERIFICATION_RECIPIENT')->getValue()
        );
    }

    public function test_email_body_is_clean_and_references_the_invoice(): void
    {
        $command = new GenerateAdvanceRequest();
        $method = (new ReflectionClass($command))->getMethod('buildEmailBody');
        $body = $method->invoke($command, '55', 'December 2026');

        self::assertStringContainsString('LDR is requesting an advance payment of $1,000,000.00', $body);
        self::assertStringContainsString('attached invoice', $body);
        self::assertStringNotContainsString('REVIEW', strtoupper($body));
        self::assertStringNotContainsString('SAMPLE', strtoupper($body));
    }

    public function test_advance_month_and_issue_date_remain_selectable(): void
    {
        $command = new GenerateAdvanceRequest();
        $command->setInput(new ArrayInput([
            '--month' => '2026-10', '--advance-month' => '2026-12', '--invoice-date' => '2026-11-01', '--send-to-me' => true,
        ], $command->getDefinition()));
        $reflection = new ReflectionClass($command);
        $defaultWindow = $reflection->getMethod('resolveMonthWindow')->invoke($command);
        $displayWindow = $reflection->getMethod('resolveMonthWindow')->invoke($command, 'advance-month', $defaultWindow);
        $issueDate = $reflection->getMethod('resolveInvoiceDate')->invoke($command);
        $invoice = $reflection->getMethod('buildInvoiceData')->invoke($command, '55', $displayWindow, $issueDate);

        self::assertSame(['label' => 'October 2026', 'start' => '2026-10-01'], $defaultWindow);
        self::assertSame('December 2026', $invoice['month']);
        self::assertSame('LDR', $invoice['program']);
        self::assertSame(1000000.0, $invoice['amount']);
        self::assertSame('November 1, 2026', $invoice['issue_date']);
        self::assertSame('LDR-ADV-20261201-55', $invoice['invoice_number']);
        self::assertFalse($invoice['sample']);
    }

    public function test_advance_month_defaults_to_the_query_month(): void
    {
        $command = new GenerateAdvanceRequest();
        $command->setInput(new ArrayInput(['--month' => '2026-10'], $command->getDefinition()));
        $method = (new ReflectionClass($command))->getMethod('resolveMonthWindow');
        $window = $method->invoke($command);
        self::assertSame($window, $method->invoke($command, 'advance-month', $window));
    }

    public function test_command_rejects_progress_law_before_delivery(): void
    {
        $command = new GenerateAdvanceRequest();
        $input = new ArrayInput([
            '--month' => '2027-01', '--company' => 'PLAW',
        ], $command->getDefinition());
        $output = new BufferedOutput();
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $output));

        self::assertSame(GenerateAdvanceRequest::FAILURE, $command->handle());
        self::assertStringContainsString('Advance requests are LDR only.', $output->fetch());
    }

    public function test_invalid_invoice_date_is_rejected_before_delivery(): void
    {
        $command = new GenerateAdvanceRequest();
        $command->setInput(new ArrayInput(['--invoice-date' => '2026-02-30'], $command->getDefinition()));
        $this->expectException(\InvalidArgumentException::class);
        (new ReflectionClass($command))->getMethod('resolveInvoiceDate')->invoke($command);
    }
}
