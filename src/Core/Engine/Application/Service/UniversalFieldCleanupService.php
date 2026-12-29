<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionStructureRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordCompanionStructureRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;

/**
 * Handles cascading cleanup of field references from filters and many-to-many configurations
 * strictly within the target architectural tier prefix.
 */
final readonly class UniversalFieldCleanupService
{
    private ?UniversalPersistenceManager $persistence;
    private ?EngineRecordCompanionStructureRepositoryInterface $repository;
    private string $tablePrefix;

    public function __construct(
        UniversalPersistenceManager|EngineRecordCompanionStructureRepositoryInterface $persistence,
        ?string $tablePrefix = null,
        ?EngineRecordCompanionStructureRepositoryInterface $repository = null,
    ) {
        $this->persistence = $persistence instanceof UniversalPersistenceManager ? $persistence : null;
        $this->repository = $repository
            ?? ($persistence instanceof EngineRecordCompanionStructureRepositoryInterface ? $persistence : null);
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = $this->assertAllowedPrefix($resolved);
    }

    /**
     * Cleans up references to a deleted field from filter and relation records.
     *
     * @throws InvalidArgumentException When the supplied tier prefix is invalid.
     */
    public function cleanupFieldReferences(string $fieldKey, int $moduleId, ?string $tablePrefix = null): void
    {
        $prefix = $tablePrefix !== null ? $this->assertAllowedPrefix($tablePrefix) : $this->tablePrefix;
        $repo = $this->resolveRepository();
        $repo->cleanupModuleFilterFieldReferences($prefix, $moduleId, $fieldKey);
        $repo->cleanupModuleRelationMmFieldReferences($prefix, $moduleId, $fieldKey);
    }

    private function resolveRepository(): EngineRecordCompanionStructureRepositoryInterface
    {
        if ($this->repository !== null) {
            return $this->repository;
        }
        if ($this->persistence === null) {
            throw new InvalidArgumentException('Field cleanup persistence repository is required.');
        }

        return new SqlEngineRecordCompanionStructureRepository($this->persistence->getPdo());
    }

    private function assertAllowedPrefix(string $prefix): string
    {
        $tier = AppTier::tryFromPrefix($prefix);
        if ($tier === null || $tier->prefix() !== $prefix) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix "%s".', $prefix));
        }

        return $tier->prefix();
    }
}
