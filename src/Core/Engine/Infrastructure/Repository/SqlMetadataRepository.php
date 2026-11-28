<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\Relation1mMetadata;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\RelationMmMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Repository\Loader\SqlFieldMetadataLoader;
use App\Core\Engine\Infrastructure\Repository\Loader\SqlFilterMetadataLoader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/** Concrete PDO implementation of MetadataRepositoryInterface. */
final readonly class SqlMetadataRepository implements MetadataRepositoryInterface
{
    private const string SELECT_MODULE_FIELDS = 'SELECT `id`, `type`, `name`, `label`, `route_url`, '
        . '`api_endpoint`, `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `has_calendar`, '
        . '`has_kanban`, `kanban_field_name`, `has_gantt`, `has_inventory`, `has_tree`, `default_view`, '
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
        private PDO $pdo,
        ?SqlFacetedOptionsResolver $optionsResolver = null,
        ?SqlFilterMetadataLoader $filterLoader = null,
        ?SqlFieldMetadataLoader $fieldLoader = null,
        ?string $tablePrefix = null,
        ?PermissionGuard $guard = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = $prefix;
        $this->optionsResolver = $optionsResolver ?? new SqlFacetedOptionsResolver($pdo, $prefix, $guard);
        $userColumnsRepo = new SqlFilterUserColumnsRepository($pdo, $prefix);
        $this->filterLoader = $filterLoader ?? new SqlFilterMetadataLoader($pdo, $userColumnsRepo, $prefix, $guard);
        $this->fieldLoader = $fieldLoader ?? new SqlFieldMetadataLoader($pdo, $prefix);
    }

    /** {@inheritdoc} */
    public function findModule(string $moduleName): ModuleMetadata
    {
        $modTable = "{$this->tablePrefix}core_module_records";
        $select = SqlModuleCatalogReader::buildModuleSelectSql($this->pdo, $modTable, self::SELECT_MODULE_FIELDS);
        $sql = "{$select} FROM `{$modTable}` "
            . 'WHERE (`system_key` = :kname OR `name` = :mname) AND `is_active` = 1 '
            . 'ORDER BY CASE WHEN `system_key` = :sname THEN 1 ELSE 2 END, `id` ASC LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $activeTier = AppTier::tryFromPrefix($this->tablePrefix) ?? (new TierPrefixResolver())->resolveTier();
        $scopedKey = str_contains($moduleName, '.')
            ? $moduleName
            : SqlModuleCatalogReader::resolveScopedSystemKey(
                $moduleName,
                $activeTier->value,
                $this->pdo,
                $this->tablePrefix
            );
        $mName = $moduleName;
        if (str_contains($moduleName, '.')) {
            $mName = substr($moduleName, (int) strpos($moduleName, '.') + 1);
        } elseif ($scopedKey !== $moduleName) {
            $mName = BootstrapModuleCatalogConfig::resolveCanonicalAlias($moduleName);
        }
        $stmt->execute([':kname' => $scopedKey, ':mname' => $mName, ':sname' => $scopedKey]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        foreach ([str_replace('-', '_', $moduleName), substr($moduleName, 7)] as $idx => $alt) {
            $shouldRetry = $row === false
                && ($idx === 0 ? str_contains($moduleName, '-') : str_starts_with($moduleName, 'system_'));
            if ($shouldRetry) {
                $stmt->execute([':kname' => $alt, ':mname' => $alt, ':sname' => $alt]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        }
        if ($row === false || !$this->isRowAllowedForActiveTier($row)) {
            throw ModuleNotFoundException::forName($moduleName);
        }

        return ModuleMetadata::fromRow($row);
    }

    /** {@inheritdoc} */
    public function findModuleById(int $moduleId): ModuleMetadata
    {
        $modTable = "{$this->tablePrefix}core_module_records";
        $select = SqlModuleCatalogReader::buildModuleSelectSql($this->pdo, $modTable, self::SELECT_MODULE_FIELDS);
        $sql = "{$select} FROM `{$modTable}` WHERE `id` = :id AND `is_active` = 1 LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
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
        $sql = "{$select} FROM `{$modTable}` WHERE `is_active` = 1 ORDER BY `label` ASC, `id` ASC";

        $stmt = $this->pdo->query($sql);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $activeTier = AppTier::tryFromPrefix($this->tablePrefix) ?? (new TierPrefixResolver())->resolveTier();
        $modules = [];
        foreach ($rows as $row) {
            if (!$this->isRowAllowedForActiveTier($row)) {
                continue;
            }
            /** @var string $name */
            $name = $row['name'];
            $metadata = ModuleMetadata::fromRow($row);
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
        if ($activeTier->isPanel()) {
            return true;
        }
        if (isset($row['tier_id']) && is_numeric($row['tier_id'])) {
            return (int) $row['tier_id'] === $activeTier->tierId();
        }
        $explicitTier = $this->resolveRowExplicitTier($row);

        return $explicitTier === null || $explicitTier === $activeTier;
    }

    /** @param array<string, mixed> $row */
    private function resolveRowExplicitTier(array $row): ?AppTier
    {
        $rowTier = isset($row['tier']) && is_string($row['tier']) ? AppTier::tryFromProfile($row['tier']) : null;
        if ($rowTier !== null) {
            return $rowTier;
        }
        $table = (string) ($row['table_name'] ?? '');
        $tableTier = strlen($table) >= 2 ? AppTier::tryFromPrefix(substr($table, 0, 2)) : null;
        if ($tableTier !== null) {
            return $tableTier;
        }
        $resolver = new TierPrefixResolver();
        $name = strtolower(trim((string) ($row['name'] ?? '')));
        $sysKey = strtolower(trim((string) ($row['system_key'] ?? '')));

        return $resolver->findModuleTier($name) ?? ($sysKey !== '' ? $resolver->findModuleTier($sysKey) : null);
    }

    /** {@inheritdoc} */
    public function findFields(int $moduleId): array
    {
        return $this->fieldLoader->findFields($moduleId);
    }

    /** {@inheritdoc} */
    public function findGlobalSearchFields(int $moduleId): array
    {
        return $this->fieldLoader->findGlobalSearchFields($moduleId);
    }

    /** {@inheritdoc} */
    public function findSections(int $moduleId): array
    {
        return $this->fieldLoader->findSections($moduleId);
    }

    /** {@inheritdoc} */
    public function findFilter(int $moduleId, ?int $filterId, ?int $userId = null): FilterMetadata
    {
        return $this->filterLoader->findFilter($moduleId, $filterId, $this, $userId);
    }

    /** {@inheritdoc} */
    public function findModuleFilters(int $moduleId, PermissionContext $context): array
    {
        return $this->filterLoader->findModuleFilters($moduleId, $context, $this);
    }

    /** {@inheritdoc} */
    public function findAllModuleOptions(): array
    {
        return $this->optionsResolver->findAllModuleOptions();
    }

    /** {@inheritdoc} */
    public function findFacetedFilterOptions(ModuleMetadata $m, array $fields, PermissionContext $ctx): array
    {
        return $this->optionsResolver->findFacetedFilterOptions($fields, $m, $ctx);
    }

    /** {@inheritdoc} */
    public function findRelationsBySourceModule(int $sourceModuleId): array
    {
        $rel1mTable = "{$this->tablePrefix}core_relation_1m_records";
        $modTable = "{$this->tablePrefix}core_module_records";
        $sql = self::SELECT_1M_REL_FIELDS . " FROM `{$rel1mTable}` r "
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

    /** {@inheritdoc} */
    public function findMmRelationsBySourceModule(int $sourceModuleId): array
    {
        $relMmTable = "{$this->tablePrefix}core_relation_mm_records";
        $modTable = "{$this->tablePrefix}core_module_records";
        $sql = "SELECT r.`id`, r.`name`, r.`label`, r.`source_module_ids`, r.`target_module_ids`,
                       r.`intermediate_table`, r.`relation_type`, r.`view_scope`, r.`record_limit`,
                       r.`is_active`, r.`sort_order`, r.`visible_fields`, r.`allowed_actions`,
                       sm.`name` AS `source_module_name`, tm.`name` AS `target_module_name`,
                       tm.`label` AS `target_module_label`, tm.`route_url` AS `target_module_route`,
                       tm.`icon_class` AS `target_module_icon`
                FROM `{$relMmTable}` r
                LEFT JOIN `{$modTable}` sm
                       ON sm.`id` = CAST(JSON_UNQUOTE(JSON_EXTRACT(r.`source_module_ids`, '$[0]')) AS UNSIGNED)
                LEFT JOIN `{$modTable}` tm
                       ON tm.`id` = CAST(JSON_UNQUOTE(JSON_EXTRACT(r.`target_module_ids`, '$[0]')) AS UNSIGNED)
                WHERE JSON_CONTAINS(r.`source_module_ids`, :source_module_id) AND r.`is_active` = 1
                ORDER BY r.`sort_order` ASC, r.`id` ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':source_module_id' => (string) json_encode($sourceModuleId)]);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $row): RelationMmMetadata => RelationMmMetadata::fromRow($row), $rows);
    }

    /** {@inheritdoc} */
    public function findAllUserOptions(?string $tablePrefix = null): array
    {
        return $this->optionsResolver->findAllUserOptions($tablePrefix);
    }

    /** {@inheritdoc} */
    public function findAllStructureOptions(?string $tablePrefix = null): array
    {
        return $this->optionsResolver->findAllStructureOptions($tablePrefix);
    }

    /** {@inheritdoc} */
    public function findAllPicklistOptions(?int $moduleId = null): array
    {
        return $this->optionsResolver->findAllPicklistOptions($moduleId);
    }

    /** {@inheritdoc} */
    public function findAllUitypeOptions(): array
    {
        return $this->optionsResolver->findAllUitypeOptions();
    }

    /** {@inheritdoc} */
    public function findWidget(int $widgetId): ?WidgetMetadata
    {
        $widgetTable = "{$this->tablePrefix}core_widget_records";
        $sql = self::SELECT_WIDGET_FIELDS . " FROM `{$widgetTable}` WHERE `id` = :id AND `is_active` = 1 LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $widgetId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? WidgetMetadata::fromRow($row) : null;
    }

    /** {@inheritdoc} */
    public function findAllActiveWidgets(): array
    {
        $widgetTable = "{$this->tablePrefix}core_widget_records";
        $sql = self::SELECT_WIDGET_FIELDS . " FROM `{$widgetTable}` "
            . 'WHERE `is_active` = 1 ORDER BY `category` ASC, `label` ASC, `id` ASC';
        $stmt = $this->pdo->query($sql);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return array_map(static fn(array $row): WidgetMetadata => WidgetMetadata::fromRow($row), $rows);
    }

    /** {@inheritdoc} */
    public function findGridRelationsByModule(int $moduleId): array
    {
        $gridTable = "{$this->tablePrefix}core_relation_grid_records";
        $widgetTable = "{$this->tablePrefix}core_widget_records";
        $tabIdCol = SqlTableSchemaHelper::hasColumn($this->pdo, $gridTable, 'tab_id') ? ', rg.`tab_id`' : '';
        $sql = "SELECT rg.`id`, rg.`name`, rg.`label`, rg.`module_id`, rg.`widget_id`, rg.`pos_x`, rg.`pos_y`,
                       rg.`width`, rg.`height`, rg.`is_locked`, rg.`widget_params`, rg.`is_active`,
                       rg.`sort_order`{$tabIdCol}, w.`id` AS `w_id`, w.`name` AS `w_name`, w.`label` AS `w_label`,
                       w.`category` AS `w_category`, w.`handler_class` AS `w_handler_class`,
                       w.`default_w` AS `w_default_w`, w.`default_h` AS `w_default_h`, w.`min_w` AS `w_min_w`,
                       w.`max_w` AS `w_max_w`, w.`min_h` AS `w_min_h`, w.`max_h` AS `w_max_h`,
                       w.`is_resizable` AS `w_is_resizable`, w.`is_movable` AS `w_is_movable`,
                       w.`is_active` AS `w_is_active`, w.`is_system` AS `w_is_system`,
                       w.`description` AS `w_description`, w.`default_params` AS `w_default_params`
                FROM `{$gridTable}` rg JOIN `{$widgetTable}` w ON w.`id` = rg.`widget_id`
                WHERE rg.`module_id` = :module_id AND rg.`is_active` = 1 AND w.`is_active` = 1
                ORDER BY rg.`sort_order` ASC, rg.`pos_y` ASC, rg.`pos_x` ASC, rg.`id` ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module_id' => $moduleId]);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn(array $row): RelationGridMetadata => RelationGridMetadata::fromRow(
            $row,
            WidgetMetadata::fromRow([
                'id' => $row['w_id'] ?? $row['widget_id'] ?? 0, 'name' => $row['w_name'] ?? $row['widget_name'] ?? '',
                'label' => $row['w_label'] ?? $row['widget_label'] ?? '',
                'category' => $row['w_category'] ?? $row['widget_category'] ?? 'general',
                'handler_class' => $row['w_handler_class'] ?? null,
                'default_w' => $row['w_default_w'] ?? 6, 'default_h' => $row['w_default_h'] ?? 4,
                'min_w' => $row['w_min_w'] ?? 2, 'max_w' => $row['w_max_w'] ?? 12,
                'min_h' => $row['w_min_h'] ?? 2, 'max_h' => $row['w_max_h'] ?? 12,
                'is_resizable' => $row['w_is_resizable'] ?? 1, 'is_movable' => $row['w_is_movable'] ?? 1,
                'is_active' => $row['w_is_active'] ?? 1, 'is_system' => $row['w_is_system'] ?? 0,
                'description' => $row['w_description'] ?? null, 'default_params' => $row['w_default_params'] ?? null,
            ])
        ), $rows);
    }

    /** {@inheritdoc} */
    public function findPicklistValues(int $picklistId): array
    {
        return $this->optionsResolver->findPicklistValues($picklistId);
    }

    /** {@inheritdoc} */
    public function clearCache(?int $moduleId = null): void
    {
        $this->filterLoader->clearCache();
    }
}
