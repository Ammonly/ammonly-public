<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\CmsCustomerTicketPayloadFormatter;
use App\Core\Sync\Infrastructure\Repository\SqlCmsCustomerTicketProjector;
use App\Core\Sync\Infrastructure\Repository\SqlCmsCustomerTicketSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Orchestrates bidirectional synchronization of unified CMS customer tickets,
 * product returns (`category = 'return'`), RMA complaints (`category = 'complaint'`),
 * and public conversation comments between `cms` (`t3_`) and `workspace` (`t2_`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class CmsCustomerTicketWorkspaceSyncService
{
    private const int CMS_SYNC_PROFILE_ID = 2;

    private SqlCmsCustomerTicketSyncRepository $repository;
    private SqlCmsCustomerTicketProjector $projector;
    private WorkspaceIdentityResolverService $identityResolver;
    private SyncIdentityMapRepositoryInterface $identityMap;
    private SyncOwnershipResolverService $ownershipResolver;
    private CmsCustomerTicketPayloadFormatter $payloadFormatter;

    public function __construct(
        private PDO $pdo,
        ?SqlCmsCustomerTicketSyncRepository $repository = null,
        ?SqlCmsCustomerTicketProjector $projector = null,
        ?WorkspaceIdentityResolverService $identityResolver = null,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
        ?SyncOwnershipResolverService $ownershipResolver = null
    ) {
        $this->identityMap = $identityMap ?? new SqlSyncIdentityMapRepository($pdo);
        $this->repository = $repository ?? new SqlCmsCustomerTicketSyncRepository($pdo, $this->identityMap);
        $this->projector = $projector ?? new SqlCmsCustomerTicketProjector($this->repository);
        $this->identityResolver = $identityResolver
            ?? new WorkspaceIdentityResolverService($pdo, null, $this->identityMap);
        $this->ownershipResolver = $ownershipResolver ?? new SyncOwnershipResolverService($pdo);
        $this->payloadFormatter = new CmsCustomerTicketPayloadFormatter();
    }

    public static function createFromPdo(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function syncCmsTicketToWorkspace(int $cmsTicketId): ?int
    {
        if (
            $cmsTicketId <= 0
            || SyncExecutionContext::isSuppressed('cms_tickets', $cmsTicketId)
            || !$this->repository->hasTicketSyncTables()
        ) {
            return null;
        }
        $ticket = $this->repository->findCmsTicketById($cmsTicketId);
        if ($ticket === null) {
            return null;
        }

        $workspaceTicketId = null;
        SyncExecutionContext::enter('cms_tickets', $cmsTicketId);
        try {
            $workspaceTicketId = $this->persistCmsTicketInWorkspace($cmsTicketId, $ticket);
        } catch (PDOException $e) {
            error_log('[CmsCustomerTicketWorkspaceSyncService] Ticket sync failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave('cms_tickets', $cmsTicketId);
        }

        return $workspaceTicketId;
    }

    public function syncCmsTicketCommentToWorkspace(int $cmsCommentId): ?int
    {
        $row = ($cmsCommentId > 0 && $this->repository->hasTable(AppTier::workspace()->moduleTable('comments')))
            ? $this->repository->findCmsTicketCommentWithParent($cmsCommentId)
            : null;
        if ($row === null) {
            return null;
        }
        $existingMappedComment = $this->resolveMappedTargetId('cms_ticket_comments', $cmsCommentId, 'comments');
        if (!empty($row['is_synced']) && $existingMappedComment !== null) {
            return $existingMappedComment;
        }
        $parentCmsTicketId = (int) ($row['ticket_id'] ?? 0);
        $wsTicketId = ($parentCmsTicketId > 0
            ? $this->resolveMappedTargetId('cms_tickets', $parentCmsTicketId, 'tickets')
            : null) ?? 0;
        if ($wsTicketId <= 0 && !empty($row['ticket_no'])) {
            $wsTicketId = (int) ($this->repository->findWorkspaceTicketIdByNumber((string) $row['ticket_no']) ?? 0);
        }
        if ($wsTicketId <= 0 && $parentCmsTicketId > 0) {
            $wsTicketId = (int) ($this->syncCmsTicketToWorkspace($parentCmsTicketId) ?? 0);
        }

        return $wsTicketId > 0 ? $this->persistSyncedTicketComment($cmsCommentId, $wsTicketId, $row) : null;
    }

    /** @param array<string, mixed> $row */
    private function persistSyncedTicketComment(int $cmsCommentId, int $wsTicketId, array $row): ?int
    {
        [$first, $last] = $this->payloadFormatter->splitFullName((string) ($row['requester_name'] ?? 'Customer'));
        $cmsCompId = !empty($row['company_id']) ? (int) $row['company_id'] : null;
        $orderId = !empty($row['order_id']) ? (int) $row['order_id'] : null;
        $wsCompId = $this->resolveWorkspaceCompanyId($cmsCompId, $orderId);
        $contactId = $this->identityResolver->resolveOrCreateContact(
            $first,
            $last,
            (string) ($row['requester_email'] ?? ''),
            null,
            $wsCompId
        );
        $syncedId = null;
        SyncExecutionContext::enter('comments', $cmsCommentId);
        try {
            $wsCommentId = $this->repository->insertWorkspaceCustomerCommentAndWakeTicket([
                'workspace_ticket_id' => $wsTicketId,
                'content'             => (string) $row['content'],
                'company_id'          => $wsCompId,
                'contact_id'          => $contactId,
                'author_display_name' => (string) ($row['author_display_name'] ?? 'Customer'),
                'owner'               => $this->identityResolver->resolveDefaultOwnerId(),
            ]);
            if ($wsCommentId > 0) {
                $this->repository->markCmsCommentSynced($cmsCommentId);
                $this->recordIdentityMappingSafe($cmsCommentId, $wsCommentId, 'cms_ticket_comments', 'comments');
                $syncedId = $wsCommentId;
            }
        } catch (PDOException $e) {
            error_log('[CmsCustomerTicketWorkspaceSyncService] Comment sync failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave('comments', $cmsCommentId);
        }

        return $syncedId;
    }

    public function syncCmsReturnToWorkspaceTicket(int $returnId): ?int
    {
        $ret = ($returnId > 0 && $this->repository->hasTicketSyncTables())
            ? $this->repository->findCmsReturnWithOrder($returnId)
            : null;
        if ($ret === null) {
            return null;
        }
        $existingMapped = $this->resolveMappedTargetId('cms_returns', $returnId, 'tickets');
        if ($existingMapped !== null) {
            return $existingMapped;
        }
        $wsCompId = $this->resolveWorkspaceCompanyId(
            !empty($ret['company_id']) ? (int) $ret['company_id'] : null,
            (int) ($ret['order_id'] ?? 0)
        );

        return $wsCompId !== null ? $this->persistCmsReturnTicket($returnId, $wsCompId, $ret) : null;
    }

    /** @param array<string, mixed> $ret */
    private function persistCmsReturnTicket(int $returnId, int $wsCompId, array $ret): ?int
    {
        $returnNo = (string) ($ret['return_number'] ?? ('RET-' . $returnId));
        $orderNo = (string) ($ret['order_number'] ?? ('#' . (int) ($ret['order_id'] ?? 0)));
        $email = (string) ($ret['customer_email'] ?? $ret['guest_email'] ?? '');
        $contactId = $email !== ''
            ? $this->identityResolver->resolveOrCreateContact('Customer', 'Return', $email, null, $wsCompId)
            : null;
        $ownerId = $this->identityResolver->resolveDefaultOwnerId();
        [$allowed, $existing] = $this->resolveAuthoritativeWorkspaceTicketId(
            0, $returnNo, $wsCompId, 'cms_returns', $returnId
        );
        if (!$allowed) {
            return null;
        }
        $payload = $this->payloadFormatter->buildReturnTicketPayload($ret, $returnNo, $orderNo, $wsCompId, $ownerId);

        SyncExecutionContext::enter('tickets', $existing ?? $returnId);
        try {
            $wsTicketId = $this->repository->upsertWorkspaceTicket($payload, $existing);
            if ($wsTicketId > 0) {
                $this->repository->attachWorkspaceRequesterContact($wsTicketId, $contactId);
                $this->repository->linkCmsReturnToWorkspaceTicket($returnId, $returnNo);
                $this->recordIdentityMappingSafe($returnId, $wsTicketId, 'cms_returns');
            }

            return $wsTicketId > 0 ? $wsTicketId : null;
        } finally {
            SyncExecutionContext::leave('tickets', $existing ?? $returnId);
        }
    }

    public function projectWorkspaceTicketsAndCommentsToCms(int $limit = 25, ?int $onlyTicketId = null): int
    {
        return $this->projector->projectWorkspaceTicketsAndCommentsToCms($limit, $onlyTicketId);
    }

    public function reconcileUnsyncedBatch(int $limit = 50, ?CmsComplaintTicketSyncService $complaintSync = null): int
    {
        $batch = $this->repository->fetchUnsyncedIdsBatch($limit);
        $count = 0;
        foreach ($batch['tickets'] as $tid) {
            $count += $this->syncCmsTicketToWorkspace($tid) !== null ? 1 : 0;
        }
        foreach ($batch['comments'] as $cid) {
            $count += $this->syncCmsTicketCommentToWorkspace($cid) !== null ? 1 : 0;
        }
        foreach ($batch['returns'] as $rid) {
            $count += $this->syncCmsReturnToWorkspaceTicket($rid) !== null ? 1 : 0;
        }
        foreach ($complaintSync !== null ? $batch['complaints'] : [] as $cmpId) {
            $count += $complaintSync->syncComplaintByIdToTickets($cmpId) !== null ? 1 : 0;
        }

        return $count;
    }

    /** @param array<string, mixed> $ticket */
    private function persistCmsTicketInWorkspace(int $cmsTicketId, array $ticket): ?int
    {
        $ticketNo = trim((string) ($ticket['ticket_no'] ?? ''));
        $cmsCompId = !empty($ticket['company_id']) ? (int) $ticket['company_id'] : null;
        $orderId = !empty($ticket['order_id']) ? (int) $ticket['order_id'] : null;
        $wsCompId = $ticketNo !== '' ? $this->resolveWorkspaceCompanyId($cmsCompId, $orderId) : null;
        if ($wsCompId === null) {
            return null;
        }
        [$allowed, $existingWsId] = $this->resolveAuthoritativeWorkspaceTicketId(
            $cmsTicketId, $ticketNo, $wsCompId, 'cms_tickets', $cmsTicketId
        );
        if (!$allowed) {
            error_log(sprintf(
                '[CmsCustomerTicketWorkspaceSyncService] Blocked CMS->Workspace ticket retargeting (id=%d, no=%s).',
                $cmsTicketId,
                $ticketNo
            ));

            return null;
        }

        [$first, $last] = $this->payloadFormatter->splitFullName((string) ($ticket['requester_name'] ?? 'Customer'));
        $email = (string) ($ticket['requester_email'] ?? '');
        $phone = !empty($ticket['requester_phone']) ? (string) $ticket['requester_phone'] : null;
        $contactId = $email !== ''
            ? $this->identityResolver->resolveOrCreateContact($first, $last, $email, $phone, $wsCompId)
            : null;
        $resolvedOwn = $this->ownershipResolver->resolveTargetOwnership(
            'cms', 'workspace', 'cms_tickets', 'tickets',
            ['first_name' => $first, 'last_name' => $last, 'email' => $email],
            ['company_id' => $wsCompId, 'contact_id' => $contactId]
        );
        $ownerId = $resolvedOwn['owner'] > 0 ? $resolvedOwn['owner'] : $this->identityResolver->resolveDefaultOwnerId();
        $enrichedTicket = $this->repository->enrichTicketWithWorkspaceAssetIds($ticket);
        $payload = $this->payloadFormatter->buildTicketPayload($enrichedTicket, $ticketNo, $wsCompId, $ownerId);

        SyncExecutionContext::enter('tickets', $existingWsId ?? $cmsTicketId);
        try {
            $wsId = $this->repository->upsertWorkspaceTicket($payload, $existingWsId);
        } finally {
            SyncExecutionContext::leave('tickets', $existingWsId ?? $cmsTicketId);
        }
        if ($wsId > 0) {
            $this->repository->attachWorkspaceRequesterContact($wsId, $contactId);
            $this->repository->markCmsTicketSynced($cmsTicketId);
            $this->recordIdentityMappingSafe($cmsTicketId, $wsId);
        }

        return $wsId > 0 ? $wsId : null;
    }

    private function resolveWorkspaceCompanyId(?int $cmsCompId, ?int $orderId): ?int
    {
        $cmpRow = $this->repository->findCmsCompanyRow($cmsCompId, $orderId);
        if ($cmpRow !== null) {
            return $this->identityResolver->resolveOrCreateCompany(
                (string) ($cmpRow['company_name'] ?? ''),
                (string) ($cmpRow['vat_id'] ?? ''),
                [],
                (int) $cmpRow['id']
            );
        }
        $b2c = RuntimeSettingResolver::getString(
            'sync.cms_b2c_company_name', $this->pdo, AppTier::panel()->prefix(), 'B2C CMS Customers'
        );

        return $this->identityResolver->resolveOrCreateCompany($b2c, '', []);
    }

    /** @return array{0: bool, 1: ?int} */
    private function resolveAuthoritativeWorkspaceTicketId(
        int $cmsTicketId,
        string $ticketNo,
        int $wsCompId,
        string $sourceModule,
        int $sourceId,
    ): array {
        $mapped = $this->resolveMappedTargetId($sourceModule, $sourceId, 'tickets');
        if ($mapped !== null) {
            $ok = $this->repository->isWorkspaceTicketOwnedByCmsSource($mapped, $cmsTicketId, $ticketNo, $wsCompId,
                true);

            return $ok ? [true, $mapped] : [false, null];
        }
        $cand = $this->repository->findWorkspaceTicketIdByNumber($ticketNo);
        if ($cand === null) {
            return [true, null];
        }
        $otherSource = $this->identityMap->resolveTargetId('workspace', 'tickets', $cand, 'cms', $sourceModule);
        $owned = ($otherSource === null || $otherSource === $sourceId)
            && $this->repository->isWorkspaceTicketOwnedByCmsSource($cand, $cmsTicketId, $ticketNo, $wsCompId, false);

        return $owned ? [true, $cand] : [false, null];
    }

    private function resolveMappedTargetId(string $cmsModule, int $cmsRecordId, string $wsModule): ?int
    {
        return $this->identityMap->resolveTargetId('cms', $cmsModule, $cmsRecordId, 'workspace', $wsModule);
    }

    private function recordIdentityMappingSafe(
        int $cmsId,
        int $wsId,
        string $sourceModule = 'cms_tickets',
        string $targetModule = 'tickets',
    ): void {
        try {
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                profileId: self::CMS_SYNC_PROFILE_ID,
                sourceTier: 'cms',
                sourceModule: $sourceModule,
                sourceRecordId: $cmsId,
                targetTier: 'workspace',
                targetModule: $targetModule,
                targetRecordId: $wsId
            ));
        } catch (PDOException $e) {
            error_log('[CmsCustomerTicketWorkspaceSyncService] Identity map notice: ' . $e->getMessage());
        }
    }
}
