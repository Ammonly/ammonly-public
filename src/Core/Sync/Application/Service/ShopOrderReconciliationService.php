<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\ShopOrderSyncRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\ShopOrderStatusSyncMapper;
use PDOException;

/**
 * Handles CRM -> Shop order status synchronization, batch reconciliation, and correlation/audit recording
 * for ShopOrderCrmSyncService.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class ShopOrderReconciliationService
{
    private const int SHOP_SYNC_PROFILE_ID = 2;

    public function __construct(
        private ShopOrderSyncRepositoryInterface $repository,
        private ShopOrderStatusSyncMapper $statusMapper,
        private ?SyncIdentityMapRepositoryInterface $identityMap = null,
        private ?SyncAuditRepositoryInterface $auditRepository = null,
    ) {
    }

    public function executeCrmOrderStatusSync(int $crmOrderId, ?string $overrideOrderStatus): bool
    {
        try {
            $crmOrder = $this->repository->findCrmOrderById($crmOrderId);
            $shopOrder = ($crmOrder !== null || $overrideOrderStatus !== null)
                ? $this->repository->findShopOrderForCrmOrder(
                    $crmOrderId,
                    (string) ($crmOrder['order_number'] ?? ''),
                    $this->resolveMappedShopOrderId($crmOrderId)
                )
                : null;
            if ($shopOrder === null) {
                return false;
            }

            $shopOrderId = (int) $shopOrder['id'];
            $currentShopStatus = (string) ($shopOrder['status'] ?? 'new');
            $crmStatus = $overrideOrderStatus ?? (string) ($crmOrder['order_status'] ?? 'created');
            $specialAccess = isset($crmOrder['special_access']) ? (int) $crmOrder['special_access'] : 1;
            $targetShopStatus = $this->statusMapper->mapCrmToShopStatus($crmStatus, $currentShopStatus, $specialAccess);
            $hasCrmLink = isset($shopOrder['crm_order_id']) && (int) $shopOrder['crm_order_id'] === $crmOrderId;

            return ($targetShopStatus !== $currentShopStatus || !$hasCrmLink)
                && $this->applyShopStatusUpdate(
                    $crmOrderId,
                    $shopOrderId,
                    $currentShopStatus,
                    $targetShopStatus,
                    (string) ($crmOrder['order_number'] ?? '')
                );
        } catch (PDOException $e) {
            error_log('[ShopOrderReconciliationService] CRM -> Shop status sync failed: ' . $e->getMessage());
            $this->repository->enqueueRetryJob('crm', 'shop', 'orders', $crmOrderId, 'update', $e->getMessage());
            return false;
        }
    }

    /**
     * @param callable(int): (?int) $syncShopOrderToCrm
     * @return array{shop_to_crm: int, crm_to_shop: int}
     */
    public function reconcileOrdersBatch(int $limit, callable $syncShopOrderToCrm): array
    {
        $shopToCrm = 0;
        foreach ($this->repository->findUnsyncedShopOrderIds($limit) as $shopOrderId) {
            if ($syncShopOrderToCrm($shopOrderId) !== null) {
                $shopToCrm++;
            }
        }

        $crmToShop = 0;
        foreach ($this->repository->findLinkedOrderPairsForReconciliation($limit * 2) as $pair) {
            $crmId = (int) ($pair['crm_id'] ?? 0);
            $shopId = (int) ($pair['shop_id'] ?? 0);
            $currentStatus = (string) ($pair['shop_status'] ?? 'new');
            $targetStatus = $this->statusMapper->mapCrmToShopStatus(
                (string) ($pair['order_status'] ?? 'created'),
                $currentStatus,
                (int) ($pair['special_access'] ?? 1)
            );
            $hasLink = isset($pair['crm_order_id']) && (int) $pair['crm_order_id'] === $crmId;
            if (
                ($targetStatus !== $currentStatus || !$hasLink)
                && $this->applyShopStatusUpdate(
                    $crmId,
                    $shopId,
                    $currentStatus,
                    $targetStatus,
                    (string) ($pair['order_number'] ?? '')
                )
            ) {
                $crmToShop++;
            }
        }

        return ['shop_to_crm' => $shopToCrm, 'crm_to_shop' => $crmToShop];
    }

    public function applyShopStatusUpdate(
        int $crmOrderId,
        int $shopOrderId,
        string $oldStatus,
        string $newStatus,
        string $orderNumber
    ): bool {
        $started = (int) round(microtime(true) * 1000);
        SyncExecutionContext::enter('shop_orders', $shopOrderId);
        try {
            $updated = $this->repository->updateShopOrderStatus($shopOrderId, $newStatus, $crmOrderId);
            if ($updated) {
                $this->recordCorrelationSafe(
                    $shopOrderId,
                    $crmOrderId,
                    ['order_number' => $orderNumber, 'status' => $newStatus],
                    'crm_to_shop'
                );
                $this->recordAuditSafe([
                    'profile_id'       => self::SHOP_SYNC_PROFILE_ID,
                    'direction'        => 'crm_to_shop',
                    'source_tier'      => 'crm',
                    'target_tier'      => 'shop',
                    'module_name'      => 'orders',
                    'source_record_id' => $crmOrderId,
                    'target_record_id' => $shopOrderId,
                    'http_method'      => 'PATCH',
                    'endpoint_url'     => '/internal/sync/shop-orders/' . $shopOrderId . '/status',
                    'http_status'      => 200,
                    'duration_ms'      => max(0, (int) round(microtime(true) * 1000) - $started),
                    'diff_summary'     => ['status' => ['old' => $oldStatus, 'new' => $newStatus]],
                    'status'           => 'success',
                ]);
            }

            return $updated;
        } finally {
            SyncExecutionContext::leave('shop_orders', $shopOrderId);
        }
    }

    /** @param array<string, mixed> $payload */
    public function recordCorrelationSafe(int $shopId, int $crmId, array $payload, string $dir): void
    {
        if ($this->identityMap === null) {
            return;
        }
        try {
            $hash = hash('sha256', (string) json_encode($payload));
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                profileId: self::SHOP_SYNC_PROFILE_ID,
                sourceTier: 'shop',
                sourceModule: 'shop_orders',
                sourceRecordId: $shopId,
                targetTier: 'crm',
                targetModule: 'orders',
                targetRecordId: $crmId,
                sourceVersionHash: $hash,
                targetVersionHash: $hash,
                lastSyncDirection: $dir
            ));
        } catch (PDOException $e) {
            error_log('[ShopOrderReconciliationService] Identity map skip: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $entry */
    public function recordAuditSafe(array $entry): void
    {
        if ($this->auditRepository === null) {
            return;
        }
        try {
            $this->auditRepository->log($entry);
        } catch (PDOException $e) {
            error_log('[ShopOrderReconciliationService] Audit log skip: ' . $e->getMessage());
        }
    }

    private function resolveMappedShopOrderId(int $crmOrderId): ?int
    {
        if ($this->identityMap === null) {
            return null;
        }
        try {
            return $this->identityMap->resolveTargetId('crm', 'orders', $crmOrderId, 'shop', 'shop_orders');
        } catch (PDOException $e) {
            error_log('[ShopOrderReconciliationService] Identity lookup skip: ' . $e->getMessage());
            return null;
        }
    }
}
