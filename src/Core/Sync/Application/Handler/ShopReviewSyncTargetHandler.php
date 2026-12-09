<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopReviewCrmSyncService;
use App\Core\Sync\Domain\Contract\SyncTargetHandlerInterface;

/**
 * Sync handler strategy bridging Storefront product reviews (`shop_reviews`) and CRM Marketing (`reviews`).
 *
 * @package App\Core\Sync\Application\Handler
 */
final readonly class ShopReviewSyncTargetHandler implements SyncTargetHandlerInterface
{
    public function __construct(
        private ShopReviewCrmSyncService $reviewSync,
    ) {
    }

    public function supports(string $sourceTier, string $moduleName, string $operation): bool
    {
        unset($operation);

        return in_array($moduleName, ['shop_reviews', 'shop_review'], true)
            || ($sourceTier === 'crm' && $moduleName === 'reviews');
    }

    public function sync(
        string $sourceTier,
        string $moduleName,
        int $recordId,
        ?int $profileId = null,
        string $operation = 'update',
    ): array {
        unset($profileId);
        if ($sourceTier === 'shop' || in_array($moduleName, ['shop_reviews', 'shop_review'], true)) {
            $crmId = $this->reviewSync->syncShopReviewToCrm($recordId);

            return $crmId !== null && $crmId > 0
                ? ['status' => 'success', 'target_record_id' => $crmId]
                : ['status' => 'failed', 'error' => 'Shop review could not be synchronized to CRM.'];
        }

        $updated = $this->reviewSync->syncCrmReviewToShop($recordId, $operation);

        return ['status' => 'success', 'updated' => $updated];
    }
}
