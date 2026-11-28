<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessEntity;
use App\Core\Access\Domain\Model\ModuleAccessLevel;

/**
 * Access Definition Repository Interface (Access Dictionary).
 *
 * Contract for managing named access definitions and module levels per access definition.
 *
 * @package App\Core\Access\Domain\Repository
 */
interface AccessDefinitionRepositoryInterface
{
    /**
     * Finds all active access definitions.
     *
     * @return list<AccessEntity> List of access definitions.
     */
    public function findAll(): array;

    /**
     * Finds a single access definition by ID.
     *
     * @param int $id Access definition primary key.
     * @return AccessEntity|null Found entity or null.
     */
    public function findById(int $id): ?AccessEntity;

    /**
     * Creates a new access definition.
     *
     * @param array<string, mixed> $data Creation payload.
     * @param int                  $createdBy Creator user ID.
     * @return AccessEntity Created domain entity.
     */
    public function create(array $data, int $createdBy = 1): AccessEntity;

    /**
     * Updates an existing access definition.
     *
     * @param int                  $id   Access definition ID.
     * @param array<string, mixed> $data Update payload.
     * @return AccessEntity Updated domain entity.
     */
    public function update(int $id, array $data): AccessEntity;

    /**
     * Deletes an access definition by ID.
     *
     * @param int $id Access definition ID.
     * @return bool True if deleted successfully.
     */
    public function delete(int $id): bool;

    /**
     * Retrieves configured module access levels for a specific access definition.
     *
     * @param int $accessId Access definition ID.
     * @return array<string, ModuleAccessLevel> Map of module name to access level.
     */
    public function getAccessModules(int $accessId): array;

    /**
     * Sets or updates module access level for a specific access definition.
     *
     * @param int               $accessId   Access definition ID.
     * @param string            $moduleName Module identifier.
     * @param ModuleAccessLevel $level      Configured access level.
     * @param int|null          $updatedBy  Actor user ID.
     */
    public function setAccessModuleLevel(
        int $accessId,
        string $moduleName,
        ModuleAccessLevel $level,
        ?int $updatedBy = null
    ): void;

    /**
     * Sets or updates module access levels for multiple modules in batch for an access definition.
     *
     * @param int               $accessId    Access definition ID.
     * @param list<string>      $moduleNames Module identifiers.
     * @param ModuleAccessLevel $level       Configured access level.
     * @param int|null          $updatedBy   Actor user ID.
     */
    public function setAccessModuleLevelsBatch(
        int $accessId,
        array $moduleNames,
        ModuleAccessLevel $level,
        ?int $updatedBy = null
    ): void;
}
