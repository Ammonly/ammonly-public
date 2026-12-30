<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Sync\Domain\Repository\CmsCartSyncRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Infrastructure\Client\CommercePeerHttpGateway;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Topology-aware decorator for CmsCartSyncRepositoryInterface:
 * delegates to local SQL (`SqlCmsCartSyncRepository`) in `single-db`, and bridges remote nodes
 * over signed System-Plane REST API (`/api/v1/system/sync/commerce`) on multi-server clusters.
 */
final class HttpCmsCartSyncRepository implements CmsCartSyncRepositoryInterface
{
    private readonly ?CommercePeerHttpGateway $crmGateway;
    private readonly ?CommercePeerHttpGateway $shopGateway;
    /** @var array<int, list<array<string, mixed>>> */
    private array $prefetchedCartItems = [];

    public function __construct(
        private readonly CmsCartSyncRepositoryInterface $localRepository,
        ?TierApiClientInterface $crmApiClient = null,
        ?TierApiClientInterface $shopApiClient = null,
        private readonly ?SyncIdentityMapRepositoryInterface $identityMap = null,
    ) {
        $this->crmGateway = $crmApiClient !== null
            ? new CommercePeerHttpGateway($crmApiClient, AppTier::workspace())
            : null;
        $this->shopGateway = $shopApiClient !== null
            ? new CommercePeerHttpGateway($shopApiClient, AppTier::cms())
            : null;
    }

    public function canAccessShop(): bool
    {
        return $this->localRepository->canAccessShop() || $this->shopGateway !== null;
    }

    public function canAccessCrm(): bool
    {
        return $this->localRepository->canAccessCrm() || $this->crmGateway !== null;
    }

    public function findShopCartById(int $shopCartId): ?array
    {
        if ($this->localRepository->canAccessShop() || $this->shopGateway === null) {
            return $this->localRepository->findShopCartById($shopCartId);
        }
        $res = $this->shopGateway->pull('carts', ['id' => $shopCartId]);
        if (!$res['ok'] || !is_array($res['data']['record'] ?? null)) {
            return null;
        }
        if (is_array($res['data']['items'] ?? null)) {
            $this->prefetchedCartItems[$shopCartId] = array_values(
                array_filter($res['data']['items'], 'is_array')
            );
        }

        return $res['data']['record'];
    }

    public function fetchShopCartItems(int $shopCartId): array
    {
        if ($this->localRepository->canAccessShop() || $this->shopGateway === null) {
            return $this->localRepository->fetchShopCartItems($shopCartId);
        }
        if (isset($this->prefetchedCartItems[$shopCartId])) {
            $items = $this->prefetchedCartItems[$shopCartId];
            unset($this->prefetchedCartItems[$shopCartId]);

            return $items;
        }
        $res = $this->shopGateway->pull('carts', ['id' => $shopCartId]);

        return $res['ok'] && is_array($res['data']['items'] ?? null)
            ? array_values(array_filter($res['data']['items'], 'is_array'))
            : [];
    }

    public function findCrmCartById(int $crmCartId): ?array
    {
        if ($this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            return $this->localRepository->findCrmCartById($crmCartId);
        }
        $res = $this->crmGateway->pull('carts', ['id' => $crmCartId]);

        return $res['ok'] && is_array($res['data']['record'] ?? null) ? $res['data']['record'] : null;
    }

    public function findCrmCartIdByShopId(int $shopCartId): ?int
    {
        return $this->identityMap?->resolveTargetId('cms', 'cms_carts', $shopCartId, 'workspace', 'carts')
            ?? $this->localRepository->findCrmCartIdByShopId($shopCartId);
    }

    public function findShopCartIdByCrmId(int $crmCartId): ?int
    {
        return $this->identityMap?->resolveTargetId('workspace', 'carts', $crmCartId, 'cms', 'cms_carts')
            ?? $this->localRepository->findShopCartIdByCrmId($crmCartId);
    }

    public function upsertCrmCartHeader(array $data, ?int $existingCrmCartId = null): int
    {
        if ($this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            return $this->localRepository->upsertCrmCartHeader($data, $existingCrmCartId);
        }
        $res = $this->crmGateway->push('carts', 'upsert', [
            'record_id' => $existingCrmCartId,
            'record'    => $data,
        ]);

        return $res['ok'] ? (int) ($res['data']['record_id'] ?? ($existingCrmCartId ?? 0)) : 0;
    }

