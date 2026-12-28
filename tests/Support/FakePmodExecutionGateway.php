<?php

declare(strict_types=1);

namespace Cmd\Reports\Tests\Support;

use Cmd\Reports\Pmod\Contracts\PmodExecutionGateway;
use Cmd\Reports\Pmod\Contracts\PmodTaskGateway;
use Cmd\Reports\Pmod\Data\PmodWorkItem;
use RuntimeException;

final class FakePmodExecutionGateway implements PmodExecutionGateway, PmodTaskGateway
{
    /** @var list<array<string, mixed>> */
    public array $tasks = [];

    public ?string $createTaskResult = '900';

    public ?string $createTaskException = null;

    public function createTask(string $tenantId, array $payload): ?string
    {
        if ($this->createTaskException !== null) {
            throw new RuntimeException($this->createTaskException);
        }
        $this->tasks[] = ['tenant_id' => $tenantId] + $payload;

        return $this->createTaskResult;
    }

    public function getTask(string $tenantId, string $taskId): ?array
    {
        return null;
    }

    /**
     * @var list<array<string, mixed>>
     */
    public array $transactions = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $notes = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $draftCreations = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $draftUpdates = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $settlementVoids = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $createDraftResponses = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $updateDraftResponses = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $voidSettlementResponses = [];

    /** @var list<string> Settlement ids that fail to void. */
    public array $failingVoids = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    public array $settlementOffers = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $settlementStatusUpdates = [];

    /**
     * @var array<string, string>
     */
    public array $updateDraftExceptions = [];

    /**
     * Indexed by 1-based createDraft call sequence; throw the listed message on that call.
     *
     * @var array<int, string>
     */
    public array $createDraftExceptionsByCall = [];

    /** @var list<array<string, mixed>> */
    public array $bankAccountCalls = [];

    /** @var list<array<string, mixed>> */
    public array $debtCalls = [];

    /** @var list<array<string, mixed>> */
    public array $documentUploads = [];

    /**
     * Gateway calls in the order they were made, e.g. ['uploadContactDocument', 'addBankAccount'].
     * @var list<string>
     */
    public array $callOrder = [];

    /** @var list<array{first_name: string, last_name: string}> */
    public array $contactNames = [['first_name' => 'John', 'last_name' => 'Doe'], ['first_name' => 'Jane', 'last_name' => 'Doe']];

    public ?string $getContactNamesException = null;

    /** @var array{on_hold: bool, reason: ?string} */
    public array $gatewayHold = ['on_hold' => false, 'reason' => null];

    /** @var list<string> */
    public array $holdReleaseNotes = [];

    /** What resumeContact() answers: 'resumed' or 'not_paused'. */
    public string $resumeResult = 'not_paused';

    public ?string $resumeContactException = null;
    public ?string $getGatewayHoldException = null;
    public ?string $requestHoldReleaseException = null;
    public ?string $uploadContactDocumentException = null;
    public ?string $addBankAccountException = null;
    public ?string $createDebtException     = null;
    public ?string $cancelDebtException     = null;
    public ?string $cancelDraftException    = null;

    /** @var list<array<string, mixed>> */
    public array $cancelDebtCalls  = [];

    /** @var list<array<string, mixed>> */
    public array $cancelDraftCalls = [];

    /** @var list<array<string, mixed>> */
    public array $debts = [];

    public function createContactNote(PmodWorkItem $workItem, string $content, bool $public = true): array
    {
        $note = [
            'note_id' => 'note-' . (count($this->notes) + 1),
            'contact_id' => $workItem->contactId,
            'content' => $content,
            'public' => $public,
        ];

        $this->notes[] = $note;

        return $note;
    }

    public function createDraft(PmodWorkItem $workItem, array $payload): array
    {
        $this->draftCreations[] = [
            'work_item' => $workItem,
            'payload' => $payload,
        ];

        $callIndex = count($this->draftCreations);
        if (isset($this->createDraftExceptionsByCall[$callIndex])) {
            throw new RuntimeException($this->createDraftExceptionsByCall[$callIndex]);
        }

        $draftId = (string) ($payload['draft_id'] ?? ('draft-' . $callIndex));

        return $this->createDraftResponses[$draftId] ?? ['draft_id' => $draftId, 'status' => 'created'];
    }

    public function getContactTransactions(PmodWorkItem $workItem): array
    {
        return $this->transactions;
    }

    public function getContactDebts(PmodWorkItem $workItem): array
    {
        return $this->debts;
    }

    public function getContactSummary(PmodWorkItem $workItem): array
    {
        return ['contact_id' => $workItem->contactId];
    }

    public function updateDraft(PmodWorkItem $workItem, string $draftId, array $payload): array
    {
        $this->draftUpdates[] = [
            'work_item' => $workItem,
            'draft_id' => $draftId,
            'payload' => $payload,
        ];

        if (isset($this->updateDraftExceptions[$draftId])) {
            throw new RuntimeException($this->updateDraftExceptions[$draftId]);
        }

        return $this->updateDraftResponses[$draftId] ?? ['draft_id' => $draftId, 'status' => 'updated'];
    }

