<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Administrative repository contract for managing per-tier API accounts and inspecting bound identities.
 */
interface ApiAccountAdminRepositoryInterface
{
    /**
     * Checks whether the specified tier user account is flagged as a superuser.
     */
    public function isTierUserSuperuser(int $tierId, int $userId): bool;

    /**
     * Fetches a sanitized API account snapshot by ID on the target tier (never exposing secret hashes).
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $tierId, int $accountId): ?array;

    /**
     * Lists API accounts registered on the specified tier.
     *
     * @return list<array<string, mixed>>
     */
    public function listByTier(int $tierId): array;

    /**
     * Persists a newly provisioned API account record and returns its primary key ID.
     *
     * @param array<string, mixed> $attributes
     */
    public function insert(int $tierId, array $attributes): int;

    /**
     * Updates mutable bindings and network/rate policies on an existing API account.
     *
     * @param array<string, mixed> $attributes
     */
    public function updateBindings(int $tierId, int $accountId, array $attributes): void;

    /**
     * Rotates the stored token prefix, SHA-256 key hash, and optional client secret hash.
     */
    public function updateCredentials(
        int $tierId,
        int $accountId,
        string $keyPrefix,
        string $keyHash,
        ?string $secretHash,
        bool $preserveExistingSecret = false,
    ): void;

    /**
     * Lists active users, profiles, and access rules available for binding on the specified tier.
     *
     * @return array{
     *     users: list<array<string, mixed>>,
     *     profiles: list<array<string, mixed>>,
     *     access: list<array<string, mixed>>
     * }
     */
    public function listBindingOptions(int $tierId): array;

    /**
     * Lists recent API calls attributed to the specified API account on the target tier.
     *
     * @return list<array<string, mixed>>
     */
    public function listAccountLogs(int $tierId, int $accountId, int $limit = 25): array;
}
