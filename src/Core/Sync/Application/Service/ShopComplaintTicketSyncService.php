<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\PanelShopTierConnectionPool;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Sync\Infrastructure\Repository\SqlShopComplaintTicketSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Bridges Storefront RMA complaints (`s_mod_complaints_records`) with CRM/Helpdesk Tickets
 * using `#8 settings_parameters` (`RuntimeSettingResolver`) and `#1061 sync_profiles`.
 */
final readonly class ShopComplaintTicketSyncService
{
    private CrmIdentityResolverService $identityResolver;
    private SyncIdentityMapRepositoryInterface $identityMap;
    private SqlShopComplaintTicketSyncRepository $repository;
    private SyncOwnershipResolverService $ownershipResolver;

    public function __construct(
        private PDO $pdo,
        ?CrmIdentityResolverService $identityResolver = null,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
        private ?ShopSyncOutboxService $outboxService = null,
        ?SqlShopComplaintTicketSyncRepository $repository = null,
        ?PanelShopTierConnectionPool $pool = null,
        ?SyncOwnershipResolverService $ownershipResolver = null,
    ) {
        $resolvedPool = $pool ?? PanelShopTierConnectionPool::fromEnvironment($pdo);
        $this->identityMap = $identityMap ?? new SqlSyncIdentityMapRepository($resolvedPool->panel());
        $this->identityResolver = $identityResolver
            ?? new CrmIdentityResolverService($resolvedPool->crm(), null, $this->identityMap);
        $this->repository = $repository ?? new SqlShopComplaintTicketSyncRepository($pdo, $resolvedPool);
        $this->ownershipResolver = $ownershipResolver ?? new SyncOwnershipResolverService($resolvedPool->crm());
    }

    public function syncComplaintByIdToTickets(int $complaintId): ?int
    {
        $payload = $this->repository->fetchShopComplaintPayloadById($complaintId);

        return $payload !== null ? $this->syncComplaintToTickets($payload) : null;
    }

    /** @param array<string, mixed> $complaint */
    public function syncComplaintToTickets(array $complaint): ?int
    {
        $complaintId = (int) ($complaint['complaint_id'] ?? 0);
        $rmaNumber = trim((string) ($complaint['rma_number'] ?? ''));
        $isSuppressed = SyncExecutionContext::isSuppressed('shop_complaints', $complaintId);
        if ($complaintId <= 0 || $rmaNumber === '' || $isSuppressed) {
            return null;
        }
        if (!$this->repository->hasCrmTicketsAndCompaniesTables()) {
            $this->outboxService?->enqueueImmediateSync('shop_complaint', $complaintId, 'create');
            return null;
        }

        $crmTicketId = null;
        SyncExecutionContext::enter('shop_complaints', $complaintId);
        try {
            $crmTicketId = $this->persistCrmTicket($complaintId, $rmaNumber, $complaint);
        } catch (PDOException $e) {
            error_log('[ShopComplaintTicketSyncService] Complaint -> Ticket sync failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave('shop_complaints', $complaintId);
        }

        return $crmTicketId;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function enrichComplaintRowsBatch(array $rows): array
    {
        if ($rows === [] || !$this->repository->hasCrmTicketsTable()) {
            return $rows;
        }
        $ticketNos = [];
        foreach ($rows as $row) {
            $tno = trim((string) ($row['ticket_no'] ?? $row['complaint_number'] ?? $row['rma_number'] ?? ''));
            if ($tno !== '') {
                $ticketNos[$tno] = $tno;
            }
        }
        $ticketsByNo = $ticketNos !== []
            ? $this->repository->fetchTicketsByNumbers(array_values($ticketNos))
            : [];
        $enriched = [];
        foreach ($rows as $row) {
            $tno = trim((string) ($row['ticket_no'] ?? $row['complaint_number'] ?? $row['rma_number'] ?? ''));
            $crmId = !empty($row['crm_ticket_id']) ? (int) $row['crm_ticket_id'] : 0;
            $ticket = ($tno !== '' ? ($ticketsByNo[$tno] ?? null) : null)
                ?? $this->repository->findLinkedCrmTicket($crmId, $tno);
            $enriched[] = $ticket !== null ? $this->applyTicketToRow($row, $ticket) : $row;
        }

        return $enriched;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function enrichComplaintRowFromTickets(array $row): array
    {
        return $this->enrichComplaintRowsBatch([$row])[0] ?? $row;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $ticket
     * @return array<string, mixed>
     */
    private function applyTicketToRow(array $row, array $ticket): array
    {
        $row['crm_ticket_id'] = (int) ($ticket['crm_id'] ?? $ticket['id'] ?? ($row['crm_ticket_id'] ?? 0));
        $row['ticket_no'] = (string) $ticket['ticket_no'];
        $row['status'] = self::mapTicketStatusToComplaintStatus(
            (string) ($ticket['ticket_status'] ?? 'verification'),
            $this->pdo
        );
        if (!empty($ticket['resolution_comment'])) {
            $row['resolution_comment'] = (string) $ticket['resolution_comment'];
            $row['admin_notes'] = (string) $ticket['resolution_comment'];
        }

        return $row;
    }

    public static function mapTicketStatusToComplaintStatus(string $ticketStatus, ?PDO $pdo = null): string
    {
        $map = SqlDeclarativeSyncProfileReader::getPicklistMap(
            'crm',
            'shop',
            'tickets',
            'ticket_status',
            'source_to_target',
            'shop_complaints',
            $pdo
        );
        $clean = strtolower(trim($ticketStatus));

        return (string) ($map[$clean] ?? 'in_verification');
    }

    /** @param array<string, mixed> $complaint */
    private function persistCrmTicket(int $complaintId, string $rmaNumber, array $complaint): ?int
    {
        $existingId = $this->repository->findCrmTicketIdByNumber($rmaNumber);
        if ($existingId !== null) {
            $this->linkShopComplaintToTicket($complaintId, $existingId, $rmaNumber);
            return $existingId;
        }

        $companyId = $this->resolveCrmCompanyId((int) ($complaint['order_id'] ?? 0));
        if ($companyId === null) {
            error_log('[ShopComplaintTicketSyncService] Unable to resolve CRM company for complaint #' . $complaintId);
            $this->outboxService?->enqueueImmediateSync('shop_complaint', $complaintId, 'create');
            return null;
        }

        [$first, $last] = $this->splitContactPerson((string) ($complaint['contact_person'] ?? 'Customer'));
        $contactId = $this->identityResolver->resolveOrCreateContact(
            $first,
            $last,
            (string) ($complaint['contact_email'] ?? ''),
            isset($complaint['contact_phone']) ? (string) $complaint['contact_phone'] : null,
            $companyId
        );
        $resolvedOwn = $this->ownershipResolver->resolveTargetOwnership(
            'shop',
            'crm',
            'shop_complaints',
            'tickets',
            [
                'first_name' => $first,
                'last_name'  => $last,
                'email'      => (string) ($complaint['contact_email'] ?? ''),
            ],
            ['company_id' => $companyId, 'contact_id' => $contactId]
        );
        $ownerId = $resolvedOwn['owner'] > 0
            ? $resolvedOwn['owner']
            : $this->identityResolver->resolveDefaultOwnerId();
        $orderNo = trim((string) ($complaint['order_number'] ?? ('#' . (int) ($complaint['order_id'] ?? 0))));
        $subject = mb_substr(sprintf('[RMA %s] Order %s', $rmaNumber, $orderNo), 0, 255);
        $description = $this->formatTicketDescription($complaint, $orderNo);
        $defaults = $this->resolveComplaintTicketDefaults();

        $ticketId = $this->repository->insertCrmComplaintTicket([
            ':tno'   => $rmaNumber,
            ':subj'  => $subject,
            ':type'  => $defaults['ticket_type'],
            ':stat'  => $defaults['ticket_status'],
            ':cat'   => $defaults['category'],
            ':prio'  => $defaults['priority'],
            ':cmp'   => $companyId,
            ':chan'  => $defaults['channel'],
            ':descr' => $description,
            ':cby'   => $ownerId,
            ':own'   => $ownerId,
        ]);
        if ($ticketId > 0) {
            $this->repository->attachRequesterContact($ticketId, $contactId);
            if ($this->repository->hasHelpdeskTicketsTable()) {
                $this->repository->linkHelpdeskTicketIdOnComplaint($complaintId, $rmaNumber);
            }
            $this->linkShopComplaintToTicket($complaintId, $ticketId, $rmaNumber);
        }

        return $ticketId > 0 ? $ticketId : null;
    }

    /**
     * @return array{ticket_type: string, ticket_status: string, category: string, priority: string, channel: string}
     */
    private function resolveComplaintTicketDefaults(): array
    {
        $meta = SqlDeclarativeSyncProfileReader::getModuleMetadata(
            'crm',
            'shop',
            'tickets',
            'shop_complaints',
            $this->pdo
        );

        return [
            'ticket_type'   => RuntimeSettingResolver::getString(
                'sync.complaint_ticket_type',
                $this->pdo,
                AppTier::panel()->prefix(),
                (string) ($meta['default_ticket_type'] ?? 'complaint')
            ),
            'ticket_status' => RuntimeSettingResolver::getString(
                'sync.complaint_ticket_status',
                $this->pdo,
                AppTier::panel()->prefix(),
                (string) ($meta['default_ticket_status'] ?? 'verification')
            ),
            'category'      => RuntimeSettingResolver::getString(
                'sync.complaint_ticket_category',
                $this->pdo,
                AppTier::panel()->prefix(),
                (string) ($meta['default_category'] ?? 'hardware')
            ),
            'priority'      => RuntimeSettingResolver::getString(
                'sync.complaint_ticket_priority',
                $this->pdo,
                AppTier::panel()->prefix(),
                (string) ($meta['default_priority'] ?? 'p3_medium')
            ),
            'channel'       => RuntimeSettingResolver::getString(
                'sync.complaint_ticket_channel',
                $this->pdo,
                AppTier::panel()->prefix(),
                (string) ($meta['default_channel'] ?? 'portal')
            ),
        ];
    }

    private function resolveCrmCompanyId(int $orderId): ?int
    {
        $cmp = $this->repository->findShopOrderCompanyRow($orderId);
        if ($cmp !== null) {
            $direct = !empty($cmp['crm_company_id']) ? (int) $cmp['crm_company_id'] : null;
            return $direct ?? $this->identityResolver->resolveOrCreateCompany(
                (string) ($cmp['cmp_name'] ?? ''),
                (string) ($cmp['vat_id'] ?? ''),
                [],
                (int) $cmp['id']
            );
        }

        $b2cName = RuntimeSettingResolver::getString(
            'sync.shop_b2c_company_name',
            $this->pdo,
            AppTier::panel()->prefix(),
            'B2C Storefront Customers'
        );

        return $this->identityResolver->resolveOrCreateCompany($b2cName, '', []);
    }

    private function linkShopComplaintToTicket(int $complaintId, int $ticketId, string $ticketNo): void
    {
        $this->repository->linkCrmTicketOnComplaint($complaintId, $ticketId, $ticketNo);
        if ($this->repository->hasSyncIdentityMapTable()) {
            $profileId = SqlDeclarativeSyncProfileReader::findProfileIdForModulePair(
                'crm',
                'shop',
                'tickets',
                'shop_complaints',
                $this->pdo
            );
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                $profileId,
                'shop',
                'shop_complaints',
                $complaintId,
                'crm',
                'tickets',
                $ticketId
            ));
        }
    }

    /** @param array<string, mixed> $complaint */
    private function formatTicketDescription(array $complaint, string $orderNo): string
    {
        $lines = [
            'Storefront RMA: ' . (string) ($complaint['rma_number'] ?? ''),
            'Order: ' . $orderNo,
            'Preferred resolution: ' . (string) ($complaint['preferred_solution'] ?? 'repair'),
        ];
        foreach ((is_array($complaint['items'] ?? null) ? $complaint['items'] : []) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $sn = !empty($it['serial_number']) ? ' [SN: ' . $it['serial_number'] . ']' : '';
            $nm = (string) ($it['product_name'] ?? ('#' . (int) ($it['order_item_id'] ?? 0)));
            $qty = max(1, (int) ($it['quantity'] ?? 1));
            $lines[] = sprintf('- Item: %s (%s) x%d%s', $nm, (string) ($it['sku'] ?? '-'), $qty, $sn);
        }
        $lines[] = '';
        $lines[] = 'Defect description:';
        $lines[] = trim((string) ($complaint['defect_description'] ?? ''));

        return implode("\n", $lines);
    }

    /** @return array{0: string, 1: string} */
    private function splitContactPerson(string $person): array
    {
        $parts = preg_split('/\s+/', trim($person), 2) ?: [];
        $first = trim((string) ($parts[0] ?? 'Customer')) ?: 'Customer';
        $last = trim((string) ($parts[1] ?? 'Storefront')) ?: 'Storefront';

        return [$first, $last];
    }
}
