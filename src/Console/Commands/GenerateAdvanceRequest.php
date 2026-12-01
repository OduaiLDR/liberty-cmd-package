<?php

namespace Cmd\Reports\Console\Commands;

use Cmd\Reports\Services\AdvanceRequestInvoiceBuilder;
use Cmd\Reports\Services\AdvanceRequestRegistration;
use Cmd\Reports\Services\DBConnector;
use Cmd\Reports\Services\EmailSenderService;
use Cmd\Reports\Services\ReviewInvoiceNumbers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class GenerateAdvanceRequest extends Command
{
    protected $signature = 'Generate:advance-request
                            {--month= : Default advance month as YYYY-MM (defaults to previous calendar month)}
                            {--advance-month= : Override the advance month displayed on the email and invoice, as YYYY-MM}
                            {--invoice-date= : Invoice issue date as YYYY-MM-DD (defaults to today)}
                            {--review-terms : Use company-to-company review numbering; requires --send-to-me or --dry-run}
                            {--company=all : Send the LDR advance; accepts LDR or all}
                            {--dry-run : Calculate and display results without sending email}
                            {--send-to-me : Send only to oduai@libertydebtrelief.com instead of TblReports recipients}';

    protected $description = 'Generate and email the monthly LDR advance request.';

    private const VERIFICATION_RECIPIENT = 'oduai@libertydebtrelief.com';
    private const LDR_SENDER = 'NGF@libertydebtrelief.com';
    private const ADVANCE_TOTAL = 1000000.0;

    private ?AdvanceRequestRegistration $registration = null;
    private ?ReviewInvoiceNumbers $reviewNumbers = null;

    public function useReviewInvoiceNumbers(ReviewInvoiceNumbers $numbers): void
    {
        $this->reviewNumbers = $numbers;
    }

    /** Inject a registration (tests). */
    public function useRegistration(?AdvanceRequestRegistration $registration): void
    {
        $this->registration = $registration;
    }

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        if (!in_array($company, ['ALL', 'LDR'], true)) {
            $this->error('Advance requests are LDR only. Use --company=LDR or omit the option.');
            return Command::FAILURE;
        }
        $advanceWindow = $this->resolveMonthWindow('advance-month', $this->resolveMonthWindow());
        $invoiceDate = $this->resolveInvoiceDate();
        $monthLabel = $advanceWindow['label'];
        $this->info('[INFO] Advance month: ' . $monthLabel . '; invoice date: ' . $invoiceDate->format('Y-m-d'));

        $sendToMe = (bool) $this->option('send-to-me');
        $isDryRun = (bool) $this->option('dry-run');
        $reviewTerms = (bool) $this->option('review-terms');
        if ($reviewTerms && !$sendToMe && !$isDryRun) {
            $this->error('--review-terms requires --send-to-me or --dry-run; scheduled live delivery is unchanged.');
            return Command::FAILURE;
        }

        try {
            $azure = DBConnector::fromEnvironment('ldr');
            $azure->initializeSqlServer();
            $tranche = $this->fetchNextTranche($azure);
        } catch (\Throwable $e) {
            $this->error('Advance tranche lookup failed: ' . $e->getMessage());
            Log::error('GenerateAdvanceRequest: tranche lookup failed', ['exception' => $e]);
            return Command::FAILURE;
        }

        $this->info(sprintf('[INFO] LDR advance: $%s | Tranche %s', number_format(self::ADVANCE_TOTAL, 2), $tranche));
        $invoice = $this->buildInvoiceData($tranche, $advanceWindow, $invoiceDate);
        if ($reviewTerms) {
            $invoice = $this->applyReviewNumber($invoice, $invoiceDate, !$isDryRun);
        }

        // Only live sends reserve a production invoice number.
        $registeredNumber = null;
        if (! $isDryRun && ! $sendToMe) {
            $this->registration ??= AdvanceRequestRegistration::fromEnv(function (string $message, array $context): void {
                $this->error('[INVOICE REGISTRY] ' . $message);
                Log::error('[INVOICE REGISTRY] ' . $message, $context);
            });
            $registeredNumber = $this->registration->reserve('LDR', $monthLabel, $tranche, (string) $invoice['issue_date']);
            if ($registeredNumber !== null) {
                $invoice['invoice_number'] = $registeredNumber;
            }
        }

        $pdfBytes = (new AdvanceRequestInvoiceBuilder())->build($invoice);
        $filename = $invoice['invoice_number'] . '.pdf';
        if ($isDryRun || $sendToMe) {
            $path = $this->writeInvoicePreview($filename, $pdfBytes);
            $this->info("[INFO] Invoice PDF written to {$path}");
        }
        if ($isDryRun) {
            $this->info('[DRY RUN] Invoice PDF generated; no email sent.');
            return Command::SUCCESS;
        }

        $email = new EmailSenderService('MS');
        $sender = (string) env('ADVANCE_REQUEST_LDR_FROM', self::LDR_SENDER);
        $subject = 'LDR Advance Request';
        $body = $this->buildEmailBody($tranche, $monthLabel);
        $attachments = [[
            'name' => $filename,
            'contentType' => 'application/pdf',
            'contentBytes' => base64_encode($pdfBytes),
        ]];
        if ($sendToMe) {
            $sent = $email->sendMailHtml($subject, $body, [self::VERIFICATION_RECIPIENT], [], [], $attachments, $sender);
            $recipientDescription = self::VERIFICATION_RECIPIENT;
        } else {
            $sent = $email->sendMailUsingTblReportsHtml(
                $azure,
                ['AdvanceRequest'],
                ['LDR'],
                $subject,
                $body,
                $attachments,
                false,
                true,
                $sender
            );
            $recipientDescription = 'TblReports recipients';
        }

        if ($registeredNumber !== null) {
            $this->registration->record('LDR', $registeredNumber, self::ADVANCE_TOTAL, $sent ? 'sent' : 'issued', $pdfBytes, $monthLabel, $tranche, (string) $invoice['issue_date']);
        }
        if ($sent) {
            $this->info("[INFO] LDR advance request sent to {$recipientDescription}.");
            return Command::SUCCESS;
        }

        $this->error('[ERROR] LDR advance request email failed.');
        return Command::FAILURE;
    }

    private function resolveMonthWindow(string $option = 'month', ?array $fallback = null): array
    {
        $month = $this->option($option);
        if ($month === null && $fallback !== null) {
            return $fallback;
        }
        if ($month !== null && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $month)) {
            throw new \InvalidArgumentException("Invalid --{$option} value '{$month}', expected YYYY-MM.");
        }

        $start = $month !== null
            ? \Carbon\Carbon::createFromFormat('Y-m-d', $month . '-01')->startOfMonth()
            : now()->subMonthNoOverflow()->startOfMonth();

        return [
            'label' => $start->format('F Y'),
            'start' => $start->format('Y-m-d'),
        ];
    }

    private function resolveInvoiceDate(): \DateTimeInterface
    {
        $value = $this->option('invoice-date');
        if ($value === null) {
            return now();
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException('Invalid --invoice-date; expected a valid YYYY-MM-DD date.');
        }
        return $date;
    }

    private function fetchNextTranche(DBConnector $connector): string
    {
        $result = $connector->querySqlServer(
            'SELECT COALESCE(MAX(Tranche), 0) + 1 AS NEXT_TRANCHE FROM dbo.TblDebtTrancheSales'
        );
        $this->assertQuerySucceeded($result, 'next tranche calculation');
        return (string) ($result['data'][0]['NEXT_TRANCHE'] ?? $result['data'][0]['Next_Tranche'] ?? 1);
    }

    private function buildEmailBody(string $tranche, string $month): string
    {
        $formattedAmount = '$' . number_format(self::ADVANCE_TOTAL, 2);

        return '<div style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.6; color: #222;">'
            . '<p style="margin: 0 0 18px 0;">James,</p>'
            . '<p style="margin: 0 0 18px 0;">'
            . 'LDR is requesting an advance payment of ' . $formattedAmount
            . ' toward the sale of Tranche ' . $tranche . ' for ' . $month
            . ' enrollments, which will be processed later this month.'
            . '</p>'
            . '<p style="margin: 0 0 18px 0;">'
            . 'Please process this request and wire the funds at your earliest convenience.'
            . '</p>'
            . '<p style="margin: 0 0 18px 0;">Please refer to the attached invoice for the request summary and wire instructions.</p>'
            . '<p style="margin: 0;">Thanks</p>'
            . '</div>';
    }

    private function buildInvoiceData(string $tranche, array $window, ?\DateTimeInterface $invoiceDate = null): array
    {
        $trancheToken = preg_replace('/[^A-Za-z0-9]+/', '-', strtoupper($tranche)) ?: 'UNKNOWN';

        return [
            'program' => 'LDR',
            'amount' => self::ADVANCE_TOTAL,
            'tranche' => $tranche,
            'month' => $window['label'],
            'invoice_number' => sprintf('LDR-ADV-%s-%s', str_replace('-', '', $window['start']), $trancheToken),
            'issue_date' => ($invoiceDate ?? now())->format('F j, Y'),
            'sample' => false,
        ];
    }

    private function applyReviewNumber(array $invoice, \DateTimeInterface $date, bool $reserve): array
    {
        $this->reviewNumbers ??= ReviewInvoiceNumbers::fromLocalStorage();
        $invoice['invoice_number'] = $this->reviewNumbers->next('LDR', 'NGF', $date->format('Y-m-d'), $reserve);
        return $invoice;
    }

    private function writeInvoicePreview(string $filename, string $pdfBytes): string
    {
        $directory = storage_path('app/advance-request-invoices');
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException("Unable to create invoice preview directory: {$directory}");
        }

        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        if (file_put_contents($path, $pdfBytes) === false) {
            throw new \RuntimeException("Unable to write invoice preview: {$path}");
        }

        return $path;
    }

    private function assertQuerySucceeded(array $result, string $operation): void
    {
        if (($result['success'] ?? true) === false) {
            throw new \RuntimeException("{$operation} failed: " . ($result['error'] ?? 'unknown database error'));
        }
    }
}
