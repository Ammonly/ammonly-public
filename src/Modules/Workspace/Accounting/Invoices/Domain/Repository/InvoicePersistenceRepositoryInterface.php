<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for CRM Invoices (#70), KSeF XML/UPO documents, advance ledgers,
 * correction chains, bank accounts (#110), proformas (#73), and CRM KSeF integration lookups.
 */
interface InvoicePersistenceRepositoryInterface
{
    /**
     * Executes a callback inside a database transaction, rolling back on any failure.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed;

    /** @return array<string, mixed>|null */
    public function findInvoiceById(int $invoiceId, bool $forUpdate = false): ?array;

    /** @return list<array<string, mixed>> */
    public function findInvoiceLines(int $invoiceId): array;

    /** @return array<string, mixed>|null */
    public function findOrderById(int $orderId, bool $forUpdate = false): ?array;

    /** @return list<array<string, mixed>> */
    public function findOrderLines(int $orderId): array;

    /** @return array<string, mixed>|null */
    public function findCompanyById(int $companyId): ?array;

    /** @return array<string, mixed>|null */
    public function findContactById(int $contactId): ?array;

    /** @return array<string, mixed>|null */
    public function findDefaultStructure(?int $structureId = null): ?array;

    /** @return array<string, mixed>|null */
    public function findBankAccountById(int $bankAccountId): ?array;

    /** @return array<string, mixed>|null */
    public function findDefaultBankAccount(?int $structureId, string $currency): ?array;

    /** @return array<string, mixed>|null */
    public function findActiveKsefIntegration(?int $structureId = null): ?array;

    /** @return list<array<string, mixed>> */
    public function findAcceptedAdvancesForOrder(int $orderId): array;

    /**
     * Returns all accepted advance invoices (`ZAL`) and advance corrections (`KOR_ZAL`) for an order,
     * including advances already linked to a settlement (`ROZ`) invoice.
     *
     * @return list<array<string, mixed>>
     */
    public function findAllAcceptedOrderAdvances(int $orderId): array;

    /** @return list<array<string, mixed>> */
    public function findAdvanceAllocationsForSettlement(int $settlementInvoiceId): array;

    public function findLatestAcceptedCorrectionId(int $sourceInvoiceId): ?int;

    public function findOpenCorrectionDraftId(int $rootOrSourceInvoiceId): ?int;

    /**
     * @param array<string, mixed>       $invoiceData
     * @param list<array<string, mixed>> $lines
     */
    public function insertInvoiceWithLines(array $invoiceData, array $lines): int;

    /** @param array<string, mixed> $changes */
    public function updateInvoiceFields(int $invoiceId, array $changes): void;

    /** @param array<string, mixed> $changes */
    public function updateOrderInvoicingState(int $orderId, array $changes): void;

    /** @param list<array<string, mixed>> $allocations */
    public function saveAdvanceAllocations(int $settlementInvoiceId, array $allocations): void;

    public function saveFrozenKsefDocument(
        int $invoiceId,
        string $fa3Xml,
        string $sha256Hex,
        string $sha256Base64Url,
        ?string $offlineCertSerial = null,
        ?string $offlineSignatureBase64Url = null,
    ): void;

    /** @return array<string, mixed>|null */
    public function findKsefDocument(int $invoiceId): ?array;

    public function saveUpoDocument(int $invoiceId, string $upoXml, string $upoSha256Hex): void;
}
