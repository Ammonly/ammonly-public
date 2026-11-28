<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sharing\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sharing\Domain\Model\SharingFieldPolicy;

/**
 * Persistence contract for per-tier, per-module sharing field governance policies.
 *
 * @package App\Core\Sharing\Domain\Repository
 */
interface SharingFieldPolicyRepositoryInterface
{
    /**
     * Finds explicit policy row for `(tierId, moduleName)` or returns null if unseeded.
     */
    public function findPolicy(int $tierId, string $moduleName): ?SharingFieldPolicy;

    /**
     * Returns all persisted policy rows for the specified tier keyed by `module_name`.
     *
     * @return array<string, SharingFieldPolicy>
     */
    public function findPoliciesForTier(int $tierId): array;

    /**
     * Lists active CRUD modules registered in the specified tier.
     *
     * @return list<array{id: int, name: string, label: string, icon_class: string}>
     */
    public function fetchCrudModulesForTier(int $tierId): array;

    /**
     * Upserts a single `(tierId, moduleName)` policy row and invalidates local caches.
     */
    public function upsertPolicy(SharingFieldPolicy $policy, ?int $updatedBy = null): void;

    /**
     * Updates one column (`owner`, `co_owners`, or `shared_with`) across a batch of modules.
     *
     * @param list<string> $moduleNames
     */
    public function bulkUpdateColumn(
        int $tierId,
        array $moduleNames,
        string $fieldKey,
        bool $enabled,
        ?int $updatedBy = null
    ): int;
}
