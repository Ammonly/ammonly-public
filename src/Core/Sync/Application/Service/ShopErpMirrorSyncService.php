<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Repository\PanelShopTierConnectionPool;
use App\Core\Sync\Infrastructure\Repository\SqlShopErpMirrorReadProjector;
use App\Core\Sync\Infrastructure\Repository\SqlShopErpMirrorSyncRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Coordinates cross-tier synchronization between Shop `s_*` ERP/Helpdesk mirrors and CRM/Helpdesk
 * (`#66 Quotes`, `#50/#2050 Tickets`, `#85/#2085 Comments`, `#84 Calendar`, `#51 Contracts`,
 * `#75 Projects`, `#92 SoldItems`, `#99 Digitals`, `#101 KnowledgeBase`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class ShopErpMirrorSyncService
{
    private SqlShopErpMirrorSyncRepository $repository;
    private SqlShopErpMirrorReadProjector $projector;
    private ShopComplaintTicketSyncService $complaintSync;
    private ShopCustomerTicketCrmSyncService $ticketSync;

    public function __construct(
        private PDO $pdo,
        ?SqlShopErpMirrorSyncRepository $repository = null,
        ?SqlShopErpMirrorReadProjector $projector = null,
        ?ShopComplaintTicketSyncService $complaintSync = null,
        ?PanelShopTierConnectionPool $pool = null,
        ?ShopCustomerTicketCrmSyncService $ticketSync = null
    ) {
        $resolvedPool = $pool ?? PanelShopTierConnectionPool::fromEnvironment($pdo);
        $this->repository = $repository ?? new SqlShopErpMirrorSyncRepository($pdo, $resolvedPool);
        $this->projector = $projector ?? new SqlShopErpMirrorReadProjector($this->repository);
        $this->complaintSync = $complaintSync
            ?? new ShopComplaintTicketSyncService($pdo, null, null, null, null, $resolvedPool);
        $this->ticketSync = $ticketSync
            ?? new ShopCustomerTicketCrmSyncService($pdo, null, null, null, null, null, $resolvedPool);
    }

    public static function createFromPdo(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function syncShopComplaintToTickets(int $shopComplaintId): ?int
    {
        return $this->complaintSync->syncComplaintByIdToTickets($shopComplaintId);
    }

    public function syncShopComplaintCommentToTickets(int $shopCommentId): ?int
    {
        $row = $this->repository->findShopComplaintCommentWithParent($shopCommentId);
        if ($row === null) {
            return null;
        }
        if (!empty($row['is_synced']) && !empty($row['crm_comment_id'])) {
            return (int) $row['crm_comment_id'];
        }
        $crmTicketId = (int) ($row['crm_ticket_id'] ?? 0);
        if ($crmTicketId <= 0) {
            $crmTicketId = (int) ($this->complaintSync->syncComplaintByIdToTickets((int) $row['complaint_id']) ?? 0);
        }
        $commentId = $crmTicketId > 0
            ? $this->repository->persistTicketCommentAcrossTiers(
                $shopCommentId,
                $crmTicketId,
                (int) ($row['helpdesk_ticket_id'] ?? 0),
                (string) $row['content'],
                (string) ($row['author_display_name'] ?? 'Customer')
            )
            : 0;

        return $commentId > 0 ? $commentId : null;
    }

    public function syncShopQuoteToCrm(int $shopQuoteId): ?int
    {
        $row = $this->repository->findShopQuoteById($shopQuoteId);
        if ($row === null) {
            return null;
        }
        $crmCompanyId = !empty($row['crm_company_id']) ? (int) $row['crm_company_id'] : null;
        $crmId = $this->repository->upsertCrmQuoteFromShop($row, $crmCompanyId);
        if ($crmId > 0) {
            $this->repository->linkShopQuoteToCrm($shopQuoteId, $crmId);
        }

        return $crmId > 0 ? $crmId : null;
    }

    /** @return array{status: string, target_record_id?: int, error?: string} */
    public function syncShopAppointmentToCrm(int $shopAppointmentId): array
    {
        $appt = $this->repository->findShopAppointmentById($shopAppointmentId);
        if ($appt === null) {
            return ['status' => 'failed', 'error' => 'Shop appointment record not found.'];
        }
        $crmCompanyId = !empty($appt['crm_company_id']) ? (int) $appt['crm_company_id'] : null;
        $reservation = $this->repository->reserveCrmCalendarEventAtomic($appt, $crmCompanyId);
        if ($reservation['status'] === 'conflict') {
            $this->repository->updateShopAppointmentSyncState($shopAppointmentId, null, 'cancelled');
            return ['status' => 'conflict', 'error' => 'Selected time slot is already reserved in CRM Calendar.'];
        }
        $crmEventId = (int) ($reservation['event_id'] ?? 0);
        $reserved = $reservation['status'] === 'reserved' && $crmEventId > 0;
        if ($reserved) {
            $this->repository->updateShopAppointmentSyncState(
                $shopAppointmentId,
                $crmEventId,
                (string) ($appt['status'] ?? 'planned')
            );
        }

        return $reserved
            ? ['status' => 'success', 'target_record_id' => $crmEventId]
            : ['status' => 'failed', 'error' => 'CRM Calendar module is unavailable.'];
    }

    public function syncShopTicketToCrm(int $shopTicketId): ?int
    {
        return $this->ticketSync->syncShopTicketToCrm($shopTicketId);
    }

    public function syncShopTicketCommentToCrm(int $shopCommentId): ?int
    {
        return $this->ticketSync->syncShopTicketCommentToCrm($shopCommentId);
    }

    public function syncShopReturnToCrm(int $shopReturnId): ?int
    {
        return $this->ticketSync->syncShopReturnToCrmTicket($shopReturnId);
    }

    public function syncShopCustomerToCrm(int $shopUserId): ?int
    {
        return $this->repository->syncShopCustomerToCrm($shopUserId);
    }

    public function projectSingleCrmTicketToShop(int $crmTicketId): int
    {
        if ((new TierResidencyPolicy($this->pdo))->isOnDemandTier(AppTier::shop(), $this->pdo)) {
            return 0;
        }

        return $this->ticketSync->projectCrmTicketsAndCommentsToShop(1, $crmTicketId);
    }

    /** @return array<string, int> */
    public function reconcileErpMirrorsBatch(int $limit = 100): array
    {
        if ((new TierResidencyPolicy($this->pdo))->isOnDemandTier(AppTier::shop(), $this->pdo)) {
            return [
                'companies_contacts'  => 0,
                'quotes'              => 0,
                'contracts_projects'  => 0,
                'sold_items_digitals' => 0,
                'invoices'            => 0,
                'knowledge_base'      => $this->projector->projectKnowledgeBaseToShop($limit),
                'rma_threads'         => 0,
                'tickets_unsynced'    => $this->ticketSync->reconcileUnsyncedBatch($limit, $this->complaintSync),
                'customer_tickets'    => 0,
            ];
        }

        return [
            'companies_contacts'  => $this->projector->projectCrmCompaniesAndContactsToShop($limit),
            'quotes'              => $this->projector->projectCrmQuotesToShop($limit),
            'contracts_projects'  => $this->projector->projectCrmContractsAndProjectsToShop($limit),
            'sold_items_digitals' => $this->projector->projectSoldItemsAndDigitalsToShop($limit),
            'invoices'            => $this->projector->projectCrmInvoicesToShop($limit),
            'knowledge_base'      => $this->projector->projectKnowledgeBaseToShop($limit),
            'rma_threads'         => $this->projector->projectRmaTicketsAndCommentsToShop($limit),
            'tickets_unsynced'    => $this->ticketSync->reconcileUnsyncedBatch($limit, $this->complaintSync),
            'customer_tickets'    => $this->ticketSync->projectCrmTicketsAndCommentsToShop($limit),
        ];
    }
}
