<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for managing configurable user impersonation grants in persistent storage.
 *
 * @package App\Modules\Workspace\Start\Users\Domain\Repository
 */
interface UserImpersonationRepositoryInterface
{
    /**
     * Checks whether an actor user is explicitly granted impersonation rights for a target user.
     *
     * @param int $userId Actor user identifier.
     * @param int $targetUserId Target user identifier.
     * @return bool True if an active grant exists.
     */
    public function canImpersonate(int $userId, int $targetUserId): bool;

    /**
     * Retrieves all target user IDs that a given actor user is authorized to impersonate.
     *
     * @param int $userId Actor user identifier.
     * @return array<int, int> List of target user IDs.
     */
    public function getGrantedTargetUserIds(int $userId): array;

    /**
     * Retrieves a full map of all active impersonation grants (actor_id => array of target_ids).
     *
     * @return array<int, array<int, int>> Map of actor user ID to list of granted target user IDs.
     */
    public function getAllGrantsMap(): array;

    /**
     * Retrieves all actor user IDs authorized to impersonate a given target user.
     *
     * @param int $targetUserId Target user identifier.
     * @return array<int, int> List of actor user IDs.
     */
    public function getGrantedActorUserIds(int $targetUserId): array;

    /**
     * Persists or replaces all impersonation grants for a specific actor user.
     *
     * @param int $userId Actor user identifier.
     * @param array<int, int> $targetUserIds List of target user IDs to grant access to.
     * @param int $operatorId Identity of administrator performing the change.
     */
    public function saveGrants(int $userId, array $targetUserIds, int $operatorId): void;
}
