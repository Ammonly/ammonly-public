<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\ModuleAccessLevel;

/**
 * Access Management Application Service Contract.
 *
 * Defines the public contract for managing module permissions, explicit rules, and cache compilation.
 *
 * @package App\Core\Access\Application\Service
 */
interface AccessManagerServiceInterface
{
    /**
     * Builds module permissions matrix with counts and metadata, optionally filtered by scope.
     *
     * @param string|null $scope Scope filter ('admin', 'user', or null for all).
     * @return list<array<string, mixed>> List of module descriptors with access levels.
     */
    public function getModuleMatrix(?string $scope = null): array;

    /**
     * Updates base access level for a module.
     *
     * @param string      $moduleName Target module.
     * @param string      $levelValue Raw enum value.
     * @param int|null    $userId     Actor user ID.
     * @param string|null $scope      Target scope ('admin' or 'user').
     * @return ModuleAccessLevel Resulting access tier.
     */
    public function updateModuleLevel(
        string $moduleName,
        string $levelValue,
        ?int $userId = null,
        ?string $scope = null
    ): ModuleAccessLevel;

    /**
     * Retrieves all defined rules for a module.
     *
     * @param string      $moduleName Target module.
     * @param string|null $scope      Target scope ('admin' or 'user').
     * @return list<array<string, mixed>> Serialized rule array list.
     */
    public function getModuleRules(string $moduleName, ?string $scope = null): array;

    /**
     * Creates and compiles a new access rule.
     *
     * @param array<string, mixed> $payload Incoming rule definition.
     * @param int|null             $userId  Author user ID.
     * @param string|null          $scope   Target scope ('admin' or 'user').
     * @return AccessRule Created rule entity.
     */
    public function createRule(array $payload, ?int $userId = null, ?string $scope = null): AccessRule;

    /**
     * Deletes an existing access rule and recompiles cache.
     *
     * @param int         $ruleId Rule identifier.
     * @param string|null $scope  Target scope ('admin' or 'user').
     * @return bool True if deleted.
     */
    public function deleteRule(int $ruleId, ?string $scope = null): bool;

    /**
     * Forces full recompile of all modules and users.
     *
     * @param string|null $scope Target scope ('admin' or 'user').
     */
    public function recompileAll(?string $scope = null): void;

    /**
     * Updates base access level for multiple modules.
     *
     * @param string             $levelValue  Raw enum value.
     * @param array<int, string> $moduleNames Target module names (empty for all).
     * @param int|null           $userId      Actor user ID.
     * @param string|null        $scope       Target scope ('admin' or 'user').
     * @return int Number of updated modules.
     */
    public function bulkUpdateModuleLevels(
        string $levelValue,
        array $moduleNames = [],
        ?int $userId = null,
        ?string $scope = null
    ): int;

    /**
     * Updates module access levels for an access definition in a single transaction and batch compilation pass.
     *
     * @param int          $accessId    Target access definition ID.
     * @param list<string> $moduleNames System module names.
     * @param string       $level       Enum string value.
     * @param int|null     $actorId     Actor user ID.
     * @param string|null  $scope       Optional scope ('admin' or 'user').
     */
    public function setAccessModuleLevelsBatch(
        int $accessId,
        array $moduleNames,
        string $level,
        ?int $actorId = null,
        ?string $scope = null
    ): void;

    /**
     * Builds precalculated access permissions matrix for a specific user.
     *
     * @param int         $userId Target user ID.
     * @param string|null $scope  Optional tier scope filter.
     * @return array<string, mixed> User access matrix with module breakdown and cache status.
     */
    public function getUserAccessMatrix(int $userId, ?string $scope = null): array;
}
