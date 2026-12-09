<?php

namespace Cmd\Reports;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Cmd\Reports\Console\Commands\ImportCompanyHolidays;
use Cmd\Reports\Console\Commands\ReferralCommissions\ProcessReferralCommissions;
use Cmd\Reports\Console\Commands\SettlementApprovalEmails\ProcessSettlementApprovalEmails;
use Cmd\Reports\Console\Commands\TestDatabaseConnections;
use Cmd\Reports\Console\Commands\SyncBalances;
use Cmd\Reports\Console\Commands\SyncBalancesHistory;
use Cmd\Reports\Console\Commands\SyncEPFData;
use Cmd\Reports\Console\Commands\SyncEpfReversals;
use Cmd\Reports\Console\Commands\UpdateEPFRates;
use Cmd\Reports\Console\Commands\SyncNGOEPFClearRates;
use Cmd\Reports\Console\Commands\SyncEnrollmentPlans;
use Cmd\Reports\Console\Commands\SyncDebtAccounts;
use Cmd\Reports\Console\Commands\SyncSubmittedDate;
use Cmd\Reports\Console\Commands\SyncFirstPaymentDate;
use Cmd\Reports\Console\Commands\SyncFirstPaymentClearedDate;
use Cmd\Reports\Console\Commands\SyncTimeInProgram;
use Cmd\Reports\Console\Commands\SyncSettlementData;
use Cmd\Reports\Console\Commands\SyncSettledDebtsData;
use Cmd\Reports\Console\Commands\SyncEnrollmentStatus;
use Cmd\Reports\Console\Commands\SyncEnrollmentData;
use Cmd\Reports\Console\Commands\ImportMissingEnrollments;
use Cmd\Reports\Console\Commands\EnrollmentIntegrityCheck;
use Cmd\Reports\Console\Commands\SyncVerifiedDebts;
use Cmd\Reports\Console\Commands\GenerateCompanyStatsReport\GenerateCompanyStatsReport;
use Cmd\Reports\Console\Commands\GenerateLegalReport\GenerateLegalReport;
use Cmd\Reports\Console\Commands\GenerateAgentSummaryReport\GenerateAgentSummaryReport;
use Cmd\Reports\Console\Commands\GenerateDPPPastDueReport\GenerateDPPPastDueReport;
use Cmd\Reports\Console\Commands\GenerateResumePayments\GenerateResumePayments;
use Cmd\Reports\Console\Commands\GenerateResumePayments\ResumePaymentsHealth;
use Cmd\Reports\Pmod\Console\Commands\DumpForthStagesStatuses;
use Cmd\Reports\Pmod\Console\Commands\ProbeForthPmodEndpoints;
use Cmd\Reports\Console\Commands\GenerateNSFReport\GenerateNSFReport;
use Cmd\Reports\Console\Commands\GeneratePauseHoldReport\GeneratePauseHoldReport;
use Cmd\Reports\Console\Commands\GenerateGraduationReport\GenerateGraduationReport;
use Cmd\Reports\Console\Commands\GenerateSuppressionReport\GenerateSuppressionReport;
use Cmd\Reports\Console\Commands\GenerateWelcomeLetterReport\GenerateWelcomeLetterReport;
use Cmd\Reports\Console\Commands\GenerateWelcomePacketReport\GenerateWelcomePacketReport;
use Cmd\Reports\Console\Commands\GenerateDroppedReport\GenerateDroppedReport;
use Cmd\Reports\Console\Commands\GenerateCancellationReport\GenerateCancellationReport;
use Cmd\Reports\Console\Commands\GenerateScrubListReport\GenerateScrubListReport;
use Cmd\Reports\Console\Commands\GenerateScrubListReportPLAW\GenerateScrubListReportPLAW;
use Cmd\Reports\Console\Commands\GenerateScrubListReportLDR\GenerateScrubListReportLDR;
use Cmd\Reports\Console\Commands\GenerateSettlementReports\GenerateSettlementReports;
use Cmd\Reports\Console\Commands\GenerateLookbackSummaryReport\GenerateLookbackSummaryReport;
use Cmd\Reports\Console\Commands\GenerateEnrollmentSummaryReport\GenerateEnrollmentSummaryReport;
use Cmd\Reports\Console\Commands\GenerateEnrollmentGrossNetReport\GenerateEnrollmentGrossNetReport;
use Cmd\Reports\Console\Commands\GenerateReportSummary\GenerateReportSummary;
use Cmd\Reports\Console\Commands\GenerateSyncSummary\GenerateSyncSummary;
use Cmd\Reports\Console\Commands\GenerateRetentionCommissionReport\GenerateRetentionCommissionReport;
use Cmd\Reports\Console\Commands\GenerateRetentionManagerCommission\GenerateRetentionManagerCommission;
use Cmd\Reports\Console\Commands\GenerateCancelRequestsAgentReport\GenerateCancelRequestsAgentReport;
use Cmd\Reports\Console\Commands\GenerateRetentionBonusCommission\GenerateRetentionBonusCommission;
use Cmd\Reports\Console\Commands\GenerateNSFCommissionReport\GenerateNSFCommissionReport;
use Cmd\Reports\Console\Commands\CompareLookbackShadow;
use Cmd\Reports\Console\Commands\CompareRetentionLeadershipShadow;
use Cmd\Reports\Console\Commands\ExportNsfShadow;
use Cmd\Reports\Console\Commands\ReadNsfTeamLeaderShadow;
use Cmd\Reports\Console\Commands\ReadNsfWorkbook;
use Cmd\Reports\Console\Commands\GenerateEnrollmentBonusReport\GenerateEnrollmentBonusReport;
use Cmd\Reports\Console\Commands\GenerateLendingTowerInvoices\GenerateLendingTowerInvoices;
use Cmd\Reports\Console\Commands\SyncContactsData;
use Cmd\Reports\Console\Commands\SyncCollectionCompanies;
use Cmd\Reports\Console\Commands\SyncLastDepositDate;
use Cmd\Reports\Console\Commands\SyncVeritasTransactions;
use Cmd\Reports\Console\Commands\ProcessAgentTrainingCompletions;
use Cmd\Reports\Console\Commands\SyncPhoneNumbers;
use Cmd\Reports\Console\Commands\LoadSmsProspects;
use Cmd\Reports\Console\Commands\SyncCalls;
use Cmd\Reports\Console\Commands\RefreshForthApiTokens;
use Cmd\Reports\Console\Commands\SyncNegotiatorPayrollData;
use Cmd\Reports\Console\Commands\UpdateLendingUSAStatuses;
use Cmd\Reports\Pmod\Actions\AdditionalPaymentAction;
use Cmd\Reports\Pmod\Actions\CapturePmodRequestAction;
use Cmd\Reports\Pmod\Actions\ChangePaymentAction;
use Cmd\Reports\Pmod\Actions\IncreaseAllFuturePaymentsAction;
use Cmd\Reports\Pmod\Actions\PaymentRefundAction;
use Cmd\Reports\Pmod\Actions\PmodExtendProgramAction;
use Cmd\Reports\Pmod\Actions\PmodIncreasePaymentsAction;
use Cmd\Reports\Pmod\Actions\PmodIncreasePaymentsAndExtendProgramAction;
use Cmd\Reports\Pmod\Actions\PmodLumpSumAction;
use Cmd\Reports\Pmod\Actions\RescheduleAllPaymentsAction;
use Cmd\Reports\Pmod\Actions\SkipPaymentAction;
use Cmd\Reports\Pmod\Contracts\PmodExecutionGateway;
use Cmd\Reports\Pmod\Enums\PmodActionType;
use Cmd\Reports\Pmod\Services\ForthPayPmodExecutionGateway;
use Cmd\Reports\Pmod\Services\PmodDispatcher;
use Cmd\Reports\Pmod\Services\PmodEmailNotificationService;
use Cmd\Reports\Console\Commands\SyncAgentCommissionTierEnrollments;
use Cmd\Reports\Console\Commands\GenerateEmployeesReport\GenerateEmployeesReport;
use Cmd\Reports\Console\Commands\SyncLeaderboardRecords\SyncLeaderboardRecords;
use Cmd\Reports\Console\Commands\GenerateConsumerAffairsFundedReport\GenerateConsumerAffairsFundedReport;
use Cmd\Reports\Console\Commands\GenerateConsumerAffairsSettlementReport\GenerateConsumerAffairsSettlementReport;
use Cmd\Reports\Console\Commands\GenerateLowBalanceReport\GenerateLowBalanceReport;
use Cmd\Reports\Console\Commands\GenerateUnclearedSettlementPaymentsReport\GenerateUnclearedSettlementPaymentsReport;
use Cmd\Reports\Console\Commands\GenerateOfferAuthorizationReport\GenerateOfferAuthorizationReport;
use Cmd\Reports\Console\Commands\GenerateReconsiderationReport\GenerateReconsiderationReport;
use Cmd\Reports\Console\Commands\GenerateMissingAssignmentsReport\GenerateMissingAssignmentsReport;
use Cmd\Reports\Console\Commands\SyncEmployeeSfUids;
use Cmd\Reports\Console\Commands\SyncDroppedStatus\SyncDroppedStatus;
use Cmd\Reports\Console\Commands\SyncDroppedStatus\SyncDroppedStatusPreview;
use Cmd\Reports\Console\Commands\GenerateAdvanceRecoupReport\GenerateAdvanceRecoupReport;
use Cmd\Reports\Console\Commands\GenerateParamountEpfSummary\GenerateParamountEpfSummary;
use Cmd\Reports\Console\Commands\GenerateAdvanceRequest;
use Cmd\Reports\Console\Commands\BackfillLegacyInvoices;

class ReportsServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/sms-exports.php', 'sms-exports');
        $this->mergeConfigFrom(__DIR__ . '/../config/prospect-list-builder.php', 'prospect-list-builder');
        $this->mergeConfigFrom(__DIR__ . '/../config/epf-reversals.php', 'epf-reversals');
        if (config('cache.stores.'.\Cmd\Reports\Services\ProspectListRuns::STORE) === null) {
            config(['cache.stores.'.\Cmd\Reports\Services\ProspectListRuns::STORE
                => \Cmd\Reports\Services\ProspectListRuns::storeConfig((array) config('cache.stores.database', []))]);
        }
        // Fail before routes, commands, or queue workers can touch any data if demo
        // simulation was accidentally enabled against a real connection.
        \Cmd\Reports\Services\SmsDemoGuard::enabled();
        $this->publishes([
            __DIR__ . '/../database/settlement-approval-email-migrations/2026_10_19_000001_create_settlement_approval_email_jobs.php'
                => database_path('migrations/2026_10_19_000001_create_settlement_approval_email_jobs.php'),
        ], 'settlement-approval-email-migrations');
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/pmod.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/sms-api.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/sms-download.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/prospect-list-builder.php');
        $this->publishes([
            __DIR__ . '/../database/prospect-list-migrations' => database_path('migrations'),
        ], 'prospect-list-builder-migrations');
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'reports');

        $this->publishes([
            __DIR__ . '/../database/sms-migrations/2026_10_06_092340_add_sms_export_tracking.php' => database_path('migrations/2026_10_06_092340_add_sms_export_tracking.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_07_000001_add_sms_export_requests.php' => database_path('migrations/2026_10_07_000001_add_sms_export_requests.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_07_000002_add_sms_selection_requests.php' => database_path('migrations/2026_10_07_000002_add_sms_selection_requests.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_12_000001_create_sms_prospects_tables.php' => database_path('migrations/2026_10_12_000001_create_sms_prospects_tables.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_19_000001_complete_sms_workflow.php' => database_path('migrations/2026_10_19_000001_complete_sms_workflow.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_19_000002_create_sms_enrichment_tables.php' => database_path('migrations/2026_10_19_000002_create_sms_enrichment_tables.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_20_000001_create_sms_availability_summary.php' => database_path('migrations/2026_10_20_000001_create_sms_availability_summary.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_20_000002_create_sms_prospect_backfill_ledger.php' => database_path('migrations/2026_10_20_000002_create_sms_prospect_backfill_ledger.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_20_000003_add_sms_record_approval.php' => database_path('migrations/2026_10_20_000003_add_sms_record_approval.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_22_000001_add_sms_run_file_options.php' => database_path('migrations/2026_10_22_000001_add_sms_run_file_options.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_22_000002_add_sms_tu_summary_date_proof.php' => database_path('migrations/2026_10_22_000002_add_sms_tu_summary_date_proof.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_23_000001_add_sms_contact_attribution_evidence.php' => database_path('migrations/2026_10_23_000001_add_sms_contact_attribution_evidence.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_23_000002_add_sms_run_archive_receipt.php' => database_path('migrations/2026_10_23_000002_add_sms_run_archive_receipt.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_23_000003_create_sms_email_outbox.php' => database_path('migrations/2026_10_23_000003_create_sms_email_outbox.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_23_000004_create_sms_file_publications.php' => database_path('migrations/2026_10_23_000004_create_sms_file_publications.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_24_000001_create_sms_external_events.php' => database_path('migrations/2026_10_24_000001_create_sms_external_events.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_27_000001_add_sms_state_holds.php' => database_path('migrations/2026_10_27_000001_add_sms_state_holds.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_28_000002_add_phone_source_provenance.php' => database_path('migrations/2026_10_28_000002_add_phone_source_provenance.php'),
            __DIR__ . '/../database/sms-migrations/2026_10_29_000001_add_phone_contact_metadata.php' => database_path('migrations/2026_10_29_000001_add_phone_contact_metadata.php'),
        ], 'reports-sms-migrations');
        $this->publishes([
            __DIR__ . '/../database/sms-migrations/2026_10_25_000001_create_sms_debtplete_imports.php'
                => database_path('migrations/2026_10_25_000001_create_sms_debtplete_imports.php'),
        ], 'reports-sms-import-migrations');
        $this->publishes([
            __DIR__ . '/../database/sms-migrations/2026_10_26_000001_create_sms_automatic_handoffs.php'
                => database_path('migrations/2026_10_26_000001_create_sms_automatic_handoffs.php'),
            __DIR__ . '/../database/sms-migrations/2026_11_19_000001_add_sms_run_handoff_choice.php'
                => database_path('migrations/2026_11_19_000001_add_sms_run_handoff_choice.php'),
        ], 'reports-sms-automatic-handoff-migrations');
        // PMOD migrations ship with the package but are NOT auto-loaded.
        // Consumers must explicitly opt in by publishing them:
        //     php artisan vendor:publish --tag=pmod-migrations
        // This gives sensitive deployments full control over when/how schema
        // changes are applied (and lets tenancy-aware apps publish into a
        // tenant migrations directory of their choice).
        $this->publishes([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'pmod-migrations');

        // Invoice state classifications are an explicit, separately deployable migration.
        $this->publishes([
            __DIR__ . '/../database/lending-tower-migrations' => database_path('migrations'),
        ], 'lending-tower-migrations');

        // Try new dbConfig first, fallback to legacy configs
        $dbConfigPath = __DIR__ . '/../config/dbConfig.php';
        $databaseConfigPath = __DIR__ . '/../config/database.php';
        $snowflakeConfigPath = __DIR__ . '/../config/snowflake.php';

        if (is_file($dbConfigPath)) {
            $this->mergeConfigFrom($dbConfigPath, 'dbConfig');
            $this->publishes([
                $dbConfigPath => config_path('dbConfig.php'),
            ], 'reports-config');
        } elseif (is_file($databaseConfigPath)) {
            // Legacy database config support
            $this->mergeConfigFrom($databaseConfigPath, 'database');
            $this->publishes([
                $databaseConfigPath => config_path('database.php'),
            ], 'reports-config');
        } elseif (is_file($snowflakeConfigPath)) {
            // Legacy snowflake config support
            $this->mergeConfigFrom($snowflakeConfigPath, 'snowflake');
            $this->publishes([
                $snowflakeConfigPath => config_path('snowflake.php'),
            ], 'reports-config');
        }

        // Register console commands
        if ($this->app->runningInConsole()) {
            if (config('epf-reversals.daily_enabled')) {
                $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                    $schedule->command('sync:epf-reversals')
                        ->dailyAt('04:00')->timezone('America/Los_Angeles')->withoutOverlapping(30);
                });
            }
            $this->commands([
                TestDatabaseConnections::class,
                SyncBalances::class,
                SyncBalancesHistory::class,
                SyncEnrollmentPlans::class,
                SyncDebtAccounts::class,
                SyncSubmittedDate::class,
                SyncFirstPaymentDate::class,
                SyncFirstPaymentClearedDate::class,
                SyncTimeInProgram::class,
                SyncEPFData::class,
                SyncEpfReversals::class,
                UpdateEPFRates::class,
                SyncNGOEPFClearRates::class,
                SyncSettlementData::class,
                SyncSettledDebtsData::class,
                SyncEnrollmentStatus::class,
                SyncEnrollmentData::class,
                ImportMissingEnrollments::class,
                EnrollmentIntegrityCheck::class,
                SyncVerifiedDebts::class,
                GenerateCompanyStatsReport::class,
                GenerateLegalReport::class,
                GenerateAgentSummaryReport::class,
                GenerateDPPPastDueReport::class,
                GenerateResumePayments::class,
                ResumePaymentsHealth::class,
                DumpForthStagesStatuses::class,
                ProbeForthPmodEndpoints::class,
                GenerateNSFReport::class,
                GeneratePauseHoldReport::class,
                GenerateGraduationReport::class,
                GenerateSuppressionReport::class,
                GenerateWelcomeLetterReport::class,
                GenerateWelcomePacketReport::class,
                GenerateDroppedReport::class,
                GenerateCancellationReport::class,
                GenerateScrubListReport::class,
                GenerateScrubListReportPLAW::class,
                GenerateScrubListReportLDR::class,
                GenerateSettlementReports::class,
                GenerateLookbackSummaryReport::class,
                GenerateEnrollmentSummaryReport::class,
                GenerateEnrollmentGrossNetReport::class,
                GenerateReportSummary::class,
                GenerateSyncSummary::class,
                GenerateRetentionCommissionReport::class,
                GenerateRetentionManagerCommission::class,
                GenerateCancelRequestsAgentReport::class,
                GenerateRetentionBonusCommission::class,
                GenerateNSFCommissionReport::class,
                CompareLookbackShadow::class,
                CompareRetentionLeadershipShadow::class,
                ExportNsfShadow::class,
                ReadNsfTeamLeaderShadow::class,
                ReadNsfWorkbook::class,
                GenerateEnrollmentBonusReport::class,
                GenerateLendingTowerInvoices::class,
                ImportCompanyHolidays::class,
                ProcessReferralCommissions::class,
                ProcessSettlementApprovalEmails::class,
                SyncContactsData::class,
                SyncCollectionCompanies::class,
                SyncLastDepositDate::class,
                SyncVeritasTransactions::class,
                ProcessAgentTrainingCompletions::class,
                SyncPhoneNumbers::class,
                LoadSmsProspects::class,
                \Cmd\Reports\Console\Commands\SmsReadinessCommand::class,
                \Cmd\Reports\Console\Commands\SmsRunArchiveCommand::class,
                \Cmd\Reports\Console\Commands\SmsRunEmailCommand::class,
                \Cmd\Reports\Console\Commands\SmsRunPublicationCommand::class,
                \Cmd\Reports\Console\Commands\SmsRunDebtPleteImportCommand::class,
                \Cmd\Reports\Console\Commands\RecoverSmsRunDebtPleteImports::class,
                \Cmd\Reports\Console\Commands\RecoverSmsAutomaticHandoffs::class,
                \Cmd\Reports\Console\Commands\RefreshSmsAvailability::class,
                \Cmd\Reports\Console\Commands\SmsStoredDebtCommand::class,
                \Cmd\Reports\Console\Commands\RegisterJudeSmsEvent::class,
                SyncCalls::class,
                SyncNegotiatorPayrollData::class,
                RefreshForthApiTokens::class,
                UpdateLendingUSAStatuses::class,
                SyncAgentCommissionTierEnrollments::class,
                GenerateEmployeesReport::class,
                SyncLeaderboardRecords::class,
                GenerateConsumerAffairsFundedReport::class,
                GenerateConsumerAffairsSettlementReport::class,
                GenerateLowBalanceReport::class,
                GenerateUnclearedSettlementPaymentsReport::class,
                GenerateOfferAuthorizationReport::class,
                GenerateReconsiderationReport::class,
                GenerateMissingAssignmentsReport::class,
                SyncDroppedStatusPreview::class,
                SyncDroppedStatus::class,
                SyncEmployeeSfUids::class,
                GenerateAdvanceRecoupReport::class,
                GenerateParamountEpfSummary::class,
                GenerateAdvanceRequest::class,
                BackfillLegacyInvoices::class,
            ]);
        }

        // seed permissions for central and tenants
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Cmd\Reports\Console\Commands\SeedCmdReportPermissions::class,
            ]);

            $this->callAfterResolving('artisan', function (): void {
                $this->app->call(\Cmd\Reports\Console\Commands\SeedCmdReportPermissions::class);
            });
        }
    }

    public function register()
    {
        $inspectPath = 'api/internal/prospect-lists/*/inspect';
        $this->app['config']->push('telescope.ignore_paths', $inspectPath);
        $this->app['config']->push('debugbar.except', $inspectPath);
        // Use a client without an event dispatcher so scrub credentials and phone numbers stay out of HTTP telemetry.
        $this->app->bind(\Cmd\Reports\Services\TcpaLitigatorScrubber::class,
            static fn () => new \Cmd\Reports\Services\TcpaLitigatorScrubber(new \Illuminate\Http\Client\Factory()));

        // Lightweight until explicitly preparing/sending a handoff. Reading run
        // status must not resolve a recipient database or contact Graph.
        $this->app->bind(\Cmd\Reports\Services\SmsRunEmailGateway::class,
            static fn () => new \Cmd\Reports\Services\SmsTableRunEmailGateway());
        // 'dropbox' unless S3 is chosen explicitly; an unknown provider fails instead of falling back.
        $this->app->bind(\Cmd\Reports\Services\SmsRunLinkPublisher::class, static fn () => match (config('sms-exports.file_publication_provider', 'dropbox')) {
            'dropbox' => new \Cmd\Reports\Services\SmsDropboxRunLinkPublisher(),
            's3' => new \Cmd\Reports\Services\SmsS3RunLinkPublisher(),
            default => throw new \RuntimeException('Unknown SMS file publication provider.'),
        });
        $this->app->bind(\Cmd\Reports\Services\SmsDebtPleteImportGateway::class,
            static fn () => new \Cmd\Reports\Services\SmsDebtPleteImportClient());
        // Lazy and disabled by default. Never reuse the legacy export disk's destination.
        $this->app->bind(\Cmd\Reports\Services\SmsRunArchiveStore::class, static function () {
            $region = config('sms-exports.run_archive_region');
            $policy = config('sms-exports.run_archive_policy_sha256');
            if (! config('sms-exports.run_archive_enabled', false) || ! is_string($region)
                || ! preg_match('/^[a-z]{2}(?:-[a-z]+)+-\d$/D', $region) || ! is_string($policy)
                || ! preg_match('/^[a-f0-9]{64}$/D', $policy)) {
                throw new \RuntimeException('The SMS archive provider requires its reviewed explicit configuration.');
            }
            return new \Cmd\Reports\Services\SmsS3RunArchiveStore(
                new \Aws\S3\S3Client(['version' => 'latest', 'region' => $region]),
                (string) config('sms-exports.run_archive_bucket'),
                (string) config('sms-exports.run_archive_expected_owner'),
                (string) config('sms-exports.run_archive_encryption'),
                config('sms-exports.run_archive_kms_key_arn')
            );
        });
        // Bind the Forth CRM/Pay execution gateway as the default implementation.
        // Host apps that need a different gateway can override this binding in their
        // own service provider after calling parent::register().
        $this->app->singleton(PmodExecutionGateway::class, ForthPayPmodExecutionGateway::class);
        $this->app->singleton(PmodEmailNotificationService::class);

        // Singleton so Generate:resume-payments reuses one Panther/Chromium
        // browser session across all contacts in a run.
        $this->app->singleton(\Cmd\Reports\Pmod\Services\DppSeleniumService::class, static function (): \Cmd\Reports\Pmod\Services\DppSeleniumService {
            return \Cmd\Reports\Pmod\Services\DppSeleniumService::fromConfig();
        });

        // DebtPayPro "post" data-API client for Phase 4 status/note writes
        // (replicates the VBA UpdateCRMData* subs). Constructor needs config, so
        // bind it explicitly rather than relying on autowiring.
        $this->app->singleton(\Cmd\Reports\Pmod\Services\DppDataClient::class, static function (): \Cmd\Reports\Pmod\Services\DppDataClient {
            return \Cmd\Reports\Pmod\Services\DppDataClient::fromConfig();
        });

        $this->app->singleton(PmodDispatcher::class, function ($app) {
            $gateway = $app->make(PmodExecutionGateway::class);
            $liveDraftUpdates = (bool) config('services.pmod.live_draft_updates', false);

            return new PmodDispatcher([
                // Full automation handlers
                new ChangePaymentAction($gateway, $liveDraftUpdates),
                new AdditionalPaymentAction($gateway, $liveDraftUpdates),
                new SkipPaymentAction($gateway, $liveDraftUpdates),
                new RescheduleAllPaymentsAction($gateway, $liveDraftUpdates),
                new IncreaseAllFuturePaymentsAction($gateway, $liveDraftUpdates),
                new PmodLumpSumAction($gateway, $liveDraftUpdates),
                new PmodIncreasePaymentsAction($gateway, $liveDraftUpdates),
                new PmodIncreasePaymentsAndExtendProgramAction($gateway, $liveDraftUpdates),
                new PmodExtendProgramAction($gateway, $liveDraftUpdates),
                new PaymentRefundAction($gateway, $liveDraftUpdates),
                new CapturePmodRequestAction($gateway, PmodActionType::VOID_SETTLEMENT),
                new CapturePmodRequestAction($gateway, PmodActionType::SETTLEMENT_APPROVAL),
            ]);
        });
    }
}
