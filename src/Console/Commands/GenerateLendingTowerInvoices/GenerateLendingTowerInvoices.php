<?php

namespace Cmd\Reports\Console\Commands\GenerateLendingTowerInvoices;

use Cmd\Reports\Invoices\InvoiceRegistryGate;
use Cmd\Reports\Services\DBConnector;
use Cmd\Reports\Services\EmailSenderService;
use Cmd\Reports\Services\GraphMailboxClient;
use Cmd\Reports\Services\ReviewInvoiceNumbers;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Bills LDR and Progress Law separately at 7% using the first-payment clearing month. */
class GenerateLendingTowerInvoices extends Command
{
    protected $signature = 'reports:generate-lending-tower-invoices
                            {--month= : First-payment clearing month, YYYY-MM (defaults to previous month)}
                            {--company=all : Generate separate LDR and PLAW invoices, or select one company}
                            {--dry-run : Calculate and print the figures without creating or sending anything}
                            {--save= : Write the PDFs and backup workbooks instead of emailing}
                            {--send-to-me : Send only to oduai@libertydebtrelief.com}
                            {--review-terms : Use company-to-company numbers for private or saved previews}
                            {--test-to= : Email only to this address, marked TEST}
                            {--reissue : Replace earlier invoices for the month under the cleared-month policy}
                            {--force : Resend a completed cleared-month invoice}';

    protected $description = 'Generate separate Lending Tower invoices for LDR and Progress Law at 7%.';

    private const TIMEZONE = 'America/Los_Angeles';
    private const FEE_BASIS_POINTS = 700;

    private ?ReviewInvoiceNumbers $reviewNumbers = null;

    public function useReviewInvoiceNumbers(ReviewInvoiceNumbers $numbers): void
    {
        $this->reviewNumbers = $numbers;
    }


    /**
     * Issuer and bill-to blocks, from cmd-runner's ExpenseInvoiceService::BILL_TO (confirmed by Bryan
     * for the expense invoices); the package cannot read app code, so keep them in step. That source
     * has no city for Lending Tower; its head office is Newport Beach (checked 2026-09-24).
     */
    private const LENDING_TOWER = ['name' => 'Lending Tower', 'lines' => ['5000 Birch St Suite 3000', 'Newport Beach, CA 92660']];

    private const BILL_TO = [
        'PLAW' => ['name' => 'Progress Law', 'lines' => ['3030 Euclid Ave Suite LL1', 'Cleveland, OH 44115']],
        'LDR' => ['name' => 'Liberty Debt Relief', 'lines' => ['333 City Blvd W 17th Fl', 'Orange, CA 92868']],
    ];

    private const INVOICE_PREFIX = ['PLAW' => 'LT-PL', 'LDR' => 'LT-LDR'];

    /**
     * Each company has its own registry switch and number series. Only live sends are registered.
     */
    private const REGISTRY_SERIES = ['PLAW' => 'LT-PL', 'LDR' => 'LT-LDR'];

    private const REGISTRY_SWITCH = ['PLAW' => 'INVOICE_LT_PL_ENABLED', 'LDR' => 'INVOICE_LT_LDR_ENABLED'];

    /** @var array<string, InvoiceRegistryGate|null> */
    private array $gates = [];

    /** TblReports.Report_Name rows holding each invoice's To / CC / BCC for live sends. */
    private const REPORT_NAMES = [
        'PLAW' => 'Lending Tower Invoice - Progress Law',
        'LDR' => 'Lending Tower Invoice - LDR',
    ];

    /**
     * Default sender for live invoices, overridden by LENDING_TOWER_INVOICE_FROM. The invoice prints
     * the same address as its contact, so it never tells a client to write to a mailbox that cannot
     * receive mail.
     */
    private const INVOICE_CONTACT = 'invoices@lendingtower.com';

    /** Where live sends are archived on the local disk (storage/app/private), next to the expense invoices. */
    private const ARCHIVE_PREFIX = 'cmd/lending-tower-invoices';

