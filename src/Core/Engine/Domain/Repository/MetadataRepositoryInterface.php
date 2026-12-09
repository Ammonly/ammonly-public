<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\SectionMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;

/**
 * Metadata Repository Interface.
 *
 * Defines the contract for reading engine metadata from persistent storage.
 * Implemented by SqlMetadataRepository (Infrastructure) and decorated
 * by RequestScopedMetadataCache for per-request in-memory caching.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface MetadataRepositoryInterface // NOSONAR
{
    /**
     * Finds a module metadata record by its machine-readable name.
     *
     * @param string $moduleName Machine-readable module name slug.
     * @return ModuleMetadata Resolved module value object.
     * @throws ModuleNotFoundException When the module name cannot be found.
     */
    public function findModule(string $moduleName): ModuleMetadata;

    /**
     * Finds a module metadata record by its primary key ID.
     *
     * @param int $moduleId Module primary key ID.
     * @return ModuleMetadata Resolved module value object.
     * @throws ModuleNotFoundException When the module ID cannot be found.
     */
    public function findModuleById(int $moduleId): ModuleMetadata;

    /**
     * Returns all active module metadata definitions indexed by machine-readable name.
     *
     * @return array<string, ModuleMetadata>
     */
    public function findAllActiveModules(): array;

    /**
     * Returns all field definitions for a given module, ordered by sort_order.
     *
     * @param int $moduleId Module primary key.
     * @return array<int, FieldMetadata> Ordered list of field metadata value objects.
     */
    public function findFields(int $moduleId): array;

    /**
     * Returns field definitions configured for global search for a given module.
     *
     * @param int $moduleId Module primary key.
     * @return array<int, FieldMetadata> Ordered list of global search field metadata.
     */
    public function findGlobalSearchFields(int $moduleId): array;

    /**
     * Returns all logical field sections configured for a given module, ordered by sort_order.
     *
     * @param int $moduleId Module primary key.
     * @return array<int, SectionMetadata> Ordered list of section metadata value objects.
     */
    public function findSections(int $moduleId): array;

    /**
     * Finds the filter configuration for a given module.
     *
     * If no specific filter ID is given, returns the default filter (is_default=1).
     * If no default filter exists, returns a fallback showing all non-system fields.
     *
     * @param int      $moduleId Module primary key.
     * @param int|null $filterId Optional specific filter primary key.
     * @param int|null $userId   Optional target user ID to apply personal column customizations.
     * @return FilterMetadata Resolved filter value object.
     */
    public function findFilter(int $moduleId, ?int $filterId, ?int $userId = null): FilterMetadata;

    /**
     * Returns all accessible filter configurations for a given module and user context.
     *
     * @param int               $moduleId Module primary key.
     * @param PermissionContext $context  Active user security context.
     * @return array<int, FilterMetadata> List of visible filter value objects.
     */
    public function findModuleFilters(int $moduleId, PermissionContext $context): array;

    /**
     * Finds a single widget metadata definition by its ID.
     *
     * @param int $widgetId Widget primary key.
     * @return WidgetMetadata|null Resolved widget or null.
     */
    public function findWidget(int $widgetId): ?WidgetMetadata;

    /**
     * Returns all active widgets in the catalog.
     *
     * @return array<int, WidgetMetadata>
     */
    public function findAllActiveWidgets(): array;

    /**
     * Returns all GRID widget placement relations for a given module.
     *
     * @param int $moduleId Module primary key ID.
     * @return array<int, RelationGridMetadata>
     */
    public function findGridRelationsByModule(int $moduleId): array;

    /**
     * Returns a list of all active module id and label pairs for relational dropdowns.
     *
     * @return array<int, array{id: int, name: string, label: string}>
     */
    public function findAllModuleOptions(): array;

    /**
     * Returns distinct faceted filter options present in the module table for all filterable fields.
     *
     * @param ModuleMetadata            $module  Module metadata.
     * @param array<int, FieldMetadata> $fields  Module field definitions.
     * @param PermissionContext         $context Security context.
     * @return array<string, array<int, array{id: int|string, label: string, is_active?: int}>>
     */
    public function findFacetedFilterOptions(
        ModuleMetadata    $module,
        array             $fields,
        PermissionContext $context
    ): array;

    /**
     * Returns a list of all user id, username and active status pairs for relational dropdowns.
     *
     * @param string|null $tablePrefix Optional table prefix override ('p_', 'h_', 'c_', or 's_').
     * @return array<int, array{id: int, label: string, is_active?: int}>
     */
    public function findAllUserOptions(?string $tablePrefix = null, ?PermissionContext $context = null): array;

    /**
     * Returns a list of all active structure node options for relational dropdowns.
     *
     * @param string|null            $tablePrefix Optional table prefix override ('p_', 'h_', 'c_', or 's_').
     * @param PermissionContext|null $context     Optional active actor security context.
     * @return array<int, array{id: int, label: string, is_active?: int}>
     */
    public function findAllStructureOptions(?string $tablePrefix = null, ?PermissionContext $context = null): array;

    /**
     * Returns a list of all active picklist options, optionally filtered by module ID.
     *
     * @param int|null $moduleId Optional module ID filter.
     * @return array<int, array<string, mixed>> List of picklist catalog options.
     */
    public function findAllPicklistOptions(?int $moduleId = null): array;

    /**
     * Returns a list of all active UiType options ordered by label.
     *
     * @return array<int, array{id: int, name: string, label: string}> List of UiType options.
     */
    public function findAllUitypeOptions(): array;

    /**
     * Returns all values for a given picklist ID ordered by sort_order.
     *
     * @param int $picklistId Picklist primary key ID.
     * @return array<int, array<string, mixed>> List of picklist values.
     */
    public function findPicklistValues(int $picklistId): array;

    /**
     * Returns all active 1:M relations where the given module is the source parent.
     *
     * @param int $sourceModuleId Source module primary key ID.
     * @return array<int, \App\Core\Engine\Domain\Model\Relation1mMetadata> List of relations.
     */
    public function findRelationsBySourceModule(int $sourceModuleId): array;

    /**
     * Returns all active M:M relations where the given module is in source_module_ids.
     *
     * @param int $sourceModuleId Source module primary key ID.
     * @return array<int, \App\Core\Engine\Domain\Model\RelationMmMetadata> List of M:M relations.
     */
    public function findMmRelationsBySourceModule(int $sourceModuleId): array;

    /**
     * Clears cached metadata entries, optionally limited to a specific module ID.
     *
     * @param int|null $moduleId Optional module ID to invalidate.
     */
    public function clearCache(?int $moduleId = null): void;
}
