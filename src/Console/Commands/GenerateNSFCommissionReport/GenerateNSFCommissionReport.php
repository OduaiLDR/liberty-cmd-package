<?php

namespace Cmd\Reports\Console\Commands\GenerateNSFCommissionReport;

use Cmd\Reports\Services\PayrollReportArtifactArchive;

use Cmd\Reports\Services\DBConnector;
use Cmd\Reports\Services\PayrollCommissionResultSnapshot;
use Cmd\Reports\Services\CommissionAgentEmailFiles;
use Cmd\Reports\Services\CommissionResultsWriter;
use Cmd\Reports\Services\CommissionReportRunLock;
use Cmd\Reports\Services\NsfCommissionSource;
use Cmd\Reports\Services\NsfReportReadiness;
use Cmd\Reports\Services\NsfStructuredCapture;
use Cmd\Reports\Services\CommissionRosterProvider;
use Cmd\Reports\Services\UnassignedCommissionAgents;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class GenerateNSFCommissionReport extends Command
{
    protected $signature = 'reports:generate-nsf-commission-report
                            {source=both : ldr | plaw | both}
                            {period? : Period start date YYYY-MM-01; defaults to first day of last month}
                            {--no-email : Build/save snapshot but do not send email}
                            {--structured-shadow : Save structured evidence alongside a query-only workbook for comparison}
                            {--test-recipient= : Send EVERY email (All + agent copies) only to this address}';

    protected $description = 'Generate NSF Commission Report for LDR and/or Progress Law. Runs for the previous calendar month.';

    private const SOURCE_CONFIG = [
        'ldr' => [
            'display'           => 'LDR',
            'custom_agent'      => 742134,
            'custom_nsf_return' => 742148,
            'custom_nsf_action' => 742136,
            'custom_nsf_recoup' => 742146,
            'agents'            => [
                'Bill Mendoza',
                'Gabriel Yol',
                'Harry Gardner',
                'Jose Zuniga',
                'Luna Bradford',
                'Lucas Wright',
                'Samantha Lotz',
                'Timothy Phillips',
                'Katherine Caceres',
            ],
        ],
        'plaw' => [
            'display'           => 'Progress Law',
            'custom_agent'      => 742135,
            'custom_nsf_return' => 742149,
            'custom_nsf_action' => 742137,
            'custom_nsf_recoup' => 742147,
            'agents'            => [
                'Anthony Clark',
                'June Brock',
                'Lucas Wright',
                'Marlon Solorzano',
                'Lilith Bailey',
                'Oaklynn Edwards',
            ],
        ],
    ];

    // Rate = $4.00 regardless of tier. Bill Mendoza is an NSF coordinator with a fixed $4.00 rate
    // (his manager rejected the November 2026 payroll report priced on the tier grid).
    private const FLAT_RATE_AGENTS = ['Anthony Clark', 'Lucas Wright', 'Bill Mendoza'];

    /**
     * One-month rate corrections from the NSF manager's payroll review, keyed by period start.
     * They apply to that month only and win over the flat rate and the tier grid. The grid rule
     * (actions / assignments) stays as it is: these agents' ratios were 58.6% and 48.5%, and other
     * agents at similar ratios were approved on the grid, so this is a per-person correction.
     */
    private const PERIOD_RATE_OVERRIDES = [
        '2026-11-01' => ['June Brock' => 4.00, 'Tyler West' => 3.00],
    ];

    // Keep monthly NSF/commission snapshots for current month + previous 5 months.
    private const SNAPSHOT_RETENTION_MONTHS = 6;

    public static function supportsQueryOnlyCapture(): bool { return true; }

    public function handle(): int
    {
        $queryOnly = getenv('PAYROLL_NSF_QUERY_ONLY') === '1';
        if ($this->option('structured-shadow') && !$queryOnly) {
            $this->error('Structured NSF comparison requires query-only capture.');
            return Command::FAILURE;
        }
        if ($queryOnly && (!PayrollReportArtifactArchive::captureRequested() || !$this->option('no-email'))) {
            $this->error('Query-only NSF requires a reserved capture and no email.');
            return Command::FAILURE;
        }
        $arg     = strtolower((string) $this->argument('source'));
        $captureStructured = $this->option('structured-shadow') || getenv('PAYROLL_NSF_STRUCTURED_CAPTURE') === '1';
        if ($captureStructured && ($arg !== 'both' || !$this->option('no-email') || !PayrollReportArtifactArchive::captureRequested())) {
            $this->error('Payroll NSF structured capture requires a reserved two-company run and no email.');
            return Command::FAILURE;
        }
        $sources = ($arg === 'both') ? ['ldr', 'plaw'] : [$arg];
        $captureId = $captureStructured ? bin2hex(random_bytes(16)) : null;

        foreach ($sources as $src) {
            if (!isset(self::SOURCE_CONFIG[$src])) {
                $this->error("Unknown source: $src");
                return Command::FAILURE;
            }
            if (!$this->runForSource($src, $queryOnly, $captureId)) return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function runForSource(string $source, bool $queryOnly, ?string $captureId): bool
    {
        $cfg     = self::SOURCE_CONFIG[$source];
        $display = $cfg['display'];
        $this->info("[INFO] GenerateNSFCommissionReport — $display");

        $periodArg = (string) ($this->argument('period') ?? '');
        if ($periodArg !== '' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])-01$/D', $periodArg)) {
            $this->error('Period must be a valid month start (YYYY-MM-01).');
            return false;
        }
        $startDate = $periodArg !== '' ? date('Y-m-01', strtotime($periodArg)) : date('Y-m-01', strtotime('first day of last month'));
        $endDate   = date('Y-m-t', strtotime($startDate));
        $this->info("[INFO] Period: $startDate → $endDate");

        try {
            $sf  = $this->initSnowflake($source);
            $sql = $this->initSqlServer($source);
        } catch (\Throwable $e) {
            $this->error("[$display] Connector init: " . $e->getMessage());
            Log::error("GenerateNSFCommissionReport[$display]: connector init failed", ['ex' => $e]);
            return false;
        }

        try {
            // Session ownership survives the writer's COMMIT. All entry points,
            // including scheduled and manual CLI runs, share this source/month lock.
            $runLock = $queryOnly ? null : CommissionReportRunLock::acquire($sql, 'nsf', $source, $startDate);
            $readiness = null;
            $allFile = null;
            $outputDirectory = null;
            try {
            $readiness = $queryOnly
                ? NsfReportReadiness::timing($startDate) + ['source' => $source, 'runId' => bin2hex(random_bytes(16))]
                : NsfReportReadiness::begin($sql, $source, $startDate);
            $dataRows = $this->fetchNSFRows($sf, $cfg, $startDate, $endDate);
            $this->info("[INFO] [$display] NSF rows fetched: " . count($dataRows));

            if (empty($dataRows)) {
                // Complete the normal zero-result pipeline, including the summary
                // workbook consumed by CS managers. Returning here leaves both
                // old payable amounts and an old manager-input snapshot in place.
                $this->info("[INFO] [$display] Source returned no NSF data; rebuilding this period with zero earnings.");
                Log::info("GenerateNSFCommissionReport[$display]: no data for {$startDate}–{$endDate}");
            }

            // Enrich each row with its valid_commission flag before passing to formatter
            foreach ($dataRows as &$row) {
                $row['valid_commission'] = $this->isValidCommission($row);
            }
            unset($row);

            // Agent list comes from the roster Rama manages in the Commission Review app.
            // fromRoster() returns null when the roster is empty OR unreachable — the two are worth
            // telling apart, because a broken roster must not be reported as "nobody is missing".
            $rosterAgents = CommissionRosterProvider::fromRoster($sql, 'nsf', $source);
            if ($rosterAgents === null) {
                $this->warn(
                    "[WARN] [$display] The NSF roster in Azure (dbo.TblCommissionRoster) is empty or "
                    . 'unreachable. Falling back to the built-in agent list — this run is NOT roster-driven. '
                    . 'Check that the Commission Review roster is mirroring to Azure.'
                );
                Log::warning("GenerateNSFCommissionReport[$display]: NSF roster unavailable; fell back to the built-in agent list.");
            }
            $agents = $rosterAgents ?? $cfg['agents'];

            // Commission is computed per agent from their row counts, so an agent who is not on the
            // roster has no amount until we compute one. Jacob, 2026-09-04: "If anyone shows on the
            // data sheet with commission, then they should be in the email alerting her that there
            // is someone missing from the roster." Price everyone in the data, then split.
            $dataAgents = array_values(array_unique(array_filter(
                array_map(fn (array $r): string => trim((string) ($r['AGENT'] ?? '')), $dataRows)
            )));
            $pricedRows = $this->buildCommissionRows($dataRows, array_values(array_unique(array_merge($agents, $dataAgents))), $sql, $startDate);

            $rosterKeys = array_map(
                fn ($n) => strtolower((string) preg_replace('/\s+/', ' ', trim((string) $n))),
                $agents
            );
            $isOnRoster = fn (string $name): bool => in_array(
                strtolower((string) preg_replace('/\s+/', ' ', trim($name))),
                $rosterKeys,
                true
            );

            // Workbook/payable rows retain the roster scope. Payroll capture
            // keeps every priced identity so missing roster earners are auditable.
            $payloads = $this->commissionPayloads($pricedRows, $isOnRoster);
            $commissionRows = $payloads['rosterRows'];

            $unassigned = UnassignedCommissionAgents::fromTotals(
                array_column(
                    array_values(array_filter($pricedRows, fn (array $r): bool => !$isOnRoster((string) $r['agent']))),
                    'commission',
                    'agent'
                ),
                $rosterAgents
            ); 
            if ($unassigned !== []) {
                $this->warn(
                    "[WARN] [$display] " . count($unassigned) . ' agent(s) earned NSF commission this period '
                    . 'but are not on the roster: ' . implode(', ', array_column($unassigned, 'agent'))
                );
            }

            $structuredCapture = $captureId !== null
                ? NsfStructuredCapture::fromCalculation(
                    (string) getenv('PAYROLL_COMMISSION_RUN_ID'),
                    $readiness,
                    $dataRows,
                    $pricedRows,
                    $unassigned,
                    $isOnRoster,
                    $rosterAgents !== null,
                )
                : null;

            // Build before changing payable amounts: failed workbook generation must not
            // leave Azure updated while the manager still has the previous report.
            $formatter = new Formatter();
            if ($queryOnly) {
                // Each comparison attempt owns its workbook until the archive verifies it with its data.
                $directory = $structuredCapture === null ? $source : $source . '-' . $readiness['runId'];
                $outputDirectory = storage_path('app/payroll-nsf-query-tmp/' . getenv('PAYROLL_COMMISSION_RUN_ID') . '/' . $directory);
                if (!is_dir($outputDirectory) && !@mkdir($outputDirectory, 0700, true) && !is_dir($outputDirectory)) throw new \RuntimeException('Cannot create query-only workbook directory.');
            }
            $allFile = $formatter->buildWorkbook(
                $dataRows, $commissionRows, $display, $startDate, $endDate, null, $source, $unassigned, $readiness, $outputDirectory
            );
            $this->info("[INFO] [$display] Workbook: {$allFile['filename']}");

            // Per-agent workbooks are no longer built, snapshotted or emailed.
            // Jacob, 2026-09-04: "don't sent the individual ones since we can send from Debt Plete"
            // — Commission Review's Send / Send All delivers each agent their own statement.
            // Only the " - All" snapshot was ever read back: GenerateRetentionManagerCommission's
            // defaultNsfSnapshotPaths() looks for "… - All.xlsx" and nothing else.
            $files = [$allFile];

            // Verify a staged snapshot before SQL, then publish only after SQL commits.
            // This is ordered publication, not a filesystem/database transaction.
            $nsfResults = array_map(fn ($r) => ['agent' => $r['agent'], 'amount' => $r['commission']], $commissionRows);
            $snapshotPath = $queryOnly ? null : $this->persistWithSnapshot($allFile, $startDate, function () use ($sql, $source, $startDate, $nsfResults): void {
                CommissionResultsWriter::replaceComponent(
                    $sql, 'nsf', $source, $startDate, 'Commission',
                    $nsfResults
                );
            });
            $context = PayrollReportArtifactArchive::captureRequested()
                ? ['commissionResults' => PayrollCommissionResultSnapshot::component('nsf', $source, $startDate, 'commission', $payloads['sourceResults'],
                    PayrollCommissionResultSnapshot::NSF_ALL_PRICED_AGENTS)] + ($queryOnly ? ['queryOnly' => true] : []) : [];
            if ($structuredCapture !== null) {
                $context['nsfStructuredCapture'] = $structuredCapture;
                $context['nsfCaptureInvocationId'] = $captureId;
            }
            PayrollReportArtifactArchive::captureFromEnvironment('nsf', $source, $startDate, $allFile, $context);
            if (!$queryOnly) {
                NsfReportReadiness::complete($sql, $readiness);
                $this->info("[INFO] [$display] Snapshot saved: {$snapshotPath}");
                $this->cleanupOldSnapshots($startDate);
            }

            if ($this->option('no-email')) {
                $this->info("[INFO] [$display] --no-email set; skipping email send.");
            } else {
                $this->sendReport($sql, $files, $display, $startDate, $endDate, $unassigned, $rosterAgents === null, $readiness);
            }

            foreach ($files as $f) {
                if (file_exists($f['path'])) {
                    @unlink($f['path']);
                }
            }
            } catch (\Throwable $error) {
                if (!$queryOnly && $readiness !== null) {
                    try { NsfReportReadiness::fail($sql, $readiness); }
                    catch (\Throwable $markerError) {
                        Log::error('NSF readiness failure could not be recorded; payroll readiness is unverified.', ['error' => $markerError->getMessage()]);
                    }
                }
                throw $error;
            } finally {
                if ($queryOnly && is_array($allFile) && isset($allFile['path']) && is_file($allFile['path'])) @unlink($allFile['path']);
                if ($queryOnly && $outputDirectory !== null && is_dir($outputDirectory)) @rmdir($outputDirectory);
                if ($runLock !== null) $runLock->release();
            }
        } catch (\Throwable $e) {
            $this->error("[$display] Failed: " . $e->getMessage());
            Log::error("GenerateNSFCommissionReport[$display]: failed", ['ex' => $e]);
            return false;
        }
        return true;
    }

    protected function fetchNSFRows(DBConnector $sf, array $cfg, string $startDate, string $endDate): array
    {
        return NsfCommissionSource::fetch($sf, $cfg, $startDate, $endDate);
    }

    /** Preserve computed source amounts independently from the payable roster filter. */
    private function commissionPayloads(array $pricedRows, callable $isOnRoster): array
    {
        return [
            'rosterRows' => array_values(array_filter($pricedRows, fn (array $row): bool => $isOnRoster((string) $row['agent']))),
            'sourceResults' => array_map(fn (array $row): array => ['agent' => $row['agent'], 'amount' => $row['commission']], $pricedRows),
        ];
    }

    /**
     * Compute commission summary per agent.
     *
     * Commission rules (cleared-payment bands confirmed by the user):
     *   Assignments = rows where AGENT = this agent
     *   Actions     = rows where AGENT = this agent AND NSF_ACTION not empty
     *   Ratio       = Actions / Assignments
     *   Valid       = rows where AGENT = this agent AND valid_commission = true
     *   Clear tier  = successful clears in bands 1–50 / 51–100 / 101+
     *   Rate        = tier lookup (or flat $4 for special agents)
     *   Commission  = Rate * Valid
     */
    private function buildCommissionRows(array $dataRows, array $agents, DBConnector $sqlConn, ?string $periodStart = null): array
    {
        $rateTable = [
            1 => [1 => 1.50, 2 => 1.75, 3 => 2.00],
            2 => [1 => 2.50, 2 => 2.75, 3 => 3.00],
            3 => [1 => 3.50, 2 => 3.75, 3 => 4.00],
        ];

        $nameKey = static fn (string $name): string => strtolower((string) preg_replace('/\s+/', ' ', trim($name)));
        // Roster names come first; retain their spelling but price each identity once.
        $uniqueAgents = [];
        foreach ($agents as $agent) {
            $key = $nameKey((string) $agent);
            if ($key !== '' && !isset($uniqueAgents[$key])) {
                $uniqueAgents[$key] = trim((string) $agent);
            }
        }
        $agents = array_values($uniqueAgents);

        // Pre-index rows by the same identity used by the roster and Azure.
        $byAgent = [];
        foreach ($dataRows as $row) {
            $agent = $nameKey((string) ($row['AGENT'] ?? ''));
            if ($agent === '') continue;
            $byAgent[$agent][] = $row;
        }

        // Batch-fetch location from TblEmployees
        $locationMap = [];
        if (!empty($agents)) {
            $inList = implode(',', array_map(
                fn ($a) => "'" . str_replace("'", "''", $a) . "'",
                $agents
            ));
            $empRes = $sqlConn->querySqlServer(
                "SELECT Employee_Name, Location, Company FROM TblEmployees WHERE Employee_Name IN ($inList)"
            );
            foreach ($empRes['data'] ?? [] as $emp) {
                $name = (string) ($emp['Employee_Name'] ?? $emp['employee_name'] ?? '');
                $locationMap[$nameKey($name)] = [
                    'location' => (string) ($emp['Location'] ?? $emp['location'] ?? ''),
                    'company'  => (string) ($emp['Company']  ?? $emp['company']  ?? ''),
                ];
            }
        }

        $rows = [];
        foreach ($agents as $agent) {
            $agentKey = $nameKey($agent);
            $agentRows   = $byAgent[$agentKey] ?? [];
            $assignments = count($agentRows);

            $actions = 0;
            $clears  = 0;
            foreach ($agentRows as $r) {
                $action = trim((string) ($r['NSF_ACTION'] ?? ''));
                if ($action !== '') {
                    $actions++;
                }
                if ($this->isValidCommission($r)) {
                    $clears++;
                }
            }

            $ratio = ($assignments > 0) ? ($actions / $assignments) : 0;

            $actionsTier = $this->matchTier($ratio, [0.2, 0.4, 0.6]);
            // Actions select the ratio column; successful clears select the
            // payment-count band. Many actions alone must not raise that band.
            $clearedTier = $this->matchTier($clears, [1, 51, 101]);

            // Compare case/space-insensitively: the agent list can now come from the managed
            // roster, where a name may differ in casing or spacing from the constant below.
            // A miss here would silently pay the tier rate instead of the flat rate.
            $flatRateKeys = array_map(
                $nameKey,
                self::FLAT_RATE_AGENTS
            );
            $periodRates = [];
            foreach (self::PERIOD_RATE_OVERRIDES[(string) $periodStart] ?? [] as $name => $periodRate) {
                $periodRates[$nameKey((string) $name)] = (float) $periodRate;
            }
            if (isset($periodRates[$agentKey])) {
                $rate = $periodRates[$agentKey];
            } elseif (in_array($agentKey, $flatRateKeys, true)) {
                $rate = 4.00;
            } else {
                $rate = ($actionsTier > 0 && $clearedTier > 0)
                    ? ($rateTable[$clearedTier][$actionsTier] ?? 0)
                    : 0;
            }

            $rows[] = [
                'agent'        => $agent,
                'assignments'  => $assignments,
                'actions'      => $actions,
                'ratio'        => $ratio,
                'actions_tier' => $actionsTier,
                'cleared_tier' => $clearedTier,
                'rate'         => $rate,
                'clears'       => $clears,
                'commission' => $rate * $clears,
                'location'   => $locationMap[$agentKey]['location'] ?? '',
                'company'    => $locationMap[$agentKey]['company']  ?? '',
            ];
        }

        return $rows;
    }

    /**
     * Same earned month/year as the manager calculation; stale prior-year fields
     * must not qualify merely because their month numbers match.
     */
    private function isValidCommission(array $row): bool
    {
        return NsfCommissionSource::validCommission($row);
    }

    /**
     * MATCH type 1: largest value in sorted $thresholds that is <= $value.
     * Returns 1-based index, or 0 if value is below all thresholds.
     */
    private function matchTier($value, array $thresholds): int
    {
        $tier = 0;
        foreach ($thresholds as $i => $threshold) {
            if ($value >= $threshold) {
                $tier = $i + 1;
            }
        }
        return $tier;
    }

    /**
     * Email the All workbook to the report distribution list. Per-agent copies are not sent from
     * here — Commission Review in DebtPlete delivers those.
     *
     * @param array<int,array{filename:string,path:string}>       $files
     * @param array<int,array{agent:string,amount:float}>          $unassigned Earners missing from the roster.
     */
    /**
     * One line saying the report is a preview when it ran before the month's payment cutoff. This
     * used to be the Run Status sheet the workbook opened on; Jacob had that sheet removed
     * (2026-10-05), and a preview should still never be mistaken for final payroll figures.
     */
    private function provisionalNoteHtml(?array $readiness): string
    {
        if ($readiness === null || empty($readiness['isProvisional'])) {
            return '';
        }

        return '<p><strong>Preview:</strong> this ran before the payment cutoff ('
            . htmlspecialchars((string) $readiness['cutoffPacific'])
            . '), so returned payments can still change. A run after the cutoff gives the final figures.</p>';
    }

    private function sendReport(
        DBConnector $sql,
        array $files,
        string $display,
        string $start,
        string $end,
        array $unassigned = [],
        bool $rosterUnavailable = false,
        ?array $readiness = null
    ): void {
        $parts = CommissionAgentEmailFiles::partition($files);
        foreach ($parts['missing'] as $missingName) {
            $this->warn("[WARN] [$display] Attachment missing: {$missingName}");
        }
        $allFiles = $parts['all'];
        $agentFiles = $parts['agents'];

        $subject = "NSF Commission Report - $display";

        // Jacob, 2026-09-03: "For the NSF Report, change the email body to be similar to the others,
        // remove the table and just have a message." The per-agent table used to be duplicated here
        // from the attached workbook's Commission sheet, which is where it belongs.
        $body = '<p>See attached NSF Commission Report - ' . htmlspecialchars($display) . '.</p>'
            . $this->provisionalNoteHtml($readiness)
            . UnassignedCommissionAgents::emailBlockHtml($unassigned, $rosterUnavailable, 'NSF roster');

        $email  = new \Cmd\Reports\Services\EmailSenderService();
        // --test-recipient overrides the recipient for this run; NSF_REPORT_TEST_TO
        // is the env-level fallback. Either one redirects ALL mail (All + agents).
        $testTo = trim((string) ($this->option('test-recipient') ?: env('NSF_REPORT_TEST_TO', '')));
        $reportNames = ['NSFCommissionReport', 'NSF Commission Report'];
        $company = [strtoupper($display === 'Progress Law' ? 'PLAW' : 'LDR')];

        if ($allFiles !== []) {
            $attachments = CommissionAgentEmailFiles::toAttachments($allFiles);
            if ($testTo !== '') {
                $this->info("[INFO] [$display] NSF_REPORT_TEST_TO set — sending All only to $testTo");
                $sent = $email->sendMailHtml($subject, $body, [$testTo], [], [], $attachments);
            } else {
                $sent = $email->sendMailUsingTblReportsHtml(
                    $sql,
                    $reportNames,
                    $company,
                    $subject,
                    $body,
                    $attachments,
                    true
                );
            }
            if ($sent) {
                $this->info("[INFO] [$display] All NSF report emailed (" . count($attachments) . " attachment(s)).");
            } else {
                $this->warn("[WARN] [$display] All NSF email not sent.");
                Log::warning("GenerateNSFCommissionReport[$display]: All email not sent.");
            }
        } else {
            $this->warn("[WARN] [$display] No All workbook to email.");
        }

        // Per-agent copies are not emailed from here any more — Jacob, 2026-09-04: "don't sent the
        // individual ones since we can send from Debt Plete". $agentFiles is expected to be empty;
        // warn rather than send if a caller ever passes one, so a partial revert cannot quietly
        // resume the old behaviour.
        if ($agentFiles !== []) {
            $this->warn(
                "[WARN] [$display] " . count($agentFiles) . ' per-agent workbook(s) were built but not '
                . 'emailed. Agent statements are sent from Commission Review in DebtPlete.'
            );
        }
    }

    private function saveSnapshotCopy(array $file, string $startDate): string
    {
        return $this->persistWithSnapshot($file, $startDate, static function (): void {});
    }

    /** Stage first; a failed write must never publish a report or reach email delivery. */
    private function persistWithSnapshot(array $file, string $startDate, callable $persist): string
    {
        [$staged, $dest] = $this->stageSnapshotCopy($file, $startDate);
        try {
            $persist();
            if (!@rename($staged, $dest)) {
                throw new \RuntimeException('NSF commission results were saved, but the manager snapshot could not be published. No email was sent. Reconcile and rerun this source/period before payroll review: ' . $dest);
            }
            return $dest;
        } finally {
            if (is_file($staged)) {
                @unlink($staged);
            }
        }
    }

    /** @return array{0:string,1:string} Unpublished file and its final destination. */
    private function stageSnapshotCopy(array $file, string $startDate): array
    {
        if (!isset($file['path'], $file['filename']) || !is_file((string) $file['path'])) {
            throw new \RuntimeException('Cannot save NSF commission snapshot because workbook file is missing.');
        }

        $month = date('Y-m', strtotime($startDate));
        $dir = storage_path("app/commission-snapshots/{$month}/nsf");
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create NSF commission snapshot directory: ' . $dir);
        }

        $dest = $dir . DIRECTORY_SEPARATOR . (string) $file['filename'];
        $staged = $dir . DIRECTORY_SEPARATOR . '.nsf-' . bin2hex(random_bytes(12)) . '.tmp';
        try {
            if (!$this->copySnapshotFile((string) $file['path'], $staged)) {
                throw new \RuntimeException('Cannot copy NSF commission workbook to its staged snapshot: ' . $dest);
            }
            $sourceHash = @hash_file('sha256', (string) $file['path']);
            $snapshotHash = @hash_file('sha256', $staged);
            if ($sourceHash === false || $snapshotHash === false || !hash_equals($sourceHash, $snapshotHash)) {
                throw new \RuntimeException('NSF commission snapshot verification failed; prior results and snapshot were preserved.');
            }
            return [$staged, $dest];
        } catch (\Throwable $error) {
            if (is_file($staged)) {
                @unlink($staged);
            }
            throw $error;
        }
    }

    protected function copySnapshotFile(string $source, string $destination): bool
    {
        return @copy($source, $destination);
    }

    private function cleanupOldSnapshots(string $currentStartDate): void
    {
        $root = storage_path('app/commission-snapshots');
        if (!is_dir($root)) {
            return;
        }

        $cutoff = (new \DateTimeImmutable(date('Y-m-01', strtotime($currentStartDate))))
            ->modify('-' . (self::SNAPSHOT_RETENTION_MONTHS - 1) . ' months')
            ->format('Y-m');

        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !preg_match('/^\d{4}-\d{2}$/', $entry)) {
                continue;
            }

            if ($entry < $cutoff) {
                $path = $root . DIRECTORY_SEPARATOR . $entry;
                $this->deleteDirectory($path);
                $this->info("[INFO] Deleted old commission snapshot folder: {$path}");
            }
        }
    }

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($child)) {
                $this->deleteDirectory($child);
            } else {
                @unlink($child);
            }
        }
        @rmdir($path);
    }

    protected function initSnowflake(string $source): DBConnector { return DBConnector::fromEnvironment($source); }

    protected function initSqlServer(string $source): DBConnector
    {
        $c = DBConnector::fromEnvironment($source);
        $c->initializeSqlServer();
        return $c;
    }
}
