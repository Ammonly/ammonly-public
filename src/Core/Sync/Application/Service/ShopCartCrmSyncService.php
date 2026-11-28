<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\CartConversionNotifierInterface;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\ShopCartCrmPayloadBuilder;
use App\Core\Sync\Infrastructure\Repository\PanelShopTierConnectionPool;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Sync\Infrastructure\Repository\SqlShopCartSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlShopCustomerSyncHelper;
use App\Core\Sync\Infrastructure\Repository\SqlShopSalesSyncSchemaInspector;
use App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use PDO;
use PDOException;

/**
 * Bidirectional Shop Cart <-> CRM Carts Synchronization Service.
 */
final readonly class ShopCartCrmSyncService implements CartConversionNotifierInterface
{
    private ShopSalesSyncAuditRecorder $auditRecorder;
    private ShopCartIdentityResolver $cartIdentityResolver;

    public function __construct(
        private SqlShopCartSyncRepository $repository,
        private SqlShopSalesSyncSchemaInspector $schema,
        private CrmIdentityResolverService $identityResolver,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
        ?SyncAuditRepositoryInterface $auditRepository = null,
        ?ShopSalesSyncAuditRecorder $auditRecorder = null,
        private ShopCartCrmPayloadBuilder $payloadBuilder = new ShopCartCrmPayloadBuilder(),
        private ?SyncOwnershipResolverService $ownershipResolver = null,
    ) {
        $this->auditRecorder = $auditRecorder ?? new ShopSalesSyncAuditRecorder($identityMap, $auditRepository);
        $this->cartIdentityResolver = new ShopCartIdentityResolver(
            $repository,
            $schema,
            $identityResolver,
            $this->auditRecorder
        );
    }

    public static function createFromPdo(PDO $pdo): self
    {
        $pool = PanelShopTierConnectionPool::fromEnvironment($pdo);
        $helper = new SqlShopCustomerSyncHelper($pdo, null, $pool);
        $schema = new SqlShopSalesSyncSchemaInspector($pdo, $helper, $pool);
        $identityMap = new SqlSyncIdentityMapRepository($pool->panel());

        return new self(
            new SqlShopCartSyncRepository($pool->shop(), $schema),
            $schema,
            new CrmIdentityResolverService($pool->crm(), null, $identityMap),
            $identityMap,
            new SqlSyncAuditRepository($pool->panel()),
            null,
            new ShopCartCrmPayloadBuilder(new SqlDeclarativeSyncProfileReader($pool->panel())),
            new SyncOwnershipResolverService($pool->crm())
        );
    }

    public function notifyCartConverted(
        int $crmCartId,
        string $cartStatus,
        ?int $quoteId = null,
        ?int $orderId = null,
    ): void {
        unset($quoteId, $orderId);
        if (
            $crmCartId <= 0
            || !$this->repository->canAccessShop()
            || !$this->repository->canAccessCrm()
        ) {
            return;
        }

        $crmCart = $this->repository->findCrmCartById($crmCartId);
        $shopCartId = $this->cartIdentityResolver->resolveTargetShopCartId($crmCartId, $crmCart);
        if ($shopCartId === null || $shopCartId <= 0) {
            return;
        }

        SyncExecutionContext::enter('shop_carts', $shopCartId);
        try {
            $normalizedStatus = $this->payloadBuilder->normalizeCartStatus($cartStatus);
            $this->repository->updateShopCartHeader($shopCartId, [
                'cart_status' => $normalizedStatus,
                'crm_cart_id' => $crmCartId,
            ]);
            $this->auditRecorder->recordAudit([
                'direction'        => 'crm_to_shop',
                'source_tier'      => 'crm',
                'target_tier'      => 'shop',
                'module_name'      => 'carts',
                'source_record_id' => $crmCartId,
                'target_record_id' => $shopCartId,
                'http_method'      => 'PATCH',
                'endpoint_url'     => '/internal/sync/carts/' . $crmCartId . '/converted',
                'http_status'      => 200,
                'diff_summary'     => ['cart_status' => $normalizedStatus],
                'status'           => 'success',
            ]);
        } catch (PDOException $e) {
            error_log('[ShopCartCrmSyncService] Cart conversion notify failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave('shop_carts', $shopCartId);
        }
    }

    public function syncShopCartToCrm(int $shopCartId): ?int
    {
        $shopCart = $this->canSyncShopCart($shopCartId) ? $this->repository->findShopCartById($shopCartId) : null;
        if ($shopCart === null) {
            return null;
        }

        $started = (int) round(microtime(true) * 1000);
        $crmCartId = null;
        SyncExecutionContext::enter('shop_carts', $shopCartId);
        try {
            $crmCartId = $this->persistShopCartToCrm($shopCart, $shopCartId, $started);
        } catch (PDOException $e) {
            error_log('[ShopCartCrmSyncService] Shop -> CRM cart sync failed: ' . $e->getMessage());
            $this->schema->enqueueRetryJob('shop', 'crm', 'shop_carts', $shopCartId, 'update', $e->getMessage());
        } finally {
            SyncExecutionContext::leave('shop_carts', $shopCartId);
        }

        return $crmCartId;
    }

    public function syncCrmCartToShop(int $crmCartId, string $operation = 'update'): bool
    {
        $crmCart = $this->canSyncCrmCart($crmCartId) ? $this->repository->findCrmCartById($crmCartId) : null;
        $shopCartId = $this->canSyncCrmCart($crmCartId)
            ? $this->cartIdentityResolver->resolveTargetShopCartId($crmCartId, $crmCart)
            : null;
        if ($shopCartId === null || $shopCartId <= 0) {
            return false;
        }

        $synced = false;
        SyncExecutionContext::enter('shop_carts', $shopCartId);
        try {
            $this->applyCrmCartChangesToShop($crmCartId, $shopCartId, $crmCart, $operation);
            $synced = true;
        } catch (PDOException $e) {
            error_log('[ShopCartCrmSyncService] CRM -> Shop cart sync failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave('shop_carts', $shopCartId);
        }

        return $synced;
    }

    private function canSyncShopCart(int $shopCartId): bool
    {
        return $shopCartId > 0
            && !SyncExecutionContext::isSuppressed('shop_carts', $shopCartId)
            && $this->repository->canAccessShop()
            && $this->repository->canAccessCrm();
    }

    private function canSyncCrmCart(int $crmCartId): bool
    {
        return $crmCartId > 0
            && !SyncExecutionContext::isSuppressed('carts', $crmCartId)
            && $this->repository->canAccessShop()
            && $this->repository->canAccessCrm();
    }

    /** @param array<string, mixed>|null $crmCart */
    private function applyCrmCartChangesToShop(
        int $crmCartId,
        int $shopCartId,
        ?array $crmCart,
        string $operation
    ): void {
        $patch = ['crm_cart_id' => $crmCartId];
        if ($operation === 'delete' || ($crmCart !== null && (int) ($crmCart['special_access'] ?? 1) === 3)) {
            $patch['special_access'] = 3;
            $patch['cart_status'] = 'archived';
        } elseif ($crmCart !== null) {
            $patch['cart_status'] = $this->payloadBuilder->normalizeCartStatus(
                (string) ($crmCart['cart_status'] ?? 'active')
            );
        }
        $this->repository->updateShopCartHeader($shopCartId, $patch);
        $this->auditRecorder->recordCorrelation('shop_carts', $shopCartId, 'carts', $crmCartId, $patch, 'crm_to_shop');
    }

    /** @return array{abandoned_promoted: int, synced_carts: int} */
    public function reconcileAbandonedAndUnsyncedBatch(int $inactivityMinutes = 45, int $limit = 100): array
    {
        $abandonedIds = $this->repository->promoteAbandonedCarts($inactivityMinutes, $limit);
        $synced = 0;
        $processed = [];
        foreach ($abandonedIds as $shopCartId) {
            $processed[$shopCartId] = true;
            if ($this->syncShopCartToCrm($shopCartId) !== null) {
                $synced++;
            }
        }
        foreach ($this->repository->findUnsyncedIdentifiableCartIds($limit) as $shopCartId) {
            if (isset($processed[$shopCartId])) {
                continue;
            }
            if ($this->syncShopCartToCrm($shopCartId) !== null) {
                $synced++;
            }
        }

        return ['abandoned_promoted' => count($abandonedIds), 'synced_carts' => $synced];
    }

    /** @param array<string, mixed> $shopCart */
    private function persistShopCartToCrm(array $shopCart, int $shopCartId, int $started): ?int
    {
        $existingCrmId = $this->cartIdentityResolver->resolveExistingCrmId($shopCart, $shopCartId);
        $existingCrm = $existingCrmId !== null ? $this->repository->findCrmCartById($existingCrmId) : null;
        $items = $this->repository->fetchShopCartItems($shopCartId);

        $identity = $this->cartIdentityResolver->resolveCartIdentity($shopCart);
        $resolvedOwn = $this->ownershipResolver?->resolveTargetOwnership(
            'shop', 'crm', 'shop_carts', 'carts', $shopCart, [
                'company_id' => $identity['crm_company_id'],
                'contact_id' => $identity['crm_contact_id'],
            ], $existingCrm
        );
        $ownerId = $resolvedOwn !== null ? $resolvedOwn['owner'] : $this->identityResolver->resolveDefaultOwnerId();
        $header = $this->payloadBuilder->buildHeaderPayload(
            $shopCart, $shopCartId, $items, $identity, $ownerId, $existingCrm
        );
        if ($resolvedOwn !== null && $resolvedOwn['shared_with_json'] !== null) {
            $header['shared_with'] = $resolvedOwn['shared_with_json'];
        }
        $crmId = $this->upsertCrmSuppressed($header, $existingCrmId);
        if ($crmId <= 0) {
            return null;
        }
        if ($resolvedOwn !== null) {
            $this->ownershipResolver?->persistTargetSharedEmails('crm', 'carts', $crmId, $resolvedOwn['shared_with']);
        }

        $invRows = $this->payloadBuilder->buildInventoryRows(
            $items,
            $ownerId,
            fn(string $type, ?int $id): ?int => $type === 'service'
                ? $this->schema->resolveCrmServiceId($id)
                : $this->schema->resolveCrmProductId($id)
        );
        SyncExecutionContext::enter('carts', $crmId);
        try {
            $this->repository->replaceCrmCartInventory(
                $crmId,
                $invRows,
                (string) $header['currency'],
                $ownerId
            );
        } finally {
            SyncExecutionContext::leave('carts', $crmId);
        }

        $this->finalizeShopToCrmSync($shopCartId, $crmId, $identity, $header, count($invRows), $started);

        return $crmId;
    }

    /** @param array<string, mixed> $header */
    private function upsertCrmSuppressed(array $header, ?int $existingCrmId): int
    {
        if ($existingCrmId !== null && $existingCrmId > 0) {
            SyncExecutionContext::enter('carts', $existingCrmId);
        }
        try {
            return $this->repository->upsertCrmCartHeader($header, $existingCrmId);
        } finally {
            if ($existingCrmId !== null && $existingCrmId > 0) {
                SyncExecutionContext::leave('carts', $existingCrmId);
            }
        }
    }

    /**
     * @param array<string, mixed> $identity
     * @param array<string, mixed> $header
     */
    private function finalizeShopToCrmSync(
        int $shopCartId,
        int $crmId,
        array $identity,
        array $header,
        int $invCount,
        int $started,
    ): void {
        $shopPatch = ['crm_cart_id' => $crmId];
        if ($identity['crm_contact_id'] !== null) {
            $shopPatch['crm_contact_id'] = $identity['crm_contact_id'];
        }
        if ($identity['crm_company_id'] !== null) {
            $shopPatch['crm_company_id'] = $identity['crm_company_id'];
        }
        $this->repository->updateShopCartHeader($shopCartId, $shopPatch);
        $this->auditRecorder->recordCorrelation('shop_carts', $shopCartId, 'carts', $crmId, $header, 'shop_to_crm');
        $this->auditRecorder->recordAudit([
            'direction'        => 'shop_to_crm',
            'source_tier'      => 'shop',
            'target_tier'      => 'crm',
            'module_name'      => 'shop_carts',
            'source_record_id' => $shopCartId,
            'target_record_id' => $crmId,
            'http_method'      => 'POST',
            'endpoint_url'     => '/internal/sync/shop-carts/' . $shopCartId,
            'http_status'      => 200,
            'duration_ms'      => max(0, (int) round(microtime(true) * 1000) - $started),
            'request_payload'  => ['items_count' => $invCount, 'status' => $header['cart_status']],
            'status'           => 'success',
        ]);
    }
}
