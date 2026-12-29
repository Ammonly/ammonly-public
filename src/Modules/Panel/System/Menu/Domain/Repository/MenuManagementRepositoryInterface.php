<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Repository contract for multi-tier navigation menu management persistence and catalog lookups.
 *
 * @package App\Modules\Panel\System\Menu\Domain\Repository
 */
interface MenuManagementRepositoryInterface
{
    /** @return list<array<string, mixed>> */
    public function findItemsByTier(int $targetTierId): array;

    /** @return array<string, mixed>|null */
    public function findItemById(int $id): ?array;

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    public function findTierIdsByItemIds(array $ids): array;

    public function resolveModuleRouteUrl(string $moduleName): ?string;

    public function nextSortOrder(int $tierId, ?int $parentId): int;

    /** @param array<string, mixed> $fields */
    public function insertItem(array $fields): int;

    /** @param array<string, mixed> $fields */
    public function updateItem(int $id, array $fields): void;

    public function deleteItemAndReassignChildren(int $id, ?int $parentId): bool;

    /** @param array<int, array<string, mixed>> $items */
    public function reorderItems(array $items): void;

    /** @return array<string, mixed>|null */
    public function findNeighbor(int $tierId, ?int $parentId, int $currSort, string $direction): ?array;

    public function swapSortOrders(int $firstId, int $firstSort, int $secondId, int $secondSort): void;

    public function rebuildTierTree(int $targetTierId): int;

    /** @return list<int> */
    public function compactTierOrdering(int $targetTierId, ?int $parentId = null): array;

    public function syncTierPhysicalTable(int $tierId, ?int $deletedId = null): void;

    /** @return list<array<string, mixed>> */
    public function fetchTemplatesCatalog(int $targetTierId = 1): array;

    /** @return list<array<string, mixed>> */
    public function fetchModulesCatalog(): array;

    /** @return list<array<string, mixed>> */
    public function fetchPicklistCatalog(string $picklistName): array;

    /** @return list<array<string, mixed>> */
    public function fetchLanguagesCatalog(): array;
}
