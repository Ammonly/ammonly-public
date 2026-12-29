<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsReviewWorkspaceSyncService;
use App\Core\Sync\Domain\Contract\SyncTargetHandlerInterface;

/**
 * Sync handler strategy bridging Storefront product reviews (`cms_reviews`) and CRM Marketing (`reviews`).
 *
 * @package App\Core\Sync\Application\Handler
 */
final readonly class CmsReviewSyncTargetHandler implements SyncTargetHandlerInterface
{
    public function __construct(
        private CmsReviewWorkspaceSyncService $reviewSync,
    ) {
    }

    public function supports(string $sourceTier, string $moduleName, string $operation): bool
    {
        unset($operation);

        return in_array($moduleName, ['cms_reviews', 'cms_review'], true)
            || (in_array($sourceTier, ['workspace', 'crm'], true) && $moduleName === 'reviews');
    }

    public function sync(
        string $sourceTier,
        string $moduleName,
        int $recordId,
        ?int $profileId = null,
        string $operation = 'update',
    ): array {
        unset($profileId);
        if (
            in_array($sourceTier, ['cms', 'shop'], true)
            || in_array($moduleName, ['cms_reviews', 'cms_review'], true)
        ) {
            $crmId = $this->reviewSync->syncShopReviewToCrm($recordId);

            return $crmId !== null && $crmId > 0
                ? ['status' => 'success', 'target_record_id' => $crmId]
                : ['status' => 'failed', 'error' => 'Shop review could not be synchronized to CRM.'];
        }

        $updated = $this->reviewSync->syncCrmReviewToShop($recordId, $operation);

        return ['status' => 'success', 'updated' => $updated];
    }
}
