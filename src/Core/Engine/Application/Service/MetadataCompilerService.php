<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Service\Support\PicklistBadgeMetadataResolver;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Compiles database metadata (modules, fields, sections, filters) into standalone
 * PHP cache files optimized for OPcache, achieving Zero-Query runtime reads (O(1)).
 */
final readonly class MetadataCompilerService
{
    private const string TABLE_MODULES = 'core_module_records';
    private const string TABLE_SECTIONS = 'core_section_records';
    private const string TABLE_FIELDS = 'core_field_records';
    private const string TABLE_UITYPES = 'core_uitype_records';
    private const string TABLE_FILTERS = 'core_filter_records';
    private const string TABLE_PICKLIST_VALUES = 'core_picklist_value_records';
    private const string TABLE_RELATIONS_1M = 'core_relation_1m_records';
    private const string TABLE_WIDGETS = 'core_widget_records';

    private string $tablePrefix;
    private MetadataCacheFileWriter $fileWriter;

    /** MetadataCompilerService constructor. */
    public function __construct(
        private PDO $pdo,
        private string $cacheDir,
        ?string $tablePrefix = null,
        ?MetadataCacheFileWriter $fileWriter = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $prefixTier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($prefixTier === null || $prefixTier->prefix() !== $resolvedPrefix) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Allowed prefixes: p_, h_, c_, s_.', $resolvedPrefix)
            );
        }

        $this->tablePrefix = $prefixTier->prefix();
        $this->fileWriter = $fileWriter ?? new MetadataCacheFileWriter();
    }

    /**
     * Compiles metadata for the given canonical application tier profile.
     *
     * @throws InvalidArgumentException When profile is not one of panel, helpdesk, crm, shop.
     */
    public function compile(string $profile, ?int $tierId = null): string
    {
        $tier = $this->resolveCanonicalTier($profile);
        $data = $this->fetchData($tier->value, $tierId);

        return $this->fileWriter->writeCompiledMetadata($this->cacheDir, $tier, $data);
    }

    /**
     * @return array<string, mixed>
     * @throws InvalidArgumentException When profile is not one of panel, helpdesk, crm, shop.
     */
    public function fetchData(string $profile, ?int $tierId = null): array
    {
        $tier = $this->resolveCanonicalTier($profile);
        $resolvedTier = $tierId ?? $tier->tierId();
        $sqlFilterTier = ($resolvedTier === 1 && $tierId === null) ? null : $resolvedTier;
        [$modulesByName, $modulesById] = $this->fetchModules($tier, $sqlFilterTier);
        $allowedModuleIds = array_keys($modulesById);
        $picklistValues = $this->fetchPicklistValues();
        [$fieldsByModule, $globalSearchFields] = $this->fetchFields($sqlFilterTier, $allowedModuleIds);

        return [
            'compiled_at'          => date('c'),
            'profile'              => $tier->value,
            'tier_id'              => $resolvedTier,
            'modules'              => $modulesByName,
            'modules_by_id'        => $modulesById,
            'sections'             => $this->fetchSections($sqlFilterTier, $allowedModuleIds),
            'fields'               => PicklistBadgeMetadataResolver::enrichCompiledModuleFields(
                $fieldsByModule,
                $picklistValues
            ),
            'global_search_fields' => PicklistBadgeMetadataResolver::enrichCompiledModuleFields(
                $globalSearchFields,
                $picklistValues
            ),
            'default_filters'      => $this->fetchDefaultFilters($sqlFilterTier, $allowedModuleIds),
            'picklist_values'      => $picklistValues,
            'uitypes'              => $this->fetchUiTypes(),
            'relations_1m'         => $this->fetchRelations1m($sqlFilterTier, $allowedModuleIds),
            'widgets'              => $this->fetchWidgets(),
        ];
    }

    private function resolveCanonicalTier(string $profile): AppTier
    {
        $tier = AppTier::tryFrom($profile);
        if ($tier === null) {
            throw new InvalidArgumentException(
                sprintf(
                    'Invalid metadata compilation profile "%s". Allowed profiles: panel, helpdesk, crm, shop.',
                    $profile
                )
            );
        }

        return $tier;
    }

    private function quoteTable(string $suffix): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . $suffix);
    }

    /** @return array{0: array<string, mixed>, 1: array<int, mixed>} */
    private function fetchModules(AppTier $activeTier, ?int $resolvedTier): array
    {
        $modulesByName = [];
        $modulesById = [];
        foreach ($this->fetchModuleRows($resolvedTier) as $row) {
            $name = (string) $row['name'];
            $id = (int) $row['id'];
            if ($this->shouldIndexByName($modulesByName[$name] ?? null, $row, $activeTier)) {
                $modulesByName[$name] = $row;
            }
            $sysKey = trim((string) ($row['system_key'] ?? ''));
            if ($sysKey !== '') {
                $modulesByName[$sysKey] = $row;
            }
            $rowTier = trim((string) ($row['tier'] ?? ''));
            if ($rowTier !== '') {
                $modulesByName[$rowTier . '.' . $name] = $row;
            }
            $modulesById[$id] = $row;
        }

        return [$modulesByName, $modulesById];
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchModuleRows(?int $resolvedTier): array
    {
        $modTable = $this->tablePrefix . self::TABLE_MODULES;
        $quotedModTable = SqlIdentifierValidator::quote($modTable);
        $baseCols = 'SELECT `id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`, `version`, '
            . '`is_active`, `has_list`, `has_grid`, `has_calendar`, `has_kanban`, `kanban_field_name`, `has_gantt`, '
            . '`has_inventory`, `has_tree`, `default_view`, `default_create_mode`, `create_presentation_mode`, '
            . '`description`, `table_name`, `table_alias`, `primary_key`, `allowed_hosts`';
        $selectSql = SqlModuleCatalogReader::buildModuleSelectSql($this->pdo, $modTable, $baseCols);
        $hasTierId = isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable)['tier_id']);
        $modSql = "{$selectSql} FROM {$quotedModTable} WHERE `is_active` = 1 ";
        $params = [];
        if ($resolvedTier !== null && $hasTierId) {
            $modSql .= 'AND (`tier_id` = :tier_id OR `tier_id` = 0) ';
            $params[':tier_id'] = $resolvedTier;
        }
        $stmt = $this->pdo->prepare($modSql . 'ORDER BY `id` ASC');
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$hasTierId) {
            foreach ($rows as &$row) {
                $row['tier_id'] ??= 0;
                $row['system_key'] ??= '';
                $row['is_panel_managed'] ??= 0;
                $row['tier'] ??= 'crm';
            }
        }

        return $rows;
    }

    private function isAllowedModule(?int $resolvedTier, array $allowedModuleIds, int $moduleId): bool
    {
        return $resolvedTier === null || $allowedModuleIds === [] || in_array($moduleId, $allowedModuleIds, true);
    }

    /**
     * @param array<int> $allowedModuleIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function fetchSections(?int $resolvedTier, array $allowedModuleIds): array
    {
        $sectionsTable = $this->quoteTable(self::TABLE_SECTIONS);
        $secStmt = $this->pdo->query(
            'SELECT `id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_active`, '
            . "`is_system`, `is_default` FROM {$sectionsTable} "
            . 'WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC'
        );
        $sections = [];
        foreach (($secStmt ? $secStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $sRow) {
            $mId = (int) $sRow['module_id'];
            if ($this->isAllowedModule($resolvedTier, $allowedModuleIds, $mId)) {
                $sections[$mId][] = $sRow;
            }
        }

        return $sections;
    }

    /**
     * @param array<int> $allowedModuleIds
     * @return array{0: array<int, array<int, array<string, mixed>>>, 1: array<int, array<int, array<string, mixed>>>}
     */
    private function fetchFields(?int $resolvedTier, array $allowedModuleIds): array
    {
        $fieldsTableName = $this->tablePrefix . self::TABLE_FIELDS;
        $uitypesTableName = $this->tablePrefix . self::TABLE_UITYPES;
        $quotedFields = SqlIdentifierValidator::quote($fieldsTableName);
        $quotedUitypes = SqlIdentifierValidator::quote($uitypesTableName);
        $extraSelect = $this->buildOptionalFieldColumnsSql($fieldsTableName, $uitypesTableName);
        $fieldSql = 'SELECT `f`.`id`, `f`.`module_id`, `f`.`field_key`, `f`.`column_expression`, `f`.`label`, '
            . '`f`.`is_sortable`, `f`.`is_filterable`, `f`.`is_mandatory`, `f`.`is_unique`, `f`.`is_system`, '
            . '`f`.`is_readonly`, `f`.`is_summary`, `f`.`is_quick_create`, `f`.`is_global_search`, `f`.`sort_order`, '
            . '`f`.`section_id`, `f`.`picklist_id`, `f`.`relation_module`, `f`.`relation_table`, `f`.`relation_key`, '
            . '`f`.`relation_label`, `f`.`relation_display`, `f`.`validation_rules`, `f`.`filter_options`, '
            . '`f`.`default_value`, `f`.`placeholder`, `f`.`hidden_views`, '
            . "`f`.`description`, `u`.`name` AS `uitype_name`{$extraSelect} "
            . "FROM {$quotedFields} `f` JOIN {$quotedUitypes} `u` ON `u`.`id` = `f`.`uitype_id` "
            . 'ORDER BY `f`.`sort_order` ASC, `f`.`id` ASC';
        $fStmt = $this->pdo->query($fieldSql);
        $fields = [];
        $globalSearch = [];
        foreach (($fStmt ? $fStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $fRow) {
            $mId = (int) $fRow['module_id'];
            if (!$this->isAllowedModule($resolvedTier, $allowedModuleIds, $mId)) {
                continue;
            }
            $fields[$mId][] = $fRow;
            if (!empty($fRow['is_global_search'])) {
                $globalSearch[$mId][] = $fRow;
            }
        }

        return [$fields, $globalSearch];
    }

    private function buildOptionalFieldColumnsSql(string $fieldsTable, string $uitypesTable): string
    {
        $fieldCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fieldsTable);
        $uitypeCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $uitypesTable);
        $parts = [];
        $optionalCols = [
            'special_access', 'is_encrypted', 'is_title', 'is_subtitle', 'icon_class',
            'is_editable_when_locked', 'input_pattern', 'ui_widget', 'duplicate_matcher', 'duplicate_mode',
        ];
        foreach ($optionalCols as $col) {
            if (isset($fieldCols[$col])) {
                $parts[] = '`f`.' . SqlIdentifierValidator::quote($col);
            }
        }
        if (isset($uitypeCols['icon_class'])) {
            $parts[] = '`u`.`icon_class` AS `uitype_icon_class`';
        }
        foreach (['is_searchable_type', 'supports_placeholder'] as $col) {
            if (isset($uitypeCols[$col])) {
                $parts[] = '`u`.' . SqlIdentifierValidator::quote($col);
            }
        }

        return $parts !== [] ? ', ' . implode(', ', $parts) : '';
    }

    /**
     * @param array<int> $allowedModuleIds
     * @return array<int, array<string, mixed>>
     */
    private function fetchDefaultFilters(?int $resolvedTier, array $allowedModuleIds): array
    {
        $rawTable = $this->tablePrefix . self::TABLE_FILTERS;
        $filtersTable = $this->quoteTable(self::TABLE_FILTERS);
        $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $rawTable, $filtersTable);
        $fltStmt = $this->pdo->query(
            'SELECT `id`, `module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, '
            . "`default_order`, `per_page`, `is_default`, `is_system`, `scope`, `owner`, {$coSelect}, `conditions` "
            . "FROM {$filtersTable} WHERE `is_default` = 1"
        );
        $defaultFilters = [];
        foreach (($fltStmt ? $fltStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $fltRow) {
            $mId = (int) $fltRow['module_id'];
            if ($this->isAllowedModule($resolvedTier, $allowedModuleIds, $mId)) {
                $defaultFilters[$mId] = $fltRow;
            }
        }

        return $defaultFilters;
    }

    /** @return array<int, array<int, array<string, mixed>>> */
    private function fetchPicklistValues(): array
    {
        $pvTable = $this->quoteTable(self::TABLE_PICKLIST_VALUES);
        $pvStmt = $this->pdo->query(
            'SELECT `id`, `picklist_id`, `value`, `label`, `color`, `icon_class`, `is_default`, `sort_order` '
            . "FROM {$pvTable} WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `label` ASC, `id` ASC"
        );
        $picklistValues = [];
        foreach (($pvStmt ? $pvStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $pvRow) {
            $picklistValues[(int) $pvRow['picklist_id']][] = $pvRow;
        }

        return $picklistValues;
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchUiTypes(): array
    {
        $uitypesTable = $this->quoteTable(self::TABLE_UITYPES);
        $uStmt = $this->pdo->query("SELECT `id`, `name`, `label` FROM {$uitypesTable} ORDER BY `label` ASC");

        return $uStmt ? $uStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /**
     * @param array<int> $allowedModuleIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function fetchRelations1m(?int $resolvedTier, array $allowedModuleIds): array
    {
        $relTable = $this->quoteTable(self::TABLE_RELATIONS_1M);
        $modTable = $this->quoteTable(self::TABLE_MODULES);
        $relStmt = $this->pdo->query(
            'SELECT `r`.`id`, `r`.`source_module_id`, `r`.`target_module_id`, `r`.`name`, `r`.`label`, '
            . '`r`.`target_field_key`, `relation_type`, `r`.`is_active`, `r`.`sort_order`, `r`.`visible_fields`, '
            . '`r`.`allowed_actions`, `sm`.`name` AS `source_module_name`, `tm`.`name` AS `target_module_name`, '
            . '`tm`.`route_url` AS `target_module_route`, `tm`.`icon_class` AS `target_module_icon` '
            . "FROM {$relTable} `r` JOIN {$modTable} `sm` ON `sm`.`id` = `r`.`source_module_id` "
            . "JOIN {$modTable} `tm` ON `tm`.`id` = `r`.`target_module_id` "
            . 'WHERE `r`.`is_active` = 1 ORDER BY `r`.`sort_order` ASC, `r`.`id` ASC'
        );
        $relations1m = [];
        foreach (($relStmt ? $relStmt->fetchAll(PDO::FETCH_ASSOC) : []) as $relRow) {
            $srcId = (int) $relRow['source_module_id'];
            if ($this->isAllowedModule($resolvedTier, $allowedModuleIds, $srcId)) {
                $relations1m[$srcId][] = $relRow;
            }
        }

        return $relations1m;
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchWidgets(): array
    {
        $widgetsTable = $this->quoteTable(self::TABLE_WIDGETS);
        $wSql = 'SELECT `id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`, `min_w`, '
            . '`max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`, `description`, '
            . "`default_params` FROM {$widgetsTable} WHERE `is_active` = 1 "
            . 'ORDER BY `category` ASC, `label` ASC, `id` ASC';
        $wStmt = $this->pdo->query($wSql);

        return $wStmt ? $wStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /**
     * @param array<string, mixed>|null $current
     * @param array<string, mixed>      $candidate
     */
    private function shouldIndexByName(?array $current, array $candidate, AppTier $activeTier): bool
    {
        if ($current === null) {
            return true;
        }
        $currTier = AppTier::tryFromProfile((string) ($current['tier'] ?? ''));
        $candTier = AppTier::tryFromProfile((string) ($candidate['tier'] ?? ''));
        if ($candTier === $activeTier) {
            return true;
        }

        $isCrmToHelpdesk = $currTier === AppTier::from('crm') && $candTier === AppTier::from('helpdesk');

        return $currTier !== $activeTier && !$isCrmToHelpdesk;
    }
}
