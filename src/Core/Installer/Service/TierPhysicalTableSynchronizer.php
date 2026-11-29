<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/** Synchronizes physical per-tier metadata and configuration tables across all registered tiers. */
final class TierPhysicalTableSynchronizer implements ResettableCacheInterface
{
    private const array CORE_CATALOG_TABLES = [
        'core_picklist_records', 'core_picklist_value_records',
        'core_tag_records', 'core_tag_value_records', 'core_uitype_records',
        'core_relation_mm_records', 'core_widget_records', 'core_record_widget_records',
        'core_record_view_records', 'core_action_records', 'mod_access_records', 'core_access_modules',
        'core_access_rules', 'mod_cron_records', 'mod_integrations_records', 'mod_mail_template_records',
        'core_language_records', 'core_language_associations',
        'core_system_requirements', 'core_api_methods', 'core_tier_api_methods',
        'core_data_mapping_records', 'mod_currencies_records', 'mod_discounts_records',
    ];
    private const array CRM_CATALOG_TABLES = [
        'core_picklist_records', 'core_picklist_value_records',
        'core_tag_records', 'core_tag_value_records', 'mod_currencies_records',
        'mod_discounts_records', 'mod_tax_rates_records', 'mod_tax_groups_records',
        'mod_tax_group_items', 'mod_tax_rules_records', 'mod_pdf_template_records',
        'mod_workflows_records', 'mod_checklist_records', 'core_inventory_field_records',
    ];

    public static function resetMemoryState(): void
    {
        TierCatalogTableSyncHelper::resetMemoryState();
    }

    public static function synchronize(PDO $pdo): void
    {
        self::resetMemoryState();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $isMysql = $driver === 'mysql';
        if ($isMysql) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
        }

