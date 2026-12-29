<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for bidirectional Shop (`s_mod_*`) <-> CRM (`c_mod_*`) order and customer sync.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface CmsOrderSyncRepositoryInterface
{
    /**
     * Checks whether both `c_mod_orders_records` and `s_mod_orders_records` tables exist.
     */
    public function hasOrderTables(): bool;

    /**
     * Checks whether the active database connection has DML visibility into the specified tier (`crm` or `shop`).
     */
    public function canAccessTier(string $tier): bool;

    /**
     * Resolves an existing CRM company by tax ID / name or inserts a new active CRM company.
     *
     * @param array<string, mixed> $cleanData
     */
    public function resolveOrCreateCrmCompany(string $name, string $vatId, array $cleanData): ?int;

    /**
     * Resolves an existing CRM contact by email or inserts a new contact and links `c_rel_companies_contacts_records`.
     *
     * @param array<string, mixed> $cleanData
     */
    public function resolveOrCreateCrmContact(
        string $first,
        string $last,
        string $email,
        ?string $phone,
        ?int $crmCompanyId,
        array $cleanData
    ): ?int;

    /**
     * Loads a CMS order row enriched with resolved `workspace_company_id` and `workspace_contact_id`.
     *
     * @return array<string, mixed>|null
     */
    public function findShopOrderWithLinks(int $shopOrderId): ?array;

    /**
     * Loads CMS order items enriched with `workspace_product_id`, `workspace_service_id`, and catalog unit.
     *
     * @return list<array<string, mixed>>
     */
    public function findShopOrderItemsWithCrmLinks(int $shopOrderId): array;

    /**
     * Finds a CRM order record by primary key ID.
     *
     * @return array<string, mixed>|null
     */
    public function findCrmOrderById(int $crmOrderId): ?array;

    /**
     * Finds an existing CRM order primary key by unique `order_number`.
     */
    public function findCrmOrderIdByNumber(string $orderNumber): ?int;

    /**
     * Finds the matching CMS order record by mapped ID or `order_number`.
     *
     * @return array<string, mixed>|null
     */
    public function findShopOrderForCrmOrder(int $crmOrderId, string $orderNumber, ?int $mappedShopId = null): ?array;

    /**
     * Resolves active CRM currency ID for the given ISO currency code (falls back to `1`).
     */
    public function resolveCrmCurrencyId(string $currencyCode): int;

    /**
     * Inserts or updates `c_mod_orders_records` header row and returns the CRM order ID.
     *
     * @param array<string, mixed> $headerData
     */
    public function upsertCrmOrderHeader(array $headerData, ?int $existingCrmOrderId = null): int;

    /**
     * Replaces synchronized line items in `t2_mod_orders_line_items` for the given Workspace order ID.
     *
     * @param list<array<string, mixed>> $lineItemRows
     */
    public function replaceWorkspaceOrderLineItems(int $workspaceOrderId, array $lineItemRows): int;

    /**
     * Finalizes order linkage hook after Workspace order creation (correlation stored in `core_sync_identity_map`).
     */
    public function linkShopOrderToCrm(int $shopOrderId, int $crmOrderId): void;

    /**
     * Updates `t3_mod_orders_records.status` when Workspace order status changes.
     */
    public function updateShopOrderStatus(int $shopOrderId, string $newStatus, int $crmOrderId): bool;

    /**
     * Lists active unmapped CMS order IDs for batch reconciliation.
     *
     * @return list<int>
     */
    public function findUnsyncedShopOrderIds(int $limit = 100): array;

    /**
     * Lists linked `(crm, shop)` order pairs for O(1) batch status drift reconciliation.
     *
     * @return list<array<string, mixed>>
     */
    public function findLinkedOrderPairsForReconciliation(int $limit = 200): array;

    /**
     * Enqueues a failed sync mutation in `p_core_sync_queue_records` when available.
     */
    public function enqueueRetryJob(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        int $sourceRecordId,
        string $operation,
        string $errorMessage
    ): void;
}
