<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlOnDemandLeaseRepository;
use App\Core\Commerce\Checkout\Application\DTO\CmsOrderSyncPayloadDto;
use App\Core\Tier\Application\Service\ActiveTierContext;
use PDO;

/**
 * Queues placed storefront orders into the local Tier 3 outbox (`t3_core_sync_outbox`)
 * for downward Panel Control Plane ingestion (`OneWayPanelSyncHubService`), and attaches a
 * 20-minute post-checkout Grace-Window Ephemeral Lease on `On-Demand` tiers.
 *
 * @package App\Core\Commerce\Checkout\Application\Service
 */
final readonly class CmsOrderSyncService
{
    private CmsSyncOutboxService $outboxService;

    public function __construct(
        private PDO $pdo,
        ?CmsSyncOutboxService $outboxService = null
    ) {
        $this->outboxService = $outboxService ?? new CmsSyncOutboxService(null, $pdo);
    }

    /**
     * Enqueues a newly placed storefront order in `t3_core_sync_outbox` for immediate Panel pull.
     */
    public function enqueueOrderSync(CmsOrderSyncPayloadDto $dto): void
    {
        if ($dto->cmsOrderId === null || $dto->cmsOrderId <= 0) {
            return;
        }

        $this->registerPostCheckoutGraceWindowLeaseIfOnDemand($dto->cmsOrderId, $dto->orderNumber);

        $payloadDigest = hash(
            'sha256',
            sprintf('%s|%.2f|%d', $dto->orderNumber, $dto->grandTotal, count($dto->fallbackItems))
        );
        $this->outboxService->enqueueImmediateSync('cms_order', $dto->cmsOrderId, 'create', $payloadDigest);
    }

    /**
     * Binds newly placed orders on an `On-Demand` tier to a 20-minute `ready` Grace-Window lease so
     * confirmation reloads and self-service Grace-Window edits succeed before automatic physical eviction.
     */
    private function registerPostCheckoutGraceWindowLeaseIfOnDemand(int $orderId, string $orderNumber): void
    {
        $tier = ActiveTierContext::tier();
        if (!(new TierResidencyPolicy($this->pdo))->isOnDemandTier($tier, $this->pdo)) {
            return;
        }
        (new SqlOnDemandLeaseRepository($this->pdo))->registerPostCheckoutGraceWindowLease(
            $tier,
            $orderId,
            $orderNumber,
            CmsOrderGraceWindowService::GRACE_MINUTES * 60
        );
    }
}