        try {
            if ($isMysql) {
                TierCatalogTableSyncHelper::preloadMysqlColumns($pdo);
            }
            self::normalizeModuleTierLabels($pdo);
            self::backfillTierProfilePermissions($pdo, 'p_', null);
            foreach (TierRegistry::workloadPrefixIdMap() as $prefix => $tierId) {
                self::syncTierModules($pdo, $prefix, $tierId);
                self::syncTierModuleScopedMetadata($pdo, $prefix);
                self::backfillTierProfilePermissions($pdo, $prefix, $tierId);
                self::syncCoreCatalogTables($pdo, $prefix);
                self::syncTierInstanceRow($pdo, $prefix, $tierId);
            }
            foreach (TierRegistry::prefixes() as $targetPrefix) {
                if ($targetPrefix !== 'c_') {
                    self::syncCrmCatalogTables($pdo, $targetPrefix);
                }
            }
            $schemaMap = TierCatalogTableSyncHelper::loadTableColumnsMap($pdo, $driver);
            SystemSharedFieldProvisioner::applyCombinedSystemColumns($pdo, $schemaMap, $driver);
            SystemOwnershipFieldProvisioner::synchronize($pdo, $schemaMap);
            SystemSharedFieldProvisioner::synchronize($pdo, $schemaMap);
            self::seedDefaultAutonumberPrefixes($pdo);
            self::syncMenuTables($pdo);
        } finally {
            if ($isMysql) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
            }
        }
    }

    /**
     * Upserts 2-step view template and language records from `p_` into `h_`, `c_`, and `s_` tables.
     */
    public static function syncExtensionPackageTables(PDO $pdo): void
    {
        self::resetMemoryState();
        foreach (TierRegistry::workloadPrefixes() as $prefix) {
            foreach (TierCatalogTableSyncHelper::UPSERT_PACKAGE_TABLES as $baseName) {
                TierCatalogTableSyncHelper::upsertCatalogTable($pdo, 'p_' . $baseName, $prefix . $baseName);
            }
        }
    }

    private static function syncMenuTables(PDO $pdo): void
    {
        foreach (TierRegistry::workloadPrefixIdMap() as $prefix => $tierId) {
            $tierTable = $prefix . 'core_menu_records';
            $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, 'p_core_menu_records', $tierTable);
            if ($cols !== '') {
                TierCatalogTableSyncHelper::execBatch(
                    $pdo,
                    TierCatalogTableSyncHelper::buildWorkloadMenuSyncBatch($tierTable, $cols, $tierId)
                );
            }
        }
        foreach (TierRegistry::prefixes() as $prefix) {
            $tbl = $prefix . 'core_menu_records';
            if (TierCatalogTableSyncHelper::isBaseTable($pdo, $tbl)) {
                self::assignDefaultMenuTemplates($pdo, $tbl);
            }
        }
    }

    private static function assignDefaultMenuTemplates(PDO $pdo, string $tbl): void
    {
        $modViews4 = "'system_menu', 'system_structure', 'structure', 'system_profiles', 'profiles', "
            . "'system_access', 'access', 'system_sharing'";
        $unassigned = "(`target_type` IS NULL OR `target_type` = '' OR `target_type` = 'view')";
        TierCatalogTableSyncHelper::execBatch($pdo, [
            "UPDATE `{$tbl}` SET `target_type` = `type`, `template_id` = NULL "
                . "WHERE `type` IN ('header', 'group', 'divider')",
            "UPDATE `{$tbl}` SET `target_type` = 'module_view', `template_id` = COALESCE(`template_id`, 5) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` IN ('dashboard', 'shop_catalog')",
            "UPDATE `{$tbl}` SET `target_type` = 'module_view', `template_id` = COALESCE(`template_id`, 4) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` IN ({$modViews4})",
            "UPDATE `{$tbl}` SET `target_type` = 'category_view', `template_id` = COALESCE(`template_id`, 6) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` = 'categories'",
            "UPDATE `{$tbl}` SET `target_type` = 'shop_categories' "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` = 'shop_categories'",
            "UPDATE `{$tbl}` SET `target_type` = 'page_view', `template_id` = COALESCE(`template_id`, 7) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` IN ('shop_pages', 'pages')",
            "UPDATE `{$tbl}` SET `target_type` = 'custom_url', `template_id` = COALESCE(`template_id`, 7) "
                . "WHERE `type` = 'link'",
            "UPDATE `{$tbl}` SET `target_type` = COALESCE(NULLIF(`target_type`, ''), 'module_view'), "
                . "`template_id` = COALESCE(`template_id`, 1) WHERE `type` = 'view'",
        ]);
    }

    private static function normalizeModuleTierLabels(PDO $pdo): void
    {
        $t = 'p_core_module_records';
        $wkPfx = TierRegistry::workloadPrefixes();
        $tblLike = implode(' OR ', array_map(
            static fn(string $p): string => "`table_name` LIKE '" . str_replace('_', '\_', $p) . "%'",
            $wkPfx
        ));
        $relLike = implode(' OR ', array_map(
            static fn(string $p): string => "`relation_table` LIKE '" . str_replace('_', '\_', $p) . "%'",
            $wkPfx
        ));
        TierCatalogTableSyncHelper::execBatch($pdo, [
            "UPDATE `{$t}` SET `tier` = 'crm' WHERE `tier_id` = 3 AND `tier` = 'user'",
            "UPDATE `{$t}` SET `tier` = 'panel' WHERE `tier_id` = 1 AND `tier` IN ('admin', 'user')",
            "UPDATE `{$t}` SET `table_name` = CONCAT('p_', SUBSTRING(`table_name`, 3)) "
                . "WHERE `name` IN ('categories', 'shop_pages', 'pages', "
                . "'shop_shipping_methods', 'shop_payment_methods') AND ({$tblLike})",
            "UPDATE `p_core_field_records` SET `relation_table` = CONCAT('p_', SUBSTRING(`relation_table`, 3)) "
                . "WHERE {$relLike}",
            "UPDATE `p_core_field_records` SET `column_expression` = REPLACE(REPLACE(REPLACE(`column_expression`, "
                . "'c_rel_users_structure', 'p_rel_users_structure'), "
                . "'c_mod_structure_records', 'p_mod_structure_records'), "
                . "'c_mod_users_records', 'p_mod_users_records') WHERE `column_expression` LIKE '%c\_%'",
        ]);
    }

    private static function syncTierModules(PDO $pdo, string $prefix, int $tierId): void
    {
        $target = $prefix . 'core_module_records';
        $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, 'p_core_module_records', $target);
        if ($cols === '') {
            return;
        }
        $resolvedTier = AppTier::tryFromTierId($tierId);
        $tierName = $resolvedTier !== null ? $resolvedTier->value : 'panel';
        $prefixLikes = implode(' OR ', array_map(
            static fn(string $p): string => "`table_name` LIKE '" . str_replace('_', '\_', $p) . "%'",
            TierRegistry::prefixes()
        ));
        $lookupPdo = str_contains($cols, '`is_control_plane_only`') ? $pdo : null;
        $controlPlaneOnly = array_values(array_filter(
            EngineModuleTierGuard::getControlPlaneOnlyModules($lookupPdo),
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1
        ));
        $excluded = array_merge(['users', 'system_users'], $controlPlaneOnly);
        $excludedSql = implode(', ', array_map(static fn(string $name): string => "'{$name}'", $excluded));
        $panelOnlySql = implode(', ', array_map(static fn(string $name): string => "'{$name}'", $controlPlaneOnly));
        $queries = [
            "REPLACE INTO `{$target}` ({$cols}) SELECT {$cols} FROM `p_core_module_records` "
                . "WHERE (`tier_id` = {$tierId} OR `tier_id` = 0 OR (`tier_id` = 1 AND `is_panel_managed` = 1)) "
                . "AND `name` NOT IN ({$excludedSql})",
        ];
        if ($tierId !== 1) {
            if ($controlPlaneOnly !== []) {
                $queries[] = "DELETE FROM `{$target}` WHERE `name` IN ({$panelOnlySql})";
            }
            $queries[] = "UPDATE `{$target}` SET `route_url` = '/notifications' WHERE `name` = 'notifications'";
            if (str_contains($cols, '`has_cards`')) {
                $queries[] = "UPDATE `{$target}` SET `has_cards` = COALESCE((SELECT p.`has_cards` FROM "
                    . "`p_core_module_records` p WHERE p.`id` = `{$target}`.`id`), `has_cards`), `cards_config_json` "
                    . "= COALESCE((SELECT p.`cards_config_json` FROM `p_core_module_records` p WHERE p.`id` = "
                    . "`{$target}`.`id`), `cards_config_json`) WHERE `name` = 'users'";
            }
        }
        array_push(
            $queries,
            "UPDATE `{$target}` SET `table_name` = CONCAT('{$prefix}', SUBSTRING(`table_name`, 3)) "
                . "WHERE {$prefixLikes}",
            "DELETE FROM `{$target}` WHERE `tier_id` != {$tierId} "
                . "AND (`name` IN (SELECT `name` FROM (SELECT `name` FROM `{$target}` "
                . "WHERE `tier_id` = {$tierId}) AS `e`) "
                . "OR `id` NOT IN (SELECT `min_id` FROM (SELECT MIN(`id`) AS `min_id` "
                . "FROM `{$target}` GROUP BY `name`) AS `k`))",
            "DELETE FROM `{$target}` WHERE `tier_id` != {$tierId} "
                . "AND (`route_url` IN (SELECT `route_url` FROM (SELECT `route_url` FROM `{$target}` "
                . "WHERE `tier_id` = {$tierId}) AS `er`) "
                . "OR `id` NOT IN (SELECT `min_id` FROM (SELECT MIN(`id`) AS `min_id` "
                . "FROM `{$target}` GROUP BY `route_url`) AS `kr`))",
            "UPDATE `{$target}` SET `tier_id` = {$tierId}, `tier` = '{$tierName}' WHERE `tier_id` != {$tierId}",
        );
        TierCatalogTableSyncHelper::execBatch($pdo, $queries);
    }

    private static function syncTierModuleScopedMetadata(PDO $pdo, string $prefix): void
    {
        $modTable = $prefix . 'core_module_records';
        if (!TierCatalogTableSyncHelper::isBaseTable($pdo, $modTable)) {
            return;
        }

        $scoped = [
            'core_section_records', 'core_field_records', 'core_filter_records',
            'core_prefix_records', 'core_grid_tab_records', 'core_relation_grid_records',
            'core_relation_record_widget_records',
        ];
        foreach ($scoped as $baseName) {
            [$source, $target] = ['p_' . $baseName, $prefix . $baseName];
            $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $source, $target);
            $aliasedCols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $source, $target, 's');
            if ($cols === '' || $aliasedCols === '') {
                continue;
            }
            TierCatalogTableSyncHelper::execSafe($pdo, "REPLACE INTO `{$target}` ({$cols}) "
                . "SELECT {$aliasedCols} FROM `{$source}` s INNER JOIN `{$modTable}` m ON m.`id` = s.`module_id`");
            if ($baseName === 'core_relation_grid_records') {
                TierCatalogTableSyncHelper::execSafe($pdo, "DELETE FROM `{$target}` WHERE `module_id` "
                    . "NOT IN (SELECT `id` FROM `{$modTable}`)");
            } elseif ($baseName === 'core_relation_record_widget_records') {
                TierCatalogTableSyncHelper::execSafe($pdo, "DELETE FROM `{$target}` WHERE `user_id` IS NULL "
                    . "AND `module_id` NOT IN (SELECT `id` FROM `{$modTable}`)");
            }
        }

        $fldTarget = $prefix . 'core_field_records';
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $fldTarget)) {
            TierCatalogTableSyncHelper::execBatch($pdo, [
                "UPDATE `{$fldTarget}` SET `relation_table` = CONCAT('{$prefix}', SUBSTRING(`relation_table`, 3)) "
                    . "WHERE `relation_table` LIKE 'p\_%'",
                "UPDATE `{$fldTarget}` SET `column_expression` = REPLACE(REPLACE(REPLACE(`column_expression`, "
                    . "'p_rel_users_structure', '{$prefix}rel_users_structure'), "
                    . "'p_mod_structure_records', '{$prefix}mod_structure_records'), "
                    . "'p_mod_users_records', '{$prefix}mod_users_records') WHERE `column_expression` LIKE '%p\_%'",
            ]);
        }

        $rel1mTarget = $prefix . 'core_relation_1m_records';
        $relCols = TierCatalogTableSyncHelper::resolveSharedColumnList(
            $pdo, 'p_core_relation_1m_records', $rel1mTarget
        );
        $relAliased = TierCatalogTableSyncHelper::resolveSharedColumnList(
            $pdo, 'p_core_relation_1m_records', $rel1mTarget, 'r'
        );
        if ($relCols !== '') {
            TierCatalogTableSyncHelper::execSafe($pdo, "REPLACE INTO `{$rel1mTarget}` ({$relCols}) "
                . "SELECT {$relAliased} FROM `p_core_relation_1m_records` r "
                . "WHERE r.`source_module_id` IN (SELECT `id` FROM `{$modTable}`) "
                . "OR r.`target_module_id` IN (SELECT `id` FROM `{$modTable}`)");
        }
    }

    private static function syncCoreCatalogTables(PDO $pdo, string $prefix): void
    {
        foreach (self::CORE_CATALOG_TABLES as $baseName) {
            [$source, $target] = ['p_' . $baseName, $prefix . $baseName];
            if (in_array($baseName, TierCatalogTableSyncHelper::UPSERT_PACKAGE_TABLES, true)) {
                TierCatalogTableSyncHelper::upsertCatalogTable($pdo, $source, $target);
                continue;
            }
            $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $source, $target);
            if ($cols !== '' && TierCatalogTableSyncHelper::isBaseTable($pdo, $target)) {
                $where = TierCatalogTableSyncHelper::resolveCatalogWhereClause($baseName, $prefix, $cols);
                TierCatalogTableSyncHelper::execSafe(
                    $pdo,
                    "INSERT IGNORE INTO `{$target}` ({$cols}) SELECT {$cols} FROM `{$source}`{$where}"
                );
            }
        }
        $relMmTarget = $prefix . 'core_relation_mm_records';
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $relMmTarget)) {
            TierCatalogTableSyncHelper::execSafe($pdo, "UPDATE `{$relMmTarget}` SET `intermediate_table` = "
                . "CONCAT('{$prefix}', SUBSTRING(`intermediate_table`, 3)) WHERE `intermediate_table` LIKE 'p\_%'");
        }
    }

    private static function syncTierInstanceRow(PDO $pdo, string $prefix, int $tierId): void
    {
        $target = $prefix . 'core_tiers';
        $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, 'p_core_tiers', $target);
        if ($cols !== '' && TierCatalogTableSyncHelper::isBaseTable($pdo, $target)) {
            TierCatalogTableSyncHelper::execSafe($pdo, "REPLACE INTO `{$target}` ({$cols}) "
                . "SELECT {$cols} FROM `p_core_tiers` WHERE `id` = {$tierId}");
        }
    }

    private static function syncCrmCatalogTables(PDO $pdo, string $targetPrefix): void
    {
        foreach (self::CRM_CATALOG_TABLES as $baseName) {
            [$source, $target] = ['c_' . $baseName, $targetPrefix . $baseName];
            $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $source, $target);
            if ($cols !== '' && TierCatalogTableSyncHelper::isBaseTable($pdo, $target)) {
                TierCatalogTableSyncHelper::execSafe($pdo, "INSERT IGNORE INTO `{$target}` ({$cols}) "
                    . "SELECT {$cols} FROM `{$source}`");
            }
        }
    }

    private static function seedDefaultAutonumberPrefixes(PDO $pdo): void
    {
        $caseExpr = "CASE m.`name` WHEN 'tickets' THEN 'T' WHEN 'contracts' THEN 'K' "
            . "WHEN 'quotes' THEN 'O' WHEN 'orders' THEN 'Z' WHEN 'opportunities' THEN 'S' "
            . "WHEN 'products' THEN 'PR' WHEN 'services' THEN 'US' WHEN 'digitals' THEN 'CY' "
            . "WHEN 'sold_items' THEN 'SI' WHEN 'inquiries' THEN 'INQ' WHEN 'carts' THEN 'CRT' "
            . "WHEN 'projects' THEN 'PJ' WHEN 'project_tasks' THEN 'ZD' WHEN 'documents' THEN 'D' "
            . "WHEN 'companies' THEN 'F' WHEN 'contacts' THEN 'KT' WHEN 'partners' THEN 'PT' "
            . "WHEN 'suppliers' THEN 'DS' WHEN 'work_time' THEN 'WT' WHEN 'knowledge_base' THEN 'KB' "
            . 'ELSE UPPER(LEFT(m.`name`, 2)) END';
        foreach (TierRegistry::prefixes() as $pfx) {
            [$pT, $fT, $mT] = [$pfx . 'core_prefix_records', $pfx . 'core_field_records', $pfx . 'core_module_records'];
            if (
                TierCatalogTableSyncHelper::isBaseTable($pdo, $pT)
                && TierCatalogTableSyncHelper::isBaseTable($pdo, $fT)
                && TierCatalogTableSyncHelper::isBaseTable($pdo, $mT)
            ) {
                TierCatalogTableSyncHelper::execSafe($pdo, "INSERT IGNORE INTO `{$pT}` "
                    . '(`module_id`, `field_id`, `name`, `prefix`, `postfix`, `pattern`, `leading_zeros`, '
                    . '`start_number`, `current_number`, `step`, `reset_frequency`, `is_active`, `status`, '
                    . "`special_access`, `created_by`, `owner`) SELECT f.`module_id`, f.`id`, f.`label`, {$caseExpr}, "
                    . "'', '{PREFIX}{NUMBER}', 5, 1, 1, 1, 'never', 1, 'active', 1, 1, 1 "
                    . "FROM `{$fT}` f INNER JOIN `{$mT}` m ON m.`id` = f.`module_id` WHERE f.`uitype_id` = 1005");
            }
        }
    }

    private static function backfillTierProfilePermissions(PDO $pdo, string $prefix, ?int $tierId = null): void
    {
        $modTable = $prefix . 'core_module_records';
        if (!TierCatalogTableSyncHelper::isBaseTable($pdo, $modTable)) {
            return;
        }
        $tierExpr = $tierId !== null ? (string) $tierId : '`tier_id`';
        $mTierExpr = $tierId !== null ? (string) $tierId : 'm.`tier_id`';
        $verb = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        $accessTable = $prefix . 'core_access_modules';
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $accessTable)) {
            TierCatalogTableSyncHelper::execSafe($pdo, "{$verb} `{$accessTable}` (`module_id`, `module_name`, "
                . "`tier_id`, `access_level`) SELECT `id`, `name`, {$tierExpr}, 'public_read' "
                . "FROM `{$modTable}` WHERE `is_active` = 1");
        }
        $profModTable = $prefix . 'core_profile_modules';
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $profModTable)) {
            $cols = '(`profile_id`, `module_id`, `module_name`, `tier_id`, '
                . '`can_view`, `can_create`, `can_edit`, `can_delete`)';
            TierCatalogTableSyncHelper::execBatch($pdo, [
                "{$verb} `{$profModTable}` {$cols} SELECT 1, `id`, `name`, {$tierExpr}, 1, 1, 1, 1 "
                    . "FROM `{$modTable}` WHERE `is_active` = 1",
                "{$verb} `{$profModTable}` {$cols} SELECT 2, `id`, `name`, {$tierExpr}, 1, 0, 0, 0 "
                    . "FROM `{$modTable}` WHERE `is_active` = 1",
            ]);
        }
        $fldTable = $prefix . 'core_field_records';
        $profFldTable = $prefix . 'core_profile_fields';
        if (
            TierCatalogTableSyncHelper::isBaseTable($pdo, $fldTable)
            && TierCatalogTableSyncHelper::isBaseTable($pdo, $profFldTable)
        ) {
            $fCols = '(`profile_id`, `module_id`, `module_name`, `tier_id`, `field_key`, `permission`)';
            $from = "FROM `{$fldTable}` f INNER JOIN `{$modTable}` m ON m.`id` = f.`module_id` WHERE m.`is_active` = 1";
            TierCatalogTableSyncHelper::execBatch($pdo, [
                "{$verb} `{$profFldTable}` {$fCols} "
                    . "SELECT 1, m.`id`, m.`name`, {$mTierExpr}, f.`field_key`, 'edit' {$from}",
                "{$verb} `{$profFldTable}` {$fCols} "
                    . "SELECT 2, m.`id`, m.`name`, {$mTierExpr}, f.`field_key`, 'view' {$from}",
            ]);
        }
    }
}