    public function voidSettlementOffer(PmodWorkItem $workItem, string $settlementId): array
    {
        $this->settlementVoids[] = [
            'work_item' => $workItem,
            'settlement_id' => $settlementId,
        ];

        if (in_array($settlementId, $this->failingVoids, true)) {
            throw new RuntimeException('Failed to void settlement offer');
        }

        return $this->voidSettlementResponses[$settlementId] ?? ['settlement_id' => $settlementId, 'status' => 'voided'];
    }

    public function getSettlementOffer(PmodWorkItem $workItem, string $settlementId): array
    {
        return $this->settlementOffers[$settlementId] ?? [];
    }

    public function updateSettlementOfferStatus(PmodWorkItem $workItem, string $settlementId, string $statusId): array
    {
        $this->settlementStatusUpdates[] = [
            'work_item' => $workItem,
            'settlement_id' => $settlementId,
            'status_id' => $statusId,
        ];

        return ['settlement_id' => $settlementId, 'status_id' => $statusId];
    }

    public function cancelDraft(PmodWorkItem $workItem, string $draftId): array
    {
        $this->cancelDraftCalls[] = ['work_item' => $workItem, 'draft_id' => $draftId];

        if ($this->cancelDraftException !== null) {
            throw new RuntimeException($this->cancelDraftException);
        }

        return ['draft_id' => $draftId, 'status' => 'cancelled'];
    }

    public function createRefund(PmodWorkItem $workItem, array $payload): array
    {
        return ['refund_id' => 'refund-' . uniqid(), 'status' => 'created', 'payload' => $payload];
    }

    public function refundDraft(PmodWorkItem $workItem, string $draftId, array $payload): array
    {
        return ['draft_id' => $draftId, 'status' => 'refunded', 'payload' => $payload];
    }

    public function addBankAccount(PmodWorkItem $workItem, array $payload): array
    {
        $this->bankAccountCalls[] = ['work_item' => $workItem, 'payload' => $payload];
        $this->callOrder[] = 'addBankAccount';

        if ($this->addBankAccountException !== null) {
            throw new RuntimeException($this->addBankAccountException);
        }

        return ['bank_account_id' => 'bank-' . count($this->bankAccountCalls), 'status' => 'created', 'payload' => $payload];
    }

    public function uploadContactDocument(PmodWorkItem $workItem, string $base64Content, string $fileName, string $description, string $docType): array
    {
        $this->documentUploads[] = [
            'work_item'      => $workItem,
            'base64_content' => $base64Content,
            'file_name'      => $fileName,
            'description'    => $description,
            'doc_type'       => $docType,
        ];
        $this->callOrder[] = 'uploadContactDocument';

        if ($this->uploadContactDocumentException !== null) {
            throw new RuntimeException($this->uploadContactDocumentException);
        }

        return ['document_id' => 'doc-' . count($this->documentUploads), 'status' => 'uploaded'];
    }

    public function getContactNames(PmodWorkItem $workItem): array
    {
        if ($this->getContactNamesException !== null) {
            throw new RuntimeException($this->getContactNamesException);
        }

        return $this->contactNames;
    }

    public function getGatewayHold(PmodWorkItem $workItem): array
    {
        $this->callOrder[] = 'getGatewayHold';

        if ($this->getGatewayHoldException !== null) {
            throw new RuntimeException($this->getGatewayHoldException);
        }

        return $this->gatewayHold;
    }

    public function requestHoldRelease(PmodWorkItem $workItem, string $notes): array
    {
        $this->callOrder[] = 'requestHoldRelease';

        if ($this->requestHoldReleaseException !== null) {
            throw new RuntimeException($this->requestHoldReleaseException);
        }

        $this->holdReleaseNotes[] = $notes;

        return [];
    }

    public function resumeContact(string $tenantId, string $contactId, bool $dryRun = false): array
    {
        $this->callOrder[] = 'resumeContact';

        if ($this->resumeContactException !== null) {
            throw new RuntimeException($this->resumeContactException);
        }

        return ['result' => $this->resumeResult, 'paused' => false, 'status' => 200, 'message' => ''];
    }

    public function createDebt(PmodWorkItem $workItem, array $payload): array
    {
        $this->debtCalls[] = ['work_item' => $workItem, 'payload' => $payload];

        if ($this->createDebtException !== null) {
            throw new RuntimeException($this->createDebtException);
        }

        return ['id' => 'debt-' . count($this->debtCalls), 'status' => 'created', 'payload' => $payload];
    }

    public function cancelDebt(PmodWorkItem $workItem, string $debtId): array
    {
        $this->cancelDebtCalls[] = ['work_item' => $workItem, 'debt_id' => $debtId];

        if ($this->cancelDebtException !== null) {
            throw new RuntimeException($this->cancelDebtException);
        }

        return ['debt_id' => $debtId, 'status' => 'cancelled'];
    }
}
