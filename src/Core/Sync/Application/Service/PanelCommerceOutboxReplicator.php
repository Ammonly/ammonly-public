<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Replicates outbox events for `cms_orders`/`orders`, `cms_inquiries`/`inquiries`, and `cms_carts`/`carts`
 * across isolated cluster nodes using full domain snapshots on `ApiPlane::System` (`/api/v1/system/sync/commerce`).
 */
final class PanelCommerceOutboxReplicator
{
    private ?CmsOrderWorkspaceSyncService $orderSync = null;
    private ?CmsInquiryWorkspaceSyncService $inquirySync = null;
    private ?CmsCartWorkspaceSyncService $cartSync = null;

    public function __construct(
        private readonly TierApiClientInterface $apiClient,
        private readonly SyncIdentityMapRepositoryInterface $identityMap,
        private readonly ?SyncAuditRepositoryInterface $auditRepo = null,
        private readonly ?PDO $panelPdo = null,
    ) {
    }

    /**
     * @param array<string, mixed> $item
     * @return array{handled: bool, error: ?string}
     */
    public function tryReplicate(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $item,
    ): array {
        if ($this->panelPdo === null) {
            return ['handled' => false, 'error' => null];
        }
        $module = strtolower(trim((string) ($item['module_name'] ?? '')));
        $recordId = (int) ($item['record_id'] ?? 0);
        $operation = strtolower(trim((string) ($item['operation'] ?? 'update')));
        if ($recordId <= 0) {
            return ['handled' => false, 'error' => null];
        }

        return match (true) {
            $this->matchesPair($module, ['cms_orders', 'orders'], $profile) => [
                'handled' => true,
                'error'   => $this->replicateOrder($sourceTier, $targetTier, $recordId, $operation),
            ],
            $this->matchesPair($module, ['cms_inquiries', 'inquiries'], $profile) => [
                'handled' => true,
                'error'   => $this->replicateInquiry($sourceTier, $targetTier, $recordId, $operation),
            ],
            $this->matchesPair($module, ['cms_carts', 'cms_cart', 'carts'], $profile) => [
                'handled' => true,
                'error'   => $this->replicateCart($sourceTier, $targetTier, $recordId, $operation),
            ],
            default => ['handled' => false, 'error' => null],
        };
    }

    /** @param list<string> $aliases */
    private function matchesPair(string $module, array $aliases, SyncProfile $profile): bool
    {
        return in_array($module, $aliases, true)
            && array_any($aliases, static fn(string $a): bool => $profile->hasModule($a));
    }

    private function replicateOrder(AppTier $source, AppTier $target, int $id, string $op): ?string
    {
        $svc = $this->orderService();
        if (($source->hasCapability('cms') || $source->descriptor()->exposesGuestPlane())
            && $target->hasCapability('workspace')
        ) {
            if ($op === 'delete' || $svc->getRepository()->findShopOrderWithLinks($id) === null) {
                return null;
            }

            return $svc->syncShopOrderToCrm($id) !== null ? null : 'CMS -> Workspace order sync failed.';
        }
        if ($source->hasCapability('workspace')) {
            $svc->syncCrmOrderStatusToShop($id);
        }

        return null;
    }

    private function replicateInquiry(AppTier $source, AppTier $target, int $id, string $op): ?string
    {
        $svc = $this->inquiryService();
        if (($source->hasCapability('cms') || $source->descriptor()->exposesGuestPlane())
            && $target->hasCapability('workspace')
        ) {
            if ($op === 'delete' || $svc->getRepository()->findShopChatById($id) === null) {
                return null;
            }

            return $svc->syncShopInquiryToCrm($id) !== null ? null : 'CMS -> Workspace inquiry sync failed.';
        }
        if ($source->hasCapability('workspace')) {
            $svc->syncCrmInquiryToShop($id, $op);
        }

        return null;
    }

    private function replicateCart(AppTier $source, AppTier $target, int $id, string $op): ?string
    {
        $svc = $this->cartService();
        if (($source->hasCapability('cms') || $source->descriptor()->exposesGuestPlane())
            && $target->hasCapability('workspace')
        ) {
            if ($op === 'delete' || $svc->getRepository()->findShopCartById($id) === null) {
                return null;
            }

            return $svc->syncShopCartToCrm($id) !== null ? null : 'CMS -> Workspace cart sync failed.';
        }
        if ($source->hasCapability('workspace')) {
            $svc->syncCrmCartToShop($id, $op);
        }

        return null;
    }

    private function orderService(): CmsOrderWorkspaceSyncService
    {
        if ($this->orderSync === null && $this->panelPdo instanceof PDO) {
            $this->orderSync = CmsOrderWorkspaceSyncService::createFromPdo(
                $this->panelPdo,
                $this->apiClient,
                null,
                $this->identityMap,
                $this->auditRepo
            );
        }

        /** @var CmsOrderWorkspaceSyncService */
        return $this->orderSync;
    }

    private function inquiryService(): CmsInquiryWorkspaceSyncService
    {
        if ($this->inquirySync === null && $this->panelPdo instanceof PDO) {
            $this->inquirySync = CmsInquiryWorkspaceSyncService::createFromPdo(
                $this->panelPdo,
                $this->apiClient,
                null,
                $this->identityMap,
                $this->auditRepo
            );
        }

        /** @var CmsInquiryWorkspaceSyncService */
        return $this->inquirySync;
    }

    private function cartService(): CmsCartWorkspaceSyncService
    {
        if ($this->cartSync === null && $this->panelPdo instanceof PDO) {
            $this->cartSync = CmsCartWorkspaceSyncService::createFromPdo(
                $this->panelPdo,
                $this->apiClient,
                null,
                $this->identityMap,
                $this->auditRepo
            );
        }

        /** @var CmsCartWorkspaceSyncService */
        return $this->cartSync;
    }
}