    private const CLEARED_ENROLLMENTS_SQL = <<<'SQL'
        SELECT e.LLG_ID, e.Client,
               CASE WHEN UPPER(COALESCE(e.Enrollment_Plan, '')) LIKE '%PROGRESS%'
                          OR UPPER(COALESCE(e.Enrollment_Plan, '')) LIKE 'PLAW%'
                          OR (EXISTS (SELECT 1 FROM TblContactsPLAW p WHERE p.LLG_ID = e.LLG_ID)
                              AND NOT EXISTS (SELECT 1 FROM TblContactsLDR l WHERE l.LLG_ID = e.LLG_ID))
                     THEN 'Progress Law' ELSE 'LDR' END AS Program,
               CONVERT(char(10), e.First_Payment_Cleared_Date, 23) AS First_Payment_Cleared_Date,
               CASE WHEN e.Sold_Debt IS NULL THEN 'Debt_Amount' ELSE 'Sold_Debt' END AS Debt_Source,
               CAST(COALESCE(e.Sold_Debt, e.Debt_Amount) AS DECIMAL(18,2)) AS Debt_Basis
        FROM TblEnrollment e
        WHERE e.First_Payment_Cleared_Date >= ?
          AND e.First_Payment_Cleared_Date < ?
          AND (EXISTS (SELECT 1 FROM TblContactsLDR l WHERE l.LLG_ID = e.LLG_ID)
               OR EXISTS (SELECT 1 FROM TblContactsPLAW p WHERE p.LLG_ID = e.LLG_ID))
        ORDER BY e.First_Payment_Cleared_Date, e.LLG_ID
        SQL;

    /** Inject a registry gate (tests); null forces the old behaviour for that company. */
    public function useInvoiceGate(string $company, ?InvoiceRegistryGate $gate): void
    {
        $this->gates[$company] = $gate;
    }

    private function invoiceGate(string $company): ?InvoiceRegistryGate
    {
        if (! isset(self::REGISTRY_SWITCH[$company])) {
            return null;
        }

        return $this->gates[$company] ??= InvoiceRegistryGate::forGenerator(
            self::REGISTRY_SWITCH[$company],
            alert: function (string $message, array $context): void {
                $this->error('[INVOICE REGISTRY] ' . $message);
                Log::error('[INVOICE REGISTRY] ' . $message, $context);
            }
        );
    }

    private function archiveFolder(array $period): string
    {
        return self::ARCHIVE_PREFIX . '/' . $period['suffix'] . '/cleared-month';
    }

    private function sentMarker(string $company, array $period): string
    {
        return $this->archiveFolder($period) . '/' . self::INVOICE_PREFIX[$company] . '-' . $period['suffix'] . '.sent.json';
    }

    private function hasLegacyDelivery(array $period): bool
    {
        $disk = Storage::disk('local');
        $folder = self::ARCHIVE_PREFIX . '/' . $period['suffix'];
        foreach (self::INVOICE_PREFIX as $prefix) {
            if ($disk->exists("{$folder}/{$prefix}-{$period['suffix']}.sent.json")) {
                return true;
            }
        }
        return $disk->exists($folder . '/preliminary/delivery.json');
    }

    private function shouldSend(string $company, array $period, bool $reissue): bool
    {
        $disk = Storage::disk('local');
        $marker = $this->sentMarker($company, $period);
        if (!$disk->exists($marker)) {
            return true;
        }
        $receipt = json_decode($disk->get($marker), true, 512, JSON_THROW_ON_ERROR);
        if (($receipt['status'] ?? null) !== 'sent') {
            throw new RuntimeException("A delivery attempt is recorded for {$company}. Verify delivery before retrying.");
        }
        if (!$reissue && $this->option('force')) {
            return true;
        }

        $this->warn("[SKIP] {$company} {$period['month']} was already sent under the cleared-month policy.");
        return false;
    }

