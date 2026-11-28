<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopErpMirrorSyncService;
use App\Core\Sync\Domain\Contract\SyncTargetHandlerInterface;

/**
 * Strategy handler dispatching Shop RMA Complaints, RMA Comments, B2B Quotes, and Calendar Appointments
 * through `SyncHandlerRegistry`, `SyncApiController`, and `ShopToCrmSyncOutboxWorker`.
 *
 * @package App\Core\Sync\Application\Handler
 */
final readonly class ShopErpMirrorSyncTargetHandler implements SyncTargetHandlerInterface
{
    private const array SUPPORTED_SHOP_MODULES = [
        'shop_ticket',
        'shop_tickets',
        'shop_ticket_comment',
        'shop_ticket_comments',
        'shop_return',
        'shop_returns',
        'shop_customer',
        'shop_customers',
        'shop_complaint',
        'shop_complaints',
        'shop_complaint_comment',
        'shop_complaint_comments',
        'shop_quote',
        'shop_quotes',
        'shop_appointment',
        'shop_appointments',
    ];

    public function __construct(
        private ShopErpMirrorSyncService $mirrorSync
    ) {
    }

    public function supports(string $sourceTier, string $moduleName, string $operation = 'update'): bool
    {
        unset($operation);
        $tier = strtolower(trim($sourceTier));
        $mod = strtolower(trim($moduleName));

        return $tier === 'shop' && in_array($mod, self::SUPPORTED_SHOP_MODULES, true);
    }

    /** @return array<string, mixed> */
    public function sync(
        string $sourceTier,
        string $sourceModule,
        int $recordId,
        ?int $profileId = null,
        string $operation = 'update'
    ): array {
        unset($sourceTier, $profileId, $operation);
        $mod = strtolower(trim($sourceModule));

        if (in_array($mod, ['shop_appointment', 'shop_appointments'], true)) {
            return $this->mirrorSync->syncShopAppointmentToCrm($recordId);
        }

        $targetId = match ($mod) {
            'shop_ticket', 'shop_tickets' =>
                $this->mirrorSync->syncShopTicketToCrm($recordId),
            'shop_ticket_comment', 'shop_ticket_comments' =>
                $this->mirrorSync->syncShopTicketCommentToCrm($recordId),
            'shop_return', 'shop_returns' =>
                $this->mirrorSync->syncShopReturnToCrm($recordId),
            'shop_customer', 'shop_customers' =>
                $this->mirrorSync->syncShopCustomerToCrm($recordId),
            'shop_complaint', 'shop_complaints' =>
                $this->mirrorSync->syncShopComplaintToTickets($recordId),
            'shop_complaint_comment', 'shop_complaint_comments' =>
                $this->mirrorSync->syncShopComplaintCommentToTickets($recordId),
            'shop_quote', 'shop_quotes' =>
                $this->mirrorSync->syncShopQuoteToCrm($recordId),
            default => null,
        };

        return $targetId !== null && $targetId > 0
            ? ['status' => 'success', 'target_record_id' => $targetId]
            : ['status' => 'failed', 'error' => sprintf('Could not synchronize %s #%d.', $mod, $recordId)];
    }
}
