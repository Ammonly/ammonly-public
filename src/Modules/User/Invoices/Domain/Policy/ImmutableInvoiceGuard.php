<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Domain\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\User\Invoices\Domain\Exception\InvoiceDomainException;

/**
 * Protects invoices registered in external KSeF circulation from fiscal mutation or status reversal.
 *
 * For invoices outside KSeF, record editability and status irreversibility are governed declaratively
 * by `#19 system_picklists` (`DeclarativeRecordStateLockEvaluator` / `BusinessRecordStateLockGuard`).
 */
final readonly class ImmutableInvoiceGuard
{
    private const array KSEF_LOCKED_STATUSES = ['processing', 'accepted', 'offline_pending'];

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
     * Asserts that an update payload uses a valid status enum and respects statutory KSeF circulation immutability.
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

        if ($targetStatus === null || !$currentStatus->canTransitionTo($targetStatus)) {
            throw InvoiceDomainException::invalidStatusTransition($currentStatus->value, $targetStatusRaw);
        }

        if (!$this->hasEnteredKsefCirculation($existingRecord)) {
            return;
        }

        if ($targetStatus !== $currentStatus) {
            throw InvoiceDomainException::invalidStatusTransition($currentStatus->value, $targetStatus->value);
        }

        $this->assertOnlyOperationalFieldsModified($existingRecord, $proposedChanges);
    }

    /**
     * Determines whether an invoice has been submitted to or registered in government KSeF circulation.
     *
     * @param array<string, mixed> $record
     */
    public function hasEnteredKsefCirculation(array $record): bool
    {
        $ksefNumber = trim((string) ($record['ksef_number'] ?? ''));
        $ksefStatus = strtolower(trim((string) ($record['ksef_sync_status'] ?? 'not_applicable')));

        return $ksefNumber !== '' || in_array($ksefStatus, self::KSEF_LOCKED_STATUSES, true);
    }

    /**
     * Determines whether an invoice has entered external legal circulation (KSeF registered or portal shared).
     *
     * @param array<string, mixed> $record
     */
    public function hasEnteredLegalCirculation(array $record): bool
    {
        return $this->hasEnteredKsefCirculation($record) || (int) ($record['is_shared'] ?? 0) === 1;
    }

    /**
     * @param array<string, mixed> $existingRecord
     * @param array<string, mixed> $proposedChanges
     */
    private function assertOnlyOperationalFieldsModified(array $existingRecord, array $proposedChanges): void
    {
        $invoiceNumber = (string) ($existingRecord['invoice_number'] ?? '#' . ($existingRecord['id'] ?? '0'));

        foreach ($proposedChanges as $field => $newValue) {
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