    /** @return array{gate: InvoiceRegistryGate, series: string, number: string, date: string}|null */
    private function registerNumber(string $company, array $period): ?array
    {
        $gate = $this->invoiceGate($company);
        if ($gate === null) {
            return null;
        }
        $date = $period['issue_date_iso'];
        $series = self::REGISTRY_SERIES[$company];
        $number = $gate->reserve($series, $date, ['generator' => 'lending-tower-invoices', 'company' => $company, 'period' => $period['month']]);

        return $number === null ? null : ['gate' => $gate, 'series' => $series, 'number' => $number, 'date' => $date];
    }

    /** @param array<string, string> $files */
    private function recordRegistered(array $registered, string $status, array $files, array $period, int $cents, array $extra = []): void
    {
        $number = $registered['number'];
        $registered['gate']->record($registered['series'], $number, [
            'amount' => $cents / 100,
            'invoiceDate' => $registered['date'],
            'status' => $status,
            'generator' => 'lending-tower-invoices',
            'period' => $period['month'],
        ] + $extra, [
            ['name' => "{$number}.pdf", 'kind' => 'pdf', 'bytes' => $files["{$number}.pdf"], 'contentType' => 'application/pdf'],
            ['name' => "{$number}-backup.xlsx", 'kind' => 'backup', 'bytes' => $files["{$number} backup.xlsx"], 'contentType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        ]);
    }

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $saveDir = trim((string) $this->option('save'));
        $testTo = trim((string) $this->option('test-to'));
        if ($this->option('send-to-me')) {
            if ($testTo !== '' && strcasecmp($testTo, 'oduai@libertydebtrelief.com') !== 0) {
                throw new \InvalidArgumentException('--send-to-me cannot be combined with a different --test-to recipient.');
            }
            $testTo = 'oduai@libertydebtrelief.com';
        }
        $live = ! $dryRun && $saveDir === '' && $testTo === '';
        if ($this->usingReviewTerms() && ($live || ($testTo !== '' && strcasecmp($testTo, 'oduai@libertydebtrelief.com') !== 0))) {
            $this->error('--review-terms is restricted to --send-to-me, --save or --dry-run; scheduled live delivery is unchanged.');
            return self::FAILURE;
        }

        if ($testTo !== '' && filter_var($testTo, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("--test-to must be an email address, got '{$testTo}'.");

            return self::FAILURE;
        }

        if ($live && ! filter_var(env('LENDING_TOWER_INVOICES_LIVE', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->error('Live sending is off. Use --dry-run, --save=DIR or --test-to=ADDRESS, or set '
                . 'LENDING_TOWER_INVOICES_LIVE=true once the invoices are approved.');

            return self::FAILURE;
        }

        $lock = $dryRun ? null : Cache::lock($live ? 'lending-tower-invoices' : 'lending-tower-invoices-review', 1800);
        if ($lock !== null && ! $lock->get()) {
            $this->error('Another Lending Tower invoice run is in progress.');

            return self::FAILURE;
        }

        try {
            [$start, $end, $label] = $this->resolvePeriod((string) $this->option('month'));
            $companies = $this->resolveCompanies((string) $this->option('company'));
            $period = $this->periodDetails($start, $end);
            $reissue = (bool) $this->option('reissue');
            if ($reissue && $this->option('force')) {
                throw new RuntimeException('--reissue cannot be combined with --force.');
            }

            $this->info("Lending Tower invoices for {$label} ({$start} to {$period['last_day']}, " . self::TIMEZONE . ')');
            $today = (new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE)))->format('Y-m-d');
            if ($end > $today) {
                if ($live) {
                    throw new RuntimeException("{$label} has not ended yet. Refusing to bill a partial month.");
                }
                $this->warn('[WARN] This month has not ended yet, so the figures are partial.');
            }

            $azure = DBConnector::fromEnvironment('ldr');
            $azure->initializeSqlServer();
            $enrollments = $this->sqlServerRows($azure, self::CLEARED_ENROLLMENTS_SQL, [$start, $end]);
            $invoices = array_intersect_key($this->summarizeEnrollments($enrollments), array_fill_keys($companies, true));
            foreach ($invoices as $company => $invoice) {
                $this->printInvoice($company, $invoice);
            }
            if ($dryRun) {
                return self::SUCCESS;
            }

            return $this->deliver($invoices, $period, $azure, $saveDir, $testTo, $live, $reissue)
                ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('Lending Tower invoices failed: ' . $e->getMessage());
            Log::error('GenerateLendingTowerInvoices failed', ['exception' => $e]);

            return self::FAILURE;
        } finally {
            $lock?->release();
        }
    }

    // -------------------------------------------------------------------------
    // Period and options
    // -------------------------------------------------------------------------

    /**
     * @return array{0: string, 1: string, 2: string} Inclusive start and exclusive end as Y-m-d,
     *                                                and a label such as "August 2026".
     */
    private function resolvePeriod(string $month): array
    {
        $tz = new DateTimeZone(self::TIMEZONE);

        if ($month === '') {
            $first = (new DateTimeImmutable('first day of this month', $tz))->modify('-1 month');
        } elseif (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1) {
            $first = new DateTimeImmutable($month . '-01', $tz);
        } else {
            throw new RuntimeException("--month must be YYYY-MM, got '{$month}'.");
        }

        $first = $first->setTime(0, 0);
        $next = $first->modify('first day of next month');

        return [$first->format('Y-m-d'), $next->format('Y-m-d'), $first->format('F Y')];
    }

    /**
     * Shared billing-period labels and the first-of-month issue date.
     *
     * @return array{month: string, range: string, last_day: string, suffix: string, issue_date: string, issue_date_iso: string, due_date: string}
     */
    private function periodDetails(string $start, string $end): array
    {
        $first = new DateTimeImmutable($start);
        $issue = new DateTimeImmutable($end);
        $last = $issue->modify('-1 day');

        return [
            'month' => $first->format('F Y'),
            'range' => $first->format('F j') . ' - ' . $last->format('j, Y'),
            'last_day' => $last->format('Y-m-d'),
            'suffix' => $first->format('Y-m'),
            'issue_date' => $issue->format('F j, Y'),
            'issue_date_iso' => $end,
            'due_date' => 'Upon Receipt',
        ];
    }

    /** @return list<string> */
    private function resolveCompanies(string $option): array
    {
        $company = strtoupper(trim($option));
        return match ($company) {
            '', 'ALL' => ['LDR', 'PLAW'],
            'LDR', 'PLAW' => [$company],
            default => throw new RuntimeException("--company must be PLAW, LDR or all, got '{$option}'."),
        };
    }

    private function summarizeEnrollments(array $enrollments): array
    {
        if ($this->duplicateValues(array_column($enrollments, 'LLG_ID')) !== []) {
            throw new RuntimeException('Enrollment query returned duplicate clients; invoices were not generated.');
        }
        $programs = ['LDR' => [], 'PLAW' => []];
        foreach ($enrollments as $row) {
            $company = match ($row['Program'] ?? '') {
                'LDR' => 'LDR',
                'Progress Law' => 'PLAW',
                default => throw new RuntimeException('Enrollment has an unrecognized program.'),
            };
            $programs[$company][] = $row;
        }

        $invoices = [];
        foreach ($programs as $company => $rows) {
            $basis = $this->sumBasis($rows, $company . ' enrollment');
            $invoices[$company] = [
                'enrollments' => $rows,
                'basis_cents' => $basis['cents'],
                'missing_basis' => $basis['missing'],
                'total_cents' => $this->enrollmentFee($basis['cents']),
            ];
        }
        return $invoices;
    }

    private function printInvoice(string $company, array $invoice): void
    {
        $this->newLine();
        $this->line('<options=bold>' . self::BILL_TO[$company]['name'] . '</>');
        $this->row('First payments cleared', number_format(count($invoice['enrollments'])));
        $this->row('Debt basis', $this->money($invoice['basis_cents']));
        $this->row('Fee at ' . $this->rateLabel(), $this->money($invoice['total_cents']));
        if ($invoice['missing_basis'] !== []) {
            $this->warn(sprintf('[WARN] %d enrollment(s) have neither Sold_Debt nor Debt_Amount and count as $0.', count($invoice['missing_basis'])));
        }
    }

    private function enrollmentDocument(string $company, array $invoice, array $period, ?string $registered, bool $reissue): array
    {
        $number = $registered ?? self::INVOICE_PREFIX[$company] . '-' . $period['suffix'] . ($reissue ? '-R1' : '');
        $notes = [
            'Fees are based on sold debt, or enrolled debt where no sold debt is recorded.',
            "Please include invoice number {$number} with your payment. Questions: " . $this->liveSender(),
        ];
        if ($reissue) {
            array_unshift($notes, 'Reissued using first payments cleared during the billing month. The reissued LDR and Progress Law invoices together replace any earlier Lending Tower invoice for this billing period.');
        }

        return $this->documentBase($company, $number, $period) + [
            'columns' => ['quantity' => 'Debt basis', 'rate' => 'Rate'],
            'lines' => [[
                'description' => 'Enrollment fee',
                'detail' => number_format(count($invoice['enrollments'])) . " first payments cleared in {$period['month']}",
                'quantity' => $this->money($invoice['basis_cents']),
                'rate' => $this->rateLabel(),
                'amount' => $this->money($invoice['total_cents']),
            ]],
            'totals' => [],
            'total_due' => $this->money($invoice['total_cents']),
            'notes' => $notes,
        ];
    }

    private function enrollmentBackup(string $company, array $invoice, array $period, string $number): string
    {
        $title = "Lending Tower invoice {$number}: " . self::BILL_TO[$company]['name'] . ", {$period['month']}";
        $book = new InvoiceBackupWorkbook();
        $book->addSheet(
            'Enrollments',
            $title,
            sprintf(
                '%s first payments cleared, debt basis %s, fee at %s = %s',
                number_format(count($invoice['enrollments'])),
                $this->money($invoice['basis_cents']),
                $this->rateLabel(),
                $this->money($invoice['total_cents'])
            ),
            ['LLG ID', 'Client', 'First Payment Cleared', 'Debt Source', 'Debt Basis'],
            array_map(fn (array $row): array => [
                (string) $row['LLG_ID'],
                (string) ($row['Client'] ?? ''),
                (string) ($row['First_Payment_Cleared_Date'] ?? ''),
                (string) ($row['Debt_Source'] ?? ''),
                $this->dollars($row['Debt_Basis'] ?? null),
            ], $invoice['enrollments']),
            [4]
        );

        return $book->toBytes();
    }

    private function rateLabel(): string
    {
        return rtrim(rtrim(number_format(self::FEE_BASIS_POINTS / 100, 2), '0'), '.') . '%';
    }

    private function usingReviewTerms(): bool
    {
        return $this->input !== null && (bool) $this->option('review-terms');
    }

    // -------------------------------------------------------------------------
    // Documents and delivery
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function documentBase(string $company, string $number, array $period): array
    {
        return [
            'number' => $number,
            'issue_date' => $period['issue_date'],
            'due_date' => $period['due_date'],
            'terms' => 'Upon Receipt',
            'period' => $period['range'],
            'from' => self::LENDING_TOWER + ['email' => $this->liveSender()],
            'bill_to' => self::BILL_TO[$company],
            'logo_data_uri' => null,
        ];
    }

    /**
     * Render each invoice and its backup, then save, test-send or send live.
     *
     * @param  array<string, array<string, mixed>>  $invoices
     */
    private function deliver(array $invoices, array $period, DBConnector $azure, string $saveDir, string $testTo, bool $live, bool $reissue = false): bool
    {
        $needsReissue = $live && !$reissue && $this->hasLegacyDelivery($period);
        $renderer = new InvoicePdf($this->pdfWorkDir());
        $logo = $this->logoDataUri();
        $allSent = true;
        foreach ($invoices as $company => $invoice) {
            if ($live && !$this->shouldSend($company, $period, $reissue)) {
                continue;
            }
            if ($needsReissue) {
                throw new RuntimeException('A prior invoice or early send exists for this period. Use --reissue to replace it under the cleared-month policy.');
            }
            $registered = $live ? $this->registerNumber($company, $period) : null;
            $reviewNumber = null;
            if ($this->usingReviewTerms()) {
                $this->reviewNumbers ??= ReviewInvoiceNumbers::fromLocalStorage();
                $reviewNumber = $this->reviewNumbers->next('LT', $company === 'PLAW' ? 'PL' : 'LDR',
                    $period['issue_date_iso'], $testTo !== '');
            }
            $document = $this->enrollmentDocument($company, $invoice, $period, $reviewNumber ?? $registered['number'] ?? null, $reissue);
            $document['logo_data_uri'] = $logo;
            $number = $document['number'];
            $files = [
                "{$number}.pdf" => $renderer->render($document),
                "{$number} backup.xlsx" => $this->enrollmentBackup($company, $invoice, $period, $number),
            ];

            if ($saveDir !== '') {
                $this->saveFiles($saveDir, $files);
            }
            if ($testTo !== '') {
                $allSent = $this->sendTest($company, $document, $files, $period, $testTo, $reissue) && $allSent;
            } elseif ($live) {
                $allSent = $this->sendLive($company, $document, $files, $period, $azure, $registered, $invoice['total_cents'], $reissue) && $allSent;
            }
        }

        return $allSent;
    }

    /** @param array<string, string> $files */
    private function sendTest(string $company, array $document, array $files, array $period, string $to, bool $reissue): bool
    {
        $unmarked = (bool) $this->option('send-to-me');
        $notice = $unmarked ? null : sprintf(
            'Review copy sent only to %s, from the same mailbox as the real invoice. The real one goes to the recipients in TblReports under "%s".',
            $to,
            self::REPORT_NAMES[$company]
        );

        $sent = $this->mailer()->sendMailHtml(
            ($unmarked ? '' : '[TEST] ') . $this->subject($document, $period, $reissue),
            $this->emailBody($company, $document, $period, $notice, $reissue),
            [$to],
            [],
            [],
            $this->attachments($files),
            $this->liveSender()
        );

        $sent
            ? $this->info(($unmarked ? '[INFO] ' : '[TEST] ') . "{$document['number']} ({$document['total_due']}) sent only to {$to}")
            : $this->error("[ERROR] Invoice email for {$document['number']} was not sent; see laravel.log for the Graph error.");

        return $sent;
    }

    /** @param array<string, string> $files */
    private function sendLive(string $company, array $document, array $files, array $period, DBConnector $azure, ?array $registered, int $totalCents, bool $reissue): bool
    {
        $number = $document['number'];
        $disk = Storage::disk('local');
        $folder = $this->archiveFolder($period);
        $marker = $this->sentMarker($company, $period);
        foreach ($files as $name => $bytes) {
            if (!$disk->put("{$folder}/{$name}", $bytes)) {
                throw new RuntimeException("Could not archive {$name} before delivery.");
            }
        }

        // Once the provider call starts, a timeout may have delivered the invoice.
        $receipt = [
            'number' => $number,
            'status' => 'attempting',
            'attempted_at' => (new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE)))->format(DATE_ATOM),
            'total_due' => $document['total_due'],
            'report_name' => self::REPORT_NAMES[$company],
            'from' => $this->liveSender(),
            'billing_policy' => 'first-payment-cleared-month-v1',
            'reissue' => $reissue,
        ] + ($registered === null ? [] : ['invoice_number' => $number]);
        if (!$disk->put($marker, json_encode($receipt, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Could not archive the invoice attempt before delivery.');
        }

        $sent = $this->mailer()->sendMailUsingTblReportsHtml(
            $azure,
            [self::REPORT_NAMES[$company]],
            [],
            $this->subject($document, $period, $reissue),
            $this->emailBody($company, $document, $period, null, $reissue),
            $this->attachments($files),
            includeEnvExtras: false,
            strictCompany: false,
            fromAddress: $this->liveSender()
        );

        if (!$sent) {
            if ($registered !== null) {
                $this->recordRegistered($registered, 'issued', $files, $period, $totalCents, ['notes' => 'Email delivery was not confirmed.']);
            }
            $this->error("[ERROR] {$number} email delivery was not confirmed. Verify delivery before retrying.");
            return false;
        }

        $receipt['status'] = 'sent';
        $receipt['sent_at'] = (new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE)))->format(DATE_ATOM);
        if (!$disk->put($marker, json_encode($receipt, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException("{$number} email was accepted but its receipt could not be updated. Verify delivery before retrying.");
        }
        if ($registered !== null) {
            $this->recordRegistered($registered, 'sent', $files, $period, $totalCents, ['sentAt' => $receipt['sent_at']]);
        }

        Log::info('GenerateLendingTowerInvoices: invoice sent', ['number' => $number, 'total_due' => $document['total_due']]);
        $this->info("[SENT] {$number} ({$document['total_due']})");
        return true;
    }

    private function subject(array $document, array $period, bool $reissue): string
    {
        $prefix = $reissue ? 'Reissued ' : '';
        return "{$prefix}Lending Tower Invoice {$document['number']} - {$period['month']}";
    }

    private function emailBody(string $company, array $document, array $period, ?string $testNotice, bool $reissue): string
    {
        $e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $notice = $testNotice === null ? '' : '<p><strong>TEST</strong> ' . $e($testNotice) . '</p>';
        $replacement = $reissue
            ? '<p>The reissued LDR and Progress Law invoices together replace any earlier Lending Tower invoice for this billing period.</p>'
            : '';

        return $notice . '<p>Hello,</p>'
            . '<p>Please see the attached invoice for first payments cleared in ' . $e($period['month'])
            . ' for ' . $e(self::BILL_TO[$company]['name']) . '.</p>'
            . $replacement
            . '<p>Invoice ' . $e($document['number']) . '<br>Total due ' . $e($document['total_due'])
            . '<br>Due ' . $e($document['due_date']) . '</p>'
            . '<p>The attached spreadsheet lists the clients behind the total.</p>'
            . '<p>Thank you,<br>Lending Tower</p>';
    }

    /** @param array<string, string> $files */
    private function attachments(array $files): array
    {
        $attachments = [];

        foreach ($files as $name => $bytes) {
            $attachments[] = [
                'name' => $name,
                'contentType' => str_ends_with($name, '.pdf')
                    ? 'application/pdf'
                    : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'contentBytes' => base64_encode($bytes),
            ];
        }

        return $attachments;
    }

    /** @param array<string, string> $files */
    private function saveFiles(string $dir, array $files): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}.");
        }

        foreach ($files as $name => $bytes) {
            $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;

            if (file_put_contents($path, $bytes) === false) {
                throw new RuntimeException("Cannot write {$path}.");
            }

            $this->line("  Saved {$path} (" . number_format(strlen($bytes)) . ' bytes)');
        }
    }

