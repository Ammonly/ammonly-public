<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Start\Users\Domain\Model\User;

/**
 * User Repository Contract Interface.
 *
 * Decouples domain logic from specific SQL database persistence implementation.
 *
 * @package App\Modules\Workspace\Start\Users\Domain\Repository
 */
interface UserRepositoryInterface
{
    /**
     * Finds an active user by email address.
     *
     * @param string $email User email string.
     * @return User|null User entity if found, null otherwise.
     */
    public function findByEmail(string $email): ?User;

    /**
     * Finds an active user by username or email address.
     *
     * @param string $usernameOrEmail Username or email string.
     * @return User|null User entity if found, null otherwise.
     */
    public function findByUsernameOrEmail(string $usernameOrEmail): ?User;

    /**
     * Finds an active user by primary ID.
     *
     * @param int $id Primary user identifier.
     * @return User|null User entity if found, null otherwise.
     */
    public function findById(int $id): ?User;

    /**
     * Searches active users for autocomplete suggestions by username or email.
     *
     * @param string $query Partial search string.
     * @param int $limit Maximum number of matches to return.
     * @return array<int, array{
     *     id: int,
     *     username: string,
     *     email: string,
     *     is_superuser: bool,
     *     label: string
     * }> Matching user items.
     */
    public function searchAutocomplete(string $query, int $limit = 10): array;

    /**
     * Finds multiple active users by their primary identifiers.
     *
     * @param array<int, int> $ids Array of user identifiers.
     * @return array<int, array{id: int, username: string, email: string, is_superuser: bool, label: string}> Users.
     */
    public function findUsersByIds(array $ids): array;

    /**
     * Retrieves list of all active users ordered by username.
     *
     * @param int $limit Maximum number of users to retrieve.
     * @return array<int, array{id: int, username: string, email: string, is_superuser: bool, label: string}> Users.
     */
    public function getActiveUsers(int $limit = 200): array;

    /**
     * Inserts an audit log entry for an authentication attempt.
     *
     * @param \App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog $attempt Authentication attempt value
     * object.
     * @return int Inserted log record ID.
     */
    public function logAuthAttempt(\App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog $attempt): int;

    /**
     * Updates preferred locale for a user account.
     *
     * @param int $userId Primary user ID.
     * @param string $locale Language code (e.g. 'en', 'pl').
     * @return bool True if updated successfully.
     */
    public function updateLocale(int $userId, string $locale): bool;

    /**
     * Updates password hash for a user account and unregisters active concurrent sessions.
     *
     * @param int $userId Primary user ID.
     * @param string $passwordHash Hashed password string.
     * @param string|null $keepSessionToken Optional current session token to retain.
     * @return bool True if updated successfully.
     */
    public function updatePassword(int $userId, string $passwordHash, ?string $keepSessionToken = null): bool;

    /**
     * Fetches detailed profile data for a user account.
     *
     * @param int $userId Primary user ID.
     * @return array<string, mixed>|null Associative array of user profile columns or null if not found.
     */
    public function getUserProfile(int $userId): ?array;

    /**
     * Updates avatar URL for a user account.
     *
     * @param int $userId Primary user ID.
     * @param string $avatarUrl Avatar URL or asset path.
     * @return bool True if updated successfully.
     */
    public function updateAvatar(int $userId, string $avatarUrl): bool;

    /**
     * Updates hide pinned menu preference for a user account.
     *
     * @param int $userId Primary user ID.
     * @param bool $hide True to hide pinned menu.
     * @return bool True if updated successfully.
     */
    public function updateHidePinnedMenu(int $userId, bool $hide): bool;

    /**
     * Retrieves active sessions for a user account.
     *
     * @param int $userId Primary user ID.
     * @return array<int, array<string, mixed>> List of active session records.
     */
    public function getUserActiveSessions(int $userId): array;

    /**
     * Revokes a specific active session belonging to a user.
     *
     * @param int $userId Primary user ID.
     * @param int $sessionId Primary session record ID.
     * @return bool True if session existed and was revoked.
     */
    public function revokeUserSession(int $userId, int $sessionId): bool;

    /**
     * Revokes all other active sessions for a user except the current session token per OWASP ASVS V3.4.1.
     *
     * @param int $userId Primary user ID.
     * @param string $currentSessionToken Current session ID string.
     * @param bool $acrossAllTiers Whether to revoke across other architectural tiers.
     * @return int Number of revoked sessions.
     */
    public function revokeOtherUserSessions(
        int $userId,
        string $currentSessionToken,
        bool $acrossAllTiers = true
    ): int;

    /**
     * Revokes all active sessions for a user across all tiers per OWASP ASVS V3.4.1 / V3.4.4.
     *
     * @param int $userId Primary user ID.
     * @param bool $acrossAllTiers Whether to revoke across all architectural tiers.
     * @return int Number of deleted sessions.
     */
    public function revokeAllUserSessions(int $userId, bool $acrossAllTiers = true): int;
}