    public function updateShopCartHeader(int $shopCartId, array $data): int
    {
        if ($this->localRepository->canAccessShop() || $this->shopGateway === null) {
            return $this->localRepository->updateShopCartHeader($shopCartId, $data);
        }
        if ($data === []) {
            return $shopCartId;
        }
        $res = $this->shopGateway->push('carts', 'upsert', [
            'record_id' => $shopCartId,
            'record'    => $data,
        ]);

        return $res['ok'] ? (int) ($res['data']['record_id'] ?? $shopCartId) : 0;
    }

    public function replaceCrmCartInventory(
        int $crmCartId,
        array $inventoryRows,
        string $currency,
        int $ownerId,
    ): void {
        if ($this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            $this->localRepository->replaceCrmCartInventory($crmCartId, $inventoryRows, $currency, $ownerId);

            return;
        }
        $this->crmGateway->push('carts', 'upsert', [
            'record_id' => $crmCartId,
            'record'    => ['currency' => $currency, 'owner' => $ownerId],
            'items'     => $inventoryRows,
        ]);
    }

    public function promoteAbandonedCarts(int $inactivityMinutes = 45, int $limit = 100): array
    {
        if ($this->localRepository->canAccessShop() || $this->shopGateway === null) {
            return $this->localRepository->promoteAbandonedCarts($inactivityMinutes, $limit);
        }
        $res = $this->shopGateway->push('carts', 'promote_abandoned', [
            'idle_minutes' => $inactivityMinutes,
            'limit'        => $limit,
        ]);
        $ids = $res['ok'] && is_array($res['data']['abandoned_ids'] ?? null) ? $res['data']['abandoned_ids'] : [];

        return array_values(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0));
    }

    public function findUnsyncedIdentifiableCartIds(int $limit = 100): array
    {
        if ($this->localRepository->canAccessShop() || $this->shopGateway === null) {
            return $this->localRepository->findUnsyncedIdentifiableCartIds($limit);
        }
        $res = $this->shopGateway->pull('carts', ['limit' => max(1, $limit)]);
        $ids = $res['ok'] && is_array($res['data']['ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $res['data']['ids']), static fn(int $i): bool => $i > 0))
            : [];
        if ($this->identityMap === null) {
            return $ids;
        }

        return array_values(array_filter(
            $ids,
            fn(int $id): bool => $this->identityMap->resolveTargetId('cms', 'cms_carts', $id, 'workspace', 'carts')
                === null
        ));
    }

    public function resolveRemoteCrmParty(
        array $shopCart,
        string $firstName,
        string $lastName,
        string $email,
        ?array $userSummary = null,
    ): ?array {
        if ($this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            return null;
        }
        $companySummary = is_array($shopCart['_company_summary'] ?? null) ? $shopCart['_company_summary'] : [];

        return $this->crmGateway->resolveWorkspaceParty([
            'first_name'   => $firstName,
            'last_name'    => $lastName,
            'email'        => $email,
            'phone'        => (string) ($userSummary['phone'] ?? ''),
            'company_name' => (string) ($companySummary['company_name'] ?? ($userSummary['company_name'] ?? '')),
            'vat_id'       => (string) ($companySummary['vat_id'] ?? ($userSummary['vat_id'] ?? '')),
        ]);
    }

    public function resolveRemoteCrmCatalogItemId(string $itemType, ?int $shopItemId, ?string $sku = null): ?int
    {
        $isService = $itemType === 'service';
        if ($shopItemId !== null && $shopItemId > 0) {
            $mapped = $this->identityMap?->resolveTargetId(
                'cms',
                $isService ? 'cms_services' : 'cms_products',
                $shopItemId,
                'workspace',
                $isService ? 'services' : 'products'
            );
            if ($mapped !== null) {
                return $mapped;
            }
        }
        $cleanSku = trim((string) ($sku ?? ''));
        if ($cleanSku === '' || $this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            return null;
        }
        $map = $this->crmGateway->resolveWorkspaceSkus([['item_type' => $itemType, 'sku' => $cleanSku]]);

        return $map[($isService ? 'services:' : 'products:') . $cleanSku] ?? null;
    }
}
