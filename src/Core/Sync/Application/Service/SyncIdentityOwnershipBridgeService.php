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
 * Cross-Tier Identity & Ownership Bridge Service between CRM and Helpdesk.
 *
 * Translates CRM Contacts (c_rel_tickets_contacts_records) <-> Helpdesk Co-Owners Users
 * (h_mod_tickets_records_co_owners), assigns Helpdesk ticket owner to system user
 * `synchronizacja`, and enriches cross-tier comment authorship metadata.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncIdentityOwnershipBridgeService
{
    private const string SYNC_SYSTEM_USERNAME = 'synchronizacja';

    private ?SyncIdentityOwnershipRepositoryInterface $ownershipRepo;

    /**
     * @param SyncIdentityOwnershipRepositoryInterface|PDO|null $pdo                 Ownership repository or PDO.
     * @param HelpdeskUserProvisioningService|null              $provisioningService Optional Helpdesk user provisioner.
     */
    public function __construct(
        SyncIdentityOwnershipRepositoryInterface|PDO|null $pdo = null,
        private ?HelpdeskUserProvisioningService $provisioningService = null
    ) {
        if ($pdo instanceof SyncIdentityOwnershipRepositoryInterface) {
            $this->ownershipRepo = $pdo;
        } elseif ($pdo instanceof PDO) {
            $this->ownershipRepo = new SqlSyncIdentityOwnershipRepository($pdo);
        } else {
            $this->ownershipRepo = null;
        }
    }

    /**
     * Resolves (or provisions) the dedicated `synchronizacja` system user ID for the requested tier.
     *
     * @return int System user ID (defaults to 1 if repository unavailable).
     */
    public function resolveSyncSystemUserId(?AppTier $tier = null): int
    {
        if ($this->ownershipRepo === null) {
            return 1;
        }

        $effectiveTier = $tier ?? AppTier::from('helpdesk');
        $resolved = $this->ownershipRepo instanceof SqlSyncIdentityOwnershipRepository
            ? $this->ownershipRepo->findSystemUserIdByUsername(self::SYNC_SYSTEM_USERNAME, $effectiveTier)
            : $this->ownershipRepo->findSystemUserIdByUsername(self::SYNC_SYSTEM_USERNAME);

        return $resolved ?? 1;
    }

    /**
     * Synchronizes CRM ticket contacts into Helpdesk ticket co_owners and sets owner to `synchronizacja`.
     *
     * @param array<string, mixed> $policy
     * @return list<int>
     */
    public function syncCrmTicketContactsToHelpdeskCoOwners(
        int $crmTicketId,
        int $helpdeskTicketId,
        array $policy = []
    ): array {
        if ($this->ownershipRepo === null || $crmTicketId <= 0 || $helpdeskTicketId <= 0) {
            return [];
        }

        $helpdeskUserIds = [];
        foreach ($this->ownershipRepo->fetchCrmTicketContactIds($crmTicketId) as $contactId) {
            $hdUserId = $this->resolveHelpdeskUserIdForContact($contactId);
            if ($hdUserId !== null && $hdUserId > 0) {
                $helpdeskUserIds[] = $hdUserId;
            }
        }
        $helpdeskUserIds = array_values(array_unique($helpdeskUserIds));
        $ownerMode = (string) ($policy['helpdesk_owner_mode'] ?? 'sync_system_user');
        $targetOwnerId = ($ownerMode === 'first_contact' && isset($helpdeskUserIds[0]))
            ? $helpdeskUserIds[0]
            : $this->resolveSyncSystemUserId(AppTier::from('helpdesk'));

        $coOwnersJson = json_encode(
            array_map(static fn(int $uid): string => 'user:' . $uid, $helpdeskUserIds),
            JSON_UNESCAPED_UNICODE
        ) ?: '[]';

        $this->ownershipRepo->replaceHelpdeskTicketOwnerAndCoOwners(
            $helpdeskTicketId,
            $targetOwnerId,
            $coOwnersJson,
            $helpdeskUserIds
        );

        return $helpdeskUserIds;
    }

    /**
     * Synchronizes Helpdesk ticket creator and co_owners users back to CRM ticket contacts.
     *
     * @param array<string, mixed> $sourcePayload
     * @return list<int>
     */
    public function syncHelpdeskUsersToCrmTicketContacts(
        int $helpdeskTicketId,
        int $crmTicketId,
        array $sourcePayload = []
    ): array {
        if ($this->ownershipRepo === null || $helpdeskTicketId <= 0 || $crmTicketId <= 0) {
            return [];
        }

        $creatorId = (int) ($sourcePayload['created_by'] ?? ($sourcePayload['owner'] ?? 0));
        $hdUserIds = array_values(array_unique(array_filter(
            array_merge(
                $creatorId > 0 ? [$creatorId] : [],
                $this->ownershipRepo->fetchHelpdeskTicketCoOwnerUserIds($helpdeskTicketId)
            )
        )));

        $linkedContacts = [];
        foreach ($hdUserIds as $index => $hdUid) {
            $contactId = $this->resolveCrmContactIdForHelpdeskUser($hdUid);
            if ($contactId !== null && $contactId > 0) {
                $linkedContacts[] = $contactId;
                $this->ownershipRepo->linkCrmTicketContact(
                    $crmTicketId,
                    $contactId,
                    $index === 0 ? 'requester' : 'participant'
                );
            }
        }

        return array_values(array_unique($linkedContacts));
    }

    /**
     * Enriches comment payload with cross-tier authorship metadata (author_display_name, author_origin_type).
     *
     * @param array<string, mixed> $transformed Target payload being prepared.
     * @param array<string, mixed> $sourceData  Original source comment payload.
     * @param string               $sourceTier  Source tier ('crm' or 'helpdesk').
     */
    public function enrichCommentAuthorship(array &$transformed, array $sourceData, string $sourceTier): void
    {
        $authorUserId = (int) ($sourceData['owner'] ?? ($sourceData['created_by'] ?? 0));
        if ($sourceTier === 'crm') {
            $transformed['owner'] = $this->resolveSyncSystemUserId(AppTier::from('helpdesk'));
            $transformed['author_origin_type'] = 'crm_user';
            $transformed['author_display_name'] = $this->resolveUserFullName(
                $authorUserId,
                'Support Specialist',
                AppTier::from('crm')
            );
            return;
        }

        if ($sourceTier === 'helpdesk') {
            $contactId = $this->resolveCrmContactIdForHelpdeskUser($authorUserId);
            if ($contactId !== null && $contactId > 0) {
                $transformed['contact_id'] = $contactId;
            }
            $transformed['author_origin_type'] = 'helpdesk_contact';
            $transformed['author_display_name'] = $this->resolveUserFullName(
                $authorUserId,
                'Helpdesk Client',
                AppTier::from('helpdesk')
            );
        }
    }

    /**
     * Resolves Helpdesk user_id for a given CRM contact_id via p_core_sync_actors or email lookup.
     *
     * @param int $contactId CRM contact ID.
     * @return int|null Helpdesk user ID.
     */
    public function resolveHelpdeskUserIdForContact(int $contactId): ?int
    {
        if ($this->ownershipRepo === null || $contactId <= 0) {
            return null;
        }

        $actorEntityId = $this->ownershipRepo->findHelpdeskActorEntityIdByContact($contactId);
        if ($actorEntityId !== null) {
            return $actorEntityId;
        }

        $contact = $this->ownershipRepo->findCrmContactRow($contactId);

        return $contact !== null ? $this->resolveHelpdeskUserFromContactRow($contactId, $contact) : null;
    }

    /** @param array<string, mixed> $contact */
    private function resolveHelpdeskUserFromContactRow(int $contactId, array $contact): ?int
    {
        $hdUid = (int) ($contact['helpdesk_user_id'] ?? ($contact['portal_user_id'] ?? 0));
        if ($hdUid > 0) {
            return $hdUid;
        }

        $email = trim((string) ($contact['email'] ?? ''));
        $resolved = $this->ownershipRepo?->findHelpdeskUserIdByContactOrEmail($contactId, $email);
        if ($resolved === null && $this->provisioningService !== null) {
            $companyId = isset($contact['company_id']) ? (int) $contact['company_id'] : null;
            $provisionedId = $this->provisioningService->syncContactAccount($contact, $companyId);
            $resolved = ($provisionedId !== null && $provisionedId > 0) ? $provisionedId : null;
        }

        return $resolved;
    }

    /**
     * Resolves CRM contact_id for a given Helpdesk user_id.
     */
    public function resolveCrmContactIdForHelpdeskUser(int $helpdeskUserId): ?int
    {
        if ($this->ownershipRepo === null || $helpdeskUserId <= 0) {
            return null;
        }

        return $this->ownershipRepo->findCrmContactIdForHelpdeskUser($helpdeskUserId);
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