    private function liveSender(): string
    {
        return (string) env('LENDING_TOWER_INVOICE_FROM', self::INVOICE_CONTACT);
    }

    /**
     * The Graph app to send through. A lendingtower.com mailbox lives in Lending Tower's own
     * Microsoft 365 tenant, which only its app registration can send from (GRAPH_LT_*, the one the
     * Monevo reader already uses); any other sender goes through the Liberty app (GRAPH_*).
     */
    protected function mailer(): EmailSenderService
    {
        $prefix = str_ends_with(strtolower($this->liveSender()), '@lendingtower.com') ? 'GRAPH_LT' : 'GRAPH';

        if (! GraphMailboxClient::isConfigured($prefix)) {
            throw new RuntimeException("{$prefix}_TENANT_ID / _CLIENT_ID / _CLIENT_SECRET are not all set, so "
                . $this->liveSender() . ' cannot be sent from.');
        }

        return new EmailSenderService($prefix);
    }

    protected function logoDataUri(): ?string
    {
        $path = __DIR__ . '/assets/lending-tower-logo.png';

        if (! is_file($path)) {
            $this->warn("[WARN] Logo not found at {$path}; the invoices will show a text wordmark instead.");

            return null;
        }

        return 'data:image/png;base64,' . base64_encode((string) file_get_contents($path));
    }

