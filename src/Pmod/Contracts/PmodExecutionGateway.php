<?php

declare(strict_types=1);

namespace Cmd\Reports\Pmod\Contracts;

use Cmd\Reports\Pmod\Data\PmodWorkItem;

interface PmodExecutionGateway
{
    /** @return array<string, mixed> */
    public function createContactNote(PmodWorkItem $workItem, string $content, bool $public = true): array;

    /** @return list<array<string, mixed>> */
    public function getContactTransactions(PmodWorkItem $workItem): array;

    /** @return list<array<string, mixed>> */
    public function getContactDebts(PmodWorkItem $workItem): array;

    /** @return array<string, mixed> */
    public function getContactSummary(PmodWorkItem $workItem): array;

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createDraft(PmodWorkItem $workItem, array $payload): array;

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updateDraft(PmodWorkItem $workItem, string $draftId, array $payload): array;

    /** @return array<string, mixed> */
    public function cancelDraft(PmodWorkItem $workItem, string $draftId): array;

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createRefund(PmodWorkItem $workItem, array $payload): array;

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function refundDraft(PmodWorkItem $workItem, string $draftId, array $payload): array;

    /** @return array<string, mixed> */
    public function voidSettlementOffer(PmodWorkItem $workItem, string $settlementId): array;

    /** @return array<string, mixed> */
    public function getSettlementOffer(PmodWorkItem $workItem, string $settlementId): array;

    /** @return array<string, mixed> */
    public function updateSettlementOfferStatus(PmodWorkItem $workItem, string $settlementId, string $statusId): array;

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function addBankAccount(PmodWorkItem $workItem, array $payload): array;

    /**
     * Upload a base64-encoded document to the contact's CRM file tab, filed under the given Forth
     * document type id (ids differ per Forth account).
     * @return array<string, mixed>
     */
    public function uploadContactDocument(PmodWorkItem $workItem, string $base64Content, string $fileName, string $description, string $docType): array;

    /**
     * The client's name and, when there is one, the co-applicant's.
     * @return list<array{first_name: string, last_name: string}>
     */
    public function getContactNames(PmodWorkItem $workItem): array;

    /**
     * The client's current Forth gateway hold. The reason is Forth's own label, e.g. "Banking Information Changed".
     * @return array{on_hold: bool, reason: ?string}
     */
    public function getGatewayHold(PmodWorkItem $workItem): array;

    /**
     * Asks Forth to release the client's gateway hold. Forth reviews the request, so the hold can stay for a while.
     * @return array<string, mixed>
     */
    public function requestHoldRelease(PmodWorkItem $workItem, string $notes): array;

    /**
     * Resumes a client whose payments are paused. A client who isn't paused is not an error ('not_paused').
     * @return array{result: string, paused: bool|null, status: int, message: string}
     */
    public function resumeContact(string $tenantId, string $contactId, bool $dryRun = false): array;

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createDebt(PmodWorkItem $workItem, array $payload): array;

    /** @return array<string, mixed> */
    public function cancelDebt(PmodWorkItem $workItem, string $debtId): array;
}
