<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for bidirectional CMS Cart <-> Workspace Carts synchronization.
 */
interface CmsCartSyncRepositoryInterface
{
    public function canAccessShop(): bool;

    public function canAccessCrm(): bool;

    /** @return array<string, mixed>|null */
    public function findShopCartById(int $shopCartId): ?array;

    /** @return list<array<string, mixed>> */
    public function fetchShopCartItems(int $shopCartId): array;

    /** @return array<string, mixed>|null */
    public function findCrmCartById(int $crmCartId): ?array;

    public function findCrmCartIdByShopId(int $shopCartId): ?int;

    public function findShopCartIdByCrmId(int $crmCartId): ?int;

    /** @param array<string, mixed> $data */
    public function upsertCrmCartHeader(array $data, ?int $existingCrmCartId = null): int;

    /** @param array<string, mixed> $data */
    public function updateShopCartHeader(int $shopCartId, array $data): int;

    /** @param list<array<string, mixed>> $inventoryRows */
    public function replaceCrmCartInventory(int $crmCartId, array $inventoryRows, string $currency, int $ownerId): void;

    /** @return list<int> */
    public function promoteAbandonedCarts(int $inactivityMinutes = 45, int $limit = 100): array;

    /** @return list<int> */
    public function findUnsyncedIdentifiableCartIds(int $limit = 100): array;

    /**
     * Resolves Workspace company & contact IDs remotely when Workspace SQL tables are not local.
     *
     * @param array<string, mixed>      $shopCart
     * @param array<string, mixed>|null $userSummary
     * @return array{workspace_company_id: ?int, workspace_contact_id: ?int}|null
     */
    public function resolveRemoteCrmParty(
        array $shopCart,
        string $firstName,
        string $lastName,
        string $email,
        ?array $userSummary = null,
    ): ?array;

    /**
     * Resolves Workspace product/service ID remotely by SKU when catalog tables are not local.
     */
    public function resolveRemoteCrmCatalogItemId(string $itemType, ?int $shopItemId, ?string $sku = null): ?int;
}
