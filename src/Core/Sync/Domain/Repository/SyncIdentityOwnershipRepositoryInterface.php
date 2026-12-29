<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for cross-tier Workspace <-> Target Workload ownership and contact-to-user mapping.
 */
interface SyncIdentityOwnershipRepositoryInterface
{
    /**
     * Resolves the dedicated synchronization system user ID by username across user tables.
     */
    public function findSystemUserIdByUsername(string $username): ?int;

    /**
     * Fetches Workspace contact IDs linked to a Workspace ticket.
     *
     * @return list<int>
     */
    public function fetchWorkspaceTicketContactIds(int $workspaceTicketId): array;

    /**
     * Updates target workload ticket owner and replaces user co-owner relation rows in a single batch.
     *
     * @param list<int> $targetUserIds
     */
    public function replaceTargetTicketOwnerAndCoOwners(
        int $targetTicketId,
        int $ownerId,
        string $coOwnersJson,
        array $targetUserIds,
    ): void;

    /**
     * Fetches target tier user co-owner IDs assigned to a synchronized ticket.
     *
     * @return list<int>
     */
    public function fetchTargetTicketCoOwnerUserIds(int $targetTicketId): array;

    /**
     * Links a Workspace contact to a Workspace ticket with the specified role (`requester` or `participant`).
     */
    public function linkWorkspaceTicketContact(int $workspaceTicketId, int $contactId, string $role): void;

    /**
     * Resolves target tier actor `entity_id` from `t1_core_sync_actors` by related Workspace contact ID.
     */
    public function findTargetActorEntityIdByContact(int $contactId): ?int;

    /**
     * Fetches a Workspace contact row with explicit schema columns by ID.
     *
     * @return array<string, mixed>|null
     */
    public function findWorkspaceContactRow(int $contactId): ?array;

    /**
     * Resolves a target tier user ID by direct `contact_id` reference or matching email address.
     */
    public function findTargetUserIdByContactOrEmail(int $contactId, string $email): ?int;

    /**
     * Resolves a Workspace contact ID for a given target tier user ID via sync actors, `contact_id`, or email.
     */
    public function findWorkspaceContactIdForTargetUser(int $targetUserId): ?int;

    /**
     * Resolves full display name for a user across user tables.
     */
    public function resolveUserFullName(int $userId, string $fallback): string;
}
