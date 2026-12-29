<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Repository contract for immutable version history of API accounts, profiles, and access rules.
 */
interface SecurityConfigVersionRepositoryInterface
{
    /**
     * Appends a new configuration snapshot version and returns the assigned version number.
     *
     * @param array<string, mixed>|null $beforeSnapshot
     * @param array<string, mixed>      $afterSnapshot
     */
    public function recordVersion(
        string $entityType,
        int $entityId,
        int $tierId,
        ?array $beforeSnapshot,
        array $afterSnapshot,
        int $actorId,
        string $reason = 'configuration_update',
    ): int;

    /**
     * Lists recorded configuration versions for an entity in descending version order.
     *
     * @return list<array<string, mixed>>
     */
    public function listVersions(string $entityType, int $entityId, int $tierId, int $limit = 20): array;

    /**
     * Finds a specific configuration version snapshot for rollback.
     *
     * @return array<string, mixed>|null
     */
    public function findVersion(string $entityType, int $entityId, int $tierId, int $versionNo): ?array;
}
