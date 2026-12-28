<?php

declare(strict_types=1);

namespace Cmd\Reports\Pmod\Services;

use Cmd\Reports\Pmod\Contracts\PmodCreditorDirectory;
use Cmd\Reports\Pmod\Contracts\PmodExecutionGateway;
use Cmd\Reports\Pmod\Contracts\PmodTaskGateway;
use Cmd\Reports\Pmod\Data\PmodWorkItem;
use Cmd\Reports\Pmod\Support\PmodBusinessDateResolver;
use Cmd\Reports\Services\DBConnector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

final class ForthPayPmodExecutionGateway implements PmodExecutionGateway, PmodCreditorDirectory, PmodTaskGateway
{
    private const FORTH_CRM_BASE_URL = 'https://api.forthcrm.com/v1';
    private const FORTH_PAY_BASE_URL = 'https://api.forthpay.com/v1';

    /** Forth honours a perPage large enough to return the whole catalogue in one call. */
    private const CREDITOR_PAGE_SIZE = 25000;

    /**
     * Only reached if a future server-side cap forces real paging. Sized so any
     * sane cap (>= 200/page) still covers the catalogue. If Forth ever caps
     * perPage low enough that this truncates, the map logs
     * "creditor catalogue incomplete" and names fail closed to manual review —
     * but the real fix then is a warm-ahead command, not a bigger cap: 500+
     * sequential requests inside a PMOD job would blow the job timeout and
     * never write the cache at all.
     */
    private const CREDITOR_MAX_PAGES = 60;

    private ?DBConnector $dbConnector = null;
    private array $apiKeyCache = [];

    /** @var array<string, array<string, list<string>>> in-request memo of the creditor catalogue */
    private array $creditorMapCache = [];

    /** @var array<string, array<string, mixed>|null> in-request memo of single creditor lookups */
    private array $creditorRecordCache = [];

    private function getDbConnector(): DBConnector
    {
        if ($this->dbConnector === null) {
            $this->dbConnector = DBConnector::fromEnvironment('plaw');
            $this->dbConnector->initializeSqlServer();
        }
        return $this->dbConnector;
    }

    private function getApiKey(string $tenantId): string
    {
        $category = strtoupper($tenantId);

        if (isset($this->apiKeyCache[$category])) {
            return $this->apiKeyCache[$category];
        }

        $cacheKey = "pmod_api_key_{$category}";
        $apiKey = Cache::get($cacheKey);

        if ($apiKey) {
            $this->apiKeyCache[$category] = $apiKey;
            return $apiKey;
        }

        try {
            $connector = $this->getDbConnector();
            $sql = "SELECT API_Key FROM TblAPIKeys WHERE Category = ?";
            $result = $connector->querySqlServer($sql, [$category]);

            if ($result['success'] && !empty($result['data'])) {
                $apiKey = $result['data'][0]['API_Key'] ?? null;

                if ($apiKey) {
                    Cache::put($cacheKey, $apiKey, now()->addHours(1));
                    $this->apiKeyCache[$category] = $apiKey;

                    Log::info('PMOD: Fetched API key from TblAPIKeys', [
                        'tenant' => $tenantId,
                        'category' => $category,
                    ]);

                    return $apiKey;
                }
            }

            Log::warning('PMOD: API key not found in TblAPIKeys, falling back to env', [
                'tenant' => $tenantId,
                'category' => $category,
            ]);
        } catch (\Throwable $e) {
            Log::warning('PMOD: Failed to fetch API key from database, falling back to env', [
                'tenant' => $tenantId,
                'error' => $e->getMessage(),
            ]);
        }

        $apiKey = match ($tenantId) {
            'ldr' => config('services.crm.ldr_api_key'),
            'plaw' => config('services.crm.plaw_api_key'),
            'lt' => config('services.crm.lt_api_key'),
            default => throw new \InvalidArgumentException("Unknown tenant: {$tenantId}"),
        };

        if (empty($apiKey)) {
            throw new \RuntimeException("CRM API key not configured for tenant: {$tenantId}");
        }

        return $apiKey;
    }

    private function crmClient(string $tenantId): \Illuminate\Http\Client\PendingRequest
    {
        return Http::acceptJson()
            ->timeout(120)
            ->baseUrl(self::FORTH_CRM_BASE_URL)
            ->withHeaders([
                'Api-Key' => $this->getApiKey($tenantId),
            ]);
    }

    private function payClient(string $tenantId): \Illuminate\Http\Client\PendingRequest
    {
        return Http::acceptJson()
            ->timeout(120)
            ->baseUrl(self::FORTH_PAY_BASE_URL)
            ->withHeaders([
                'Api-Key' => $this->getApiKey($tenantId),
            ]);
    }

