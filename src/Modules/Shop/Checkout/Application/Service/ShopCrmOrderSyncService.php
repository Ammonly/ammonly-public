<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Modules\Shop\Checkout\Application\DTO\ShopCrmOrderPayloadDto;
use PDO;

/**
 * Queues placed storefront orders into the local Tier 4 outbox (`s_core_sync_outbox`)
 * for downward Panel Control Plane ingestion (`ShopToCrmSyncOutboxWorker`).
 *
 * Strictly adheres to unidirectional `Panel -> Workload Tiers` isolation: never queries
 * or mutates `c_*` or `p_*` tables during storefront checkout requests.
 *
 * @package App\Modules\Shop\Checkout\Application\Service
 */
final readonly class ShopCrmOrderSyncService
{
    private ShopSyncOutboxService $outboxService;

    public function __construct(
        PDO $pdo,
        ?ShopSyncOutboxService $outboxService = null
    ) {
        $this->outboxService = $outboxService ?? new ShopSyncOutboxService(
            new SqlShopSyncOutboxRepository($pdo),
            $pdo
        );
    }

    /**
     * Enqueues a newly placed storefront order in `s_core_sync_outbox` for immediate Panel pull.
     */
    public function enqueueOrderSync(ShopCrmOrderPayloadDto $dto): void
    {
        if ($dto->shopOrderId <= 0) {
            return;
        }

        $payloadDigest = hash(
            'sha256',
            sprintf('%s|%.2f|%d', $dto->orderNumber, $dto->grandTotal, count($dto->fallbackItems))
        );
        $this->outboxService->enqueueImmediateSync('shop_order', $dto->shopOrderId, 'create', $payloadDigest);
    }
}
