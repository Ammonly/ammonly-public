<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionStructureRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordCompanionStructureRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Identity\Structure\Domain\Exception\StructureReassignRequiredException;
use InvalidArgumentException;

/**
 * Manages user assignments to organizational structures and deletion safety checks
 * strictly within the validated active tier prefix (zero cross-tier fallback).
 */
final readonly class UniversalUserStructureService
{
    private ?UniversalPersistenceManager $persistence;
    private ?EngineRecordCompanionStructureRepositoryInterface $repository;

    public function __construct(
        UniversalPersistenceManager|EngineRecordCompanionStructureRepositoryInterface $persistence,
        ?EngineRecordCompanionStructureRepositoryInterface $repository = null,
    ) {
        $this->persistence = $persistence instanceof UniversalPersistenceManager ? $persistence : null;
        $this->repository = $repository
            ?? ($persistence instanceof EngineRecordCompanionStructureRepositoryInterface ? $persistence : null);
    }

    /**
     * Fetches assigned structure IDs for a system user.
     *
     * @param int         $userId User record ID.
     * @param string|null $prefix Optional tier table prefix.
     * @return list<int>
     */
    public function fetchUserStructureIds(int $userId, ?string $prefix = null): array
    {
        $resolvedPrefix = $this->resolveValidatedPrefix($prefix);

        return $this->resolveRepository()->fetchUserStructureIds($resolvedPrefix, $userId);
    }

    /**
     * Synchronizes user assignments in `{prefix}rel_users_structure` atomically.
     *
     * @param int         $userId User ID.
     * @param mixed       $raw    Raw input structures payload (array, JSON string, etc.).
     * @param string|null $prefix Optional tier table prefix.
     */
    public function syncUserStructures(int $userId, mixed $raw, ?string $prefix = null): void
    {
        $resolvedPrefix = $this->resolveValidatedPrefix($prefix);
        if ($userId <= 0) {
            return;
        }

        $list = [];
        if (is_array($raw)) {
            $list = $raw;
        } elseif (is_string($raw)) {
            $list = json_decode($raw, true);
        }
        $targetIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($list) ? $list : []),
            static fn(int $id): bool => $id > 0
        )));

        $this->resolveRepository()->syncUserStructureMemberships($resolvedPrefix, $userId, $targetIds);
    }

    /**
     * Asserts that an organizational structure node can be deleted without orphaned dependencies (Rule 2).
     *
     * @throws StructureReassignRequiredException When structure has children, assigned users or records.
     */
    public function assertStructureCanBeDeleted(int $structureId, ?string $prefix = null): void
    {
        $resolvedPrefix = $this->resolveValidatedPrefix($prefix);
        $counts = $this->resolveRepository()->countStructureDependencies($resolvedPrefix, $structureId);
        if ($counts['children'] > 0 || $counts['users'] > 0 || $counts['records'] > 0) {
            throw StructureReassignRequiredException::forStructure(
                $structureId,
                $counts['records'],
                $counts['users'],
                $counts['children']
            );
        }
    }

    /**
     * Asserts that a user can be deleted without orphaned record ownership (Rule 2).
     *
     * @throws StructureReassignRequiredException When user still owns active records.
     */
    public function assertUserCanBeDeleted(int $userId, ?string $prefix = null): void
    {
        $resolvedPrefix = $this->resolveValidatedPrefix($prefix);
        $records = $this->resolveRepository()->countUserCoOwnedRecords($resolvedPrefix, $userId);
        if ($records > 0) {
            throw StructureReassignRequiredException::forUser($userId, $records);
        }
    }

    private function resolveRepository(): EngineRecordCompanionStructureRepositoryInterface
    {
        if ($this->repository !== null) {
            return $this->repository;
        }
        if ($this->persistence === null) {
            throw new InvalidArgumentException('Structure persistence repository is required.');
        }

        return new SqlEngineRecordCompanionStructureRepository($this->persistence->getPdo());
    }

    private function resolveValidatedPrefix(?string $prefix): string
    {
        $resolved = $prefix !== null ? trim($prefix) : (new TierPrefixResolver())->resolvePrefix();
        if (!TierRegistry::isValidPrefix($resolved)) {
            throw new InvalidArgumentException(sprintf('Invalid tier prefix "%s".', $resolved));
        }

        return $resolved;
    }
}
