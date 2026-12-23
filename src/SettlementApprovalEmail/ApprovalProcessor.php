<?php

declare(strict_types=1);

namespace Cmd\Reports\SettlementApprovalEmail;

use Cmd\Reports\Pmod\Support\SettlementApprovalRules;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class ApprovalProcessor
{
    public function __construct(
        private ApprovalGateway $crm,
        private ?ApprovalLedger $ledger = null,
        private ?ApprovalNotifier $mail = null,
        /** @var list<string> Companies whose approvals may change the offer. The rest are skipped, and the team is emailed. */
        private array $approveFor = [],
    ) {}

    /** Read-only, and shows the rule's answer even where automatic approval is off. */
    public function preview(ApprovalEmail $email, ?ApprovalRunLog $log = null): array
    {
        $log?->event('offer_read_started');
        $offer = $this->crm->offer($email);
        if ($offer === null) {
            $log?->event('offer_missing', ['reason' => 'retry_later'], 'warning');
            return ['outcome' => 'retry_offer_missing'];
        }
        $decision = $this->decide($offer, $email, $log);
        $log?->event('approval_decision', ['outcome' => isset($decision['target']) ? 'would_approve' : 'would_skip'] + $decision);
        return isset($decision['target'])
            ? ['outcome' => 'would_approve', 'target' => $decision['target']]
            : ['outcome' => 'would_skip'] + $decision;
    }

    /** What to do with the offer: a 'target' status label, or the 'reason' it has to be skipped. */
    private function decide(array $offer, ApprovalEmail $email, ?ApprovalRunLog $log): array
    {
        $status = $this->offerStatus($offer, $email);
        $required = ApprovalEmail::AWAITING_CLIENT_STATUS[$email->company];
        $context = ['current_status' => $status, 'required_status' => $required];
        $log?->event('offer_checked', $context);
        if ($status !== $required) return $context + ['reason' => 'status_not_' . $required];

        // Same date rule as the portal's API (SettlementApprovalAction): a late approval is never accepted as normal.
        $path = SettlementApprovalRules::path(
            $this->approvalDate($email),
            $this->ymd($offer['offer_valid_date'] ?? null),
            $this->ymd($offer['start_date'] ?? $this->details($offer)['start_date'] ?? null),
        );
        if ($path === null) return $context + ['reason' => 'missing_dates'];
        if ($path === 'B') return $context + ['target' => ApprovalEmail::LATE_LABEL];

        $log?->event('payment_type_read_started');
        $paymentType = $this->paymentType($offer, $email);
        return $context + ['payment_type' => $paymentType, 'target' => ApprovalEmail::targetLabel($paymentType)];
    }

    public function process(ApprovalEmail $email, string $body, ?ApprovalRunLog $log = null): string
    {
        if ($this->ledger === null || $this->mail === null) throw new RuntimeException('Live processing dependencies are missing.');
        $log?->event('ledger_claim_started');
        $state = $this->ledger->claim($email);
        if ($state === null) {
            $log?->event('ledger_busy', ['reason' => 'another_worker_holds_lease'], 'warning');
            return 'busy';
        }
        $processingError = null;
        try {
            $stage = $state['stage'];
            $knownStages = ['ready', 'status_attempting', 'status_updated', 'note_attempting', 'notification_ready', 'mail_attempting', 'completed', 'skipped', 'needs_review'];
            $log?->event('ledger_claimed', ['stage' => in_array($stage, $knownStages, true) ? $stage : 'unknown']);
            if (in_array($stage, ['completed', 'skipped', 'needs_review'], true)) {
                $log?->event('ledger_terminal', ['outcome' => $stage, 'reason' => $stage === 'needs_review' ? 'manual_review_required' : 'previously_processed']);
                return $stage;
            }
            // Graph sendMail and note creation are not safely replayable after an uncertain result.
            if (in_array($stage, ['note_attempting', 'mail_attempting'], true)) {
                $this->ledger->save($email, ['stage' => 'needs_review', 'error_code' => 'uncertain_' . $stage]);
                $log?->event('manual_review_required', ['reason' => 'uncertain_' . $stage], 'warning');
                return 'needs_review';
            }

            if (in_array($stage, ['ready', 'status_attempting'], true)) {
                $log?->event('offer_read_started');
                $offer = $this->crm->offer($email);
                if ($offer === null) {
                    $log?->event('offer_missing', ['reason' => 'retry_later'], 'warning');
                    return 'retry_offer_missing';
                }
                $decision = [];
                if ($stage === 'ready') {
                    $decision = in_array($email->company, $this->approveFor, true)
                        ? $this->decide($offer, $email, $log)
                        : ['current_status' => $this->offerStatus($offer, $email), 'reason' => 'automatic_approval_off'];
                }
                if ($stage === 'status_attempting') {
                    $status = $this->offerStatus($offer, $email);
                    // A PUT may have succeeded before a timeout/process crash. Only reconcile it.
                    if ((string) $status !== (string) $state['target_status']) {
                        $this->ledger->save($email, ['stage' => 'needs_review', 'error_code' => 'uncertain_status_update']);
                        $log?->event('manual_review_required', ['reason' => 'uncertain_status_update'], 'warning');
                        return 'needs_review';
                    }
                    $this->ledger->save($email, ['stage' => 'status_updated']);
                    $stage = 'status_updated';
                    $log?->event('status_reconciled', ['current_status' => $status]);
                } elseif (!isset($decision['target'])) {
                    $log?->event('approval_decision', ['outcome' => 'skipped'] + $decision);
                    $this->ledger->save($email, ['stage' => 'notification_ready', 'result' => 'skipped']);
                    $stage = 'notification_ready';
                    $state['result'] = 'skipped';
                } else {
                    $log?->event('status_catalog_read_started', ['target' => $decision['target']]);
                    $target = $this->crm->statusId($email, $decision['target']);
                    $log?->event('approval_decision', $decision + ['target_status' => $target]);
                    $log?->event('live_configuration_check_started');
                    // The email subject needs this one too, so a renamed status has to fail before any write.
                    $this->crm->statusId($email, ApprovalEmail::LATE_LABEL);
                    $this->crm->assertReady($email);
                    $this->mail->assertReady();
                    $this->ledger->save($email, ['stage' => 'status_attempting', 'target_status' => $target, 'result' => 'completed']);
                    $log?->event('status_update_started', ['target_status' => $target]);
                    $this->crm->updateStatus($email, $target);
                    $log?->event('status_verification_started', ['target_status' => $target]);
                    $saved = $this->crm->offer($email);
                    if ($saved === null || (string) $this->offerStatus($saved, $email) !== $target) {
                        throw new RuntimeException('Settlement status could not be verified; reconcile before repeating.');
                    }
                    $this->ledger->save($email, ['stage' => 'status_updated']);
                    $stage = 'status_updated';
                    $state['result'] = 'completed';
                    $state['target_status'] = $target;
                    $log?->event('status_verified', ['target_status' => $target]);
                }
            }

            if ($stage === 'status_updated') {
                // A resumed job may have sat overnight. Do not attest approval after a later void/status change.
                $log?->event('status_before_note_check_started');
                $current = $this->crm->offer($email);
                if ($current === null || (string) $this->offerStatus($current, $email) !== (string) $state['target_status']) {
                    $this->ledger->save($email, ['stage' => 'needs_review', 'error_code' => 'status_changed_before_note']);
                    $log?->event('manual_review_required', ['reason' => 'status_changed_before_note'], 'warning');
                    return 'needs_review';
                }
                $this->crm->assertReady($email);
                $this->ledger->save($email, ['stage' => 'note_attempting']);
                $log?->event('note_create_started');
                $this->crm->addNote($email);
                $log?->event('note_created');
                $this->ledger->save($email, ['stage' => 'notification_ready']);
                $stage = 'notification_ready';
            }
            if ($stage === 'notification_ready') {
                $log?->event('notification_configuration_check_started');
                $this->mail->assertReady();
                $result = $state['result'] ?? 'completed';
                $suffix = match (true) {
                    $result === 'skipped' => ' - Skipped',
                    (string) ($state['target_status'] ?? '') === $this->crm->statusId($email, ApprovalEmail::LATE_LABEL) => ' - Out of Timestamp',
                    default => '',
                };
                $this->ledger->save($email, ['stage' => 'mail_attempting']);
                $log?->event('notification_send_started', ['outcome' => $result]);
                $this->mail->send('Client Approved Settlement' . $suffix, $body);
                $log?->event('notification_accepted', ['outcome' => $result]);
                $this->ledger->save($email, ['stage' => $result, 'error_code' => null]);
                return $result;
            }
            throw new RuntimeException('Unrecognized settlement approval processing stage.');
        } catch (\Throwable $e) {
            $processingError = $e;
            throw $e;
        } finally {
            try {
                $this->ledger->release($email);
            } catch (\Throwable $cleanupError) {
                $log?->failure($cleanupError, 'ledger_release_failed', 'ledger_release_started');
                // A cleanup failure is still fatal, but must never mask an earlier processing error.
                if ($processingError === null) throw $cleanupError;
            }
        }
    }

    private function offerStatus(array $offer, ApprovalEmail $email): int
    {
        $contact = $offer['contact_id'] ?? null;
        $offerId = $offer['id'] ?? null;
        $status = $offer['offer_status'] ?? null;
        // Live Forth offers use status_id; keep legacy id and flat fixtures supported.
        if (is_array($status)) $status = $status['status_id'] ?? $status['id'] ?? null;
        if ((!is_int($offerId) && !is_string($offerId)) || (string) $offerId !== $email->settlementId
            || (!is_int($contact) && !is_string($contact)) || (string) $contact !== $email->contactId) {
            throw new RuntimeException('Settlement/customer mismatch; no approval will be applied.');
        }
        if ((!is_int($status) && !is_string($status)) || !ctype_digit((string) $status)) {
            throw new RuntimeException('Offer status is missing or invalid.');
        }
        return (int) $status;
    }

    private function details(array $offer): array
    {
        $data = $offer['json'] ?? $offer['JSON'] ?? [];
        if (is_string($data)) $data = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        return is_array($data) ? $data : [];
    }

    private function approvalDate(ApprovalEmail $email): string
    {
        return (new DateTimeImmutable($email->receivedAt ?: 'now'))
            ->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('Y-m-d');
    }

    private function ymd(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') return null;
        try {
            $date = new DateTimeImmutable(trim($value));
        } catch (Throwable) {
            return null;
        }
        // Forth can send 0000-00-00 for an empty date.
        return (int) $date->format('Y') < 2000 ? null : $date->format('Y-m-d');
    }

    private function paymentType(array $offer, ApprovalEmail $email): int
    {
        $type = $this->details($offer)['pay_type'] ?? $this->crm->paymentType($email);
        if ((!is_int($type) && !is_string($type)) || !ctype_digit((string) $type) || (int) $type < 1) {
            throw new RuntimeException('Offer payment type is missing or invalid.');
        }
        return (int) $type;
    }
}
