<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsInquiryWorkspaceSyncService;
use App\Core\Sync\Domain\Contract\SyncTargetHandlerInterface;

/**
 * Sync handler strategy bridging Shop product inquiries (`cms_inquiries`) and CRM (`inquiries`).
 *
 * @package App\Core\Sync\Application\Handler
 */
final readonly class CmsInquirySyncTargetHandler implements SyncTargetHandlerInterface
{
    public function __construct(
        private CmsInquiryWorkspaceSyncService $inquirySync
    ) {
    }

    public function supports(string $sourceTier, string $moduleName, string $operation): bool
    {
        unset($operation);

        return in_array($moduleName, ['cms_inquiries', 'cms_inquiry'], true)
            || (
                in_array($sourceTier, ['workspace', 'crm'], true)
                && in_array($moduleName, ['inquiries', 'inquiry_messages'], true)
            );
    }

    public function sync(
        string $sourceTier,
        string $moduleName,
        int $recordId,
        ?int $profileId = null,
        string $operation = 'update'
    ): array {
        unset($profileId);
        if (
            in_array($sourceTier, ['cms', 'shop'], true)
            || in_array($moduleName, ['cms_inquiries', 'cms_inquiry'], true)
        ) {
            $crmId = $this->inquirySync->syncShopInquiryToCrm($recordId);

            return $crmId !== null && $crmId > 0
                ? ['status' => 'success', 'target_record_id' => $crmId]
                : ['status' => 'failed', 'error' => 'Shop inquiry could not be synchronized to CRM.'];
        }

        if ($moduleName === 'inquiry_messages') {
            $updated = $this->inquirySync->syncCrmMessageById($recordId);

            return ['status' => 'success', 'updated' => $updated];
        }

        $updated = $this->inquirySync->syncCrmInquiryToShop($recordId, $operation);

        return ['status' => 'success', 'updated' => $updated];
    }
}
