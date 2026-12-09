<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\ShopCustomerTicketPayloadFormatter;
use App\Core\Sync\Infrastructure\Repository\PanelShopTierConnectionPool;
use App\Core\Sync\Infrastructure\Repository\SqlShopCustomerTicketProjector;
use App\Core\Sync\Infrastructure\Repository\SqlShopCustomerTicketSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Orchestrates bidirectional synchronization of unified Storefront customer tickets,
 * product returns (`category = 'return'`), RMA complaints (`category = 'complaint'`),
 * and public conversation comments between Tier 4 (`s_`) and Tier 3 (`c_`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class ShopCustomerTicketCrmSyncService
{
    private const int SHOP_SYNC_PROFILE_ID = 2;

    private SqlShopCustomerTicketSyncRepository $repository;
    private SqlShopCustomerTicketProjector $projector;
    private CrmIdentityResolverService $identityResolver;
    private SyncIdentityMapRepositoryInterface $identityMap;
    private SyncOwnershipResolverService $ownershipResolver;
    private ShopCustomerTicketPayloadFormatter $payloadFormatter;

    public function __construct(
        private PDO $pdo,
        ?SqlShopCustomerTicketSyncRepository $repository = null,
        ?SqlShopCustomerTicketProjector $projector = null,
        ?CrmIdentityResolverService $identityResolver = null,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
        ?SyncOwnershipResolverService $ownershipResolver = null,
        ?PanelShopTierConnectionPool $pool = null
    ) {
        $resolvedPool = $pool ?? PanelShopTierConnectionPool::fromEnvironment($pdo);
        $this->repository = $repository ?? new SqlShopCustomerTicketSyncRepository($pdo, $resolvedPool);
        $this->projector = $projector ?? new SqlShopCustomerTicketProjector($this->repository);
        $this->identityMap = $identityMap ?? new SqlSyncIdentityMapRepository($resolvedPool->panel());
        $this->identityResolver = $identityResolver
            ?? new CrmIdentityResolverService($resolvedPool->crm(), null, $this->identityMap);
        $this->ownershipResolver = $ownershipResolver ?? new SyncOwnershipResolverService($resolvedPool->crm());
        $this->payloadFormatter = new ShopCustomerTicketPayloadFormatter();
    }

    public static function createFromPdo(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function syncShopTicketToCrm(int $shopTicketId): ?int
    {
        if (
            $shopTicketId <= 0
            || SyncExecutionContext::isSuppressed('shop_tickets', $shopTicketId)
            || !$this->repository->hasTicketSyncTables()
        ) {
            return null;
        }
        $ticket = $this->repository->findShopTicketById($shopTicketId);
        if ($ticket === null) {
            return null;
        }

        $crmTicketId = null;
        SyncExecutionContext::enter('shop_tickets', $shopTicketId);
        try {
            $crmTicketId = $this->persistShopTicketInCrm($shopTicketId, $ticket);
        } catch (PDOException $e) {
            error_log('[ShopCustomerTicketCrmSyncService] Ticket sync failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave('shop_tickets', $shopTicketId);
        }

        return $crmTicketId;
    }

    public function syncShopTicketCommentToCrm(int $shopCommentId): ?int
    {
        $row = ($shopCommentId > 0 && $this->repository->hasTable(AppTier::crm()->moduleTable('comments')))
            ? $this->repository->findShopTicketCommentWithParent($shopCommentId)
            : null;
        if ($row === null) {
            return null;
        }
        if (!empty($row['is_synced']) && !empty($row['crm_comment_id'])) {
            return (int) $row['crm_comment_id'];
        }
        $crmTicketId = (int) ($row['crm_ticket_id'] ?? 0);
        if ($crmTicketId <= 0) {
            $crmTicketId = (int) ($this->syncShopTicketToCrm((int) $row['ticket_id']) ?? 0);
        }

        return $crmTicketId > 0 ? $this->persistSyncedTicketComment($shopCommentId, $crmTicketId, $row) : null;
    }

    /** @param array<string, mixed> $row */
    private function persistSyncedTicketComment(int $shopCommentId, int $crmTicketId, array $row): ?int
    {
        [$first, $last] = $this->payloadFormatter->splitFullName((string) ($row['requester_name'] ?? 'Customer'));
        $crmCompId = $this->resolveCrmCompanyId(
            null,
            !empty($row['crm_company_id']) ? (int) $row['crm_company_id'] : null,
            null
        );
        $contactId = $this->identityResolver->resolveOrCreateContact(
            $first,
            $last,
            (string) ($row['requester_email'] ?? ''),
            null,
            $crmCompId
        );
        $syncedId = null;
        SyncExecutionContext::enter('comments', $shopCommentId);
        try {
            $crmCommentId = $this->repository->insertCrmCustomerCommentAndWakeTicket([
                'crm_ticket_id'       => $crmTicketId,
                'content'             => (string) $row['content'],
                'company_id'          => $crmCompId,
                'contact_id'          => $contactId,
                'author_display_name' => (string) ($row['author_display_name'] ?? 'Customer'),
                'owner'               => $this->identityResolver->resolveDefaultOwnerId(),
            ]);
            if ($crmCommentId > 0) {
                $this->repository->markShopCommentSynced($shopCommentId, $crmCommentId);
                $syncedId = $crmCommentId;
            }
        } catch (PDOException $e) {
            error_log('[ShopCustomerTicketCrmSyncService] Comment sync failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave('comments', $shopCommentId);
        }

        return $syncedId;
    }

    public function syncShopReturnToCrmTicket(int $returnId): ?int
    {
        $ret = ($returnId > 0 && $this->repository->hasTicketSyncTables())
            ? $this->repository->findShopReturnWithOrder($returnId)
            : null;
        if ($ret === null) {
            return null;
        }
        if (!empty($ret['crm_ticket_id'])) {
            return (int) $ret['crm_ticket_id'];
        }
        $crmCompId = $this->resolveCrmCompanyId(
            !empty($ret['company_id']) ? (int) $ret['company_id'] : null,
            null,
            (int) ($ret['order_id'] ?? 0)
        );

        return $crmCompId !== null ? $this->persistShopReturnTicket($returnId, $crmCompId, $ret) : null;
    }

    /** @param array<string, mixed> $ret */
    private function persistShopReturnTicket(int $returnId, int $crmCompId, array $ret): ?int
    {
        $returnNo = (string) ($ret['return_number'] ?? ('RET-' . $returnId));
        $orderNo = (string) ($ret['order_number'] ?? ('#' . (int) ($ret['order_id'] ?? 0)));
        $email = (string) ($ret['customer_email'] ?? $ret['guest_email'] ?? '');
        $contactId = $email !== ''
            ? $this->identityResolver->resolveOrCreateContact('Customer', 'Return', $email, null, $crmCompId)
            : null;
        $ownerId = $this->identityResolver->resolveDefaultOwnerId();
        [$allowed, $existing] = $this->resolveAuthoritativeCrmTicketId(
            0, $returnNo, $crmCompId, null, 'shop_returns', $returnId
        );
        if (!$allowed) {
            return null;
        }
        $payload = $this->payloadFormatter->buildReturnTicketPayload($ret, $returnNo, $orderNo, $crmCompId, $ownerId);

        SyncExecutionContext::enter('tickets', $existing ?? $returnId);
        try {
            $crmTicketId = $this->repository->upsertCrmTicket($payload, $existing);
            if ($crmTicketId > 0) {
                $this->repository->attachCrmRequesterContact($crmTicketId, $contactId);
                $this->repository->linkShopReturnToCrmTicket($returnId, $crmTicketId, $returnNo);
                $this->recordIdentityMappingSafe($returnId, $crmTicketId, 'shop_returns');
            }
            return $crmTicketId > 0 ? $crmTicketId : null;
        } finally {
            SyncExecutionContext::leave('tickets', $existing ?? $returnId);
        }
    }

    public function projectCrmTicketsAndCommentsToShop(int $limit = 100, ?int $singleCrmTicketId = null): int
    {
        return $this->projector->projectCrmTicketsAndCommentsToShop($limit, $singleCrmTicketId);
    }

    public function reconcileUnsyncedBatch(int $limit = 50, ?ShopComplaintTicketSyncService $complaintSync = null): int
    {
        $batch = $this->repository->fetchUnsyncedIdsBatch($limit);
        $count = 0;
        foreach ($batch['tickets'] as $tid) {
            $count += $this->syncShopTicketToCrm($tid) !== null ? 1 : 0;
        }
        foreach ($batch['comments'] as $cid) {
            $count += $this->syncShopTicketCommentToCrm($cid) !== null ? 1 : 0;
        }
        foreach ($batch['returns'] as $rid) {
            $count += $this->syncShopReturnToCrmTicket($rid) !== null ? 1 : 0;
        }
        foreach ($complaintSync !== null ? $batch['complaints'] : [] as $cmpId) {
            $count += $complaintSync->syncComplaintByIdToTickets($cmpId) !== null ? 1 : 0;
        }

        return $count;
    }

    /** @param array<string, mixed> $ticket */
    private function persistShopTicketInCrm(int $shopTicketId, array $ticket): ?int
    {
        $ticketNo = trim((string) ($ticket['ticket_no'] ?? ''));
        $shopCompId = !empty($ticket['company_id']) ? (int) $ticket['company_id'] : null;
        $rawCrmCompId = !empty($ticket['crm_company_id']) ? (int) $ticket['crm_company_id'] : null;
        $orderId = !empty($ticket['order_id']) ? (int) $ticket['order_id'] : null;
        $crmCompId = $ticketNo !== '' ? $this->resolveCrmCompanyId($shopCompId, $rawCrmCompId, $orderId) : null;
        if ($crmCompId === null) {
            return null;
        }
        $claimedCrmId = !empty($ticket['crm_ticket_id']) ? (int) $ticket['crm_ticket_id'] : null;
        [$allowed, $existingCrmId] = $this->resolveAuthoritativeCrmTicketId(
            $shopTicketId, $ticketNo, $crmCompId, $claimedCrmId, 'shop_tickets', $shopTicketId
        );
        if (!$allowed) {
            error_log(sprintf(
                '[ShopCustomerTicketCrmSyncService] Blocked Shop->CRM ticket retargeting (shop_ticket_id=%d, no=%s).',
                $shopTicketId,
                $ticketNo
            ));
            return null;
        }

        [$first, $last] = $this->payloadFormatter->splitFullName((string) ($ticket['requester_name'] ?? 'Customer'));
        $email = (string) ($ticket['requester_email'] ?? '');
        $phone = !empty($ticket['requester_phone']) ? (string) $ticket['requester_phone'] : null;
        $contactId = $email !== ''
            ? $this->identityResolver->resolveOrCreateContact($first, $last, $email, $phone, $crmCompId)
            : null;
        $resolvedOwn = $this->ownershipResolver->resolveTargetOwnership(
            'shop', 'crm', 'shop_tickets', 'tickets',
            ['first_name' => $first, 'last_name' => $last, 'email' => $email],
            ['company_id' => $crmCompId, 'contact_id' => $contactId]
        );
        $ownerId = $resolvedOwn['owner'] > 0 ? $resolvedOwn['owner'] : $this->identityResolver->resolveDefaultOwnerId();
        $payload = $this->payloadFormatter->buildTicketPayload($ticket, $ticketNo, $crmCompId, $ownerId);
        $payload['shop_ticket_id'] = $shopTicketId;

        SyncExecutionContext::enter('tickets', $existingCrmId ?? $shopTicketId);
        try {
            $crmId = $this->repository->upsertCrmTicket($payload, $existingCrmId);
        } finally {
            SyncExecutionContext::leave('tickets', $existingCrmId ?? $shopTicketId);
        }
        if ($crmId > 0) {
            $this->repository->attachCrmRequesterContact($crmId, $contactId);
            $this->repository->markShopTicketSynced($shopTicketId, $crmId, $crmCompId);
            $this->recordIdentityMappingSafe($shopTicketId, $crmId);
        }

        return $crmId > 0 ? $crmId : null;
    }

    private function resolveCrmCompanyId(?int $shopCompId, ?int $crmCompId, ?int $orderId): ?int
    {
        if ($crmCompId !== null && $crmCompId > 0) {
            return $crmCompId;
        }
        $cmpRow = $this->repository->findShopCompanyRow($shopCompId, $orderId);
        if ($cmpRow !== null) {
            return !empty($cmpRow['crm_company_id'])
                ? (int) $cmpRow['crm_company_id']
                : $this->identityResolver->resolveOrCreateCompany(
                    (string) ($cmpRow['company_name'] ?? ''),
                    (string) ($cmpRow['vat_id'] ?? ''),
                    [],
                    (int) $cmpRow['id']
                );
        }
        $b2c = RuntimeSettingResolver::getString(
            'sync.shop_b2c_company_name', $this->pdo, AppTier::panel()->prefix(), 'B2C Storefront Customers'
        );

        return $this->identityResolver->resolveOrCreateCompany($b2c, '', []);
    }

    /** @return array{0: bool, 1: ?int} */
    private function resolveAuthoritativeCrmTicketId(
        int $shopTicketId,
        string $ticketNo,
        int $crmCompId,
        ?int $claimedCrmId,
        string $sourceModule,
        int $sourceId,
    ): array {
        $mapped = $this->identityMap->resolveTargetId('shop', $sourceModule, $sourceId, 'crm', 'tickets')
            ?? ($shopTicketId > 0 ? $this->repository->findCrmTicketIdByShopTicketId($shopTicketId) : null);
        if ($mapped !== null) {
            $ok = ($claimedCrmId === null || $claimedCrmId === $mapped)
                && $this->repository->isCrmTicketOwnedByShopSource($mapped, $shopTicketId, $ticketNo, $crmCompId, true);

            return $ok ? [true, $mapped] : [false, null];
        }
        $cand = $claimedCrmId ?? $this->repository->findCrmTicketIdByNumber($ticketNo);
        if ($cand === null) {
            return [true, null];
        }
        $otherSource = $this->identityMap->resolveTargetId('crm', 'tickets', $cand, 'shop', $sourceModule);
        $owned = ($otherSource === null || $otherSource === $sourceId)
            && $this->repository->isCrmTicketOwnedByShopSource($cand, $shopTicketId, $ticketNo, $crmCompId, false);

        return $owned ? [true, $cand] : [false, null];
    }

    private function recordIdentityMappingSafe(
        int $shopId, int $crmId, string $sourceModule = 'shop_tickets'
    ): void {
        try {
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                profileId: self::SHOP_SYNC_PROFILE_ID,
                sourceTier: 'shop',
                sourceModule: $sourceModule,
                sourceRecordId: $shopId,
                targetTier: 'crm',
                targetModule: 'tickets',
                targetRecordId: $crmId
            ));
        } catch (PDOException $e) {
            error_log('[ShopCustomerTicketCrmSyncService] Identity map notice: ' . $e->getMessage());
        }
    }
}
