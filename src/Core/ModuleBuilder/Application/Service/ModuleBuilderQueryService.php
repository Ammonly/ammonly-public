<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\ModuleBuilder\Domain\Exception\ModuleBuilderException;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFilterDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleRelationDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleSectionDto;
use PDO;

/**
 * Queries and reconstructs module definitions for the module builder.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final readonly class ModuleBuilderQueryService
{
    private const string DEFAULT_MODULE_ICON = 'bi bi-box-seam';
    private string $tablePrefix;
    private ModuleBuilderMetadataCatalog $catalog;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?ModuleBuilderMetadataCatalog $catalog = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->catalog = $catalog ?? new ModuleBuilderMetadataCatalog($this->pdo, $this->tablePrefix);
    }

    public function getModuleDefinition(int $moduleId): ModuleDefinitionDto
    {
        $basicInfo = $this->fetchBasicInfo($moduleId);
        [$sections, $secIdToName] = $this->fetchSections($moduleId);
        $fields = $this->fetchFields($moduleId, $secIdToName);
        $filters = $this->fetchFilters($moduleId);
        $relations = $this->fetchRelations($moduleId);

        return new ModuleDefinitionDto(
            basicInfo: $basicInfo,
            sections: $sections,
            fields: $fields,
            filters: $filters,
            relations: $relations,
            id: $moduleId
        );
    }

    public function getBuilderMetadata(): array
    {
        return $this->catalog->getBuilderMetadata();
    }

    private function fetchBasicInfo(int $moduleId): ModuleBasicInfoDto
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, type, name, label, route_url, api_endpoint, icon_class, version, " .
            'is_active, has_list, has_grid, has_calendar, has_kanban, has_gantt, ' .
            'default_view, default_create_mode, create_presentation_mode, description, ' .
            "table_name, table_alias, primary_key, special_access " .
            "FROM {$this->tablePrefix}core_module_records WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $moduleId]);
        $modRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($modRow === false) {
            throw new ModuleBuilderException("Module ID {$moduleId} not found.");
        }

        $supportedViews = [];
        if (!empty($modRow['has_list'])) {
            $supportedViews[] = 'list';
        }
        if (!empty($modRow['has_grid'])) {
            $supportedViews[] = 'grid';
        }
        if (!empty($modRow['has_calendar'])) {
            $supportedViews[] = 'calendar';
        }
        if (!empty($modRow['has_kanban'])) {
            $supportedViews[] = 'kanban';
        }
        if (!empty($modRow['has_gantt'])) {
            $supportedViews[] = 'gantt';
        }

        $tableName = (string) $modRow['table_name'];
        $tier = match (true) {
            str_starts_with($tableName, 'p_') => 'panel',
            str_starts_with($tableName, 'h_') => 'helpdesk',
            str_starts_with($tableName, 's_') => 'shop',
            default => 'crm',
        };

        return new ModuleBasicInfoDto(
            name: (string) $modRow['name'],
            label: (string) $modRow['label'],
            type: (string) $modRow['type'],
            routeUrl: (string) $modRow['route_url'],
            tableName: $tableName,
            tableAlias: (string) $modRow['table_alias'],
            iconClass: (string) ($modRow['icon_class'] ?? self::DEFAULT_MODULE_ICON),
            version: (string) ($modRow['version'] ?? '0.0.1'),
            description: isset($modRow['description']) ? (string) $modRow['description'] : null,
            supportedViews: $supportedViews,
            defaultView: (string) ($modRow['default_view'] ?? 'list'),
            defaultCreateMode: (string) ($modRow['default_create_mode'] ?? 'standard'),
            createPresentationMode: (string) ($modRow['create_presentation_mode'] ?? 'drawer'),
            specialAccess: (int) ($modRow['special_access'] ?? 1),
            tier: $tier
        );
    }

    /**
     * @return array{0: list<ModuleSectionDto>, 1: array<int, string>}
     */
    private function fetchSections(int $moduleId): array
    {
        $secStmt = $this->pdo->prepare(
            "SELECT id, name, label, icon_class, sort_order, is_default, is_active " .
            "FROM {$this->tablePrefix}core_section_records WHERE module_id = :id ORDER BY sort_order ASC, id ASC"
        );
        $secStmt->execute([':id' => $moduleId]);
        $sections = [];
        $secIdToName = [];
        while ($s = $secStmt->fetch(PDO::FETCH_ASSOC)) {
            $sections[] = new ModuleSectionDto(
                name: (string) $s['name'],
                label: (string) $s['label'],
                id: (int) $s['id'],
                iconClass: isset($s['icon_class']) ? (string) $s['icon_class'] : null,
                sortOrder: (int) $s['sort_order'],
                isDefault: !empty($s['is_default']),
                isActive: !empty($s['is_active'])
            );
            $secIdToName[(int) $s['id']] = (string) $s['name'];
        }

        return [$sections, $secIdToName];
    }

    /**
     * @param array<int, string> $secIdToName
     * @return list<ModuleFieldDto>
     */
    private function fetchFields(int $moduleId, array $secIdToName): array
    {
        $fldStmt = $this->pdo->prepare(
            "SELECT f.id, f.field_key, f.label, f.uitype_id, f.section_id, f.column_expression, " .
            'f.is_mandatory, f.is_unique, f.is_sortable, f.is_filterable, f.is_summary, ' .
            'f.is_quick_create, f.is_global_search, f.is_system, f.is_readonly, ' .
            'f.default_value, f.placeholder, f.hidden_views, f.picklist_id, f.relation_module, ' .
            'f.relation_table, f.relation_key, f.relation_label, f.filter_options, ' .
            "f.validation_rules, f.sort_order, u.name AS uitype_name, u.db_type AS sql_type " .
            "FROM {$this->tablePrefix}core_field_records f " .
            "JOIN {$this->tablePrefix}core_uitype_records u ON u.id = f.uitype_id " .
            "WHERE f.module_id = :id ORDER BY f.sort_order ASC, f.id ASC"
        );
        $fldStmt->execute([':id' => $moduleId]);
        $fields = [];
        while ($f = $fldStmt->fetch(PDO::FETCH_ASSOC)) {
            $fields[] = $this->mapFieldRowToDto($f, $secIdToName);
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $f
     * @param array<int, string>   $secIdToName
     */
    private function mapFieldRowToDto(array $f, array $secIdToName): ModuleFieldDto
    {
        $opts = $this->decodeJsonList(isset($f['filter_options']) ? (string) $f['filter_options'] : null);
        $rules = $this->decodeJsonMap(isset($f['validation_rules']) ? (string) $f['validation_rules'] : null);

        $secId = isset($f['section_id']) && is_numeric($f['section_id']) ? (int) $f['section_id'] : null;
        $secName = $secId !== null && isset($secIdToName[$secId]) ? $secIdToName[$secId] : null;

        return new ModuleFieldDto(
            fieldKey: (string) $f['field_key'],
            label: (string) $f['label'],
            uitypeName: (string) $f['uitype_name'],
            id: (int) $f['id'],
            uitypeId: (int) $f['uitype_id'],
            sectionName: $secName,
            sectionId: $secId,
            columnExpression: (string) $f['column_expression'],
            sqlType: (string) ($f['sql_type'] ?? 'VARCHAR(255)'),
            isMandatory: !empty($f['is_mandatory']),
            isUnique: !empty($f['is_unique']),
            isSortable: !empty($f['is_sortable']),
            isFilterable: !empty($f['is_filterable']),
            isSummary: !empty($f['is_summary']),
            isQuickCreate: !empty($f['is_quick_create']),
            isGlobalSearch: !empty($f['is_global_search']),
            isSystem: !empty($f['is_system']),
            isReadonly: !empty($f['is_readonly']),
            defaultValue: isset($f['default_value']) ? (string) $f['default_value'] : null,
            placeholder: isset($f['placeholder']) ? (string) $f['placeholder'] : null,
            hiddenViews: isset($f['hidden_views']) ? (string) $f['hidden_views'] : null,
            picklistId: isset($f['picklist_id']) && is_numeric($f['picklist_id']) ? (int) $f['picklist_id'] : null,
            relationModule: isset($f['relation_module']) ? (string) $f['relation_module'] : null,
            relationTable: isset($f['relation_table']) ? (string) $f['relation_table'] : null,
            relationKey: isset($f['relation_key']) ? (string) $f['relation_key'] : null,
            relationLabel: isset($f['relation_label']) ? (string) $f['relation_label'] : null,
            options: $opts,
            validationRules: $rules,
            sortOrder: (int) $f['sort_order']
        );
    }

    /**
     * @return list<string>
     */
    private function decodeJsonList(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $dec = json_decode($raw, true);

        return is_array($dec) ? array_values(array_map('strval', $dec)) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonMap(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $dec = json_decode($raw, true);

        return is_array($dec) ? $dec : [];
    }

    /**
     * @return list<ModuleFilterDto>
     */
    private function fetchFilters(int $moduleId): array
    {
        $fltStmt = $this->pdo->prepare(
            "SELECT id, name, label, icon_class, visible_fields, default_sort, default_order, " .
            "per_page, is_default, scope, conditions FROM {$this->tablePrefix}core_filter_records " .
            "WHERE module_id = :id ORDER BY is_default DESC, id ASC"
        );
        $fltStmt->execute([':id' => $moduleId]);
        $filters = [];
        while ($fl = $fltStmt->fetch(PDO::FETCH_ASSOC)) {
            $vis = [];
            if (!empty($fl['visible_fields'])) {
                $decV = json_decode((string) $fl['visible_fields'], true);
                if (is_array($decV)) {
                    $vis = array_values(array_map('strval', $decV));
                }
            }
            $cond = !empty($fl['conditions']) ? json_decode((string) $fl['conditions'], true) : null;

            $filters[] = new ModuleFilterDto(
                name: (string) $fl['name'],
                label: (string) $fl['label'],
                visibleFields: $vis,
                id: (int) $fl['id'],
                iconClass: (string) ($fl['icon_class'] ?? 'bi bi-filter'),
                defaultSort: (string) ($fl['default_sort'] ?? 'id'),
                defaultOrder: (string) ($fl['default_order'] ?? 'DESC'),
                perPage: (int) ($fl['per_page'] ?? 25),
                isDefault: !empty($fl['is_default']),
                scope: (string) ($fl['scope'] ?? 'public'),
                conditions: is_array($cond) ? $cond : null
            );
        }

        return $filters;
    }

    /**
     * @return list<ModuleRelationDto>
     */
    private function fetchRelations(int $moduleId): array
    {
        $relStmt = $this->pdo->prepare(
            "SELECT r.id, r.name, r.label, r.relation_type, r.target_field_key, r.sort_order, " .
            "r.visible_fields, r.is_active, m.name AS target_module " .
            "FROM {$this->tablePrefix}core_relation_1m_records r " .
            "JOIN {$this->tablePrefix}core_module_records m ON m.id = r.target_module_id " .
            "WHERE r.source_module_id = :id ORDER BY r.sort_order ASC, r.id ASC"
        );
        $relStmt->execute([':id' => $moduleId]);
        $relations = [];
        while ($rl = $relStmt->fetch(PDO::FETCH_ASSOC)) {
            $rVis = [];
            if (!empty($rl['visible_fields'])) {
                $decR = json_decode((string) $rl['visible_fields'], true);
                if (is_array($decR)) {
                    $rVis = array_values(array_map('strval', $decR));
                }
            }
            $relations[] = new ModuleRelationDto(
                name: (string) $rl['name'],
                label: (string) $rl['label'],
                targetModule: (string) $rl['target_module'],
                id: (int) $rl['id'],
                relationType: (string) ($rl['relation_type'] ?? '1:M'),
                targetFieldKey: (string) ($rl['target_field_key'] ?? 'parent_id'),
                visibleFields: $rVis,
                sortOrder: (int) $rl['sort_order'],
                isActive: !empty($rl['is_active'])
            );
        }

        return $relations;
    }
}
