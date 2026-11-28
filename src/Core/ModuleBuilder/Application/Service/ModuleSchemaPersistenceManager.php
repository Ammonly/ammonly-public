<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\ModuleBuilder\Domain\Exception\ModuleBuilderException;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFilterDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleRelationDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleSectionDto;
use App\Core\ModuleBuilder\Domain\Service\UiTypeMetadataCatalog;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOStatement;

/**
 * Handles database persistence and synchronization of module sections, fields, filters, and relations.
 * Enforces strict module ownership verification on all caller-supplied section IDs.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final readonly class ModuleSchemaPersistenceManager
{
    private const string AUDIT_COLUMNS_SQL = 'special_access, created_at, updated_at, created_by, owner) ';

    private string $tablePrefix;

    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * @param list<ModuleSectionDto> $sections
     * @return array<string, int>
     */
    public function insertSections(int $moduleId, array $sections, int $userId, string $now): array
    {
        $secMap = [];
        $sort = 10;
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->tablePrefix}core_section_records "
            . '(module_id, name, label, icon_class, sort_order, is_active, is_default, '
            . self::AUDIT_COLUMNS_SQL
            . 'VALUES (:mid, :name, :label, :icon, :sort, 1, :def, 1, :created_at, :updated_at, :s_cby, :s_owner)'
        );
        foreach ($sections as $sec) {
            $stmt->execute([
                ':mid' => $moduleId, ':name' => $sec->name, ':label' => $sec->label,
                ':icon' => $sec->iconClass, ':sort' => $sec->sortOrder > 0 ? $sec->sortOrder : $sort,
                ':def' => $sec->isDefault ? 1 : 0, ':created_at' => $now, ':updated_at' => $now,
                ':s_cby' => $userId, ':s_owner' => $userId,
            ]);
            $secMap[$sec->name] = (int) $this->pdo->lastInsertId();
            $sort += 10;
        }

        return $secMap;
    }

    /**
     * @param list<ModuleFieldDto> $fields
     * @param array<string, int>   $secMap
     */
    public function insertFields(
        int $moduleId, array $fields, array $secMap, string $tableAlias, int $userId, string $now
    ): void {
        $firstSecId = array_first($secMap);
        $ownedSectionIds = $this->loadOwnedSectionIds($moduleId);
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->tablePrefix}core_field_records "
            . '(module_id, field_key, column_expression, label, uitype_id, is_sortable, is_filterable, '
            . 'is_mandatory, is_unique, is_system, is_readonly, is_summary, is_quick_create, is_global_search, '
            . 'sort_order, section_id, picklist_id, relation_module, relation_table, relation_key, relation_label, '
            . 'filter_options, validation_rules, default_value, placeholder, hidden_views, special_access, '
            . 'created_at, updated_at, created_by, owner) '
            . 'VALUES (:mid, :key, :col, :label, :uid, :sortable, :filterable, :mandatory, :unique, :sys, :ro, '
            . ':sum, :qc, :gs, :sort, :sec, :picklist, :rel_mod, :rel_tbl, :rel_key, :rel_lbl, :opts, :rules, '
            . ':def, :place, :hidden, 1, :created_at, :updated_at, :fld_cby, :fld_owner)'
        );

        $sort = 10;
        foreach ($fields as $field) {
            $field->validateIdentifiers($this->tablePrefix);
            $secId = $this->resolveFieldSectionId($moduleId, $field, $secMap, $firstSecId, $ownedSectionIds);
            $this->executeInsertField($stmt, $field, [
                'moduleId' => $moduleId, 'secId' => $secId,
                'uitypeId' => $this->resolveFieldUitypeId($field),
                'colExpr' => $this->resolveFieldColumnExpression($field, $tableAlias),
                'sort' => $sort, 'userId' => $userId, 'now' => $now,
            ]);
            $sort += 10;
        }
    }

    /** @param list<ModuleFilterDto> $filters */
    public function insertFilters(int $moduleId, array $filters, int $userId, string $now): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->tablePrefix}core_filter_records "
            . '(module_id, name, label, icon_class, visible_fields, default_sort, default_order, per_page, '
            . 'is_default, is_system, scope, conditions, ' . self::AUDIT_COLUMNS_SQL
            . 'VALUES (:mid, :name, :label, :icon, :vis, :sort, :ord, :per, :def, 0, :scope, :cond, 1, '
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

    /** @param list<ModuleRelationDto> $relations */
    public function insertRelations(int $moduleId, array $relations, int $userId, string $now): void
    {
        $findMod = $this->pdo->prepare(
            "SELECT id FROM {$this->tablePrefix}core_module_records WHERE name = :name LIMIT 1"
        );
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$this->tablePrefix}core_relation_1m_records "
            . '(name, label, source_module_id, target_module_id, target_field_key, relation_type, view_scope, '
            . 'record_limit, is_active, sort_order, visible_fields, ' . self::AUDIT_COLUMNS_SQL
            . 'VALUES (:name, :label, :src_mid, :tgt_mid, :tgt_key, :type, :scope, 20, 1, :sort, :vis, 1, '
            . ':created_at, :updated_at, :rel_cby, :rel_owner)'
        );
        $sort = 10;
        foreach ($relations as $rel) {
            $findMod->execute([':name' => $rel->targetModule]);
            $tgtId = $findMod->fetchColumn();
            if ($tgtId === false) {
                continue;
            }
            $stmt->execute([
                ':name' => $rel->name, ':label' => $rel->label, ':src_mid' => $moduleId,
                ':tgt_mid' => (int) $tgtId, ':tgt_key' => $rel->targetFieldKey, ':type' => $rel->relationType,
                ':scope' => 'detail', ':sort' => $rel->sortOrder > 0 ? $rel->sortOrder : $sort,
                ':vis' => !empty($rel->visibleFields) ? json_encode($rel->visibleFields) : null,
                ':created_at' => $now, ':updated_at' => $now, ':rel_cby' => $userId, ':rel_owner' => $userId,
            ]);
            $sort += 10;
        }
    }

    /**
     * @param list<ModuleSectionDto> $sections
     * @return array<string, int>
     */
    public function syncSections(int $moduleId, array $sections, int $userId, string $now): array
    {
        $secMap = [];
        $ownedSectionIds = $this->loadOwnedSectionIds($moduleId);
        $uSec = $this->pdo->prepare(
            "UPDATE {$this->tablePrefix}core_section_records SET label = :label, "
            . 'icon_class = :icon, sort_order = :sort, updated_at = :upd WHERE id = :id AND module_id = :mid'
        );
        $iSec = $this->pdo->prepare(
            "INSERT INTO {$this->tablePrefix}core_section_records "
            . '(module_id, name, label, icon_class, sort_order, is_active, is_default, '
            . self::AUDIT_COLUMNS_SQL
            . 'VALUES (:mid, :name, :label, :icon, :sort, 1, :def, 1, :created_at, :updated_at, :s_cby, :s_owner)'
        );
        $fSec = $this->pdo->prepare(
            "SELECT id FROM {$this->tablePrefix}core_section_records WHERE module_id = :mid AND name = :name LIMIT 1"
        );

        $sort = 10;
        foreach ($sections as $sec) {
            $secId = $this->resolveExistingSectionId($fSec, $moduleId, $sec, $ownedSectionIds);
            $resolvedSort = $sec->sortOrder > 0 ? $sec->sortOrder : $sort;
            if ($secId > 0) {
                $uSec->execute([
                    ':label' => $sec->label, ':icon' => $sec->iconClass,
                    ':sort' => $resolvedSort, ':upd' => $now, ':id' => $secId, ':mid' => $moduleId,
                ]);
                $secMap[$sec->name] = $secId;
            } else {
                $iSec->execute([
                    ':mid' => $moduleId, ':name' => $sec->name, ':label' => $sec->label,
                    ':icon' => $sec->iconClass, ':sort' => $resolvedSort, ':def' => (int) $sec->isDefault,
                    ':created_at' => $now, ':updated_at' => $now, ':s_cby' => $userId, ':s_owner' => $userId,
                ]);
                $newId = (int) $this->pdo->lastInsertId();
                $secMap[$sec->name] = $newId;
                $ownedSectionIds[$newId] = true;
            }
            $sort += 10;
        }

        return $secMap;
    }

    /**
     * @param list<ModuleFieldDto> $fields
     * @param array<string, int>   $secMap
     */
    public function syncFields(
        int $moduleId, array $fields, array $secMap, string $tableAlias, int $userId, string $now
    ): void {
        $firstSecId = array_first($secMap);
        $ownedSectionIds = $this->loadOwnedSectionIds($moduleId);
        $uField = $this->pdo->prepare(
            "UPDATE {$this->tablePrefix}core_field_records SET label = :label, section_id = :sec, "
            . 'is_mandatory = :mand, is_unique = :uniq, is_sortable = :sortable, is_filterable = :filterable, '
            . 'is_summary = :sum, is_quick_create = :qc, is_global_search = :gs, default_value = :def, '
            . 'placeholder = :place, sort_order = :sort, updated_at = :upd WHERE id = :id AND module_id = :mid'
        );
        $fField = $this->pdo->prepare(
            "SELECT id FROM {$this->tablePrefix}core_field_records WHERE module_id = :mid AND field_key = :key LIMIT 1"
        );

        $sort = 10;
        $newFields = [];
        foreach ($fields as $field) {
            $field->validateIdentifiers($this->tablePrefix);
            $secId = $this->resolveFieldSectionId($moduleId, $field, $secMap, $firstSecId, $ownedSectionIds);
            $fieldId = $this->resolveExistingFieldId($fField, $moduleId, $field);
            if ($fieldId !== null) {
                $this->executeUpdateField($uField, $field, $secId, $sort, $now, $moduleId, $fieldId);
            } else {
                $newFields[] = $field;
            }
            $sort += 10;
        }

        if ($newFields !== []) {
            $this->insertFields($moduleId, $newFields, $secMap, $tableAlias, $userId, $now);
        }
    }

    /** Deletes a field belonging strictly to the target module. */
    public function deleteField(int $moduleId, int $fieldId): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$this->tablePrefix}core_field_records WHERE id = :id AND module_id = :mid"
        );
        $stmt->execute([':id' => $fieldId, ':mid' => $moduleId]);
    }

    /** @param array<int, true> $ownedSectionIds */
    private function resolveExistingSectionId(
        PDOStatement $fSec, int $moduleId, ModuleSectionDto $sec, array $ownedSectionIds
    ): int {
        if ($sec->id !== null && $sec->id > 0) {
            return $this->assertOwnedSectionId($moduleId, $sec->id, $ownedSectionIds);
        }
        $fSec->execute([':mid' => $moduleId, ':name' => $sec->name]);
        $found = $fSec->fetchColumn();

        return $found !== false ? (int) $found : 0;
    }

    /** @return array<int, true> */
    private function loadOwnedSectionIds(int $moduleId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM {$this->tablePrefix}core_section_records WHERE module_id = :mid"
        );
        $stmt->execute([':mid' => $moduleId]);
        /** @var list<int|string> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        $owned = [];
        foreach ($rows as $rowId) {
            $owned[(int) $rowId] = true;
        }

        return $owned;
    }

    /** @param array<int, true> $ownedSectionIds */
    private function assertOwnedSectionId(int $moduleId, int $sectionId, array $ownedSectionIds): int
    {
        if ($sectionId <= 0 || !isset($ownedSectionIds[$sectionId])) {
            throw new ModuleBuilderException("Section ID {$sectionId} does not belong to module ID {$moduleId}.");
        }

        return $sectionId;
    }

    /**
     * @param array<string, int> $secMap
     * @param array<int, true>   $ownedSectionIds
     */
    private function resolveFieldSectionId(
        int $moduleId, ModuleFieldDto $field, array $secMap, ?int $firstSecId, array $ownedSectionIds
    ): ?int {
        $candidate = null;
        if ($field->sectionName !== null && isset($secMap[$field->sectionName])) {
            $candidate = $secMap[$field->sectionName];
        } elseif ($field->sectionId !== null) {
            $candidate = $field->sectionId;
        } elseif ($firstSecId !== null) {
            $candidate = $firstSecId;
        }

        return $candidate !== null ? $this->assertOwnedSectionId($moduleId, $candidate, $ownedSectionIds) : null;
    }

    private function resolveExistingFieldId(PDOStatement $fField, int $moduleId, ModuleFieldDto $field): ?int
    {
        if ($field->id !== null && $field->id > 0) {
            return $field->id;
        }
        $fField->execute([':mid' => $moduleId, ':key' => $field->fieldKey]);
        $found = $fField->fetchColumn();

        return $found !== false ? (int) $found : null;
    }

    private function resolveFieldUitypeId(ModuleFieldDto $field): int
    {
        if ($field->uitypeId !== null && $field->uitypeId > 0) {
            return $field->uitypeId;
        }
        $meta = UiTypeMetadataCatalog::get($field->uitypeName);

        return $meta !== null ? (int) $meta['id'] : 1001;
    }

    private function resolveFieldColumnExpression(ModuleFieldDto $field, string $tableAlias): string
    {
        if ($field->columnExpression !== '') {
            return $field->columnExpression;
        }

        return ($tableAlias !== '' ? $tableAlias . '.' : '') . $field->fieldKey;
    }

    /**
     * @param array{
     *     moduleId: int, secId: ?int, uitypeId: int,
     *     colExpr: string, sort: int, userId: int, now: string
     * } $ctx
     */
    private function executeInsertField(PDOStatement $stmt, ModuleFieldDto $field, array $ctx): void
    {
        $stmt->execute([
            ':mid' => $ctx['moduleId'], ':key' => $field->fieldKey, ':col' => $ctx['colExpr'],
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
            ':created_at' => $ctx['now'], ':updated_at' => $ctx['now'],
            ':fld_cby' => $ctx['userId'], ':fld_owner' => $ctx['userId'],
        ]);
    }

    private function executeUpdateField(
        PDOStatement $uField, ModuleFieldDto $field, ?int $secId, int $sort, string $now, int $moduleId, int $fieldId
    ): void {
        $uField->execute([
            ':label' => $field->label, ':sec' => $secId,
            ':mand' => $field->isMandatory ? 1 : 0, ':uniq' => $field->isUnique ? 1 : 0,
            ':sortable' => $field->isSortable ? 1 : 0, ':filterable' => $field->isFilterable ? 1 : 0,
            ':sum' => $field->isSummary ? 1 : 0, ':qc' => $field->isQuickCreate ? 1 : 0,
            ':gs' => $field->isGlobalSearch ? 1 : 0, ':def' => $field->defaultValue,
            ':place' => $field->placeholder, ':sort' => $field->sortOrder > 0 ? $field->sortOrder : $sort,
            ':upd' => $now, ':id' => $fieldId, ':mid' => $moduleId,
        ]);
    }
}
