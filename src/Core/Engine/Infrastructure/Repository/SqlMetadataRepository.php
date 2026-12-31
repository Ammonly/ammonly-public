<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Engine\Domain\Model\{
    FilterMetadata, ModuleMetadata, PermissionContext, Relation1mMetadata, RelationGridMetadata,
    RelationMmMetadata, WidgetMetadata
};
use App\Core\Engine\Domain\Repository\{DefaultModuleFilterMaterializerInterface, MetadataRepositoryInterface};
use App\Core\Engine\Infrastructure\Metadata\{BootstrapModuleCatalogConfig, SqlModuleCatalogReader};
use App\Core\Engine\Infrastructure\Repository\Loader\{SqlFieldMetadataLoader, SqlFilterMetadataLoader};
use App\Core\Tier\{
    Application\Policy\TierAccessPolicy, Application\Service\TierPrefixResolver,
    Domain\Model\AppTier, Domain\Service\TierRegistry
};
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;

/** Concrete PDO implementation of MetadataRepositoryInterface. */
final readonly class SqlMetadataRepository implements
    MetadataRepositoryInterface, DefaultModuleFilterMaterializerInterface
{
    private const string SELECT_MODULE_FIELDS = 'SELECT `id`, `type`, `name`, `label`, `route_url`, '
        . '`api_endpoint`, `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `has_calendar`, '
        . '`has_kanban`, `kanban_field_name`, `has_gantt`, `has_line_items`, `has_tree`, `default_view`, '
        . '`default_create_mode`, `create_presentation_mode`, `description`, `table_name`, `table_alias`, '
        . '`primary_key`, `allowed_hosts`, `tier`, `tier_id`, `system_key`, `is_panel_managed`';
    private const string SELECT_WIDGET_FIELDS = 'SELECT `id`, `name`, `label`, `category`, `handler_class`, '
        . '`default_w`, `default_h`, `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, '
        . '`is_movable`, `is_active`, `is_system`, `description`, `default_params`';
    private const string SELECT_1M_REL_FIELDS = 'SELECT r.`id`, r.`name`, r.`label`, r.`source_module_id`, '
        . 'r.`target_module_id`, r.`target_field_key`, r.`relation_type`, r.`is_active`, r.`sort_order`, '
        . 'r.`visible_fields`, r.`allowed_actions`, sm.`name` AS `source_module_name`, '
        . 'tm.`name` AS `target_module_name`, tm.`route_url` AS `target_module_route`, '
        . 'tm.`icon_class` AS `target_module_icon`';

    private string $tablePrefix;
    private SqlFacetedOptionsResolver $optionsResolver;
    private SqlFilterMetadataLoader $filterLoader;
    private SqlFieldMetadataLoader $fieldLoader;

    public function __construct(
        private PDO $pdo, ?SqlFacetedOptionsResolver $optionsResolver = null,
        ?SqlFilterMetadataLoader $filterLoader = null, ?SqlFieldMetadataLoader $fieldLoader = null,
        ?string $tablePrefix = null, ?PermissionGuard $guard = null,
    ) {
        $this->tablePrefix = $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->optionsResolver = $optionsResolver ?? new SqlFacetedOptionsResolver($pdo, $prefix, $guard);
        $uCols = new SqlFilterUserColumnsRepository($pdo, $prefix);
        $this->filterLoader = $filterLoader ?? new SqlFilterMetadataLoader($pdo, $uCols, $prefix, $guard);
        $this->fieldLoader = $fieldLoader ?? new SqlFieldMetadataLoader($pdo, $prefix);
    }

    /** {@inheritdoc} */
    public function findModule(string $moduleName): ModuleMetadata
    {
        $modTable = "{$this->tablePrefix}core_module_records";
        $select = SqlModuleCatalogReader::buildModuleSelectSql($this->pdo, $modTable, self::SELECT_MODULE_FIELDS);
        $stmt = $this->pdo->prepare(
            "{$select} FROM `{$modTable}` WHERE (`system_key` = :kname OR `name` = :mname) AND `is_active` = 1 "
            . 'ORDER BY CASE WHEN `system_key` = :sname THEN 1 ELSE 2 END, `id` ASC LIMIT 1'
        );
        $activeTier = AppTier::tryFromPrefix($this->tablePrefix) ?? (new TierPrefixResolver())->resolveTier();
        [$scopedKey, $mName] = $this->resolveModuleLookupKeys($moduleName, $activeTier);
        $stmt->execute([':kname' => $scopedKey, ':mname' => $mName, ':sname' => $scopedKey]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        foreach ($this->buildFallbackModuleNames($moduleName) as $alt) {
            if ($row !== false) { break; }
            $stmt->execute([':kname' => $alt, ':mname' => $alt, ':sname' => $alt]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if ($row === false || !$this->isRowAllowedForActiveTier($row)) {
            throw ModuleNotFoundException::forName($moduleName);
        }
        return ModuleMetadata::fromRow($row);
    }

    /** @return array{0: string, 1: string} */
    private function resolveModuleLookupKeys(string $moduleName, AppTier $activeTier): array
    {
        if (str_contains($moduleName, '.')) {
            return [$moduleName, substr($moduleName, (int) strpos($moduleName, '.') + 1)];
        }
        $sc = SqlModuleCatalogReader::resolveScopedSystemKey(
            $moduleName, $activeTier->value, $this->pdo, $this->tablePrefix
        );
        return [$sc, $sc !== $moduleName
            ? BootstrapModuleCatalogConfig::resolveCanonicalAlias($moduleName) : $moduleName];
    }

    /** @return list<string> */
    private function buildFallbackModuleNames(string $moduleName): array
    {
        $fb = str_contains($moduleName, '-') ? [str_replace('-', '_', $moduleName)] : [];
        return str_starts_with($moduleName, 'system_') ? [...$fb, substr($moduleName, 7)] : $fb;
    }

    /** {@inheritdoc} */
    public function findModuleById(int $moduleId): ModuleMetadata
    {
        $modTable = "{$this->tablePrefix}core_module_records";
        $select = SqlModuleCatalogReader::buildModuleSelectSql($this->pdo, $modTable, self::SELECT_MODULE_FIELDS);
        $stmt = $this->pdo->prepare("{$select} FROM `{$modTable}` WHERE `id` = :id AND `is_active` = 1 LIMIT 1");
        $stmt->execute([':id' => $moduleId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || !$this->isRowAllowedForActiveTier($row)) {
            throw ModuleNotFoundException::forName((string) $moduleId);
        }
        return ModuleMetadata::fromRow($row);
    }

    /** {@inheritdoc} */
    public function findAllActiveModules(): array
    {
        $modTable = "{$this->tablePrefix}core_module_records";
        $select = SqlModuleCatalogReader::buildModuleSelectSql($this->pdo, $modTable, self::SELECT_MODULE_FIELDS);
        $stmt = $this->pdo->query("{$select} FROM `{$modTable}` WHERE `is_active` = 1 ORDER BY `label` ASC, `id` ASC");
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $activeTier = AppTier::tryFromPrefix($this->tablePrefix) ?? (new TierPrefixResolver())->resolveTier();
        $modules = [];
        foreach ($rows as $row) {
            if (!$this->isRowAllowedForActiveTier($row)) {
                continue;
            }
            $name = (string) $row['name'];
            $metadata = ModuleMetadata::fromRow($row);
            if (!$this->isOperationalForCatalog($activeTier, $name, $metadata)) { continue; }
            if (!isset($modules[$name]) || ($row['tier'] ?? '') === $activeTier->value) {
                $modules[$name] = $metadata;
            }
            if (!empty($row['system_key'])) {
                $modules[(string) $row['system_key']] = $metadata;
            }
        }
        return $modules;
    }

    /** @param array<string, mixed> $row */
    private function isRowAllowedForActiveTier(array $row): bool
    {
        $activeTier = AppTier::tryFromPrefix($this->tablePrefix) ?? (new TierPrefixResolver())->resolveTier();
        if ($activeTier->isControlPlane()) {
            return true;
        }
        if (isset($row['tier_id']) && is_numeric($row['tier_id'])) {
            return (int) $row['tier_id'] === $activeTier->tierId();
        }
        $explicitTier = $this->resolveRowExplicitTier($row);
        return $explicitTier === null || $explicitTier === $activeTier;
    }

    private function isOperationalForCatalog(AppTier $tier, string $name, ModuleMetadata $meta): bool
    {
        return $tier->isControlPlane() || (
            $meta->isAvailableForHost($tier->tierId())
            && TierAccessPolicy::isModuleOperationalOnTier($tier, $name, $this->pdo)
        );
    }

    /** @param array<string, mixed> $row */
    private function resolveRowExplicitTier(array $row): ?AppTier
    {
        $rowTier = isset($row['tier']) && is_string($row['tier']) ? AppTier::tryFromProfile($row['tier']) : null;
        $tablePrefix = TierRegistry::extractTablePrefix((string) ($row['table_name'] ?? ''));
        $tableTier = $rowTier ?? ($tablePrefix !== null ? AppTier::tryFromPrefix($tablePrefix) : null);
        if ($tableTier !== null) {
            return $tableTier;
        }
        $resolver = new TierPrefixResolver();
        $name = strtolower(trim((string) ($row['name'] ?? '')));
        $sysKey = strtolower(trim((string) ($row['system_key'] ?? '')));
        return $resolver->findModuleTier($name) ?? ($sysKey !== '' ? $resolver->findModuleTier($sysKey) : null);
    }

    public function findFields(int $moduleId): array { return $this->fieldLoader->findFields($moduleId); }
    public function findGlobalSearchFields(int $id): array { return $this->fieldLoader->findGlobalSearchFields($id); }
    public function findSections(int $moduleId): array { return $this->fieldLoader->findSections($moduleId); }
    public function findFilter(int $m, ?int $f, ?int $u = null): FilterMetadata
    { return $this->filterLoader->findFilter($m, $f, $this, $u); }
    public function findModuleFilters(int $m, PermissionContext $c): array
    { return $this->filterLoader->findModuleFilters($m, $c, $this); }
    public function ensureDefaultModuleFilterId(int $m, int $u = 1): int
    { return $this->filterLoader->ensureDefaultModuleFilterId($m, $this, $u); }
    public function findAllModuleOptions(): array { return $this->optionsResolver->findAllModuleOptions(); }
    public function findFacetedFilterOptions(ModuleMetadata $m, array $fields, PermissionContext $ctx): array
    { return $this->optionsResolver->findFacetedFilterOptions($fields, $m, $ctx); }
    public function findRelationsBySourceModule(int $sourceModuleId): array
    {
        $modTable = "{$this->tablePrefix}core_module_records";
        $capCols = SqlTableSchemaHelper::hasColumn($this->pdo, $modTable, 'has_kanban')
            && SqlTableSchemaHelper::hasColumn($this->pdo, $modTable, 'has_calendar')
            ? ', tm.`has_kanban` AS `target_module_has_kanban`, tm.`has_calendar` AS `target_module_has_calendar`'
            : '';
        $sql = self::SELECT_1M_REL_FIELDS . $capCols . " FROM `{$this->tablePrefix}core_relation_1m_records` r "
            . "JOIN `{$modTable}` sm ON sm.`id` = r.`source_module_id` "
            . "JOIN `{$modTable}` tm ON tm.`id` = r.`target_module_id` "
            . 'WHERE r.`source_module_id` = :source_module_id AND r.`is_active` = 1 '
            . 'ORDER BY r.`sort_order` ASC, r.`id` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':source_module_id' => $sourceModuleId]);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn(array $row): Relation1mMetadata => Relation1mMetadata::fromRow($row), $rows);
    }

    public function findMmRelationsBySourceModule(int $sourceModuleId): array
    {
        $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $whereSql = $isSqlite
            ? 'r.`is_active` = 1' : 'JSON_CONTAINS(r.`source_module_ids`, :source_module_id) AND r.`is_active` = 1';
        $sql = "SELECT r.`id`, r.`name`, r.`label`, r.`source_module_ids`, r.`target_module_ids`, "
            . 'r.`intermediate_table`, r.`relation_type`, r.`view_scope`, r.`record_limit`, '
            . 'r.`is_active`, r.`sort_order`, r.`visible_fields`, r.`allowed_actions` '
            . "FROM `{$this->tablePrefix}core_relation_mm_records` r "
            . "WHERE {$whereSql} ORDER BY r.`sort_order` ASC, r.`id` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($isSqlite ? [] : [':source_module_id' => (string) json_encode($sourceModuleId)]);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $this->expandMmRelationRows($rows, $sourceModuleId, "{$this->tablePrefix}core_module_records");
    }

    /** @param array<int, array<string, mixed>> $rows @return list<RelationMmMetadata> */
    private function expandMmRelationRows(array $rows, int $sourceModuleId, string $modTable): array
    {
        $neededIds = [$sourceModuleId => true];
        $parsedRows = [];
        foreach ($rows as $row) {
            $srcIds = self::decodeIntList($row['source_module_ids'] ?? '[]');
            if (!in_array($sourceModuleId, $srcIds, true)) {
                continue;
            }
            $tgtIds = self::decodeIntList($row['target_module_ids'] ?? '[]');
            foreach (array_merge($srcIds, $tgtIds) as $mid) {
                $neededIds[$mid] = true;
            }
            $parsedRows[] = [$row, $srcIds, $tgtIds];
        }
        if ($parsedRows === []) {
            return [];
        }
        $modMap = $this->fetchModuleSummaryMap($modTable, array_keys($neededIds));
        $result = [];
        foreach ($parsedRows as [$row, $srcIds, $tgtIds]) {
            $srcInfo = $modMap[$sourceModuleId] ?? $modMap[$srcIds[0]] ?? null;
            $baseRow = $row + ['source_module_name' => $srcInfo['name'] ?? null];
            foreach ($this->buildExpandedTargetRows($baseRow, $tgtIds, $modMap) as $expanded) {
                $result[] = RelationMmMetadata::fromRow($expanded);
            }
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $baseRow
     * @param list<int> $tgtIds
     * @param array<int, array<string, mixed>> $modMap
     * @return list<array<string, mixed>>
     */
    private function buildExpandedTargetRows(array $baseRow, array $tgtIds, array $modMap): array
    {
        if ($tgtIds === []) {
            return [$baseRow];
        }
        $isMulti = count($tgtIds) > 1;
        $out = [];
        foreach ($tgtIds as $tgtId) {
            $tgt = $modMap[$tgtId] ?? null;
            if ($isMulti && $tgt === null) {
                continue;
            }
            $out[] = array_merge($baseRow, [
                'label' => ($isMulti && !empty($tgt['label'])) ? $tgt['label'] : ($baseRow['label'] ?? null),
                'target_module_name' => $tgt['name'] ?? null, 'target_module_label' => $tgt['label'] ?? null,
                'target_module_route' => $tgt['route_url'] ?? null, 'target_module_icon' => $tgt['icon_class'] ?? null,
            ]);
        }
        return $out;
    }

    /** @param list<int> $ids @return array<int, array<string, mixed>> */
    private function fetchModuleSummaryMap(string $modTable, array $ids): array
    {
        $phs = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `name`, `label`, `route_url`, `icon_class` FROM `{$modTable}` "
            . "WHERE `id` IN ({$phs}) AND `is_active` = 1"
        );
        $stmt->execute(array_values($ids));
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $modRow) {
            $map[(int) $modRow['id']] = $modRow;
        }
        return $map;
    }

    /** @return list<int> */
    private static function decodeIntList(mixed $raw): array
    {
        $arr = is_string($raw) ? (json_decode($raw, true) ?? []) : $raw;
        return is_array($arr)
            ? array_values(array_filter(array_map('intval', $arr), static fn(int $id): bool => $id > 0)) : [];
    }

    public function findAllUserOptions(?string $p = null, ?PermissionContext $c = null): array
    { return $this->optionsResolver->findAllUserOptions($p, 0, $c); }
    public function findAllStructureOptions(?string $p = null, ?PermissionContext $c = null): array
    { return $this->optionsResolver->findAllStructureOptions($p, $c); }
    public function findAllPicklistOptions(?int $m = null): array
    { return $this->optionsResolver->findAllPicklistOptions($m); }
    public function findAllUitypeOptions(): array { return $this->optionsResolver->findAllUitypeOptions(); }
    public function findWidget(int $widgetId): ?WidgetMetadata
    {
        $stmt = $this->pdo->prepare(
            self::SELECT_WIDGET_FIELDS . " FROM `{$this->tablePrefix}core_widget_records` "
            . 'WHERE `id` = :id AND `is_active` = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $widgetId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? WidgetMetadata::fromRow($row) : null;
    }
    public function findAllActiveWidgets(): array
    {
        $stmt = $this->pdo->query(
            self::SELECT_WIDGET_FIELDS . " FROM `{$this->tablePrefix}core_widget_records` "
            . 'WHERE `is_active` = 1 ORDER BY `category` ASC, `label` ASC, `id` ASC'
        );
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        return array_map(static fn(array $row): WidgetMetadata => WidgetMetadata::fromRow($row), $rows);
    }
    public function findGridRelationsByModule(int $moduleId): array
    {
        $gridTable = "{$this->tablePrefix}core_relation_grid_records";
        $widgetTable = "{$this->tablePrefix}core_widget_records";
        $optCols = '';
        foreach (['tab_id', 'owner', 'created_by', 'is_private', 'is_shared', 'shared_with', 'special_access'] as $c) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $gridTable, $c)) {
                $optCols .= ", rg.`{$c}`";
            }
        }
        $sql = "SELECT rg.`id`, rg.`name`, rg.`label`, rg.`module_id`, rg.`widget_id`, rg.`pos_x`, rg.`pos_y`, "
            . "rg.`width`, rg.`height`, rg.`is_locked`, rg.`widget_params`, rg.`is_active`, rg.`sort_order`{$optCols},"
            . ' w.`id` AS `w_id`, w.`name` AS `w_name`, w.`label` AS `w_label`, w.`category` AS `w_category`,'
            . ' w.`handler_class` AS `w_handler_class`, w.`default_w` AS `w_default_w`, w.`default_h` AS `w_default_h`,'
            . ' w.`min_w` AS `w_min_w`, w.`max_w` AS `w_max_w`, w.`min_h` AS `w_min_h`, w.`max_h` AS `w_max_h`,'
            . ' w.`is_resizable` AS `w_is_resizable`, w.`is_movable` AS `w_is_movable`, w.`is_active` AS `w_is_active`,'
            . ' w.`is_system` AS `w_is_system`, w.`description` AS `w_description`,'
            . " w.`default_params` AS `w_default_params` FROM `{$gridTable}` rg "
            . "JOIN `{$widgetTable}` w ON w.`id` = rg.`widget_id` "
            . 'WHERE rg.`module_id` = :module_id AND rg.`is_active` = 1 AND w.`is_active` = 1 '
            . 'ORDER BY rg.`sort_order` ASC, rg.`pos_y` ASC, rg.`pos_x` ASC, rg.`id` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module_id' => $moduleId]);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map($this->hydrateGridRelationRow(...), $rows);
    }

    /** @param array<string, mixed> $r */
    private function hydrateGridRelationRow(array $r): RelationGridMetadata
    {
        return RelationGridMetadata::fromRow($r, WidgetMetadata::fromRow([
            'id' => $r['w_id'] ?? $r['widget_id'] ?? 0, 'name' => $r['w_name'] ?? $r['widget_name'] ?? '',
            'label' => $r['w_label'] ?? $r['widget_label'] ?? '',
            'category' => $r['w_category'] ?? $r['widget_category'] ?? 'general',
            'handler_class' => $r['w_handler_class'] ?? null, 'description' => $r['w_description'] ?? null,
            'default_w' => $r['w_default_w'] ?? 6, 'default_h' => $r['w_default_h'] ?? 4,
            'min_w' => $r['w_min_w'] ?? 2, 'max_w' => $r['w_max_w'] ?? 12,
            'min_h' => $r['w_min_h'] ?? 2, 'max_h' => $r['w_max_h'] ?? 12,
            'is_resizable' => $r['w_is_resizable'] ?? 1, 'is_movable' => $r['w_is_movable'] ?? 1,
            'is_active' => $r['w_is_active'] ?? 1, 'is_system' => $r['w_is_system'] ?? 0,
            'default_params' => $r['w_default_params'] ?? null,
        ]));
    }
    public function findPicklistValues(int $id): array { return $this->optionsResolver->findPicklistValues($id); }
    public function clearCache(?int $moduleId = null): void { $this->filterLoader->clearCache(); }
}
