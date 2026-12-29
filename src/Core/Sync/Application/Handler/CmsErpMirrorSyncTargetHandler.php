<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsErpMirrorSyncService;
use App\Core\Sync\Domain\Contract\SyncTargetHandlerInterface;

/**
 * Strategy handler dispatching CMS RMA Complaints, RMA Comments, B2B Quotes, Tickets, Returns,
 * and Calendar Appointments through `SyncHandlerRegistry`, `SyncApiController`, and `OneWayPanelSyncHubService`.
 *
 * @package App\Core\Sync\Application\Handler
 */
final readonly class CmsErpMirrorSyncTargetHandler implements SyncTargetHandlerInterface
{
    private const array SUPPORTED_CMS_MODULES = [
        'cms_ticket',
        'cms_tickets',
        'cms_ticket_comment',
        'cms_ticket_comments',
        'cms_return',
        'cms_returns',
        'cms_customer',
        'cms_customers',
        'cms_complaint',
        'cms_complaints',
        'cms_complaint_comment',
        'cms_complaint_comments',
        'cms_quote',
        'cms_quotes',
        'cms_appointment',
        'cms_appointments',
    ];

    public function __construct(
        private CmsErpMirrorSyncService $mirrorSync
    ) {
    }

    public function supports(string $sourceTier, string $moduleName, string $operation = 'update'): bool
    {
        unset($operation);
        $tier = strtolower(trim($sourceTier));
        $mod = strtolower(trim($moduleName));

        return $tier === 'cms' && in_array($mod, self::SUPPORTED_CMS_MODULES, true);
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

        if (in_array($mod, ['cms_appointment', 'cms_appointments'], true)) {
            return $this->mirrorSync->syncCmsAppointmentToWorkspace($recordId);
        }

        $targetId = match ($mod) {
            'cms_ticket', 'cms_tickets' =>
                $this->mirrorSync->syncCmsTicketToWorkspace($recordId),
            'cms_ticket_comment', 'cms_ticket_comments' =>
                $this->mirrorSync->syncCmsTicketCommentToWorkspace($recordId),
            'cms_return', 'cms_returns' =>
                $this->mirrorSync->syncCmsReturnToWorkspace($recordId),
            'cms_customer', 'cms_customers' =>
                $this->mirrorSync->syncCmsCustomerToWorkspace($recordId),
            'cms_complaint', 'cms_complaints' =>
                $this->mirrorSync->syncCmsComplaintToTickets($recordId),
            'cms_complaint_comment', 'cms_complaint_comments' =>
                $this->mirrorSync->syncCmsComplaintCommentToTickets($recordId),
            'cms_quote', 'cms_quotes' =>
                $this->mirrorSync->syncCmsQuoteToWorkspace($recordId),
            default => null,
        };

        return $targetId !== null && $targetId > 0
            ? ['status' => 'success', 'target_record_id' => $targetId]
            : ['status' => 'failed', 'error' => sprintf('Could not synchronize %s #%d.', $mod, $recordId)];
    }
}
