<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain query contract for Kanban board module metadata, picklist columns, summary field catalog,
 * card badge enrichment lookups, and scoped board record rows.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineKanbanBoardRepositoryInterface
{
    /**
     * Fetches the active module catalog row for Kanban board resolution in the given tier prefix.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveModuleKanbanRow(string $tablePrefix, string $module): ?array;

    /**
     * Fetches summary field definitions (`is_summary = 1`) joined with UIType names for a module.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchModuleSummaryFields(string $tablePrefix, int $moduleId): array;

    /**
     * Fetches decoded `visible_fields` keys from the default/first saved filter for a module.
     *
     * @return list<string>
     */
    public function fetchFirstFilterVisibleFieldKeys(string $tablePrefix, int $moduleId): array;

    /**
     * Fetches field definitions joined with UIType names for an explicit slice of field keys.
     *
     * @param list<string> $fieldKeys
     * @return list<array<string, mixed>>
     */
    public function fetchSummaryFieldsByKeys(string $tablePrefix, int $moduleId, array $fieldKeys): array;

    /**
     * Resolves the picklist ID bound to the `priority` field of a module (`0` when absent).
     */
    public function findPriorityFieldPicklistId(string $tablePrefix, int $moduleId): int;

    /**
     * Batch-loads active picklist option labels, colors, and icon classes keyed by `[picklist_id][value]`.
     *
     * @param list<int> $picklistIds
     * @return array<int, array<string, array{label: string, color: string, icon_class: string}>>
     */
    public function fetchActivePicklistValuesMap(string $tablePrefix, array $picklistIds): array;

    /**
     * Batch-loads relation target display labels keyed by stringified target primary key.
     *
     * @param list<string> $whereClauses
     * @param list<mixed>  $params
     * @return array<string, string>
     */
    public function fetchScopedRelationLabelMap(
        string $table,
        string $keyCol,
        string $labelCol,
        array $whereClauses,
        array $params,
    ): array;

    /**
     * Fetches field grouping metadata (`picklist_id`, `uitype_id`, `is_encrypted`) from `core_field_records`.
     *
     * @return array<string, mixed>|null
     */
    public function findDeclaredFieldGroupingMeta(string $prefix, int $moduleId, string $fieldKey): ?array;

    /**
     * Resolves `picklist_id` for a declared field key on a module in the active tier (`0` when absent).
     */
    public function resolveFieldPicklistId(string $prefix, int $moduleId, string $fieldKey): int;

    /**
     * Resolves the physical module records table strictly within `$prefix`, or `null` when unavailable.
     */
    public function resolveModuleTableInTier(string $prefix, string $moduleName): ?string;

    /**
     * Fetches active Kanban column definitions for a picklist ID from the tier or Panel picklist catalog.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchActivePicklistColumns(string $tablePrefix, int $picklistId): array;

    /**
     * Fetches scoped Kanban board record rows joined with owner user display metadata.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchScopedBoardRecordRows(
        string $table,
        string $colSelect,
        string $usersTable,
        string $whereSql,
        array $params,
        int $limit,
    ): array;
}