    /** Per OS user, so a manual run never leaves dompdf files the scheduler's user cannot write. */
    private function pdfWorkDir(): string
    {
        $user = function_exists('posix_geteuid')
            ? (string) posix_geteuid()
            : (string) preg_replace('/\W/', '', (string) get_current_user());

        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lending-tower-invoices-' . $user;
    }

    // -------------------------------------------------------------------------
    // Money
    // -------------------------------------------------------------------------

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{cents: int, missing: list<string>}
     */
    private function sumBasis(array $rows, string $context): array
    {
        $cents = 0;
        $missing = [];

        foreach ($rows as $row) {
            $id = (string) ($row['LLG_ID'] ?? '?');
            $value = $this->toCents($row['Debt_Basis'] ?? null, "{$context} {$id}");

            if ($value === null) {
                $missing[] = $id;
                continue;
            }

            $cents += $value;
        }

        return ['cents' => $cents, 'missing' => $missing];
    }

    /** The enrollment fee on a debt basis, rounded half up to the cent. */
    private function enrollmentFee(int $basisCents): int
    {
        if ($basisCents < 0) {
            throw new RuntimeException('Enrollment debt basis is negative (' . $this->money($basisCents) . ').');
        }

        return intdiv($basisCents * self::FEE_BASIS_POINTS + 5000, 10000);
    }

