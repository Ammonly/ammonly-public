<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopOrderCrmSyncService;
use App\Core\Sync\Domain\Contract\SyncTargetHandlerInterface;

/**
 * Sync handler strategy bridging Shop orders (`shop_orders`) and CRM orders (`orders`).
 *
 * @package App\Core\Sync\Application\Handler
 */
final readonly class ShopOrderSyncTargetHandler implements SyncTargetHandlerInterface
{
    public function __construct(
        private ShopOrderCrmSyncService $shopOrderSync
    ) {
    }

    public function supports(string $sourceTier, string $moduleName, string $operation): bool
    {
        unset($operation);

        return $moduleName === 'shop_orders'
            || ($sourceTier === 'shop' && $moduleName === 'orders')
            || ($sourceTier === 'crm' && $moduleName === 'orders');
    }

    public function sync(
        string $sourceTier,
        string $moduleName,
        int $recordId,
        ?int $profileId = null,
        string $operation = 'update'
    ): array {
        unset($profileId);
        if ($sourceTier === 'shop' || $moduleName === 'shop_orders') {
            $crmId = $this->shopOrderSync->syncShopOrderToCrm($recordId);

            return $crmId !== null && $crmId > 0
                ? ['status' => 'success', 'target_record_id' => $crmId]
                : ['status' => 'failed', 'error' => 'Shop order could not be synchronized to CRM.'];
        }

        $override = $operation === 'delete' ? 'cancelled' : null;
        $updated = $this->shopOrderSync->syncCrmOrderStatusToShop($recordId, $override);

        return ['status' => 'success', 'updated' => $updated];
    }
}
