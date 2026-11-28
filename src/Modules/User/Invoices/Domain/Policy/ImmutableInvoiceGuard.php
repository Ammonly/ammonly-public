<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Domain\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\User\Invoices\Domain\Exception\InvoiceDomainException;

/**
 * Protects accepted invoices from fiscal mutation and illegal cancellation after entering legal circulation.
 */
final readonly class ImmutableInvoiceGuard
{
    private const array MUTABLE_OPERATIONAL_FIELDS = [
        'is_shared',
        'payment_status',
        'paid_amount',
        'remaining_amount',
        'paid_date',
        'ksef_sync_status',
        'ksef_number',
        'ksef_session_ref',
        'ksef_invoice_ref',
        'ksef_upo_ref',
        'ksef_qr_verification_url',
        'ksef_qr_certificate_url',
        'ksef_accepted_at',
        'co_owners',
        'owner',
    ];

    /**
     * Asserts that an update payload respects fiscal immutability and status transition rules.
     *
     * @param array<string, mixed> $existingRecord
     * @param array<string, mixed> $proposedChanges
     */
    public function assertUpdateAllowed(array $existingRecord, array $proposedChanges): void
    {
        $currentStatus = InvoiceStatus::tryFrom((string) ($existingRecord['invoice_status'] ?? 'draft'))
            ?? InvoiceStatus::Draft;
        $targetStatusRaw = isset($proposedChanges['invoice_status'])
            ? (string) $proposedChanges['invoice_status']
            : $currentStatus->value;
        $targetStatus = InvoiceStatus::tryFrom($targetStatusRaw);

        if ($targetStatus === null) {
            throw InvoiceDomainException::invalidStatusTransition($currentStatus->value, $targetStatusRaw);
        }

        $inCirculation = $this->hasEnteredLegalCirculation($existingRecord);
        if (!$currentStatus->canTransitionTo($targetStatus, $inCirculation)) {
            throw InvoiceDomainException::invalidStatusTransition($currentStatus->value, $targetStatus->value);
        }

        $isImmutable = ((int) ($existingRecord['is_immutable'] ?? 0) === 1)
            || $currentStatus === InvoiceStatus::Accepted;
        if (!$isImmutable) {
            return;
        }

        $this->assertOnlyOperationalFieldsModified($existingRecord, $proposedChanges, $targetStatus);
    }

    /**
     * Determines whether an invoice has entered external legal circulation (KSeF accepted or shared).
     *
     * @param array<string, mixed> $record
     */
    public function hasEnteredLegalCirculation(array $record): bool
    {
        $ksefNumber = trim((string) ($record['ksef_number'] ?? ''));
        $ksefStatus = (string) ($record['ksef_sync_status'] ?? 'not_applicable');
        $isShared = (int) ($record['is_shared'] ?? 0) === 1;

        return $ksefNumber !== ''
            || in_array($ksefStatus, ['processing', 'accepted', 'offline_pending'], true)
            || $isShared;
    }

    /**
     * @param array<string, mixed> $existingRecord
     * @param array<string, mixed> $proposedChanges
     */
    private function assertOnlyOperationalFieldsModified(
        array $existingRecord,
        array $proposedChanges,
        InvoiceStatus $targetStatus,
    ): void {
        $invoiceNumber = (string) ($existingRecord['invoice_number'] ?? '#' . ($existingRecord['id'] ?? '0'));

        foreach ($proposedChanges as $field => $newValue) {
            if ($field === 'invoice_status' && $targetStatus === InvoiceStatus::Cancelled) {
                continue;
            }
            if (in_array($field, self::MUTABLE_OPERATIONAL_FIELDS, true)) {
                continue;
            }
            $existingValue = $existingRecord[$field] ?? null;
            if ((string) $existingValue !== (string) $newValue) {
                throw InvoiceDomainException::immutableRecord($invoiceNumber);
            }
        }
    }
}
