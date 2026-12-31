<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\PurchaseOrders\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;

/**
 * Read-side repository contract batch-loading catalog items, supplier rows, and default currency
 * for Purchase Order reorder previews and grouped catalog-to-PO creation.
 */
interface PurchaseOrderCatalogReadRepositoryInterface
{
    /**
     * Batch-loads available (`special_access = 1`) catalog items with security columns,
     * linked supplier label, and default tax rate percentage.
     *
     * @param list<int> $itemIds
     * @return array<int, array<string, mixed>> Keyed by catalog item ID.
     */
    public function fetchCatalogReorderRows(CatalogStockItemType $itemType, array $itemIds): array;

    /**
     * Returns available (`special_access = 1`) supplier rows with security columns for BOLA checks.
     *
     * @return array<int, array<string, mixed>> Keyed by supplier ID.
     */
    public function fetchActiveSupplierSecurityRows(): array;

    /**
     * Resolves the tier's configured default currency code without hardcoded regional defaults.
     */
    public function resolveTierDefaultCurrency(): string;
}
