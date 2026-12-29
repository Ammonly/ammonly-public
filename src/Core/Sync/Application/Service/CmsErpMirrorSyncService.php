<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Repository\SqlCmsErpMirrorReadProjector;
use App\Core\Sync\Infrastructure\Repository\SqlCmsErpMirrorSyncRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Coordinates cross-tier synchronization between CMS (`t3_`) ERP/Support mirrors and Workspace (`t2_`)
 * (`#66 Quotes`, `#50 Tickets`, `#85 Comments`, `#84 Calendar`, `#51 Contracts`,
 * `#75 Projects`, `#92 SoldItems`, `#99 Digitals`, `#101 KnowledgeBase`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class CmsErpMirrorSyncService
{
    private SqlCmsErpMirrorSyncRepository $repository;
    private SqlCmsErpMirrorReadProjector $projector;
    private CmsComplaintTicketSyncService $complaintSync;
    private CmsCustomerTicketWorkspaceSyncService $ticketSync;

    public function __construct(
        private PDO $pdo,
        ?SqlCmsErpMirrorSyncRepository $repository = null,
        ?SqlCmsErpMirrorReadProjector $projector = null,
        ?CmsComplaintTicketSyncService $complaintSync = null,
        ?CmsCustomerTicketWorkspaceSyncService $ticketSync = null
    ) {
        $this->repository = $repository ?? new SqlCmsErpMirrorSyncRepository($pdo);
        $this->projector = $projector ?? new SqlCmsErpMirrorReadProjector($this->repository);
        $this->complaintSync = $complaintSync
            ?? new CmsComplaintTicketSyncService($pdo, null, null, null, null);
        $this->ticketSync = $ticketSync
            ?? new CmsCustomerTicketWorkspaceSyncService($pdo, null, null, null, null, null);
    }

    public static function createFromPdo(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function syncCmsComplaintToTickets(int $cmsComplaintId): ?int
    {
        return $this->complaintSync->syncComplaintByIdToTickets($cmsComplaintId);
    }

    public function syncCmsComplaintCommentToTickets(int $cmsCommentId): ?int
    {
        $row = $this->repository->findCmsComplaintCommentWithParent($cmsCommentId);
        if ($row === null) {
            return null;
        }
        if (!empty($row['is_synced']) && !empty($row['workspace_comment_id'])) {
            return (int) $row['workspace_comment_id'];
        }
        $wsTicketId = (int) ($row['workspace_ticket_id'] ?? 0);
        if ($wsTicketId <= 0) {
            $wsTicketId = (int) ($this->complaintSync->syncComplaintByIdToTickets((int) $row['complaint_id']) ?? 0);
        }
        $commentId = $wsTicketId > 0
            ? $this->repository->persistTicketCommentAcrossTiers(
                $cmsCommentId,
                $wsTicketId,
                (string) $row['content'],
                (string) ($row['author_display_name'] ?? 'Customer')
            )
            : 0;

        return $commentId > 0 ? $commentId : null;
    }

    public function syncCmsQuoteToWorkspace(int $cmsQuoteId): ?int
    {
        $row = $this->repository->findCmsQuoteById($cmsQuoteId);
        if ($row === null) {
            return null;
        }
        $wsCompanyId = $this->repository->resolveWorkspaceCompanyIdForCmsRecord($row);
        $wsId = $this->repository->upsertWorkspaceQuoteFromCms($row, $wsCompanyId);
        if ($wsId > 0) {
            $this->repository->linkCmsQuoteToWorkspace($cmsQuoteId, $wsId);
        }

        return $wsId > 0 ? $wsId : null;
    }

    /** @return array{status: string, target_record_id?: int, error?: string} */
    public function syncCmsAppointmentToWorkspace(int $cmsAppointmentId): array
    {
        $appt = $this->repository->findCmsAppointmentById($cmsAppointmentId);
        if ($appt === null) {
            return ['status' => 'failed', 'error' => 'CMS appointment record not found.'];
        }
        $wsCompanyId = $this->repository->resolveWorkspaceCompanyIdForCmsRecord($appt);
        $reservation = $this->repository->reserveWorkspaceCalendarEventAtomic($appt, $wsCompanyId);
        if ($reservation['status'] === 'conflict') {
            $this->repository->updateCmsAppointmentSyncState($cmsAppointmentId, null, 'cancelled');

            return ['status' => 'conflict', 'error' => 'Selected time slot is already reserved in Workspace Calendar.'];
        }
        $wsEventId = (int) ($reservation['event_id'] ?? 0);
        $reserved = $reservation['status'] === 'reserved' && $wsEventId > 0;
        if ($reserved) {
            $this->repository->updateCmsAppointmentSyncState(
                $cmsAppointmentId,
                $wsEventId,
                (string) ($appt['status'] ?? 'planned')
            );
        }

        return $reserved
            ? ['status' => 'success', 'target_record_id' => $wsEventId]
            : ['status' => 'failed', 'error' => 'Workspace Calendar module is unavailable.'];
    }

    public function syncCmsTicketToWorkspace(int $cmsTicketId): ?int
    {
        return $this->ticketSync->syncCmsTicketToWorkspace($cmsTicketId);
    }

    public function syncCmsTicketCommentToWorkspace(int $cmsCommentId): ?int
    {
        return $this->ticketSync->syncCmsTicketCommentToWorkspace($cmsCommentId);
    }

    public function syncCmsReturnToWorkspace(int $cmsReturnId): ?int
    {
        return $this->ticketSync->syncCmsReturnToWorkspaceTicket($cmsReturnId);
    }

    public function syncCmsCustomerToWorkspace(int $cmsUserId): ?int
    {
        return $this->repository->syncCmsCustomerToWorkspace($cmsUserId);
    }

    public function projectSingleWorkspaceTicketToCms(int $workspaceTicketId): int
    {
        if ((new TierResidencyPolicy($this->pdo))->isOnDemandTier(AppTier::cms(), $this->pdo)) {
            return 0;
        }

        return $this->ticketSync->projectWorkspaceTicketsAndCommentsToCms(1, $workspaceTicketId);
    }

    /** @return array<string, int> */
    public function reconcileErpMirrorsBatch(int $limit = 100): array
    {
        if ((new TierResidencyPolicy($this->pdo))->isOnDemandTier(AppTier::cms(), $this->pdo)) {
            return [
                'companies_contacts'  => 0,
                'quotes'              => 0,
                'contracts_projects'  => 0,
                'sold_items_digitals' => 0,
                'invoices'            => 0,
                'knowledge_base'      => $this->projector->projectKnowledgeBaseToCms($limit),
                'rma_threads'         => 0,
                'tickets_unsynced'    => $this->ticketSync->reconcileUnsyncedBatch($limit, $this->complaintSync),
                'customer_tickets'    => 0,
            ];
        }

        return [
            'companies_contacts'  => $this->projector->projectWorkspaceCompaniesAndContactsToCms($limit),
            'quotes'              => $this->projector->projectWorkspaceQuotesToCms($limit),
            'contracts_projects'  => $this->projector->projectWorkspaceContractsAndProjectsToCms($limit),
            'sold_items_digitals' => $this->projector->projectSoldItemsAndDigitalsToCms($limit),
            'invoices'            => $this->projector->projectWorkspaceInvoicesToCms($limit),
            'knowledge_base'      => $this->projector->projectKnowledgeBaseToCms($limit),
            'rma_threads'         => $this->projector->projectRmaTicketsAndCommentsToCms($limit),
            'tickets_unsynced'    => $this->ticketSync->reconcileUnsyncedBatch($limit, $this->complaintSync),
            'customer_tickets'    => $this->ticketSync->projectWorkspaceTicketsAndCommentsToCms($limit),
        ];
    }
}