    /**
     * Parse a DECIMAL(18,2) value into integer cents without going through a float.
     *
     * pdo_sqlsrv returns decimals as strings and drops the leading zero below one (".67"), so
     * both shapes are accepted. More than two non-zero decimal places is refused rather than
     * silently truncated.
     */
    private function toCents(mixed $value, string $context): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value * 100;
        }

        $text = trim((string) $value);

        if (preg_match('/^(-?)(\d*)(?:\.(\d*))?$/', $text, $m) !== 1 || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new RuntimeException("Unexpected money value '{$text}' for {$context}.");
        }

        $fraction = $m[3] ?? '';

        if (strlen($fraction) > 2 && trim(substr($fraction, 2), '0') !== '') {
            throw new RuntimeException("Money value '{$text}' for {$context} has more than two decimal places.");
        }

        $cents = (int) ($m[2] === '' ? '0' : $m[2]) * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');

        return $m[1] === '-' ? -$cents : $cents;
    }

    /** A DECIMAL(18,2) value as a float for the backup workbook, where it is only displayed. */
    private function dollars(mixed $value): ?float
    {
        $cents = $this->toCents($value, 'backup workbook');

        return $cents === null ? null : $cents / 100;
    }

    private function money(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return sprintf('%s$%s.%02d', $sign, number_format(intdiv($cents, 100)), $cents % 100);
    }

    // -------------------------------------------------------------------------
    // Data access and helpers
    // -------------------------------------------------------------------------

    /**
     * querySqlServer() reports failure as success=false with an empty data array. Reading only
     * `data` would turn a failed query into zero rows, which on an invoice means a $0 deduction or
     * a missing charge, so failure is raised instead.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sqlServerRows(DBConnector $connector, string $sql, array $params): array
    {
        $result = $connector->querySqlServer($sql, $params);

        if (($result['success'] ?? false) !== true) {
            throw new RuntimeException('SQL Server query failed: ' . ($result['error'] ?? 'unknown error'));
        }

        return $result['data'] ?? [];
    }

    /** @return list<string> */
    private function duplicateValues(array $values): array
    {
        $counts = array_count_values(array_map('strval', $values));

        return array_map('strval', array_keys(array_filter($counts, static fn (int $n): bool => $n > 1)));
    }

    private function row(string $label, string $value): void
    {
        $this->line(sprintf('  %-38s %s', $label, $value));
    }
}
