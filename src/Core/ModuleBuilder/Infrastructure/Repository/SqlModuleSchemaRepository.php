<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFilterDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleSectionDto;
use App\Core\ModuleBuilder\Domain\Repository\ModuleSchemaRepositoryInterface;
use PDO;
use PDOStatement;

/**
 * SQL implementation of ModuleSchemaRepositoryInterface persisting custom module schema metadata.
 */
final readonly class SqlModuleSchemaRepository implements ModuleSchemaRepositoryInterface
{
    private const string AUDIT_COLUMNS_SQL = 'special_access, created_at, updated_at, created_by, owner) ';

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
    }

    public function insertModuleCatalogRow(
        ModuleBasicInfoDto $basic,
        string $tierValue,
        int $tierId,
        string $now,
        int $userId,
    ): int {
        $rawCatalogTable = $this->tablePrefix . 'core_module_records';
        $catalogTable = SqlIdentifierValidator::quote($rawCatalogTable);
        $allocatedId = SqlModuleCatalogIdAllocator::nextCustomModuleId($this->pdo, $this->tablePrefix);
        $hasOrigin = SqlTableSchemaHelper::hasColumn($this->pdo, $rawCatalogTable, 'origin');
        $originCol = $hasOrigin ? 'origin, ' : '';
        $originVal = $hasOrigin ? ':origin, ' : '';

        $sql = "INSERT INTO {$catalogTable} "
            . "(id, {$originCol}type, name, label, route_url, api_endpoint, icon_class, version, is_active, "
            . 'has_list, has_grid, has_calendar, has_kanban, has_gantt, default_view, '
            . 'default_create_mode, create_presentation_mode, description, table_name, '
            . 'table_alias, primary_key, allowed_hosts, tier, special_access, created_at, '
            . 'updated_at, created_by, owner) '
            . "VALUES (:id, {$originVal}:type, :name, :label, :route, :api, :icon, :ver, 1, "
            . ':has_list, :has_grid, :has_cal, :has_kan, :has_gantt, :def_view, '
            . ':def_create, :pres_mode, :desc, :table, :alias, :pk, :hosts, :tier, '
            . ':special, :created_at, :updated_at, :uid_cby, :uid_owner)';
        $params = [
            ':id' => $allocatedId, ':type' => $basic->type, ':name' => $basic->name, ':label' => $basic->label,
            ':route' => $basic->routeUrl, ':api' => "/api/v1/{$tierValue}/user/engine/{$basic->name}",
            ':icon' => $basic->iconClass, ':ver' => $basic->version,
            ':has_list' => in_array('list', $basic->supportedViews, true) ? 1 : 0,
            ':has_grid' => in_array('grid', $basic->supportedViews, true) ? 1 : 0,
            ':has_cal' => in_array('calendar', $basic->supportedViews, true) ? 1 : 0,
            ':has_kan' => in_array('kanban', $basic->supportedViews, true) ? 1 : 0,
            ':has_gantt' => in_array('gantt', $basic->supportedViews, true) ? 1 : 0,
            ':def_view' => $basic->defaultView, ':def_create' => $basic->defaultCreateMode,
            ':pres_mode' => $basic->createPresentationMode, ':desc' => $basic->description,
            ':table' => $basic->tableName, ':alias' => $basic->tableAlias, ':pk' => 'id',
            ':hosts' => json_encode([$tierId]), ':tier' => $tierValue,
            ':special' => $basic->specialAccess, ':created_at' => $now, ':updated_at' => $now,
            ':uid_cby' => $userId, ':uid_owner' => $userId,
        ];
        if ($hasOrigin) {
            $params[':origin'] = 'custom';
        }
        $this->pdo->prepare($sql)->execute($params);

        return $allocatedId;
    }

    public function updateModuleCatalogRow(
        int $moduleId,
        ModuleBasicInfoDto $basic,
        string $tierValue,
        string $now,
    ): void {
        $stmt = $this->pdo->prepare(
            "UPDATE {$this->tablePrefix}core_module_records SET label = :label, icon_class = :icon, "
            . 'default_view = :def_view, default_create_mode = :def_create, '
            . 'create_presentation_mode = :pres_mode, has_list = :has_list, has_grid = :has_grid, '
            . 'has_calendar = :has_cal, has_kanban = :has_kan, has_gantt = :has_gantt, '
            . 'description = :desc, tier = :tier, updated_at = :updated_at WHERE id = :id'
        );
        $stmt->execute([
            ':label' => $basic->label, ':icon' => $basic->iconClass, ':def_view' => $basic->defaultView,
            ':def_create' => $basic->defaultCreateMode, ':pres_mode' => $basic->createPresentationMode,
            ':has_list' => in_array('list', $basic->supportedViews, true) ? 1 : 0,
            ':has_grid' => in_array('grid', $basic->supportedViews, true) ? 1 : 0,
            ':has_cal' => in_array('calendar', $basic->supportedViews, true) ? 1 : 0,
            ':has_kan' => in_array('kanban', $basic->supportedViews, true) ? 1 : 0,
            ':has_gantt' => in_array('gantt', $basic->supportedViews, true) ? 1 : 0,
            ':desc' => $basic->description, ':tier' => $tierValue, ':updated_at' => $now, ':id' => $moduleId,
        ]);
    }

    public function updateDefaultFilter(int $moduleId, ModuleFilterDto $filter, string $now): void
    {
        $uFlt = $this->pdo->prepare(
            "UPDATE {$this->tablePrefix}core_filter_records SET visible_fields = :vis, "
            . 'default_sort = :sort, default_order = :ord, updated_at = :upd '
            . 'WHERE module_id = :mid AND is_default = 1'
        );
        $uFlt->execute([
            ':vis' => json_encode($filter->visibleFields), ':sort' => $filter->defaultSort,
            ':ord' => $filter->defaultOrder, ':upd' => $now, ':mid' => $moduleId,
        ]);
    }

    public function insertSectionRecords(int $moduleId, array $sections, int $userId, string $now): array
    {
        [$secMap, $sort] = [[], 10];
        $stmt = $this->prepareSectionInsert();
        foreach ($sections as $sec) {
            $stmt->execute([
                ':mid' => $moduleId, ':name' => $sec->name, ':label' => $sec->label, ':icon' => $sec->iconClass,
                ':sort' => $sec->sortOrder > 0 ? $sec->sortOrder : $sort, ':def' => $sec->isDefault ? 1 : 0,
                ':created_at' => $now, ':updated_at' => $now, ':s_cby' => $userId, ':s_owner' => $userId,
            ]);
            $secMap[$sec->name] = (int) $this->pdo->lastInsertId();
            $sort += 10;
        }

        return $secMap;
    }

    public function upsertSectionRecord(
        int $moduleId,
        ModuleSectionDto $section,
        int $existingId,
        int $resolvedSort,
        int $userId,
        string $now,
    ): int {
        if ($existingId > 0) {
            $uSec = $this->pdo->prepare(
                "UPDATE {$this->tablePrefix}core_section_records SET label = :label, "
                . 'icon_class = :icon, sort_order = :sort, updated_at = :upd WHERE id = :id AND module_id = :mid'
            );
            $uSec->execute([
                ':label' => $section->label, ':icon' => $section->iconClass,
                ':sort' => $resolvedSort, ':upd' => $now, ':id' => $existingId, ':mid' => $moduleId,
            ]);

            return $existingId;
        }

        $this->prepareSectionInsert()->execute([
            ':mid' => $moduleId, ':name' => $section->name, ':label' => $section->label,
            ':icon' => $section->iconClass, ':sort' => $resolvedSort, ':def' => (int) $section->isDefault,
            ':created_at' => $now, ':updated_at' => $now, ':s_cby' => $userId, ':s_owner' => $userId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function loadOwnedSections(int $moduleId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name FROM {$this->tablePrefix}core_section_records WHERE module_id = :mid"
        );
        $stmt->execute([':mid' => $moduleId]);
        /** @var list<array{id: int|string, name: string}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        [$owned, $byName] = [[], []];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $owned[$id] = true;
            $byName[(string) $row['name']] = $id;
        }

        return [$owned, $byName];
    }

    public function loadOwnedFieldIdsByKey(int $moduleId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, field_key FROM {$this->tablePrefix}core_field_records WHERE module_id = :mid"
        );
        $stmt->execute([':mid' => $moduleId]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string) ($row['field_key'] ?? '');
            if ($key !== '') {
                $map[$key] = (int) ($row['id'] ?? 0);
            }
        }
        $stmt->closeCursor();

        return $map;
    }

    public function insertFieldRecords(int $moduleId, array $preparedFields, int $userId, string $now): void
    {
        [$oCol, $oVal] = $this->customOriginSql('core_field_records');
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->tablePrefix}core_field_records "
            . "({$oCol}module_id, field_key, column_expression, label, uitype_id, is_sortable, is_filterable, "
            . 'is_mandatory, is_unique, is_system, is_readonly, is_summary, is_quick_create, is_global_search, '
            . 'sort_order, section_id, picklist_id, relation_module, relation_table, relation_key, relation_label, '
            . 'filter_options, validation_rules, default_value, placeholder, hidden_views, special_access, '
            . 'created_at, updated_at, created_by, owner) '
            . "VALUES ({$oVal}:mid, :key, :col, :label, :uid, :sortable, :filterable, :mandatory, :unique, :sys, :ro, "
            . ':sum, :qc, :gs, :sort, :sec, :picklist, :rel_mod, :rel_tbl, :rel_key, :rel_lbl, :opts, :rules, '
            . ':def, :place, :hidden, 1, :created_at, :updated_at, :fld_cby, :fld_owner)'
        );
        foreach ($preparedFields as $item) {
            $this->executeFieldInsert($stmt, $moduleId, $item['field'], $item, $userId, $now);
        }
    }

    public function updateFieldRecords(int $moduleId, array $preparedUpdates, string $now): void
    {
        if ($preparedUpdates === []) {
            return;
        }
        $uField = $this->pdo->prepare(
            "UPDATE {$this->tablePrefix}core_field_records SET label = :label, section_id = :sec, "
            . 'is_mandatory = :mand, is_unique = :uniq, is_sortable = :sortable, is_filterable = :filterable, '
            . 'is_summary = :sum, is_quick_create = :qc, is_global_search = :gs, default_value = :def, '
            . 'placeholder = :place, sort_order = :sort, updated_at = :upd WHERE id = :id AND module_id = :mid'
        );
        foreach ($preparedUpdates as $item) {
            $this->executeFieldUpdate($uField, $moduleId, $item, $now);
        }
    }

    /**
     * @param array{field: ModuleFieldDto, fieldId: int, secId: ?int, sort: int} $item
     */
    private function executeFieldUpdate(
        PDOStatement $uField,
        int $moduleId,
        array $item,
        string $now,
    ): void {
        $f = $item['field'];
        $uField->execute([
            ':label' => $f->label, ':sec' => $item['secId'],
            ':mand' => (int) $f->isMandatory, ':uniq' => (int) $f->isUnique,
            ':sortable' => (int) $f->isSortable, ':filterable' => (int) $f->isFilterable,
            ':sum' => (int) $f->isSummary, ':qc' => (int) $f->isQuickCreate,
            ':gs' => (int) $f->isGlobalSearch, ':def' => $f->defaultValue,
            ':place' => $f->placeholder, ':sort' => $f->sortOrder > 0 ? $f->sortOrder : $item['sort'],
            ':upd' => $now, ':id' => $item['fieldId'], ':mid' => $moduleId,
        ]);
    }

    public function deleteFieldRecord(int $moduleId, int $fieldId): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$this->tablePrefix}core_field_records WHERE id = :id AND module_id = :mid"
        );
        $stmt->execute([':id' => $fieldId, ':mid' => $moduleId]);
    }

    public function insertFilterRecords(int $moduleId, array $filters, int $userId, string $now): void
    {
        [$oCol, $oVal] = $this->customOriginSql('core_filter_records');
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->tablePrefix}core_filter_records "
            . "({$oCol}module_id, name, label, icon_class, visible_fields, default_sort, default_order, per_page, "
            . 'is_default, is_system, scope, conditions, ' . self::AUDIT_COLUMNS_SQL
            . "VALUES ({$oVal}:mid, :name, :label, :icon, :vis, :sort, :ord, :per, :def, 0, :scope, :cond, 1, "
            . ':created_at, :updated_at, :flt_cby, :flt_owner)'
        );
        foreach ($filters as $flt) {
            $stmt->execute([
                ':mid' => $moduleId, ':name' => $flt->name, ':label' => $flt->label,
                ':icon' => $flt->iconClass, ':vis' => json_encode($flt->visibleFields),
                ':sort' => $flt->defaultSort, ':ord' => $flt->defaultOrder, ':per' => $flt->perPage,
                ':def' => $flt->isDefault ? 1 : 0, ':scope' => $flt->scope,
                ':cond' => $flt->conditions !== null ? json_encode($flt->conditions) : null,
                ':created_at' => $now, ':updated_at' => $now, ':flt_cby' => $userId, ':flt_owner' => $userId,
            ]);
        }
    }

    public function loadTargetModuleIdsByNames(array $names): array
    {
        if ($names === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($names), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id, name FROM {$this->tablePrefix}core_module_records WHERE LOWER(name) IN ({$ph})"
        );
        $stmt->execute($names);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = strtolower(trim((string) ($row['name'] ?? '')));
            if ($slug !== '') {
                $map[$slug] = (int) ($row['id'] ?? 0);
            }
        }
        $stmt->closeCursor();

        return $map;
    }

    public function insertRelationRecords(int $moduleId, array $preparedRelations, int $userId, string $now): void
    {
        if ($preparedRelations === []) {
            return;
        }
        [$oCol, $oVal] = $this->customOriginSql('core_relation_1m_records');
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->tablePrefix}core_relation_1m_records "
            . "({$oCol}name, label, source_module_id, target_module_id, target_field_key, relation_type, view_scope, "
            . 'record_limit, is_active, sort_order, visible_fields, ' . self::AUDIT_COLUMNS_SQL
            . "VALUES ({$oVal}:name, :label, :src_mid, :tgt_mid, :tgt_key, :type, :scope, 20, 1, :sort, :vis, 1, "
            . ':created_at, :updated_at, :rel_cby, :rel_owner)'
        );
        foreach ($preparedRelations as $item) {
            $rel = $item['relation'];
            $stmt->execute([
                ':name' => $rel->name, ':label' => $rel->label, ':src_mid' => $moduleId,
                ':tgt_mid' => $item['targetId'], ':tgt_key' => $rel->targetFieldKey, ':type' => $rel->relationType,
                ':scope' => 'detail', ':sort' => $item['sort'],
                ':vis' => !empty($rel->visibleFields) ? json_encode($rel->visibleFields) : null,
                ':created_at' => $now, ':updated_at' => $now, ':rel_cby' => $userId, ':rel_owner' => $userId,
            ]);
        }
    }

    private function prepareSectionInsert(): PDOStatement
    {
        [$oCol, $oVal] = $this->customOriginSql('core_section_records');

        return $this->pdo->prepare(
            "INSERT INTO {$this->tablePrefix}core_section_records "
            . "({$oCol}module_id, name, label, icon_class, sort_order, is_active, is_default, "
            . self::AUDIT_COLUMNS_SQL
            . "VALUES ({$oVal}:mid, :name, :label, :icon, :sort, 1, :def, 1, "
            . ':created_at, :updated_at, :s_cby, :s_owner)'
        );
    }

    /** @return array{0: string, 1: string} */
    private function customOriginSql(string $tableSuffix): array
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $this->tablePrefix . $tableSuffix, 'origin')
            ? ['origin, ', "'custom', "]
            : ['', ''];
    }

    /**
     * @param array{secId: ?int, uitypeId: int, colExpr: string, sort: int} $ctx
     */
    private function executeFieldInsert(
        PDOStatement $stmt,
        int $moduleId,
        ModuleFieldDto $field,
        array $ctx,
        int $userId,
        string $now,
    ): void {
        $stmt->execute([
            ':mid' => $moduleId, ':key' => $field->fieldKey, ':col' => $ctx['colExpr'],
            ':label' => $field->label, ':uid' => $ctx['uitypeId'],
            ':sortable' => $field->isSortable ? 1 : 0, ':filterable' => $field->isFilterable ? 1 : 0,
            ':mandatory' => $field->isMandatory ? 1 : 0, ':unique' => $field->isUnique ? 1 : 0,
            ':sys' => $field->isSystem ? 1 : 0, ':ro' => $field->isReadonly ? 1 : 0,
            ':sum' => $field->isSummary ? 1 : 0, ':qc' => $field->isQuickCreate ? 1 : 0,
            ':gs' => $field->isGlobalSearch ? 1 : 0,
            ':sort' => $field->sortOrder > 0 ? $field->sortOrder : $ctx['sort'],
            ':sec' => $ctx['secId'], ':picklist' => $field->picklistId,
            ':rel_mod' => $field->relationModule, ':rel_tbl' => $field->relationTable,
            ':rel_key' => $field->relationKey, ':rel_lbl' => $field->relationLabel,
            ':opts' => !empty($field->options) ? json_encode($field->options) : null,
            ':rules' => !empty($field->validationRules) ? json_encode($field->validationRules) : null,
            ':def' => $field->defaultValue, ':place' => $field->placeholder, ':hidden' => $field->hiddenViews,
            ':created_at' => $now, ':updated_at' => $now, ':fld_cby' => $userId, ':fld_owner' => $userId,
        ]);
    }
}
