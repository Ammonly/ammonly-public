<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;

/**
 * Read-side CQRS contract for item-level warehouse tree breakdowns and warehouse 360° stock item listings.
 */
interface WarehouseStockReadRepositoryInterface
{
    public function resolveStorefrontWarehouseStockQuantity(CatalogStockItemType $itemType, int $itemId): ?int;

    /**
     * Returns available (`special_access = 1`) warehouse security rows for BOLA filtering and default selection.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchActiveWarehouseSecurityRows(): array;

    /**
     * Returns global item stock metadata, hierarchical warehouse rows (direct + Nested Set subtree totals),
     * and recent stock ledger movements for a single catalog item (`product`, `service`, or `digital`).
     *
     * @return array{
     *     item: array<string, mixed>|null,
     *     warehouses: list<array<string, mixed>>,
     *     ledger: list<array<string, mixed>>
     * }
     */
    public function fetchItemStockOverview(CatalogStockItemType $itemType, int $itemId, int $ledgerLimit = 25): array;

    /**
     * Returns searchable, filterable, sortable catalog items held in a warehouse (or its Nested Set subtree)
     * for the center column of the Warehouse 360° Workspace.
     *
     * @param array{
     *     include_subwarehouses?: bool,
     *     item_type?: string,
     *     search?: string,
     *     sort_by?: string,
     *     sort_dir?: string,
     *     page?: int,
     *     per_page?: int
     * } $query
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total_count: int,
     *     page: int,
     *     per_page: int,
     *     total_pages: int
     * }
     */
    public function fetchWarehouseCatalogItems(int $warehouseId, array $query = []): array;
}
