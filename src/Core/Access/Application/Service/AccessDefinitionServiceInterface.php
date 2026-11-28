<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessEntity;
use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\ModuleAccessLevel;

/**
 * Access Definition Application Service Interface.
 *
 * Defines the contract for managing named access definitions, module access levels, and scoping rules.
 *
 * @package App\Core\Access\Application\Service
 */
interface AccessDefinitionServiceInterface
{
    /**
     * Retrieves all active access definitions.
     *
     * @return list<AccessEntity>
     */
    public function getAllDefinitions(): array;

    /**
     * Finds an access definition by ID.
     */
    public function getDefinitionById(int $id): ?AccessEntity;

    /**
     * Creates a new access definition entity.
     *
     * @param array<string, mixed> $data   Input payload.
     * @param int                  $userId Author user ID.
     */
    public function createDefinition(array $data, int $userId): AccessEntity;

    /**
     * Updates an existing access definition entity.
     *
     * @param int                  $id   Target access definition ID.
     * @param array<string, mixed> $data Input payload.
     */
    public function updateDefinition(int $id, array $data): AccessEntity;

    /**
     * Deletes an access definition entity by ID.
     */
    public function deleteDefinition(int $id): bool;

    /**
     * Retrieves module access levels configured for a specific access definition.
     *
     * @param int $accessId Target access definition ID.
     * @return array<string, ModuleAccessLevel>
     */
    public function getAccessModules(int $accessId): array;

    /**
     * Configures base access level for a module within an access definition.
     *
     * @param int      $accessId   Target access definition ID.
     * @param string   $moduleName System module name.
     * @param string   $levelValue Enum string value.
     * @param int|null $userId     Author user ID.
     */
    public function setAccessModuleLevel(
        int $accessId,
        string $moduleName,
        string $levelValue,
        ?int $userId = null
    ): void;

    /**
     * Configures base access levels for multiple modules in a single transaction and batch compilation pass.
     *
     * @param int          $accessId    Target access definition ID.
     * @param list<string> $moduleNames System module names.
     * @param string       $level       Enum string value.
     * @param int|null     $actorId     Actor user ID.
     */
    public function setAccessModuleLevelsBatch(
        int $accessId,
        array $moduleNames,
        string $level,
        ?int $actorId = null
    ): void;

    /**
     * Retrieves all access rules defined for an access definition.
     *
     * @param int         $accessId   Target access definition ID.
     * @param string|null $moduleName Optional module filter.
     * @return list<AccessRule>
     */
    public function getAccessRules(int $accessId, ?string $moduleName = null): array;

    /**
     * Finds a single access rule by ID.
     */
    public function getAccessRuleById(int $ruleId): ?AccessRule;

    /**
     * Creates and recompiles a new access rule for a specific access definition.
     *
     * @param array<string, mixed> $payload Incoming rule configuration.
     * @param int                  $userId  Author user ID.
     */
    public function createAccessRule(array $payload, int $userId): AccessRule;

    /**
     * Deletes an access rule by ID (optionally asserting ownership by access definition ID)
     * and recompiles affected modules.
     */
    public function deleteAccessRule(int $ruleId, ?int $expectedAccessId = null): bool;
}
