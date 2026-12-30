<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Sync\Domain\Repository\CmsOrderSyncRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\CmsOrderWorkspacePayloadBuilder;
use App\Core\Sync\Domain\Service\CmsOrderStatusSyncMapper;
use App\Core\Sync\Infrastructure\Client\CommercePeerHttpGateway;
use App\Core\Sync\Infrastructure\Repository\HttpCmsOrderSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlCmsCustomerSyncHelper;
use App\Core\Sync\Infrastructure\Repository\SqlCmsOrderSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use PDO;
use PDOException;

/**
 * Orchestrates bidirectional Shop (`s_mod_orders_records`) <-> CRM (`c_mod_orders_records`)
 * order header, inventory line-item, and status lifecycle synchronization.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class CmsOrderWorkspaceSyncService
{
    private const int SHOP_SYNC_PROFILE_ID = 2;

    private CmsOrderStatusSyncMapper $statusMapper;
    private CmsOrderWorkspacePayloadBuilder $payloadBuilder;
    private CmsOrderReconciliationService $reconciler;

    public function __construct(
        private CmsOrderSyncRepositoryInterface $repository,
        private ?SyncIdentityMapRepositoryInterface $identityMap = null,
        ?SyncAuditRepositoryInterface $auditRepository = null,
        ?CmsOrderStatusSyncMapper $statusMapper = null,
        ?CmsOrderWorkspacePayloadBuilder $payloadBuilder = null,
        private ?SyncOwnershipResolverService $ownershipResolver = null,
    ) {
        $this->statusMapper = $statusMapper ?? new CmsOrderStatusSyncMapper();
        $this->payloadBuilder = $payloadBuilder ?? new CmsOrderWorkspacePayloadBuilder($this->statusMapper);
        $this->reconciler = new CmsOrderReconciliationService(
            $repository,
            $this->statusMapper,
            $identityMap,
            $auditRepository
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
        $sqlRepo = new SqlCmsOrderSyncRepository($pdo, $helper);
        [, $wsClient, $cmsClient] = CommercePeerHttpGateway::resolvePanelClients($pdo, $systemApiClient, $basePath);
        $repo = ($wsClient !== null || $cmsClient !== null)
            ? new HttpCmsOrderSyncRepository($sqlRepo, $wsClient, $cmsClient)
            : $sqlRepo;

        return new self(
            $repo,
            $identityMap ?? new SqlSyncIdentityMapRepository($pdo),
            $auditRepository ?? new SqlSyncAuditRepository($pdo),
            null,
            null,
            new SyncOwnershipResolverService($pdo)
        );
    }

    public function getRepository(): CmsOrderSyncRepositoryInterface
    {
        return $this->repository;
    }

    public function syncShopOrderToCrm(int $shopOrderId): ?int
    {
        if (
            $shopOrderId <= 0
            || SyncExecutionContext::isSuppressed('cms_orders', $shopOrderId)
            || !$this->repository->canAccessTier('workspace')
        ) {
            return null;
        }

        $shopOrder = $this->repository->findShopOrderWithLinks($shopOrderId);

        return $shopOrder !== null
            ? $this->persistOrderToCrm(
                $shopOrder,
                $this->repository->findShopOrderItemsWithCrmLinks($shopOrderId),
                $shopOrderId
            )
            : null;
    }

    /**
     * @param array<string, mixed>       $payload
     * @param list<array<string, mixed>> $fallbackItems
     */
    public function syncOrderPayloadToCrm(array $payload, array $fallbackItems = []): ?int
    {
        $rawOrderId = $payload['cms_order_id'] ?? ($payload['id'] ?? 0);
        $shopOrderId = is_numeric($rawOrderId) ? (int) $rawOrderId : 0;
        if (
            ($shopOrderId > 0 && SyncExecutionContext::isSuppressed('cms_orders', $shopOrderId))
            || !$this->repository->canAccessTier('workspace')
        ) {
            return null;
        }

        $dbOrder = $shopOrderId > 0 ? $this->repository->findShopOrderWithLinks($shopOrderId) : null;
        $mergedOrder = $dbOrder !== null
            ? array_merge($dbOrder, array_filter($payload, static fn(mixed $v): bool => $v !== null))
            : $payload;

        $dbItems = $shopOrderId > 0 ? $this->repository->findShopOrderItemsWithCrmLinks($shopOrderId) : [];
        $items = $dbItems !== [] ? $dbItems : $fallbackItems;

        return $this->persistOrderToCrm($mergedOrder, $items, $shopOrderId);
    }

    public function syncCrmOrderStatusToShop(int $crmOrderId, ?string $overrideOrderStatus = null): bool
    {
        if (
            $crmOrderId <= 0
            || SyncExecutionContext::isSuppressed('orders', $crmOrderId)
            || !$this->repository->canAccessTier('cms')
        ) {
            return false;
        }

        return $this->reconciler->executeCrmOrderStatusSync($crmOrderId, $overrideOrderStatus);
    }

    /** @return array{shop_to_crm: int, crm_to_shop: int} */
    public function reconcileOrdersBatch(int $limit = 100): array
    {
        return $this->reconciler->reconcileOrdersBatch(
            $limit,
            fn(int $shopOrderId): ?int => $this->syncShopOrderToCrm($shopOrderId)
        );
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items
     */
    private function persistOrderToCrm(array $order, array $items, int $shopOrderId): ?int
    {
        $orderNumber = trim((string) ($order['order_number'] ?? ''));
        if ($orderNumber === '') {
            return null;
        }

        $started = (int) round(microtime(true) * 1000);
        if ($shopOrderId > 0) {
            SyncExecutionContext::enter('cms_orders', $shopOrderId);
        }
        $result = null;
        try {
            [$allowed, $existingCrmId] = $this->resolveAuthoritativeExistingCrmOrderId(
                $order, $shopOrderId, $orderNumber
            );
            if (!$allowed) {
                error_log(sprintf(
                    '[CmsOrderWorkspaceSyncService] Blocked CMS->Workspace order retargeting (order_id=%d, num=%s).',
                    $shopOrderId,
                    $orderNumber
                ));
            } else {
                $currencyId = $this->repository->resolveCrmCurrencyId((string) ($order['currency'] ?? ''));
                $resolvedOwn = $this->applyResolvedOrderOwnership($order);
                $header = $this->payloadBuilder->buildHeaderPayload($order, $items, $orderNumber, $currencyId);
                $crmOrderId = $this->upsertHeaderSuppressed($header, $existingCrmId);
                if ($crmOrderId > 0) {
                    $this->persistOrderSharedEmailsIfAny($crmOrderId, $resolvedOwn);
                    $inventoryRows = $this->payloadBuilder->buildInventoryRows($order, $items);
                    $this->finalizeSyncedCrmOrder(
                        $crmOrderId, $shopOrderId, $orderNumber, $existingCrmId, $started, $header, $inventoryRows
                    );
                    $result = $crmOrderId;
                }
            }
        } catch (PDOException $e) {
            error_log('[CmsOrderWorkspaceSyncService] Shop -> CRM order sync failed: ' . $e->getMessage());
            if ($shopOrderId > 0) {
                $this->repository->enqueueRetryJob(
                    'cms', 'workspace', 'cms_orders', $shopOrderId, 'create', $e->getMessage()
                );
            }
        } finally {
            if ($shopOrderId > 0) {
                SyncExecutionContext::leave('cms_orders', $shopOrderId);
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed>       $header
     * @param list<array<string, mixed>> $inventoryRows
     */
    private function finalizeSyncedCrmOrder(
        int $crmOrderId,
        int $shopOrderId,
        string $orderNumber,
        ?int $existingCrmId,
        int $started,
        array $header,
        array $inventoryRows
    ): void {
        if ($inventoryRows !== []) {
            $this->repository->replaceWorkspaceOrderLineItems($crmOrderId, $inventoryRows);
        }
        if ($shopOrderId <= 0) {
            return;
        }
        $this->repository->linkShopOrderToCrm($shopOrderId, $crmOrderId);
        $this->reconciler->recordCorrelationSafe($shopOrderId, $crmOrderId, $header, 'shop_to_crm');
        $this->reconciler->recordAuditSafe([
            'profile_id'       => self::SHOP_SYNC_PROFILE_ID,
            'direction'        => 'shop_to_crm',
            'source_tier'      => 'cms',
            'target_tier'      => 'workspace',
            'module_name'      => 'cms_orders',
            'source_record_id' => $shopOrderId,
            'target_record_id' => $crmOrderId,
            'http_method'      => $existingCrmId !== null ? 'PUT' : 'POST',
            'endpoint_url'     => '/internal/sync/shop-orders/' . $orderNumber,
            'http_status'      => $existingCrmId !== null ? 200 : 201,
            'duration_ms'      => max(0, (int) round(microtime(true) * 1000) - $started),
            'request_payload'  => ['order_number' => $orderNumber, 'items_count' => count($inventoryRows)],
            'status'           => 'success',
        ]);
    }

    /** @param array<string, mixed> $header */
    private function upsertHeaderSuppressed(array $header, ?int $existingCrmId): int
    {
        if ($existingCrmId !== null) {
            SyncExecutionContext::enter('orders', $existingCrmId);
        }
        try {
            return $this->repository->upsertCrmOrderHeader($header, $existingCrmId);
        } finally {
            if ($existingCrmId !== null) {
                SyncExecutionContext::leave('orders', $existingCrmId);
            }
        }
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>|null
     */
    private function applyResolvedOrderOwnership(array &$order): ?array
    {
        $resolvedOwn = $this->ownershipResolver?->resolveTargetOwnership(
            'cms', 'workspace', 'cms_orders', 'orders', $order, [
                'company_id' => isset($order['workspace_company_id']) ? (int) $order['workspace_company_id'] : null,
                'contact_id' => isset($order['workspace_contact_id']) ? (int) $order['workspace_contact_id'] : null,
            ]
        );
        if ($resolvedOwn !== null) {
            $order['resolved_owner'] = $resolvedOwn['owner'];
            $order['resolved_co_owners'] = $resolvedOwn['co_owners'] !== []
                ? json_encode($resolvedOwn['co_owners']) : null;
            $order['resolved_shared_with'] = $resolvedOwn['shared_with_json'];
        }

        return $resolvedOwn;
    }

    /** @param array<string, mixed>|null $resolvedOwn */
    private function persistOrderSharedEmailsIfAny(int $crmOrderId, ?array $resolvedOwn): void
    {
        if ($resolvedOwn !== null) {
            $this->ownershipResolver?->persistTargetSharedEmails(
                'workspace', 'orders', $crmOrderId, $resolvedOwn['shared_with']
            );
        }
    }

    /**
     * @param array<string, mixed> $order
     * @return array{0: bool, 1: ?int}
     */
    private function resolveAuthoritativeExistingCrmOrderId(
        array $order, int $shopOrderId, string $orderNumber
    ): array {
        unset($order);
        $mappedId = $this->resolveBoundCrmOrderId($shopOrderId);
        if ($mappedId !== null) {
            $crmRow = $this->repository->findCrmOrderById($mappedId);
            $active = $crmRow === null || !isset($crmRow['special_access']) || (int) $crmRow['special_access'] === 1;

            return $active ? [true, $mappedId] : [false, null];
        }

        $candidateId = $this->repository->findCrmOrderIdByNumber($orderNumber);
        if ($candidateId === null) {
            return [true, null];
        }
        $otherShopId = $this->identityMap?->resolveTargetId('workspace', 'orders', $candidateId, 'cms', 'cms_orders');
        $owned = ($otherShopId === null || ($shopOrderId > 0 && $otherShopId === $shopOrderId))
            && $this->isUnmappedCrmOrderCandidateOwnedByShop($candidateId, $orderNumber);

        return $owned ? [true, $candidateId] : [false, null];
    }

    private function resolveBoundCrmOrderId(int $shopOrderId): ?int
    {
        if ($shopOrderId <= 0) {
            return null;
        }
        $mapped = $this->identityMap?->resolveTargetId('cms', 'cms_orders', $shopOrderId, 'workspace', 'orders');
        if ($mapped !== null) {
            return $mapped;
        }

        return $this->repository instanceof SqlCmsOrderSyncRepository
            ? $this->repository->findCrmOrderIdByShopOrderId($shopOrderId)
            : null;
    }

    private function isUnmappedCrmOrderCandidateOwnedByShop(int $candidateId, string $orderNumber): bool
    {
        $crmRow = $this->repository->findCrmOrderById($candidateId);
        if ($crmRow === null || (isset($crmRow['special_access']) && (int) $crmRow['special_access'] !== 1)) {
            return false;
        }

        return in_array($crmRow['order_source'] ?? '', ['cms_sync', 'shop_sync'], true)
            && (string) ($crmRow['order_number'] ?? '') === $orderNumber;
    }
}
