<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\ModuleBuilder\Domain\Exception\ModuleBuilderException;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFilterDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleRelationDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleSectionDto;
use App\Core\ModuleBuilder\Domain\Repository\ModuleBuilderCatalogRepositoryInterface;
use App\Core\ModuleBuilder\Infrastructure\Repository\SqlModuleBuilderCatalogRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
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
    private ModuleBuilderCatalogRepositoryInterface $repository;
    private ModuleBuilderMetadataCatalog $catalog;

    public function __construct(
        PDO|ModuleBuilderCatalogRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        ?ModuleBuilderMetadataCatalog $catalog = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $pdo instanceof ModuleBuilderCatalogRepositoryInterface
            ? $pdo
            : new SqlModuleBuilderCatalogRepository($pdo, $this->tablePrefix);
        $this->catalog = $catalog ?? new ModuleBuilderMetadataCatalog($this->repository, $this->tablePrefix);
    }

    public function getModuleDefinition(int $moduleId): ModuleDefinitionDto
    {
        $bundle = $this->repository->findModuleDefinitionRows($moduleId);
        if ($bundle === null) {
            throw new ModuleBuilderException("Module ID {$moduleId} not found.");
        }

        $basicInfo = $this->hydrateBasicInfo($bundle['module']);
        [$sections, $secIdToName] = $this->hydrateSections($bundle['sections']);
        $fields = array_map(
            fn(array $row): ModuleFieldDto => $this->mapFieldRowToDto($row, $secIdToName),
            $bundle['fields']
        );
        $filters = array_map($this->mapFilterRowToDto(...), $bundle['filters']);
        $relations = array_map($this->mapRelationRowToDto(...), $bundle['relations']);

        return new ModuleDefinitionDto(
            basicInfo: $basicInfo,
            sections: $sections,
            fields: $fields,
            filters: $filters,
            relations: $relations,
            id: $moduleId
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getBuilderMetadata(): array
    {
        return $this->catalog->getBuilderMetadata();
    }

    /**
     * @param array<string, mixed> $modRow
     */
    private function hydrateBasicInfo(array $modRow): ModuleBasicInfoDto
    {
        $supportedViews = [];
        foreach (['list', 'grid', 'calendar', 'kanban', 'gantt'] as $view) {
            if (!empty($modRow['has_' . $view])) {
                $supportedViews[] = $view;
            }
        }
        $tableName = (string) $modRow['table_name'];
        $tierObj = AppTier::tryFromPrefix(TierRegistry::extractTablePrefix($tableName) ?? '');
        $tier = $tierObj !== null ? $tierObj->value : 'workspace';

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
     * @param list<array<string, mixed>> $rows
     * @return array{0: list<ModuleSectionDto>, 1: array<int, string>}
     */
    private function hydrateSections(array $rows): array
    {
        $sections = [];
        $secIdToName = [];
        foreach ($rows as $s) {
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
     * @param array<string, mixed> $fl
     */
    private function mapFilterRowToDto(array $fl): ModuleFilterDto
    {
        $vis = $this->decodeJsonList(!empty($fl['visible_fields']) ? (string) $fl['visible_fields'] : null);
        $cond = !empty($fl['conditions']) ? json_decode((string) $fl['conditions'], true) : null;

        return new ModuleFilterDto(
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

    /**
     * @param array<string, mixed> $rl
     */
    private function mapRelationRowToDto(array $rl): ModuleRelationDto
    {
        $rVis = $this->decodeJsonList(!empty($rl['visible_fields']) ? (string) $rl['visible_fields'] : null);

        return new ModuleRelationDto(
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
}
