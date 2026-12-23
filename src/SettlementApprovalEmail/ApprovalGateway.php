<?php

declare(strict_types=1);

namespace Cmd\Reports\SettlementApprovalEmail;

interface ApprovalGateway
{
    public function offer(ApprovalEmail $email): ?array;
    /** The offer's payment type, for when Forth's API leaves it out of the offer. */
    public function paymentType(ApprovalEmail $email): ?int;
    public function statusId(ApprovalEmail $email, string $label): string;
    public function assertReady(ApprovalEmail $email): void;
    public function updateStatus(ApprovalEmail $email, string $statusId): void;
    public function addNote(ApprovalEmail $email): void;
}
