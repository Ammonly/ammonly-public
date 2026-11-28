<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopCartCrmSyncService;
use App\Core\Sync\Domain\Contract\SyncTargetHandlerInterface;

/**
 * Sync handler strategy bridging Shop carts (`shop_carts`) and CRM carts (`carts`).
 *
 * @package App\Core\Sync\Application\Handler
 */
final readonly class ShopCartSyncTargetHandler implements SyncTargetHandlerInterface
{
    public function __construct(
        private ShopCartCrmSyncService $cartSync
    ) {
    }

    public function supports(string $sourceTier, string $moduleName, string $operation): bool
    {
        unset($operation);

        return in_array($moduleName, ['shop_carts', 'shop_cart'], true)
            || ($sourceTier === 'crm' && $moduleName === 'carts');
    }

    public function sync(
        string $sourceTier,
        string $moduleName,
        int $recordId,
        ?int $profileId = null,
        string $operation = 'update'
    ): array {
        unset($profileId);
        if ($sourceTier === 'shop' || in_array($moduleName, ['shop_carts', 'shop_cart'], true)) {
            $crmId = $this->cartSync->syncShopCartToCrm($recordId);

            return $crmId !== null && $crmId > 0
                ? ['status' => 'success', 'target_record_id' => $crmId]
                : ['status' => 'failed', 'error' => 'Shop cart could not be synchronized to CRM.'];
        }

        $updated = $this->cartSync->syncCrmCartToShop($recordId, $operation);

        return ['status' => 'success', 'updated' => $updated];
    }
}
