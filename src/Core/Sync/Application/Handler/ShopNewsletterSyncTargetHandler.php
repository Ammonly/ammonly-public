<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\WorkflowNewsletterSyncService;
use App\Core\Sync\Domain\Contract\SyncTargetHandlerInterface;

/**
 * Sync handler strategy bridging Shop newsletter subscribers (`shop_newsletter`) and CRM (`newsletter`).
 *
 * @package App\Core\Sync\Application\Handler
 */
final readonly class ShopNewsletterSyncTargetHandler implements SyncTargetHandlerInterface
{
    public function __construct(
        private WorkflowNewsletterSyncService $newsletterSync
    ) {
    }

    public function supports(string $sourceTier, string $moduleName, string $operation): bool
    {
        unset($operation);

        return $moduleName === 'shop_newsletter'
            || ($sourceTier === 'crm' && $moduleName === 'newsletter');
    }

    public function sync(
        string $sourceTier,
        string $moduleName,
        int $recordId,
        ?int $profileId = null,
        string $operation = 'update'
    ): array {
        unset($profileId);
        if ($sourceTier === 'shop' || $moduleName === 'shop_newsletter') {
            $crmId = $this->newsletterSync->syncShopSubscriptionToCrm($recordId);

            return $crmId !== null && $crmId > 0
                ? ['status' => 'success', 'target_record_id' => $crmId]
                : ['status' => 'failed', 'error' => 'Shop newsletter subscription could not be synchronized to CRM.'];
        }

        $updated = $this->newsletterSync->syncCrmRecordToShop($recordId, $operation);

        return ['status' => 'success', 'updated' => $updated];
    }
}
