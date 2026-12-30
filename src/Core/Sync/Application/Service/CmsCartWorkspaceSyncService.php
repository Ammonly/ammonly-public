<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Engine\Application\Service\CartConversionNotifierInterface;
use App\Core\Sync\Domain\Repository\CmsCartSyncRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\CmsCartWorkspacePayloadBuilder;
use App\Core\Sync\Infrastructure\Client\CommercePeerHttpGateway;
use App\Core\Sync\Infrastructure\Repository\HttpCmsCartSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Sync\Infrastructure\Repository\SqlCmsCartSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlCmsCustomerSyncHelper;
use App\Core\Sync\Infrastructure\Repository\SqlCmsSalesSyncSchemaInspector;
use App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use PDO;
use PDOException;

/**
 * Bidirectional Shop Cart <-> CRM Carts Synchronization Service.
 */
final readonly class CmsCartWorkspaceSyncService implements CartConversionNotifierInterface
{
    private CmsSalesSyncAuditRecorder $auditRecorder;
    private CmsCartIdentityResolver $cartIdentityResolver;

    public function __construct(
        private CmsCartSyncRepositoryInterface $repository,
        private SqlCmsSalesSyncSchemaInspector $schema,
        private WorkspaceIdentityResolverService $identityResolver,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
        ?SyncAuditRepositoryInterface $auditRepository = null,
        ?CmsSalesSyncAuditRecorder $auditRecorder = null,
        private CmsCartWorkspacePayloadBuilder $payloadBuilder = new CmsCartWorkspacePayloadBuilder(),
        private ?SyncOwnershipResolverService $ownershipResolver = null,
    ) {
        $this->auditRecorder = $auditRecorder ?? new CmsSalesSyncAuditRecorder($identityMap, $auditRepository);
        $this->cartIdentityResolver = new CmsCartIdentityResolver(
            $repository,
            $schema,
            $identityResolver,
            $this->auditRecorder
        );
    }

    public static function createFromPdo(
        PDO $pdo,
        ?TierApiClientInterface $systemApiClient = null,
        ?string $basePath = null,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
        ?SyncAuditRepositoryInterface $auditRepository = null,
    ): self {
        $helper = new SqlCmsCustomerSyncHelper($pdo, null);
        $schema = new SqlCmsSalesSyncSchemaInspector($pdo, $helper);
        $idMap = $identityMap ?? new SqlSyncIdentityMapRepository($pdo);
        $sqlRepo = new SqlCmsCartSyncRepository($pdo, $schema);
        [, $wsClient, $cmsClient] = CommercePeerHttpGateway::resolvePanelClients($pdo, $systemApiClient, $basePath);
        $repo = ($wsClient !== null || $cmsClient !== null)
            ? new HttpCmsCartSyncRepository($sqlRepo, $wsClient, $cmsClient, $idMap)
            : $sqlRepo;

        return new self(
            $repo,
            $schema,
            new WorkspaceIdentityResolverService($pdo, null, $idMap),
            $idMap,
            $auditRepository ?? new SqlSyncAuditRepository($pdo),
            null,
            new CmsCartWorkspacePayloadBuilder(new SqlDeclarativeSyncProfileReader($pdo)),
            new SyncOwnershipResolverService($pdo)
        );
    }

    public function getRepository(): CmsCartSyncRepositoryInterface
    {
        return $this->repository;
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

        SyncExecutionContext::enter('cms_carts', $shopCartId);
        try {
            $normalizedStatus = $this->payloadBuilder->normalizeCartStatus($cartStatus);
            $this->repository->updateShopCartHeader($shopCartId, [
                'cart_status' => $normalizedStatus,
            ]);
            $this->auditRecorder->recordAudit([
                'direction'        => 'crm_to_shop',
                'source_tier'      => 'workspace',
                'target_tier'      => 'cms',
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
            error_log('[CmsCartWorkspaceSyncService] Cart conversion notify failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave('cms_carts', $shopCartId);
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
        SyncExecutionContext::enter('cms_carts', $shopCartId);
        try {
            $crmCartId = $this->persistShopCartToCrm($shopCart, $shopCartId, $started);
        } catch (PDOException $e) {
            error_log('[CmsCartWorkspaceSyncService] Shop -> CRM cart sync failed: ' . $e->getMessage());
            $this->schema->enqueueRetryJob('cms', 'workspace', 'cms_carts', $shopCartId, 'update', $e->getMessage());
        } finally {
            SyncExecutionContext::leave('cms_carts', $shopCartId);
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
        SyncExecutionContext::enter('cms_carts', $shopCartId);
        try {
            $this->applyCrmCartChangesToShop($crmCartId, $shopCartId, $crmCart, $operation);
            $synced = true;
        } catch (PDOException $e) {
            error_log('[CmsCartWorkspaceSyncService] CRM -> Shop cart sync failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave('cms_carts', $shopCartId);
        }

        return $synced;
    }

    private function canSyncShopCart(int $shopCartId): bool
    {
        return $shopCartId > 0
            && !SyncExecutionContext::isSuppressed('cms_carts', $shopCartId)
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
        $patch = [];
        if ($operation === 'delete' || ($crmCart !== null && (int) ($crmCart['special_access'] ?? 1) === 3)) {
            $patch['special_access'] = 3;
            $patch['cart_status'] = 'archived';
        } elseif ($crmCart !== null) {
            $patch['cart_status'] = $this->payloadBuilder->normalizeCartStatus(
                (string) ($crmCart['cart_status'] ?? 'active')
            );
        }
        $this->repository->updateShopCartHeader($shopCartId, $patch);
        $this->auditRecorder->recordCorrelation('cms_carts', $shopCartId, 'carts', $crmCartId, $patch, 'crm_to_shop');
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
            'cms', 'workspace', 'cms_carts', 'carts', $shopCart, [
                'company_id' => $identity['workspace_company_id'],
                'contact_id' => $identity['workspace_contact_id'],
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
            $this->ownershipResolver?->persistTargetSharedEmails(
                'workspace', 'carts', $crmId, $resolvedOwn['shared_with']
            );
        }

        $skuByKey = $this->indexCartItemSkus($items);
        $invRows = $this->payloadBuilder->buildInventoryRows(
            $items,
            $ownerId,
            fn(string $type, ?int $id): ?int => ($type === 'service'
                ? $this->schema->resolveCrmServiceId($id)
                : $this->schema->resolveCrmProductId($id))
                ?? $this->repository->resolveRemoteCrmCatalogItemId(
                    $type,
                    $id,
                    $id !== null ? ($skuByKey[$type . ':' . $id] ?? null) : null
                )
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

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, string>
     */
    private function indexCartItemSkus(array $items): array
    {
        $map = [];
        foreach ($items as $it) {
            $isSrv = ($it['item_type'] ?? 'product') === 'service';
            $id = (int) ($isSrv ? ($it['service_id'] ?? 0) : ($it['product_id'] ?? 0));
            $sku = trim((string) ($it['sku'] ?? ''));
            if ($id > 0 && $sku !== '') {
                $map[($isSrv ? 'service:' : 'product:') . $id] = $sku;
            }
        }

        return $map;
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
        unset($identity);
        $this->auditRecorder->recordCorrelation('cms_carts', $shopCartId, 'carts', $crmId, $header, 'shop_to_crm');
        $this->auditRecorder->recordAudit([
            'direction'        => 'shop_to_crm',
            'source_tier'      => 'cms',
            'target_tier'      => 'workspace',
            'module_name'      => 'cms_carts',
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
