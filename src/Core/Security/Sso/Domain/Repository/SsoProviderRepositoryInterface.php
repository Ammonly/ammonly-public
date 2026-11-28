<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;

/**
 * Persistence contract for multi-tier SSO Identity Provider configurations.
 */
interface SsoProviderRepositoryInterface
{
    /**
     * Lists active (`special_access = 1`) providers for login button rendering and public discovery.
     *
     * @return list<SsoProviderConfig>
     */
    public function findActiveProviders(): array;

    /**
     * Lists all non-deleted (`special_access != 3`) providers for Panel management.
     *
     * @return list<SsoProviderConfig>
     */
    public function findAllManageable(): array;

    /**
     * Finds a provider by database ID.
     */
    public function findById(int $id): ?SsoProviderConfig;

    /**
     * Finds an active (`special_access = 1`) provider by unique URL slug.
     */
    public function findActiveBySlug(string $slug): ?SsoProviderConfig;

    /**
     * Inserts or updates an SSO provider, encrypting secrets with AES-256-GCM at rest.
     */
    public function save(SsoProviderConfig $config, int $actorUserId = 1): SsoProviderConfig;

    /**
     * Soft-deletes (`special_access = 3`) a provider configuration.
     */
    public function markDeleted(int $id): bool;

    /**
     * Updates cached JWKS payload and timestamp for an OIDC provider.
     */
    public function updateJwksCache(int $providerId, string $jwksJson): void;

    /**
     * Returns a repository scoped to a specific tier ID (`1..4`).
     */
    public function forTierId(int $tierId): self;
}
