<?php

namespace Cmd\Reports\Tests\Unit\Invoices;

use Cmd\Reports\Invoices\InvoiceRegistry;
use Cmd\Reports\Invoices\InvoiceRegistryGate;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GenerateLendingTowerInvoicesRegistryTest extends TestCase
{
    use LendingTowerHarness;

    private $out;
    private FakeInvoiceStore $store;
    private array $alerts = [];

    protected function setUp(): void
    {
        $this->bootHarness();
        $this->store = new FakeInvoiceStore();
    }

    protected function tearDown(): void
    {
        $this->shutHarness();
    }

    private function gate(): InvoiceRegistryGate
    {
        return new InvoiceRegistryGate(new InvoiceRegistry($this->store), function (string $m): void { $this->alerts[] = $m; });
    }

    public function test_reissue_keeps_legacy_receipt_and_delivers_one_combined_invoice(): void
    {
        $legacy = 'cmd/lending-tower-invoices/2026-09/LT-LDR-2026-09.sent.json';
        $priorPolicy = 'cmd/lending-tower-invoices/2026-09/cleared-month/LT-LDR-2026-09.sent.json';
        $this->disk()->put($legacy, '{"number":"OLD"}');
        $this->disk()->put($priorPolicy, '{"number":"PREVIOUS","status":"sent"}');
        $cmd = $this->command();

        try {
            $this->deliverLive($cmd);
            self::fail('Legacy delivery should require explicit reissue.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Use --reissue', $exception->getMessage());
        }
        self::assertSame([], $cmd->mail->sent);

        self::assertTrue($this->deliverLive($cmd, reissue: true));
        self::assertCount(1, $cmd->mail->sent);
        self::assertSame(['Lending Tower Invoice - LDR'], $cmd->mail->sent[0][1]);
        self::assertSame('Lending Tower Invoice LT-LDR-2026-09-R1 - September 2026', $cmd->mail->sent[0][3]);
        self::assertStringNotContainsStringIgnoringCase('reissued', $cmd->mail->sent[0][4]);
        self::assertStringContainsString('attached spreadsheet', $cmd->mail->sent[0][4]);
        self::assertSame(['LT-LDR-2026-09-R1.pdf', 'LT-LDR-2026-09-R1 backup.xlsx'], array_column($cmd->mail->sent[0][5], 'name'));
        self::assertTrue($this->disk()->exists('cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09-R1 backup.xlsx'));
        self::assertSame('{"number":"OLD"}', $this->disk()->get($legacy));
        self::assertSame('{"number":"PREVIOUS","status":"sent"}', $this->disk()->get($priorPolicy));
        self::assertTrue($this->deliverLive($cmd, reissue: true));
        self::assertCount(1, $cmd->mail->sent);
    }

    public function test_reissue_stops_when_the_prior_policy_delivery_is_unconfirmed(): void
    {
        $priorPolicy = 'cmd/lending-tower-invoices/2026-09/cleared-month/LT-LDR-2026-09.sent.json';
        $this->disk()->put($priorPolicy, '{"number":"PREVIOUS","status":"attempting"}');
        $cmd = $this->command();

        try {
            $this->deliverLive($cmd, reissue: true);
            self::fail('An unconfirmed prior delivery must stop a reissue.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Verify delivery before retrying', $exception->getMessage());
        }
        self::assertSame([], $cmd->mail->sent);
        self::assertSame([$priorPolicy], $this->disk()->allFiles());
    }

    public function test_switch_off_archives_without_reserving_a_number(): void
    {
        $cmd = $this->command();
        $cmd->useInvoiceGate('LDR', null);
        self::assertTrue($this->deliverLive($cmd));
        self::assertSame(0, $this->store->puts, 'nothing is written to the invoice bucket');
        self::assertSame([], $this->alerts);
        $files = $this->disk()->allFiles();
        sort($files);
        self::assertSame([
            'cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09 backup.xlsx',
            'cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09.pdf',
            'cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09.sent.json',
        ], $files);
        self::assertStringContainsString('Invoice LT-LDR-2026-09 - September 2026', $cmd->mail->sent[0]['subject'] ?? $cmd->mail->sent[0][3]);
        self::assertArrayNotHasKey('invoice_number', json_decode($this->disk()->get('cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09.sent.json'), true));
    }

    public function test_switch_on_reserves_a_pacific_dated_number_and_records_the_invoice(): void
    {
        $cmd = $this->command();
        $cmd->useInvoiceGate('LDR', $this->gate());
        self::assertTrue($this->deliverLive($cmd));

        $folder = 'lending-tower/ldr/2026/10/LT-LDR-20261001-01/';
        self::assertArrayHasKey('_reservations/LT-LDR/20261001/01.json', $this->store->objects);
        self::assertSame([$folder . 'LT-LDR-20261001-01.pdf', $folder . 'LT-LDR-20261001-01-backup.xlsx', $folder . 'record.json'], array_values(array_filter(array_keys($this->store->objects), fn ($k) => ! str_starts_with($k, '_'))));
        $record = json_decode($this->store->objects[$folder . 'record.json'], true);
        self::assertSame(['LT-LDR-20261001-01', 'lending-tower', 'ldr', 1470, 'sent', '2026-10-01', 'September 2026'], [
            $record['invoiceNumber'], $record['company'], $record['type'], $record['amount'], $record['status'], $record['invoiceDate'], $record['period'],
        ]);
        self::assertStringStartsWith('%PDF', $this->store->objects[$folder . 'LT-LDR-20261001-01.pdf']);
        $args = $cmd->mail->sent[0];
        self::assertStringContainsString('LT-LDR-20261001-01', $args['subject'] ?? $args[3]);
        // The marker is keyed by billing period and retains the registered number.
        $marker = json_decode($this->disk()->get('cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09.sent.json'), true);
        self::assertSame('LT-LDR-20261001-01', $marker['invoice_number']);
        self::assertTrue($this->disk()->exists('cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-20261001-01.pdf'));
    }

    public function test_rerun_after_a_send_reserves_nothing_and_skips(): void
    {
        $cmd = $this->command();
        $cmd->useInvoiceGate('LDR', $this->gate());
        $this->deliverLive($cmd);
        $objects = $this->store->objects;
        $again = $this->command();
        $again->useInvoiceGate('LDR', $this->gate());
        self::assertTrue($this->deliverLive($again));
        self::assertSame($objects, $this->store->objects, 'no second reservation or record');
        self::assertSame([], $again->mail->sent, 'no second email');
    }

    public function test_registry_failure_logs_loudly_and_the_invoice_still_goes_out_with_the_old_number(): void
    {
        $this->store->failAlways = true;
        $cmd = $this->command();
        $cmd->useInvoiceGate('LDR', $this->gate());
        self::assertTrue($this->deliverLive($cmd));
        self::assertNotEmpty($this->alerts);
        self::assertStringContainsString('using the OLD number', $this->alerts[0]);
        self::assertTrue($this->disk()->exists('cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09.sent.json'));
        self::assertCount(1, $cmd->mail->sent);
    }

    public function test_record_failure_after_the_send_alerts_but_does_not_fail_the_run(): void
    {
        $cmd = $this->command();
        $gate = $this->gate();
        $cmd->useInvoiceGate('LDR', $gate);
        // Reservation succeeds, then S3 goes away before the record is written.
        $this->store->objects['lending-tower/ldr/2026/10/LT-LDR-20261001-01/record.json'] = '{}';
        self::assertTrue($this->deliverLive($cmd));
        self::assertStringContainsString('NOT recorded', implode(' ', $this->alerts));
        self::assertTrue($this->disk()->exists('cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09.sent.json'));
    }

    public function test_failed_email_is_recorded_as_issued_and_its_attempt_is_retained(): void
    {
        $cmd = $this->command();
        $cmd->mail->ok = false;
        $cmd->useInvoiceGate('LDR', $this->gate());
        self::assertFalse($this->deliverLive($cmd));
        $record = json_decode($this->store->objects['lending-tower/ldr/2026/10/LT-LDR-20261001-01/record.json'], true);
        self::assertSame('issued', $record['status']);
        $attempt = json_decode($this->disk()->get('cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09.sent.json'), true);
        self::assertSame('attempting', $attempt['status']);
    }

    public function test_test_sends_and_saves_never_reserve_a_number(): void
    {
        $cmd = $this->command();
        $cmd->useInvoiceGate('LDR', $this->gate());
        $this->deliverLive($cmd, false, 'review@example.com');
        self::assertSame(0, $this->store->puts);
        self::assertTrue($cmd->mail->sent[0]['test'] ?? false, 'went out as a TEST email');
        self::assertStringStartsWith('[TEST] ', $cmd->mail->sent[0][0]);
        self::assertStringContainsString('LT-LDR-2026-09', $cmd->mail->sent[0][0]);
    }

    public function test_send_to_me_has_normal_wording_and_never_records_live_delivery(): void
    {
        $cmd = $this->command(['--send-to-me' => true]);
        $cmd->useInvoiceGate('LDR', $this->gate());
        self::assertTrue($this->deliverLive($cmd, false, 'oduai@libertydebtrelief.com'));
        self::assertCount(1, $cmd->mail->sent);
        self::assertSame(0, $this->store->puts);
        self::assertSame([], $this->disk()->allFiles());
        foreach ($cmd->mail->sent as $message) {
            self::assertStringNotContainsString('[TEST]', $message[0]);
            self::assertStringNotContainsString('<strong>TEST</strong>', $message[1]);
            self::assertStringNotContainsString('Review copy', $message[1]);
            self::assertSame(['oduai@libertydebtrelief.com'], $message[2]);
            self::assertSame([], $message[3]);
            self::assertSame([], $message[4]);
            self::assertCount(2, $message[5]);
        }
    }

    public function test_dry_run_can_email_separate_monthly_previews_only_to_oduai(): void
    {
        foreach (['2026-09' => 'September 2026', '2026-10' => 'October 2026'] as $month => $label) {
            $cmd = $this->command([
                '--month' => $month,
                '--reissue' => true,
                '--dry-run' => true,
                '--send-to-me' => true,
                '--save' => $this->root . '/unused',
            ]);
            $cmd->useInvoiceGate('LDR', $this->gate());

            self::assertSame(0, $cmd->handle());
            self::assertCount(1, $cmd->mail->sent);
            $message = $cmd->mail->sent[0];
            $number = "LT-LDR-{$month}-R1";
            self::assertSame("Lending Tower Invoice {$number} - {$label}", $message[0]);
            self::assertStringNotContainsStringIgnoringCase('reissued', $message[1]);
            self::assertStringContainsString('attached spreadsheet', $message[1]);
            self::assertSame(['oduai@libertydebtrelief.com'], $message[2]);
            self::assertSame([], $message[3]);
            self::assertSame([], $message[4]);
            self::assertSame(["{$number}.pdf", "{$number} backup.xlsx"], array_column($message[5], 'name'));
        }
        self::assertSame(0, $this->store->puts);
        self::assertSame([], $this->disk()->allFiles());
    }

    public function test_dry_run_by_itself_only_prints_totals(): void
    {
        $cmd = $this->command(['--month' => '2026-09', '--dry-run' => true]);
        self::assertSame(0, $cmd->handle());
        self::assertStringContainsString('$1,470.00', $this->out->fetch());
        self::assertSame([], $cmd->mail->sent);
        self::assertSame([], $this->disk()->allFiles());
    }

    public function test_the_real_switch_defaults_to_off(): void
    {
        self::assertNull(InvoiceRegistryGate::forGenerator('INVOICE_LT_LDR_ENABLED'));
    }

    public function test_ldr_failure_falls_back_to_the_old_number(): void
    {
        $this->store->failAlways = true;
        $cmd = $this->command();
        $cmd->useInvoiceGate('LDR', $this->gate());
        self::assertTrue($this->deliverLive($cmd));
        self::assertTrue($this->disk()->exists('cmd/lending-tower-invoices/2026-09/process-month/LT-LDR-2026-09.pdf'));
        self::assertNotEmpty($this->alerts);
    }
}