    /**
     * A contact's Forth tasks, open and completed: GET /contacts/{id}/tasks.
     *
     * Forth returns at most the contact's OLDEST 100 tasks (response.results) plus the real total
     * (response.count), and ignores page/limit/per_page/perPage (verified 2026-12-01). So when
     * total > count(tasks) the list is cut off and the newest tasks are missing; callers must not
     * read "not in the list" as "doesn't exist" then.
     * Returns null when the call fails, so the caller can tell "no tasks" from "couldn't check".
     *
     * @return array{tasks: list<array<string, mixed>>, total: int}|null
     */
    public function getContactTasks(string $tenantId, string $contactId): ?array
    {
        try {
            $response = $this->crmClient($tenantId)->get("/contacts/{$contactId}/tasks");
        } catch (\Throwable $e) {
            Log::warning('Forth tasks: list failed', [
                'tenant_id' => $tenantId,
                'contact_id' => $contactId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $results = $response->json('response.results');
        if (!$response->successful() || !is_array($results) || !array_is_list($results)) {
            Log::warning('Forth tasks: list rejected or unexpected shape', [
                'tenant_id' => $tenantId,
                'contact_id' => $contactId,
                'status' => $response->status(),
            ]);

            return null;
        }

        $count = $response->json('response.count');

        return [
            'tasks' => $results,
            'total' => is_numeric($count) ? max((int) $count, count($results)) : count($results),
        ];
    }

    /**
     * Create a Forth CRM task: POST /tasks. Returns the new task id, or null on failure.
     * Never retried here: a timeout may still have created the task, and the next run's
     * open-task check is what prevents a duplicate.
     *
     * @param array<string, mixed> $payload
     */
    public function createTask(string $tenantId, array $payload): ?string
    {
        $context = [
            'tenant_id' => $tenantId,
            'contact_id' => $payload['contact_id'] ?? null,
            'defined_task' => $payload['defined_task'] ?? null,
        ];

        try {
            $response = $this->crmClient($tenantId)->post('/tasks', $payload);
        } catch (\Throwable $e) {
            Log::error('Forth tasks: create failed', $context + ['error' => $e->getMessage()]);

            return null;
        }

        $code = $response->json('status.code');
        $id = $response->json('response.id') ?? $response->json('data.id');
        $okCode = $code === null || (is_numeric($code) && (int) $code >= 200 && (int) $code < 300);

        if (!$response->successful() || !$okCode || !is_scalar($id) || !ctype_digit((string) $id)) {
            Log::error('Forth tasks: create rejected', $context + [
                'status' => $response->status(),
                'api_code' => $code,
                'response' => mb_substr($response->body(), 0, 500),
            ]);

            return null;
        }

        Log::info('Forth tasks: created', $context + ['task_id' => (string) $id]);

        return (string) $id;
    }

    /** One Forth CRM task: GET /tasks/{id}. A deleted task answers 404 (verified 2026-12-01). */
    public function getTask(string $tenantId, string $taskId): ?array
    {
        $context = ['tenant_id' => $tenantId, 'task_id' => $taskId];

        try {
            $response = $this->crmClient($tenantId)->get("/tasks/{$taskId}");
        } catch (\Throwable $e) {
            Log::warning('Forth tasks: read failed', $context + ['error' => $e->getMessage()]);

            return null;
        }

        $task = $response->json('response');
        if (!$response->successful() || !is_array($task) || (string) ($task['id'] ?? '') !== $taskId) {
            Log::warning('Forth tasks: read rejected or unexpected shape', $context + ['status' => $response->status()]);

            return null;
        }

        return $task;
    }

    public function getContactTransactions(PmodWorkItem $workItem): array
    {
        Log::info('PMOD: Fetching contact transactions via ForthPay reports', [
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'idempotency_key' => $workItem->idempotencyKey,
        ]);

        // ForthPay /reports/transactions returns ALL records; the Forth CRM
        // /contacts/{id}/transactions endpoint is capped at 100 with no
        // pagination (confirmed with Forth team), so we use the reports endpoint.
        $response = $this->payClient($workItem->tenantId)
            ->post('/reports/transactions', [
                'client_id' => ['values' => [[$workItem->contactId]]],
                '_offset' => null,
                '_limit' => 5000,
            ]);

        if (!$response->successful()) {
            Log::error('PMOD: Failed to fetch contact transactions', [
                'contact_id' => $workItem->contactId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            return [];
        }

        $items = $response->json('response') ?? [];

        // Map ForthPay reports shape to the structure all action handlers
        // and PmodTransactionMatcher expect. Critical conversions:
        //  - transaction_type "Draft" -> type "D" (filters check uppercase 'D')
        //  - active bool -> "1"/"0" string (creditor actions strict-compare === '1')
        //  - transaction_status "Cancel" -> cancelled true (filters use empty())
        //  - id -> draft_id (for D-type, used by extractAuthoritativeDraftId)
        $typeMap = [
            'Draft'            => 'D',
            'DPG Fee'          => 'DPG',
            'ACH Credit Fee'   => 'C',
            'Disbursement Fee' => 'DF',
            'Settlement'       => 'SF',
            'Performance Fee'  => 'PF',
        ];

        $transactions = [];
        foreach ($items as $tx) {
            if (!is_array($tx)) {
                continue;
            }

            $shortType = $typeMap[$tx['transaction_type'] ?? ''] ?? '?';
            $isActive = (bool) ($tx['active'] ?? false);
            $status = $tx['transaction_status'] ?? null;

            $mapped = [
                'transaction_id'   => isset($tx['id']) ? (string) $tx['id'] : null,
                'type'             => $shortType,
                'transaction_type' => $tx['transaction_type'] ?? null,
                'process_date'     => $tx['process_date'] ?? null,
                'amount'           => $tx['amount'] ?? null,
                'memo'             => $tx['memo'] ?? null,
                'active'           => $isActive ? '1' : '0',
                'cancelled'        => $status === 'Cancel',
                'completed'        => (bool) ($tx['completed'] ?? false),
                'status_label'     => $status,
                'client_id'        => $tx['client_id'] ?? null,
                'linked_to'        => $tx['linked_to'] ?? null,
                'sub_type'         => $tx['sub_type'] ?? null,
                'cleared_date'     => $tx['cleared_date'] ?? null,
                'returned_date'    => $tx['returned_date'] ?? null,
            ];

            if ($shortType === 'D' && $mapped['transaction_id'] !== null) {
                $mapped['draft_id'] = $mapped['transaction_id'];
            }

            $transactions[] = $mapped;
        }

        Log::info('PMOD: Contact transactions fetched', [
            'contact_id' => $workItem->contactId,
            'transaction_count' => count($transactions),
        ]);

        return $transactions;
    }

    public function createContactNote(PmodWorkItem $workItem, string $content, bool $public = true): array
    {
        Log::info('PMOD: Creating contact note', [
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'public' => $public,
            'dry_run' => $workItem->dryRun,
            'idempotency_key' => $workItem->idempotencyKey,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would create contact note', [
                'contact_id' => $workItem->contactId,
                'content_length' => strlen($content),
            ]);
            return [
                'note_id' => 'dry_run_note_' . uniqid(),
                'contact_id' => $workItem->contactId,
                'content' => $content,
                'dry_run' => true,
            ];
        }

        $response = $this->crmClient($workItem->tenantId)
            ->post("/contacts/{$workItem->contactId}/notes", [
                'content' => $content,
                'public' => $public,
                'note_type' => 2,
            ]);

        if (!$response->successful()) {
            Log::error('PMOD: Failed to create contact note', [
                'contact_id' => $workItem->contactId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to create contact note');
        }

        $noteData = $response->json('response', []);

        Log::info('PMOD: Contact note created', [
            'contact_id' => $workItem->contactId,
            'note_id' => $noteData['note_id'] ?? null,
        ]);

        return $noteData;
    }

    public function createDraft(PmodWorkItem $workItem, array $payload): array
    {
        $payload = $this->withBusinessProcessDate($payload);

        Log::info('PMOD: Creating draft', [
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'payload' => $payload,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run' => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would create draft', ['payload' => $payload]);
            return ['draft_id' => 'dry_run_' . uniqid(), 'status' => 'dry_run'];
        }

        $response = null;
        for ($attempt = 1; $attempt <= 7; $attempt++) {
            $response = $this->payClient($workItem->tenantId)
                ->post('/drafts', $payload);

            if ($response->successful() || ! $this->shouldRetryWithNextDate($response->body(), $payload)) {
                break;
            }

            $payload['process_date'] = PmodBusinessDateResolver::nextBusinessDay(
                PmodBusinessDateResolver::nextDay((string) $payload['process_date'])
            );
        }

        if ($response === null || !$response->successful()) {
            Log::error('PMOD: Failed to create draft', [
                'contact_id' => $workItem->contactId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to create draft');
        }

        $draftData = $response->json();

        Log::info('PMOD: Draft created', [
            'contact_id' => $workItem->contactId,
            'draft_id' => $draftData['draft_id'] ?? null,
        ]);

        return $draftData;
    }

    public function updateDraft(PmodWorkItem $workItem, string $draftId, array $payload): array
    {
        $payload = $this->withBusinessProcessDate($payload);

        Log::info('PMOD: Updating draft', [
            'draft_id' => $draftId,
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'payload' => $payload,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run' => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would update draft', ['draft_id' => $draftId, 'payload' => $payload]);
            return ['draft_id' => $draftId, 'status' => 'dry_run'];
        }

        $response = null;
        for ($attempt = 1; $attempt <= 7; $attempt++) {
            $response = $this->payClient($workItem->tenantId)
                ->put("/drafts/{$draftId}", $payload);

            if ($response->successful() || ! $this->shouldRetryWithNextDate($response->body(), $payload)) {
                break;
            }

            $payload['process_date'] = PmodBusinessDateResolver::nextBusinessDay(
                PmodBusinessDateResolver::nextDay((string) $payload['process_date'])
            );
        }

        if ($response === null || !$response->successful()) {
            Log::error('PMOD: Failed to update draft', [
                'draft_id' => $draftId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to update draft');
        }

        $draftData = $response->json();

        Log::info('PMOD: Draft updated', ['draft_id' => $draftId]);

        return $draftData;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withBusinessProcessDate(array $payload): array
    {
        if (! empty($payload['process_date'])) {
            $payload['process_date'] = PmodBusinessDateResolver::nextBusinessDay((string) $payload['process_date']);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function shouldRetryWithNextDate(string $responseBody, array $payload): bool
    {
        return ! empty($payload['process_date'])
            && PmodBusinessDateResolver::looksLikeDateRejection($responseBody);
    }

    public function cancelDraft(PmodWorkItem $workItem, string $draftId): array
    {
        Log::info('PMOD: Cancelling draft', [
            'draft_id' => $draftId,
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run' => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would cancel draft', ['draft_id' => $draftId]);
            return ['draft_id' => $draftId, 'status' => 'dry_run_cancelled'];
        }

        $response = $this->payClient($workItem->tenantId)
            ->post("/drafts/{$draftId}/cancel");

        if (!$response->successful()) {
            Log::error('PMOD: Failed to cancel draft', [
                'draft_id' => $draftId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to cancel draft');
        }

        $draftData = $response->json();

        Log::info('PMOD: Draft cancelled', ['draft_id' => $draftId]);

        return $draftData;
    }

    public function voidSettlementOffer(PmodWorkItem $workItem, string $settlementId): array
    {
        Log::info('PMOD: Voiding settlement offer', [
            'settlement_id' => $settlementId,
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run' => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would void settlement', ['settlement_id' => $settlementId]);
            return ['settlement_id' => $settlementId, 'status' => 'dry_run_voided'];
        }

        $response = $this->crmClient($workItem->tenantId)
            ->post("/settlements/{$settlementId}/void");

        // Forth can answer HTTP 200 with an error in status.code.
        if (!$response->successful() || (int) ($response->json('status.code') ?? 200) >= 400) {
            Log::error('PMOD: Failed to void settlement offer', [
                'settlement_id' => $settlementId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to void settlement offer');
        }

        $settlementData = $response->json('response', []);

        Log::info('PMOD: Settlement offer voided', ['settlement_id' => $settlementId]);

        return $settlementData;
    }

    public function getSettlementOffer(PmodWorkItem $workItem, string $settlementId): array
    {
        Log::info('PMOD: Fetching settlement offer', [
            'settlement_id' => $settlementId,
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
        ]);

        $response = $this->crmClient($workItem->tenantId)
            ->get("/settlement_offers/{$settlementId}");

        if (! $response->successful()) {
            Log::error('PMOD: Failed to fetch settlement offer', [
                'settlement_id' => $settlementId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to fetch settlement offer');
        }

        return $this->unwrapCrmRecord($response->json());
    }

    public function updateSettlementOfferStatus(PmodWorkItem $workItem, string $settlementId, string $statusId): array
    {
        Log::info('PMOD: Updating settlement offer status', [
            'settlement_id' => $settlementId,
            'status_id' => $statusId,
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'dry_run' => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            return [
                'settlement_id' => $settlementId,
                'status_id' => $statusId,
                'status' => 'dry_run',
            ];
        }

        $response = $this->crmClient($workItem->tenantId)
            ->put("/settlement_offers/{$settlementId}/status", [
                'status_id' => (string) $statusId,
            ]);

        if (! $response->successful()) {
            Log::error('PMOD: Failed to update settlement offer status', [
                'settlement_id' => $settlementId,
                'status_id' => $statusId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to update settlement offer status');
        }

        return $this->unwrapCrmRecord($response->json());
    }

    /**
     * @param mixed $payload
     * @return array<string, mixed>
     */
    private function unwrapCrmRecord(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        $data = $payload['response'] ?? $payload;
        if (is_array($data) && array_is_list($data) && isset($data[0]) && is_array($data[0])) {
            return $data[0];
        }

        return is_array($data) ? $data : [];
    }

    public function resumePayments(PmodWorkItem $workItem): array
    {
        Log::info('PMOD: Resuming payments', [
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run' => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would resume payments', ['contact_id' => $workItem->contactId]);
            return ['contact_id' => $workItem->contactId, 'status' => 'dry_run_resumed'];
        }

        $response = $this->crmClient($workItem->tenantId)
            ->post("/contacts/{$workItem->contactId}/resume-payments");

        if (!$response->successful()) {
            Log::error('PMOD: Failed to resume payments', [
                'contact_id' => $workItem->contactId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to resume payments');
        }

        $paymentData = $response->json('response', []);

        Log::info('PMOD: Payments resumed', ['contact_id' => $workItem->contactId]);

        return $paymentData;
    }

    /**
     * Resume payments for a single contact without constructing a full
     * PmodWorkItem. Used by Generate:resume-payments Phase 4, which processes a
     * Snowflake-derived list of contacts rather than PMOD work items.
     *
     * Throws on any non-2xx so the caller can fall back to the VBA's
     * "(Unable to Resume)" reporting path.
     *
     * @return array<string, mixed>
     */
    public function resumePaymentsForContact(string $tenantId, string $contactId, bool $dryRun = false): array
    {
        Log::info('PMOD: Resuming payments (contact)', [
            'contact_id' => $contactId,
            'tenant_id' => $tenantId,
            'dry_run' => $dryRun,
        ]);

        if ($dryRun) {
            return ['contact_id' => $contactId, 'status' => 'dry_run_resumed'];
        }

        $response = $this->crmClient($tenantId)
            ->post("/contacts/{$contactId}/resume-payments");

        if (!$response->successful()) {
            Log::warning('PMOD: resume-payments not successful', [
                'contact_id' => $contactId,
                'tenant_id' => $tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to resume payments: HTTP ' . $response->status());
        }

        // Log the success status + a body snippet so the first live test gives a
        // clear yes/no on whether this endpoint actually reschedules the draft.
        Log::info('PMOD: resume-payments succeeded', [
            'contact_id' => $contactId,
            'tenant_id' => $tenantId,
            'status' => $response->status(),
            'response' => mb_substr($response->body(), 0, 300),
        ]);

        return $response->json('response', []);
    }

    /**
     * Diagnostic for the Forth resume-payments API. READ-ONLY by default (safe on
     * ANY contact, including real ones): checks token health, whether the contact
     * resolves, and which transactions path is real — surfacing any enrollment id
     * distinct from the contact id. Only when $execute is true does it fire the
     * resume POST itself (an ACTION — TEST FILES ONLY).
     *
     * Disambiguates the AI-inferred paths (developer.setforth.com, 2026-06-30) from
     * the real ones, and rules out token/contact-state confounds before we trust
     * any 404. Never throws — every call's raw status + body is reported.
     *
     * @return array<string, mixed>
     */
    public function probeResumePayments(string $tenantId, string $contactId, bool $execute = false): array
    {
        $out = ['tenant' => $tenantId, 'contact_id' => $contactId, 'execute' => $execute, 'checks' => []];

        $record = function (string $label, string $method, string $path, $resp) use (&$out): void {
            $out['checks'][] = [
                'label'  => $label,
                'call'   => $method . ' ' . $path,
                'status' => $resp->status(),
                'ok'     => $resp->successful(),
                'body'   => mb_substr($resp->body(), 0, 500),
            ];
        };

        // --- READ-ONLY (safe on real contacts) ---

        // Token health: /contact-stages is a known-good CRM endpoint. A 404 here
        // means the token is stale (refresh:forth-api-tokens), not a bad path.
        $record(
            'token_health (contact-stages)',
            'GET',
            '/contact-stages',
            $this->crmClient($tenantId)->get('/contact-stages')
        );

        // Does the contact resolve under this token? Body may reveal an enrollment id.
        $record(
            'contact resolves',
            'GET',
            "/contacts/{$contactId}",
            $this->crmClient($tenantId)->get("/contacts/{$contactId}")
        );

        // Real CRM transactions path (the gateway already uses /contacts/{id}/...).
        $record(
            'transactions (real /contacts path)',
            'GET',
            "/contacts/{$contactId}/transactions",
            $this->crmClient($tenantId)->get("/contacts/{$contactId}/transactions")
        );

        // AI-inferred transactions path — confirms whether the servicing/ prefix is real.
        $record(
            'transactions (inferred servicing path)',
            'GET',
            "/servicing/transactions/get-contact-transactions?id={$contactId}",
            $this->crmClient($tenantId)->get('/servicing/transactions/get-contact-transactions', ['id' => $contactId])
        );

        // --- ACTION (test files only) ---
        // Real path confirmed from the live doc page (2026-06-30):
        //   POST /contacts/{id}/resume  ({id} = contact id; 200 => {"response":{"paused":false}})
        // NOTE: /resume checks the real "payments paused" flag, NOT the CRM lead
        // status ("Paused / Hold") or a gateway hold. To confirm the 200 path we
        // pause first (paused=true) then resume (paused=false) — net state returns
        // to active. Safe on a test file.
        if ($execute) {
            $record(
                'pause (real /contacts/{id}/pause)',
                'POST',
                "/contacts/{$contactId}/pause",
                $this->crmClient($tenantId)->post("/contacts/{$contactId}/pause")
            );
            $record(
                'resume (real /contacts/{id}/resume)',
                'POST',
                "/contacts/{$contactId}/resume",
                $this->crmClient($tenantId)->post("/contacts/{$contactId}/resume")
            );
        }

        Log::info('PMOD: probeResumePayments', $out);

        return $out;
    }

    /**
     * Diagnostic for the Forth endpoints behind the six capture-only banking and
     * creditor actions (add/remove creditor, client banking, sponsor banking).
     *
     * Those handlers were written, tested live in 2026-06, then reverted to
     * capture-only because the Forth calls came back 404 or 400 - but which of
     * the two was never recorded per endpoint, and they are different problems:
     * 404 means the path is wrong, 400 means the path is right and the payload
     * is wrong. This separates them, endpoint by endpoint.
     *
     * READ-ONLY by default and safe on any contact, including real ones.
     *
     * $execute additionally creates a debt and immediately cancels it. That is
     * an ACTION - TEST FILES ONLY - but self-cleaning, mirroring the
     * pause/resume round-trip in probeResumePayments().
     *
     * $executeBanking is deliberately separate and NOT implied by $execute:
     * banking writes change where a client's money is drafted from. It sends an
     * EMPTY body, so it cannot set an account - a live path answers 400 (bad
     * payload) and a wrong path answers 404, which is the whole signal we need.
     *
     * Never throws - every call's raw status + body is reported.
     *
     * @return array<string, mixed>
     */
    public function probeCreditorAndBankingEndpoints(
        string $tenantId,
        string $contactId,
        bool $execute = false,
        bool $executeBanking = false,
    ): array {
        $out = [
            'tenant' => $tenantId,
            'contact_id' => $contactId,
            'execute' => $execute,
            'execute_banking' => $executeBanking,
            'checks' => [],
        ];

        $call = function (string $label, string $method, string $path, callable $send) use (&$out): ?array {
            try {
                $response = $send();

                $out['checks'][] = [
                    'label'  => $label,
                    'call'   => $method . ' ' . $path,
                    'status' => $response->status(),
                    'ok'     => $response->successful(),
                    'body'   => mb_substr($response->body(), 0, 1000),
                ];

                return $response->successful() ? ($response->json() ?? []) : null;
            } catch (\Throwable $e) {
                $out['checks'][] = [
                    'label'  => $label,
                    'call'   => $method . ' ' . $path,
                    'status' => 0,
                    'ok'     => false,
                    'body'   => 'EXCEPTION: ' . $e->getMessage(),
                ];

                return null;
            }
        };

        // --- READ-ONLY (safe on real contacts) ---

        // Token health first: a 404 here means the token is stale
        // (refresh:forth-api-tokens), not that the paths below are wrong.
        $call('token health', 'GET', '/contact-stages',
            fn () => $this->crmClient($tenantId)->get('/contact-stages'));

        $call('contact resolves', 'GET', "/contacts/{$contactId}",
            fn () => $this->crmClient($tenantId)->get("/contacts/{$contactId}"));

        // Both Remove Creditor actions call this before cancelling a debt.
        $call('list debts (remove-creditor step 1)', 'GET', "/contacts/{$contactId}/debts",
            fn () => $this->crmClient($tenantId)->get("/contacts/{$contactId}/debts"));

        // Does a creditor catalogue exist? Both Add Creditor actions hard-require
        // a Forth creditor_id and capture without one, so if portals only send a
        // creditor name we need a name -> id lookup before they can go live.
        $call('creditor catalogue (name -> id lookup)', 'GET', '/creditors',
            fn () => $this->crmClient($tenantId)->get('/creditors'));

        // addBankAccount() targets this resource. A GET establishes whether it
        // exists at all without writing anything.
        $call('bank account resource', 'GET', "/contacts/{$contactId}/bank-account",
            fn () => $this->crmClient($tenantId)->get("/contacts/{$contactId}/bank-account"));

        // Void Settlement is note-only too, and voidSettlementOffer() is the
        // same call PmodLumpSumAction and SkipPaymentAction make on their live
        // path when settlement ids are present - so this path matters beyond
        // the note-only action itself, and has never been confirmed either.
        $settlements = $call('list settlements', 'GET', "/contacts/{$contactId}/settlements",
            fn () => $this->crmClient($tenantId)->get("/contacts/{$contactId}/settlements"));

        // A void cannot be undone, so there is no safe write probe for it.
        // There is no safe read-only substitute: Forth answers 404 for a wrong VERB
        // as well as a wrong path (GET /reports/transactions 404s though POST works,
        // verified 2026-08-31), so probing the void route with a GET cannot tell an
        // absent route from a POST-only one. Reported for the record, not as a signal.
        $settlementId = $settlements['response']['results'][0]['id']
            ?? $settlements['response'][0]['id']
            ?? null;

        if ($settlementId !== null) {
            $call('void route (GET - inconclusive, see note)', 'GET', "/settlements/{$settlementId}/void",
                fn () => $this->crmClient($tenantId)->get("/settlements/{$settlementId}/void"));
        } else {
            $out['checks'][] = [
                'label'  => 'void route (GET - inconclusive, see note)',
                'call'   => 'GET /settlements/{id}/void',
                'status' => 0,
                'ok'     => false,
                'body'   => 'SKIPPED: no settlement id on this contact to probe with. Re-run against a contact that has one.',
            ];
        }

        // --- ACTION: debt create then immediate cancel (test files only) ---
        if ($execute) {
            // 'creditor' is omitted on purpose: createDebt() sends it as the Forth
            // creditor id, which we do not have here. If the path is live, Forth's
            // 400 names the fields it wants - which is exactly what we are after.
            $created = $call('create debt (add-creditor step 1)', 'POST', '/debts',
                fn () => $this->crmClient($tenantId)->post('/debts', [
                    'client_id'       => $contactId,
                    'account_number'  => 'PMOD-PROBE',
                    'balance'         => '1.00',
                    'original_amount' => '1.00',
                ]));

            $debtId = $created['response']['id'] ?? $created['id'] ?? $created['debt_id'] ?? null;

            if ($debtId !== null) {
                $call('delete probe debt (cleanup)', 'DELETE', "/debts/{$debtId}",
                    fn () => $this->crmClient($tenantId)->delete("/debts/{$debtId}"));
            } else {
                $out['checks'][] = [
                    'label'  => 'delete probe debt (cleanup)',
                    'call'   => 'DELETE /debts/{id}',
                    'status' => 0,
                    'ok'     => false,
                    'body'   => 'SKIPPED: create returned no debt id, so nothing was left behind.',
                ];
            }
        }

        // --- ACTION: banking write paths, empty body so nothing can be set ---
        if ($executeBanking) {
            $call('bank account write (PUT, empty body)', 'PUT', "/contacts/{$contactId}/bank-account",
                fn () => $this->crmClient($tenantId)->put("/contacts/{$contactId}/bank-account", []));

            $call('bank account write (POST, empty body)', 'POST', "/contacts/{$contactId}/bank-account",
                fn () => $this->crmClient($tenantId)->post("/contacts/{$contactId}/bank-account", []));

            // --- Does a sponsor need to exist as its own Forth contact first? ---
            //
            // This decides how much of the legacy VBA we have to rebuild. AddSponsorContact
            // (stage 2) creates the sponsor as a separate CRM contact purely so AddSponsor
            // (stage 3) has a Sponsor_CID to link. If Forth will take the sponsor's details
            // inline on the bank-account write, stage 2 is unnecessary and the migration is
            // a fraction of the size.
            //
            // The routing number is deliberately invalid (Forth enforces a 9-digit ABA), so
            // this CANNOT succeed and nothing can be set on the contact. What we are reading
            // is WHICH complaint comes back:
            //   "sponsor_id required"  -> the sponsor must pre-exist; stage 2 is needed
            //   a routing-number error -> the sponsor fields were accepted; stage 2 is not
            $call('sponsor inline vs sponsor_id (PUT, invalid routing so it cannot apply)',
                'PUT', "/contacts/{$contactId}/bank-account",
                fn () => $this->crmClient($tenantId)->put("/contacts/{$contactId}/bank-account", [
                    'sponsor'             => true,
                    'account_holder_name' => 'PROBE ONLY DO NOT USE',
                    'account_type'        => 'checking',
                    'routing_number'      => '000000000',
                    'account_number'      => '000000000',
                ]));
        }

        Log::info('PMOD: probeCreditorAndBankingEndpoints', $out);

        return $out;
    }

    /**
     * Resume a paused contact via the real Forth CRM endpoint (confirmed from the
     * doc page 2026-06-30): POST /contacts/{id}/resume, where {id} is the contact
     * id. Success is HTTP 200 with response.paused === false. This replaces the
     * headless-browser #resumebtn click for Phase 4's high-volume daily resume.
     *
     * Returns a structured outcome rather than throwing on business conflicts:
     *   - 'resumed'   : HTTP 200, response.paused === false (was paused, now active).
     *   - 'not_paused': HTTP 409 "Client is not paused" (already active — no-op,
     *                   confirmed live 2026-06-30). Not an error.
     *   - 'dry_run'   : no call made.
     * Only a genuine failure (other non-2xx / transport error) throws, so the caller
     * can report "(Unable to Resume)" while still writing the status.
     *
     * @return array{result: string, paused: bool|null, status: int, message: string}
     */
    public function resumeContact(string $tenantId, string $contactId, bool $dryRun = false): array
    {
        Log::info('PMOD: resume contact', [
            'contact_id' => $contactId,
            'tenant_id'  => $tenantId,
            'dry_run'    => $dryRun,
        ]);

        if ($dryRun) {
            return ['result' => 'dry_run', 'paused' => null, 'status' => 0, 'message' => 'dry_run'];
        }

        $response = $this->crmClient($tenantId)->post("/contacts/{$contactId}/resume");
        $status = $response->status();
        $message = (string) ($response->json('status.message') ?? '');

        if ($response->successful()) {
            $paused = $response->json('response.paused');

            Log::info('PMOD: contact resumed', [
                'contact_id' => $contactId,
                'tenant_id'  => $tenantId,
                'paused'     => $paused,
            ]);

            return [
                'result'  => 'resumed',
                'paused'  => is_bool($paused) ? $paused : null,
                'status'  => $status,
                'message' => $message,
            ];
        }

        // 409 "Client is not paused" — already active; nothing to resume.
        if ($status === 409) {
            Log::info('PMOD: resume contact - already not paused', [
                'contact_id' => $contactId,
                'tenant_id'  => $tenantId,
                'message'    => $message,
            ]);

            return ['result' => 'not_paused', 'paused' => false, 'status' => 409, 'message' => $message];
        }

        Log::warning('PMOD: resume contact failed', [
            'contact_id' => $contactId,
            'tenant_id'  => $tenantId,
            'status'     => $status,
            'response'   => mb_substr($response->body(), 0, 300),
        ]);

        throw new \RuntimeException("Failed to resume contact {$contactId}: HTTP {$status} {$message}");
    }

    /**
     * Update a contact via Forth CRM. Accepts integer `stage` and `status` IDs
     * (per Forth release notes 2023-07), plus any other contact fields the
     * Update Contact endpoint supports.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updateContact(PmodWorkItem $workItem, array $payload): array
    {
        Log::info('PMOD: Updating contact', [
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'payload' => $payload,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run' => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would update contact', [
                'contact_id' => $workItem->contactId,
                'payload' => $payload,
            ]);
            return [
                'contact_id' => $workItem->contactId,
                'status' => 'dry_run_updated',
                'payload' => $payload,
            ];
        }

        $response = $this->crmClient($workItem->tenantId)
            ->put("/contacts/{$workItem->contactId}", $payload);

        if (!$response->successful()) {
            Log::error('PMOD: Failed to update contact', [
                'contact_id' => $workItem->contactId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to update contact');
        }

        $data = $response->json('response', []);

        Log::info('PMOD: Contact updated', ['contact_id' => $workItem->contactId]);

        return $data;
    }

    /**
     * List all contact stages and their statuses for a tenant. Returns the raw
     * Forth response so callers can extract the integer IDs needed by
     * updateContact()'s `stage` / `status` fields.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * Contact "stages" are Forth's top-level categories (Underwriting, Client,
     * NSF, Cancel, Graduated, Lead, Admin). Each has an integer `id` that a
     * status links back to via its `cat_id`.
     *
     * @return list<array<string, mixed>>
     */
    public function listContactStages(string $tenantId): array
    {
        Log::info('PMOD: Listing contact stages', ['tenant_id' => $tenantId]);

        $response = $this->crmClient($tenantId)
            ->get('/contact-stages');

        if (!$response->successful()) {
            Log::error('PMOD: Failed to list contact stages', [
                'tenant_id' => $tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to list contact stages');
        }

        return $response->json('response.results', []);
    }

    /**
     * Contact "statuses" are the account-specific lead statuses (e.g.
     * "LDR Enrolled (NSF-1)", "System Cancel (NSF-3)"). Each carries an integer
     * `id` (what Update Contact wants) and a `cat_id` pointing at its stage.
     *
     * @return list<array<string, mixed>>
     */
    public function listContactStatuses(string $tenantId): array
    {
        Log::info('PMOD: Listing contact statuses', ['tenant_id' => $tenantId]);

        $response = $this->crmClient($tenantId)
            ->get('/contact-statuses');

        if (!$response->successful()) {
            Log::error('PMOD: Failed to list contact statuses', [
                'tenant_id' => $tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to list contact statuses');
        }

        return $response->json('response.results', []);
    }

    public function createRefund(PmodWorkItem $workItem, array $payload): array
    {
        Log::info('PMOD: Creating refund', [
            'contact_id' => $workItem->contactId,
            'tenant_id' => $workItem->tenantId,
            'payload' => $payload,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run' => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would create refund', ['payload' => $payload]);
            return ['refund_id' => 'dry_run_' . uniqid(), 'status' => 'dry_run'];
        }

        $response = $this->payClient($workItem->tenantId)
            ->post('/refunds', $payload);

        if (!$response->successful()) {
            Log::error('PMOD: Failed to create refund', [
                'contact_id' => $workItem->contactId,
                'tenant_id' => $workItem->tenantId,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            throw new \RuntimeException('Failed to create refund');
        }

        $refundData = $response->json();

        Log::info('PMOD: Refund created', [
            'contact_id' => $workItem->contactId,
            'refund_id' => $refundData['id'] ?? $refundData['refund_id'] ?? null,
        ]);

        return $refundData;
    }

    public function refundDraft(PmodWorkItem $workItem, string $draftId, array $payload): array
    {
        return $this->createRefund($workItem, [
            ...$payload,
            'client_id' => $payload['client_id'] ?? $workItem->contactId,
            'draft_id' => $draftId,
        ]);
    }

    public function getContactDebts(PmodWorkItem $workItem): array
    {
        Log::info('PMOD: Fetching contact debts', [
            'contact_id' => $workItem->contactId,
            'tenant_id'  => $workItem->tenantId,
        ]);

        $response = $this->crmClient($workItem->tenantId)
            ->get("/contacts/{$workItem->contactId}/debts");

        if (!$response->successful()) {
            Log::error('PMOD: Failed to fetch contact debts', [
                'contact_id' => $workItem->contactId,
                'status'     => $response->status(),
                'response'   => $response->body(),
            ]);
            return [];
        }

        // Forth returns the debts as a bare LIST under `response`, not wrapped in
        // `results`. Measured against production 2026-09-02 on PLAW contact
        // 462464571: {"response":[{"object":"debt","id":"148442930",...}],"status":...}.
        //
        // This read `response.results` and therefore returned [] on EVERY call, so
        // both Remove Creditor actions reported debt_not_found no matter what the
        // contact carried. Silent, because an empty list is also what a contact
        // with no debts looks like.
        //
        // `results` is still honoured in case any tenant or a future version wraps
        // it - preferring the list keeps today's behaviour exact.
        $payload = $response->json('response');

        if (is_array($payload) && array_is_list($payload)) {
            return $payload;
        }

        if (is_array($payload) && is_array($payload['results'] ?? null)) {
            return array_values($payload['results']);
        }

        Log::warning('PMOD: contact debts response was not in a recognised shape', [
            'contact_id' => $workItem->contactId,
            'type'       => get_debug_type($payload),
            'keys'       => is_array($payload) ? array_slice(array_keys($payload), 0, 10) : [],
        ]);

        return [];
    }

    public function getContactSummary(PmodWorkItem $workItem): array
    {
        Log::info('PMOD: Fetching contact summary', [
            'contact_id' => $workItem->contactId,
            'tenant_id'  => $workItem->tenantId,
        ]);

        $response = $this->crmClient($workItem->tenantId)
            ->get("/contacts/{$workItem->contactId}/summary");

        if (!$response->successful()) {
            Log::error('PMOD: Failed to fetch contact summary', [
                'contact_id' => $workItem->contactId,
                'status'     => $response->status(),
                'response'   => $response->body(),
            ]);
            return [];
        }

        return $response->json('response', []);
    }

    public function addBankAccount(PmodWorkItem $workItem, array $payload): array
    {
        Log::info('PMOD: Adding bank account', [
            'contact_id'      => $workItem->contactId,
            'tenant_id'       => $workItem->tenantId,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run'         => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would add bank account', ['contact_id' => $workItem->contactId]);
            return ['bank_account_id' => 'dry_run_' . uniqid(), 'status' => 'dry_run'];
        }

        // Try PUT (update) first, then POST (create) if that fails
        $response = $this->crmClient($workItem->tenantId)
            ->put("/contacts/{$workItem->contactId}/bank-account", $payload);

        if (!$response->successful()) {
            $response = $this->crmClient($workItem->tenantId)
                ->post("/contacts/{$workItem->contactId}/bank-account", $payload);
        }

        if (!$response->successful()) {
            $body = $response->body();
            // Treat "already existing" as success — the account is already set, goal achieved
            if (str_contains($body, 'already existing') || str_contains($body, 'Bank Account already')) {
                Log::info('PMOD: Bank account already exists — treating as success', ['contact_id' => $workItem->contactId]);
                return ['status' => 'already_exists', 'contact_id' => $workItem->contactId];
            }
            Log::error('PMOD: Failed to add bank account', [
                'contact_id' => $workItem->contactId,
                'status'     => $response->status(),
                'response'   => $body,
            ]);
            throw new \RuntimeException('Failed to add bank account');
        }

        $data = $response->json('response', []);
        Log::info('PMOD: Bank account added', ['contact_id' => $workItem->contactId]);
        return $data;
    }

    public function getContactNames(PmodWorkItem $workItem): array
    {
        $client = $this->readContact($workItem, $workItem->contactId);
        if ($client === null) {
            throw new \RuntimeException('Failed to read the client\'s name');
        }

        $coApplicantId = $client['linked_coapp']['id'] ?? null;
        $coApplicant = is_scalar($coApplicantId) && ctype_digit((string) $coApplicantId) && (int) $coApplicantId > 0
            ? $this->readContact($workItem, (string) $coApplicantId)
            : null;

        return array_map(static fn (array $contact): array => [
            'first_name' => (string) ($contact['first_name'] ?? ''),
            'last_name'  => (string) ($contact['last_name'] ?? ''),
        ], array_values(array_filter([$client, $coApplicant])));
    }

    /** @return array<string, mixed>|null */
    private function readContact(PmodWorkItem $workItem, string $contactId): ?array
    {
        $response = $this->crmClient($workItem->tenantId)->get("/contacts/{$contactId}");
        $contact = $response->json('response');

        if (!$response->successful() || !is_array($contact)) {
            Log::error('PMOD: Failed to read a contact', ['contact_id' => $contactId, 'status' => $response->status()]);

            return null;
        }

        return $contact;
    }

    public function getGatewayHold(PmodWorkItem $workItem): array
    {
        // Forth Pay's client id is the CRM contact id, and the hold is inside dpg_hold. Clients who are
        // not on hold have it too, with on_hold false (checked on both accounts, 2026-12-28).
        $response = $this->payClient($workItem->tenantId)->get("/clients/{$workItem->contactId}");
        $onHold = $response->json('response.dpg_hold.on_hold');

        if (!$response->successful() || !is_bool($onHold)) {
            Log::error('PMOD: Failed to read the gateway hold', [
                'contact_id' => $workItem->contactId,
                'status'     => $response->status(),
            ]);
            throw new \RuntimeException('Failed to read the gateway hold');
        }

        return ['on_hold' => $onHold, 'reason' => $response->json('response.dpg_hold.hold_reason')];
    }

    public function requestHoldRelease(PmodWorkItem $workItem, string $notes): array
    {
        Log::info('PMOD: Requesting gateway hold release', [
            'contact_id' => $workItem->contactId,
            'tenant_id'  => $workItem->tenantId,
            'dry_run'    => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            return ['status' => 'dry_run'];
        }

        $response = $this->payClient($workItem->tenantId)
            ->post("/clients/{$workItem->contactId}/request-release", array_filter([
                'reply_to_email' => config('services.pmod.hold_release_reply_to'),
                'notes'          => $notes,
            ]));

        // Forth can answer HTTP 200 with an error in status.code.
        if (!$response->successful() || (int) ($response->json('status.code') ?? 200) >= 400) {
            Log::error('PMOD: Failed to request the gateway hold release', [
                'contact_id' => $workItem->contactId,
                'status'     => $response->status(),
                'response'   => $response->body(),
            ]);
            throw new \RuntimeException('Failed to request the gateway hold release');
        }

        return $response->json('response') ?? [];
    }

    public function uploadContactDocument(PmodWorkItem $workItem, string $base64Content, string $fileName, string $description, string $docType): array
    {
        Log::info('PMOD: Uploading contact document', [
            'contact_id' => $workItem->contactId,
            'tenant_id'  => $workItem->tenantId,
            'file_name'  => $fileName,
            'doc_type'   => $docType,
            'dry_run'    => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would upload document', ['file_name' => $fileName]);
            return ['document_id' => 'dry_run_' . uniqid(), 'status' => 'dry_run'];
        }

        // POST /contacts/{id}/documents/upload takes a LIST of documents. This is the call the legacy
        // bot made (UploadFile, pmodLdr.md) and the one DebtPlete's DPP::uploadDebtDocument() makes
        // against api.forthcrm.com today. The old `/documents` + `content` body here was never right.
        $response = $this->crmClient($workItem->tenantId)
            ->post("/contacts/{$workItem->contactId}/documents/upload", [[
                'file_content' => $base64Content,
                'file_url'     => '',
                'file_name'    => $fileName,
                'description'  => $description,
                'doc_type'     => $docType,
            ]]);

        // Forth can answer HTTP 200 with an error in status.code, so check both (as DebtPlete does).
        $statusCode = $response->json('status.code');
        if (!$response->successful() || ($statusCode !== null && (int) $statusCode !== 200)) {
            Log::error('PMOD: Failed to upload contact document', [
                'contact_id' => $workItem->contactId,
                'status'     => $response->status(),
                'response'   => $response->body(),
            ]);
            throw new \RuntimeException('Failed to upload contact document');
        }

        $data = $response->json('response', []);
        Log::info('PMOD: Document uploaded', ['contact_id' => $workItem->contactId, 'file_name' => $fileName]);
        return $data;
    }

    public function createDebt(PmodWorkItem $workItem, array $payload): array
    {
        Log::info('PMOD: Creating debt', [
            'contact_id'      => $workItem->contactId,
            'tenant_id'       => $workItem->tenantId,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run'         => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would create debt', ['payload' => $payload]);
            return ['debt_id' => 'dry_run_' . uniqid(), 'status' => 'dry_run'];
        }

        $response = $this->crmClient($workItem->tenantId)
            ->post('/debts', array_merge($payload, ['client_id' => $workItem->contactId]));

        if (!$response->successful()) {
            Log::error('PMOD: Failed to create debt', [
                'contact_id' => $workItem->contactId,
                'status'     => $response->status(),
                'response'   => $response->body(),
            ]);
            throw new \RuntimeException('Failed to create debt');
        }

        $data = $response->json('response', []);
        Log::info('PMOD: Debt created', ['contact_id' => $workItem->contactId]);
        return $data;
    }

    /**
     * Take a debt out of the client's program.
     *
     * **This EXCLUDES the debt, it does not delete it** — `PUT /debts/{id}` with
     * `enrolled = 0`, verified against production 2026-09-03 (HTTP 200, reads back
     * `enrolled=0` with the balance intact, logged in Forth's History as
     * "Debt Updated").
     *
     * That is what the legacy actually did. `ProcessRemoveCreditorAndDecreaseTerm`
     * matched the row on Edit Debts and clicked the **include checkbox**
     * (`ColCollection(1)`, gated on column 13 reading "Yes") - it never deleted
     * anything. Jacob confirmed it from his own code on 2026-09-03: *"for this one
     * we just remove the creditor."*
     *
     * It replaced `DELETE /debts/{id}`, which worked but threw the record away
     * along with its history and any settlement offers attached to it. The two are
     * **indistinguishable in effect**: measured on 462464571, deleting and
     * excluding each dropped the Client Snapshot Debt from $35,000 back to
     * $30,000 and changed neither the program Length nor a single draft (§8.22).
     * Given identical outcomes, the reversible operation wins.
     *
     * One visible consequence, and it matches the bots' era: an excluded debt
     * still appears on the contact's debt list, marked not-included, rather than
     * vanishing.
     */
    public function cancelDebt(PmodWorkItem $workItem, string $debtId): array
    {
        Log::info('PMOD: Excluding debt from the program', [
            'debt_id'         => $debtId,
            'contact_id'      => $workItem->contactId,
            'tenant_id'       => $workItem->tenantId,
            'idempotency_key' => $workItem->idempotencyKey,
            'dry_run'         => $workItem->dryRun,
        ]);

        if ($workItem->dryRun) {
            Log::info('PMOD: DRY RUN - Would exclude debt from the program', ['debt_id' => $debtId]);
            return ['debt_id' => $debtId, 'status' => 'dry_run_excluded'];
        }

        $response = $this->crmClient($workItem->tenantId)
            ->put("/debts/{$debtId}", ['enrolled' => '0']);

        if (!$response->successful()) {
            Log::error('PMOD: Failed to exclude debt', [
                'debt_id'  => $debtId,
                'status'   => $response->status(),
                'response' => $response->body(),
            ]);
            throw new \RuntimeException('Failed to exclude debt from the program');
        }

        $data = (array) $response->json('response', []);

        // Verify from the response rather than trusting the 200. Forth echoes the
        // updated debt back, so this costs nothing - and an exclusion that silently
        // did not take would leave the creditor in the program while we report
        // success to the client.
        if (array_key_exists('enrolled', $data) && (string) $data['enrolled'] !== '0') {
            Log::error('PMOD: Debt still reads as enrolled after exclusion', [
                'debt_id'  => $debtId,
                'enrolled' => $data['enrolled'],
            ]);
            throw new \RuntimeException('Debt still reads as enrolled after exclusion');
        }

        Log::info('PMOD: Debt excluded from the program', ['debt_id' => $debtId]);

        return $data;
    }

    /**
     * Resolve a creditor NAME to Forth's creditor id. Returns null when the name
     * is unknown or matches more than one creditor — see PmodCreditorDirectory
     * for why this fails closed rather than guessing.
     *
     * Matching is done on a normalised form (uppercase, punctuation flattened to
     * spaces) so "SYNCB/ABCWH" and "SYNCB ABCWH" resolve identically. An exact
     * normalised hit wins; only if there is none does it fall back to a substring
     * match, and then only for names of 5+ characters, so a short name like
     * "AT T" cannot sweep up unrelated creditors.
     */
    /**
     * Drop the cached catalogue so the next lookup refetches. The cache key lives
     * in creditorCacheKey() and nowhere else - a caller that rebuilt the key
     * itself would silently clear the wrong entry the moment the key changed,
     * which is exactly what happened when it moved to v2.
     *
     * Returns the key it cleared, so a diagnostic can report it.
     */
    public function forgetCreditorCatalogue(string $tenantId): string
    {
        $cacheKey = self::creditorCacheKey($tenantId);

        unset($this->creditorMapCache[$cacheKey]);
        Cache::forget($cacheKey);

        return $cacheKey;
    }

    /**
     * v2: the cached shape changed when id-validation was added. The suffix stops
     * a v1 map (names only) being read back as a v2 one.
     */
    private static function creditorCacheKey(string $tenantId): string
    {
        return 'pmod_creditors_v2_' . strtolower($tenantId);
    }

    /**
     * Decide which Forth creditor id to use, given whatever the consumer claimed
     * and the creditor name they sent.
     *
     * A claimed id is VALIDATED, never trusted. Measured 2026-08-31: of four
     * creditor ids seen in real payloads, only one existed in the Forth
     * catalogue. 10016072, 10100974 and 601 are from another id space (DPP
     * legacy), while the catalogue runs 25,399,828..28,315,871. Sending one of
     * those to POST /debts would attach the debt to nothing, or to the wrong
     * creditor.
     *
     * Order: a claimed id that exists wins; otherwise resolve the name; otherwise
     * null, and the caller captures for manual review.
     */
    public function resolveCreditorId(string $tenantId, ?string $claimedId, string $creditorName): ?string
    {
        $claimedId = trim((string) $claimedId);

        if ($claimedId !== '') {
            $record = $this->fetchCreditorRecord($tenantId, $claimedId);

            if ($record !== null) {
                // The id exists. Cross-check it against the name the consumer sent
                // so a valid id belonging to a DIFFERENT creditor cannot quietly
                // attach the wrong one - the id and the name are independently
                // supplied and can disagree.
                if (self::creditorNamesAgree((string) ($record['company_name'] ?? ''), $creditorName)) {
                    return $claimedId;
                }

                Log::warning('PMOD: payload creditor_id names a different creditor than the payload name, refusing to guess', [
                    'tenant' => $tenantId,
                    'claimed_creditor_id' => $claimedId,
                    'creditor_name_sent' => $creditorName,
                    'creditor_name_in_forth' => $record['company_name'] ?? null,
                ]);

                // Fail closed. Falling through to name resolution here could pick a
                // THIRD creditor, which is worse than a manual-review email.
                return null;
            }

            Log::warning('PMOD: payload creditor_id does not exist in Forth, ignoring it', [
                'tenant' => $tenantId, 'claimed_creditor_id' => $claimedId, 'creditor_name' => $creditorName,
            ]);
        }

        return $this->findCreditorId($tenantId, $creditorName);
    }

    /**
     * Does this creditor exist in Forth?
     *
     * Asked of Forth directly, NOT of the cached catalogue. Measured 2026-09-02:
     * `GET /creditors` on PLAW returns 5,435 rows in the band 25,399,779..28,325,149,
     * yet contact 462464571 carries a debt whose creditor is id 2435 "Target", and
     * `GET /creditors/2435` answers **200**. So the catalogue is an incomplete
     * index of Forth's creditors, and membership of it is the wrong test.
     *
     * The cost of getting this wrong was real: LDR id 601 "Citibank" is a valid
     * creditor that the catalogue does not list, so a consumer sending their own
     * correct id had it discarded, then "Citibank" failed name resolution (55
     * ambiguous rows) and the request captured for no reason.
     *
     * The catalogue is still right for name -> id lookup; it is only existence
     * that moves to the direct endpoint. Two of the three suspect ids from §8.3
     * do 404 here (10016072, 10100974), so this does not weaken validation - it
     * makes it accurate.
     */
    public function creditorExists(string $tenantId, string $creditorId): bool
    {
        return $this->fetchCreditorRecord($tenantId, $creditorId) !== null;
    }

    /**
     * One creditor straight from Forth, or null when it does not exist.
     *
     * Cached 24h per id, alongside an in-request memo, because resolveCreditorId()
     * asks about the same handful of ids repeatedly. A transport failure is NOT
     * cached and falls back to catalogue membership, so an outage degrades to the
     * old behaviour rather than rejecting every id.
     *
     * @return array<string, mixed>|null
     */
    private function fetchCreditorRecord(string $tenantId, string $creditorId): ?array
    {
        $creditorId = trim($creditorId);

        if ($creditorId === '' || preg_match('/^\d+$/', $creditorId) !== 1) {
            return null;
        }

        $memoKey = strtolower($tenantId) . ':' . $creditorId;

        if (array_key_exists($memoKey, $this->creditorRecordCache)) {
            return $this->creditorRecordCache[$memoKey];
        }

        $cacheKey = 'pmod_creditor_' . $memoKey;
        $cached = Cache::get($cacheKey);

        if ($cached !== null) {
            $record = $cached === 'missing' ? null : (is_array($cached) ? $cached : null);
            $this->creditorRecordCache[$memoKey] = $record;

            return $record;
        }

        try {
            $response = $this->crmClient($tenantId)->get("/creditors/{$creditorId}");
        } catch (\Throwable $e) {
            Log::warning('PMOD: creditor lookup failed, falling back to the catalogue', [
                'tenant' => $tenantId, 'creditor_id' => $creditorId, 'error' => $e->getMessage(),
            ]);

            return isset($this->creditorCatalogue($tenantId)['ids'][$creditorId])
                ? ['id' => $creditorId, 'company_name' => $this->creditorCatalogue($tenantId)['ids'][$creditorId]]
                : null;
        }

        if ($response->status() === 404) {
            Cache::put($cacheKey, 'missing', now()->addHours(24));
            $this->creditorRecordCache[$memoKey] = null;

            return null;
        }

        if (! $response->successful()) {
            Log::warning('PMOD: creditor lookup returned an unexpected status, falling back to the catalogue', [
                'tenant' => $tenantId, 'creditor_id' => $creditorId, 'status' => $response->status(),
            ]);

            return isset($this->creditorCatalogue($tenantId)['ids'][$creditorId])
                ? ['id' => $creditorId, 'company_name' => $this->creditorCatalogue($tenantId)['ids'][$creditorId]]
                : null;
        }

        $record = $response->json('response');
        $record = is_array($record) && array_is_list($record) ? ($record[0] ?? null) : $record;

        if (! is_array($record) || ($record['id'] ?? null) === null) {
            return null;
        }

        Cache::put($cacheKey, $record, now()->addHours(24));
        $this->creditorRecordCache[$memoKey] = $record;

        return $record;
    }

    /**
     * Resolve a creditor NAME to a Forth creditor id. Returns null when the name
     * is unknown or matches more than one creditor.
     *
     * Matching is on a normalised form (uppercase, punctuation flattened to
     * spaces), so SYNCB/ABCWH and SYNCB ABCWH resolve identically. An exact hit
     * wins; only without one does it try a substring match, and then only for
     * names of 5+ characters so a short name cannot sweep up unrelated rows.
     *
     * Ambiguity is real, not theoretical: the LDR catalogue holds 55 CITI* rows
     * including CITIBANK N. A., CITIBANKNA, CITI/costco and the typo CITI/cosco,
     * so a bare Citibank correctly resolves to nothing.
     */
    public function findCreditorId(string $tenantId, string $creditorName): ?string
    {
        $needle = self::normalizeCreditorName($creditorName);

        if ($needle === '') {
            return null;
        }

        $names = $this->creditorCatalogue($tenantId)['names'];

        if (isset($names[$needle])) {
            if (count($names[$needle]) === 1) {
                Log::info('PMOD: creditor resolved by exact name', [
                    'tenant' => $tenantId, 'name' => $creditorName, 'creditor_id' => $names[$needle][0],
                ]);

                return $names[$needle][0];
            }

            Log::warning('PMOD: creditor name is ambiguous, refusing to guess', [
                'tenant' => $tenantId, 'name' => $creditorName, 'candidates' => $names[$needle],
            ]);

            return null;
        }

        if (mb_strlen($needle) < 5) {
            return null;
        }

        $hits = [];
        foreach ($names as $name => $ids) {
            if (mb_strlen((string) $name) < 5) {
                continue;
            }

            if (str_contains((string) $name, $needle) || str_contains($needle, (string) $name)) {
                foreach ($ids as $id) {
                    $hits[$id] = $name;
                }
            }
        }

        if (count($hits) === 1) {
            $id = (string) array_key_first($hits);

            Log::info('PMOD: creditor resolved by substring', [
                'tenant' => $tenantId, 'name' => $creditorName, 'matched' => reset($hits), 'creditor_id' => $id,
            ]);

            return $id;
        }

        Log::warning('PMOD: creditor could not be resolved', [
            'tenant' => $tenantId, 'name' => $creditorName, 'match_count' => count($hits),
            'candidates' => array_slice($hits, 0, 5, true),
        ]);

        return null;
    }

    /**
     * The creditor catalogue, indexed both ways: normalised name => list of ids
     * for resolution, and id => name for validating a claimed id. Cached 24h per
     * tenant; 10,077 rows on LDR as of 2026-08-31 and effectively static.
     *
     * @return array{names: array<string, list<string>>, ids: array<string, string>}
     */
    private function creditorCatalogue(string $tenantId): array
    {
        // v2: the cached shape changed when id-validation was added. The suffix
        // stops a v1 map (names only) being read back as a v2 one.
        $cacheKey = self::creditorCacheKey($tenantId);

        if (isset($this->creditorMapCache[$cacheKey])) {
            return $this->creditorMapCache[$cacheKey];
        }

        $catalogue = Cache::remember($cacheKey, now()->addHours(24), function () use ($tenantId): array {
            $names = [];
            $ids = [];
            $expected = null;

            // Forth pages with pageNo/perPage - camelCase, echoed back in the
            // envelope alongside total. It honours a perPage large enough to
            // return the whole catalogue in one request, so the normal path is a
            // single call. The loop stays so a future server-side cap degrades to
            // real paging rather than silently truncating. (_limit/_offset are
            // ignored here - that convention belongs to the ForthPay reports API.)
            for ($pageNo = 1; $pageNo <= self::CREDITOR_MAX_PAGES; $pageNo++) {
                [$rows, $total] = $this->fetchCreditorPage($tenantId, $pageNo, self::CREDITOR_PAGE_SIZE);
                $expected ??= $total;

                if ($rows === []) {
                    break;
                }

                $new = 0;
                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $id = trim((string) ($row['id'] ?? ''));
                    $name = self::normalizeCreditorName((string) ($row['company_name'] ?? ''));

                    if ($id === '' || isset($ids[$id])) {
                        continue;
                    }

                    $ids[$id] = $name;
                    $new++;

                    if ($name !== '') {
                        $names[$name][] = $id;
                    }
                }

                // No new ids means paging is not advancing - stop rather than spin.
                if ($new === 0) {
                    break;
                }

                if ($expected !== null && count($ids) >= $expected) {
                    break;
                }
            }

            if ($expected !== null && count($ids) < $expected) {
                Log::warning('PMOD: creditor catalogue incomplete - names may fail to resolve', [
                    'tenant' => $tenantId, 'fetched' => count($ids), 'total_reported' => $expected,
                ]);
            }

            Log::info('PMOD: creditor catalogue loaded', [
                'tenant' => $tenantId, 'creditors' => count($ids),
                'distinct_names' => count($names), 'total_reported' => $expected,
            ]);

            return ['names' => $names, 'ids' => $ids];
        });

        $this->creditorMapCache[$cacheKey] = $catalogue;

        return $catalogue;
    }

    /**
     * One page of the creditor catalogue.
     *
     * @return array{0: list<array<string, mixed>>, 1: int|null} rows, and the
     *         total the envelope reports (null when unavailable)
     */
    private function fetchCreditorPage(string $tenantId, int $pageNo, int $perPage): array
    {
        $response = $this->crmClient($tenantId)->get('/creditors', [
            'pageNo' => $pageNo,
            'perPage' => $perPage,
        ]);

        if (! $response->successful()) {
            Log::error('PMOD: Failed to list creditors', [
                'tenant_id' => $tenantId, 'page_no' => $pageNo,
                'status' => $response->status(), 'response' => mb_substr($response->body(), 0, 300),
            ]);

            return [[], null];
        }

        // Envelope: {"response":{"data":[...],"total":N,"pageNo":N,"perPage":N}}
        $rows = $response->json('response.data');
        $total = $response->json('response.total');

        return [
            is_array($rows) ? array_values($rows) : [],
            is_numeric($total) ? (int) $total : null,
        ];
    }

    /**
     * Do a creditor id's real name and the name the consumer sent refer to the
     * same creditor?
     *
     * Deliberately tolerant of the variants Forth actually carries - a payload
     * saying "Target" against Forth's "TARGET NB" is the same creditor - but not
     * so loose that two different companies pass. An empty sent name cannot
     * contradict anything, so a valid id stands on its own.
     */
    private static function creditorNamesAgree(string $forthName, string $sentName): bool
    {
        $sent = self::normalizeCreditorName($sentName);

        if ($sent === '') {
            return true;
        }

        $forth = self::normalizeCreditorName($forthName);

        if ($forth === '') {
            return false;
        }

        if ($forth === $sent) {
            return true;
        }

        // Same 5-character floor as findCreditorId(), so a short name cannot
        // swallow an unrelated creditor.
        return mb_strlen($forth) >= 5
            && mb_strlen($sent) >= 5
            && (str_contains($forth, $sent) || str_contains($sent, $forth));
    }

    private static function normalizeCreditorName(string $value): string
    {
        $value = strtoupper(trim($value));
        $value = preg_replace('/[^A-Z0-9 ]+/', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }
}
