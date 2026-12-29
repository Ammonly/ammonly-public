<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Modules\Cms\Ecommerce\Checkout\Application\DTO\CmsOrderSyncPayloadDto;
use PDO;

/**
 * Queues placed storefront orders into the local Tier 4 outbox (`s_core_sync_outbox`)
 * for downward Panel Control Plane ingestion (`OneWayPanelSyncHubService`).
 *
 * Strictly adheres to unidirectional `Panel -> Workload Tiers` isolation: never queries
 * or mutates `c_*` or `p_*` tables during storefront checkout requests.
 *
 * @package App\Modules\Cms\Ecommerce\Checkout\Application\Service
 */
final readonly class CmsOrderSyncService
{
    private CmsSyncOutboxService $outboxService;

    public function __construct(
        PDO $pdo,
        ?CmsSyncOutboxService $outboxService = null
    ) {
        $this->outboxService = $outboxService ?? new CmsSyncOutboxService(null, $pdo);
    }

    /**
     * Enqueues a newly placed storefront order in `s_core_sync_outbox` for immediate Panel pull.
     */
    public function enqueueOrderSync(CmsOrderSyncPayloadDto $dto): void
    {
        if ($dto->cmsOrderId === null || $dto->cmsOrderId <= 0) {
            return;
        }

        $payloadDigest = hash(
            'sha256',
            sprintf('%s|%.2f|%d', $dto->orderNumber, $dto->grandTotal, count($dto->fallbackItems))
        );
        $this->outboxService->enqueueImmediateSync('cms_order', $dto->cmsOrderId, 'create', $payloadDigest);
    }
}
