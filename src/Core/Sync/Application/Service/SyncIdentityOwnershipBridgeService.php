<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\SyncIdentityOwnershipRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityOwnershipRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Cross-Tier Identity & Ownership Bridge Service between Workspace and external workload tiers.
 */
final readonly class SyncIdentityOwnershipBridgeService
{
    private const string SYNC_SYSTEM_USERNAME = 'synchronizacja';

    private ?SyncIdentityOwnershipRepositoryInterface $ownershipRepo;

    public function __construct(
        SyncIdentityOwnershipRepositoryInterface|PDO|null $pdo = null,
    ) {
        if ($pdo instanceof SyncIdentityOwnershipRepositoryInterface) {
            $this->ownershipRepo = $pdo;
        } elseif ($pdo instanceof PDO) {
            $this->ownershipRepo = new SqlSyncIdentityOwnershipRepository($pdo);
        } else {
            $this->ownershipRepo = null;
        }
    }

    public function resolveSyncSystemUserId(?AppTier $tier = null): int
    {
        if ($this->ownershipRepo === null) {
            return 1;
        }

        $effectiveTier = $tier ?? AppTier::from('cms');
        $resolved = $this->ownershipRepo instanceof SqlSyncIdentityOwnershipRepository
            ? $this->ownershipRepo->findSystemUserIdByUsername(self::SYNC_SYSTEM_USERNAME, $effectiveTier)
            : $this->ownershipRepo->findSystemUserIdByUsername(self::SYNC_SYSTEM_USERNAME);

        return $resolved ?? 1;
    }

    /**
     * Synchronizes Workspace ticket contacts into target tier ticket `co_owners` and sets owner to `synchronizacja`.
     *
     * @param array<string, mixed> $policy
     * @return list<int>
     */
    public function syncWorkspaceTicketContactsToTargetCoOwners(
        int $workspaceTicketId,
        int $targetTicketId,
        array $policy = [],
    ): array {
        if ($this->ownershipRepo === null || $workspaceTicketId <= 0 || $targetTicketId <= 0) {
            return [];
        }

        $targetUserIds = [];
        foreach ($this->ownershipRepo->fetchWorkspaceTicketContactIds($workspaceTicketId) as $contactId) {
            $targetUserId = $this->resolveTargetUserIdForContact($contactId);
            if ($targetUserId !== null && $targetUserId > 0) {
                $targetUserIds[] = $targetUserId;
            }
        }
        $targetUserIds = array_values(array_unique($targetUserIds));
        $ownerMode = (string) ($policy['target_owner_mode'] ?? 'sync_system_user');
        $targetOwnerId = ($ownerMode === 'first_contact' && isset($targetUserIds[0]))
            ? $targetUserIds[0]
            : $this->resolveSyncSystemUserId(AppTier::from('cms'));

        $coOwnersJson = json_encode(
            array_map(static fn(int $uid): string => 'user:' . $uid, $targetUserIds),
            JSON_UNESCAPED_UNICODE
        ) ?: '[]';

        $this->ownershipRepo->replaceTargetTicketOwnerAndCoOwners(
            $targetTicketId,
            $targetOwnerId,
            $coOwnersJson,
            $targetUserIds
        );

        return $targetUserIds;
    }

    /**
     * Synchronizes target tier ticket creator and `co_owners` users back to Workspace ticket contacts.
     *
     * @param array<string, mixed> $sourcePayload
     * @return list<int>
     */
    public function syncTargetUsersToWorkspaceTicketContacts(
        int $targetTicketId,
        int $workspaceTicketId,
        array $sourcePayload = [],
    ): array {
        if ($this->ownershipRepo === null || $targetTicketId <= 0 || $workspaceTicketId <= 0) {
            return [];
        }

        $creatorId = (int) ($sourcePayload['created_by'] ?? ($sourcePayload['owner'] ?? 0));
        $targetUserIds = array_values(array_unique(array_filter(
            array_merge(
                $creatorId > 0 ? [$creatorId] : [],
                $this->ownershipRepo->fetchTargetTicketCoOwnerUserIds($targetTicketId)
            )
        )));

        $linkedContacts = [];
        foreach ($targetUserIds as $index => $targetUid) {
            $contactId = $this->resolveWorkspaceContactIdForTargetUser($targetUid);
            if ($contactId !== null && $contactId > 0) {
                $linkedContacts[] = $contactId;
                $this->ownershipRepo->linkWorkspaceTicketContact(
                    $workspaceTicketId,
                    $contactId,
                    $index === 0 ? 'requester' : 'participant'
                );
            }
        }

        return array_values(array_unique($linkedContacts));
    }

    /**
     * Enriches comment payload with cross-tier authorship metadata (`author_display_name`, `author_origin_type`).
     *
     * @param array<string, mixed> $transformed
     * @param array<string, mixed> $sourceData
     */
    public function enrichCommentAuthorship(array &$transformed, array $sourceData, string $sourceTier): void
    {
        $authorUserId = (int) ($sourceData['owner'] ?? ($sourceData['created_by'] ?? 0));
        $srcTierObj = AppTier::tryFromProfile($sourceTier);
        if ($srcTierObj !== null && $srcTierObj->hasCapability('workspace')) {
            $transformed['owner'] = $this->resolveSyncSystemUserId(AppTier::from('cms'));
            $transformed['author_origin_type'] = 'workspace_user';
            $transformed['author_display_name'] = $this->resolveUserFullName(
                $authorUserId,
                'Support Specialist',
                $srcTierObj
            );

            return;
        }

        if ($srcTierObj !== null && !$srcTierObj->isControlPlane()) {
            $contactId = $this->resolveWorkspaceContactIdForTargetUser($authorUserId);
            if ($contactId !== null && $contactId > 0) {
                $transformed['contact_id'] = $contactId;
            }
            $transformed['author_origin_type'] = 'external_contact';
            $transformed['author_display_name'] = $this->resolveUserFullName(
                $authorUserId,
                'Customer',
                $srcTierObj
            );
        }
    }

    public function resolveTargetUserIdForContact(int $contactId): ?int
    {
        if ($this->ownershipRepo === null || $contactId <= 0) {
            return null;
        }

        $actorEntityId = $this->ownershipRepo->findTargetActorEntityIdByContact($contactId);
        if ($actorEntityId !== null) {
            return $actorEntityId;
        }

        $contact = $this->ownershipRepo->findWorkspaceContactRow($contactId);

        return $contact !== null ? $this->resolveTargetUserFromContactRow($contactId, $contact) : null;
    }

    /** @param array<string, mixed> $contact */
    private function resolveTargetUserFromContactRow(int $contactId, array $contact): ?int
    {
        $portalUid = (int) ($contact['portal_user_id'] ?? 0);
        if ($portalUid > 0) {
            return $portalUid;
        }

        $email = trim((string) ($contact['email'] ?? ''));

        return $this->ownershipRepo?->findTargetUserIdByContactOrEmail($contactId, $email);
    }

    public function resolveWorkspaceContactIdForTargetUser(int $targetUserId): ?int
    {
        if ($this->ownershipRepo === null || $targetUserId <= 0) {
            return null;
        }

        return $this->ownershipRepo->findWorkspaceContactIdForTargetUser($targetUserId);
    }

    private function resolveUserFullName(int $userId, string $fallback, AppTier $tier): string
    {
        if ($this->ownershipRepo === null || $userId <= 0) {
            return $fallback;
        }

        if ($this->ownershipRepo instanceof SqlSyncIdentityOwnershipRepository) {
            return $this->ownershipRepo->resolveUserFullName($userId, $fallback, $tier);
        }

        return $this->ownershipRepo->resolveUserFullName($userId, $fallback);
    }
}
