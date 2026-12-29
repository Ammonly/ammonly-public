<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for querying module builder dictionary catalogs, module definitions, and identity locks.
 */
interface ModuleBuilderCatalogRepositoryInterface
{
    /**
     * @return list<array<string, mixed>>
     */
    public function loadHydratedUiTypes(): array;

    /**
     * @return list<array{id: int, name: string, label: string, icon: string}>
     */
    public function fetchActiveModules(): array;

    /**
     * @return list<array{id: int, name: string, label: string}>
     */
    public function fetchPicklists(): array;

    /**
     * @return list<array{id: int, name: string}>
     */
    public function fetchProfiles(): array;

    /**
     * @return array{
     *     module: array<string, mixed>,
     *     sections: list<array<string, mixed>>,
     *     fields: list<array<string, mixed>>,
     *     filters: list<array<string, mixed>>,
     *     relations: list<array<string, mixed>>
     * }|null
     */
    public function findModuleDefinitionRows(int $moduleId): ?array;

    public function existsModuleByNameOrTable(string $moduleName, string $tableName): bool;

    /**
     * @return array<string, mixed>|null
     */
    public function findModuleCatalogRow(int $moduleId): ?array;

    public function isTableReferencedByAnotherModule(string $tableName, int $deletedModuleId): bool;
}
