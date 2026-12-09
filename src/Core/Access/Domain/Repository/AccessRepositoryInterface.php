<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\ModuleAccessLevel;

/**
 * Access Control Repository Interface.
 *
 * Contract for managing module access levels, explicit rules, and fast-lookup joins.
 *
 * @package App\Core\Access\Domain\Repository
 */
interface AccessRepositoryInterface
{
    /**
     * Retrieves the base access level for a specific module within an access definition.
     *
     * @param string   $moduleName System module name.
     * @param int|null $accessId   Target access definition ID (null resolves tier default).
     * @return ModuleAccessLevel Configured access level (defaults to PRIVATE).
     */
    public function getModuleLevel(string $moduleName, ?int $accessId = null): ModuleAccessLevel;

    /**
     * Retrieves all configured module access levels mapped by module name for an access definition.
     *
     * @param int|null $accessId Target access definition ID (null resolves tier default).
     * @return array<string, ModuleAccessLevel> Keyed map of module access levels.
     */
    public function getAllModuleLevels(?int $accessId = null): array;

    /**
     * Sets or updates the base access level for a module.
     *
     * @param string            $moduleName System module name.
     * @param ModuleAccessLevel $level      Target access tier.
     * @param int|null          $updatedBy  Actor user ID performing the update.
     * @param int|null          $accessId   Target access definition ID (null resolves tier default).
     */
    public function setModuleLevel(
        string $moduleName,
        ModuleAccessLevel $level,
        ?int $updatedBy = null,
        ?int $accessId = null
    ): void;

    /**
     * Sets or updates the base access level for multiple modules in batch.
     *
     * @param list<string>      $moduleNames System module names.
     * @param ModuleAccessLevel $level       Target access tier.
     * @param int|null          $updatedBy   Actor user ID performing the update.
     * @param int|null          $accessId   Target access definition ID (null resolves tier default).
     */
    public function setModuleLevelsBatch(
        array $moduleNames,
        ModuleAccessLevel $level,
        ?int $updatedBy = null,
        ?int $accessId = null
    ): void;

    /**
     * Retrieves all defined access rules for a specific module.
     *
     * @param string $moduleName System module name.
     * @return list<AccessRule> List of access rules.
     */
    public function findRulesByModule(string $moduleName): array;

    /**
     * Retrieves all defined access rules for a specific access definition ID.
     *
     * @param int         $accessId   Target access definition ID.
     * @param string|null $moduleName Optional module filter.
     * @return list<AccessRule> List of access rules for the given access ID.
     */
    public function findRulesByAccessId(int $accessId, ?string $moduleName = null): array;

    /**
     * Counts active access rules grouped by module name.
     *
     * @return array<string, int> Associative array of module names to rule counts.
     */
    public function countRulesByModule(): array;

    /**
     * Finds a single access rule by ID.
     *
     * @param int $id Rule identifier.
     * @return AccessRule|null Found rule or null.
     */
    public function findRuleById(int $id): ?AccessRule;

    /**
     * Persists an access rule (insert or update).
     *
     * @param AccessRule $rule Domain rule entity.
     * @return int Persisted rule ID.
     */
    public function saveRule(AccessRule $rule): int;

    /**
     * Deletes an access rule by ID.
     *
     * @param int $id Rule identifier.
     * @return bool True if deleted successfully.
     */
    public function deleteRule(int $id): bool;

    /**
     * Finds all rules matching an actor and target for permission guard evaluation.
     *
     * @param string          $moduleName        Target module.
     * @param int             $actorUserId       Actor user ID.
     * @param array<int, int> $actorStructureIds Actor structure membership IDs.
     * @param int|null        $actorAccessId     Optional actor access definition ID for isolation.
     * @return list<AccessRule> Matching rules.
     */
    public function findMatchingRules(
        string $moduleName,
        int $actorUserId,
        array $actorStructureIds = [],
        ?int $actorAccessId = null
    ): array;

    /**
     * Checks if actor has permission to access a non-CRUD module.
     *
     * @param string          $moduleName        Target non-CRUD module.
     * @param int             $actorUserId       Actor user ID.
     * @param array<int, int> $actorStructureIds Actor structure membership IDs.
     * @param int|null        $actorAccessId     Optional actor access definition ID for isolation.
     * @return bool True if actor is authorized.
     */
    public function canAccessNonCrudModule(
        string $moduleName,
        int $actorUserId,
        array $actorStructureIds = [],
        ?int $actorAccessId = null
    ): bool;

    /**
     * Recompiles materialized user-owner fast lookup rows for a specific module.
     *
     * @param string $moduleName System module name.
     */
    public function recompileModule(string $moduleName): void;

    /**
     * Recompiles materialized user-owner fast lookup rows for multiple modules in a single pass.
     *
     * @param list<string> $moduleNames System module names.
     */
    public function recompileModulesBatch(array $moduleNames): void;

    /**
     * Recompiles materialized rows for a specific user across all modules.
     *
     * @param int $userId Target user ID.
     */
    public function recompileUser(int $userId): void;

    /**
     * Recompiles the entire fast lookup table for all modules and users.
     */
    public function recompileAll(): void;

    /**
     * Checks whether an actor possesses compiled shared access to an owner's records.
     *
     * @param string $moduleName  Target module name.
     * @param int    $actorUserId Actor user ID.
     * @param string $ownerType   Target owner type ('user' or 'structure').
     * @param int    $ownerId     Target owner identifier.
     * @param string $action      Action being verified ('read', 'edit', 'delete').
     * @return bool True if compiled shared permission exists.
     */
    public function hasSharedOwnerAccess(
        string $moduleName,
        int    $actorUserId,
        string $ownerType,
        int    $ownerId,
        string $action = 'read'
    ): bool;

    /**
     * Evaluates explicit module action rules for an actor.
     *
     * @param string          $moduleName        Target module name.
     * @param int             $actorUserId       Actor user ID.
     * @param array<int, int> $actorStructureIds Actor structure membership IDs.
     * @param string          $action            Target action ('create', 'read', 'edit', 'delete').
     * @param int|null        $actorAccessId     Optional actor access definition ID for isolation.
     * @return bool|null True if permitted, false if denied, null if no explicit rule defined.
     */
    public function hasModuleActionPermission(
        string $moduleName,
        int    $actorUserId,
        array  $actorStructureIds,
        string $action,
        ?int   $actorAccessId = null
    ): ?bool;
}
