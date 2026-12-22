<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\{Model\AppTier, Service\TierRegistry};
use PDO;

/** Synchronizes physical per-tier metadata and configuration tables across all registered tiers. */
final class TierPhysicalTableSynchronizer implements ResettableCacheInterface
{
    private const array CORE_CATALOG_TABLES = [
        'core_picklist_records', 'core_picklist_value_records', 'core_tag_records', 'core_tag_value_records',
        'core_uitype_records', 'core_relation_mm_records', 'core_widget_records',
        'core_record_view_records', 'core_action_records', 'mod_access_records', 'core_access_modules',
        'core_access_rules', 'mod_cron_records', 'mod_integrations_records', 'mod_mail_template_records',
        'core_language_records', 'core_language_associations', 'core_system_requirements', 'core_api_methods',
        'core_tier_api_methods', 'core_data_mapping_records', 'mod_currencies_records', 'mod_discounts_records',
    ];
    private const array CRM_CATALOG_TABLES = [
        'core_picklist_records', 'core_picklist_value_records', 'core_tag_records', 'core_tag_value_records',
        'mod_currencies_records', 'mod_discounts_records', 'mod_tax_rates_records', 'mod_tax_groups_records',
        'mod_tax_group_items', 'mod_tax_rules_records', 'mod_pdf_template_records', 'mod_workflows_records',
        'mod_checklist_records', 'core_inventory_field_records',
    ];
    private const array MODULE_PHYSICAL_TABLES = [
        'workflows' => ['mod_workflows_records', 'mod_workflow_runs_records'],
        'checklist' => ['mod_checklist_records', 'rel_checklist_records'],
        'pdf_templates' => ['mod_pdf_template_records', 'mod_pdf_template_versions_records',
            'mod_pdf_queue_records', 'mod_pdf_verification_records'],
        'documents' => ['mod_document_folders_records', 'mod_documents_records',
            'mod_documents_records_relations', 'mod_document_files_records', 'mod_document_versions_records'],
        'quotes' => ['mod_quotes_inventory'], 'orders' => ['mod_orders_inventory'],
        'carts' => ['mod_carts_inventory'], 'invoices' => ['mod_invoices_inventory'],
        'cost_invoices' => ['mod_cost_invoices_inventory'],
    ];

    public static function resetMemoryState(): void { TierCatalogTableSyncHelper::resetMemoryState(); }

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
            $panelPfx = AppTier::panel()->prefix();
            $crmPfx = AppTier::crm()->prefix();
            ProfilePermissionsPostInstallHook::backfillCatalogPermissions($pdo, $panelPfx, null);
            foreach (self::workloadPrefixIdMap() as $prefix => $tierId) {
                self::syncTierModules($pdo, $prefix, $tierId);
                self::ensureModulePhysicalTables($pdo, $prefix, $isMysql);
                self::syncTierModuleScopedMetadata($pdo, $prefix);
                ProfilePermissionsPostInstallHook::backfillCatalogPermissions($pdo, $prefix, $tierId);
                self::syncCoreCatalogTables($pdo, $prefix);
                self::syncTierInstanceRow($pdo, $prefix, $tierId);
            }
            foreach (self::allPrefixes() as $pfx) {
                if ($pfx !== $crmPfx) {
                    self::syncCrmCatalogTables($pdo, $pfx);
                }
            }
            $schemaMap = TierCatalogTableSyncHelper::loadTableColumnsMap($pdo, $driver);
            SystemSharedFieldProvisioner::applyCombinedSystemColumns($pdo, $schemaMap, $driver);
            SystemOwnershipFieldProvisioner::synchronize($pdo, $schemaMap);
            SystemSharedFieldProvisioner::synchronize($pdo, $schemaMap);
            ModuleCompanionTableProvisioner::synchronize($pdo, $schemaMap);
            (new RecordScopeIndexProvisioner($pdo))
                ->synchronize(TierCatalogTableSyncHelper::loadTableColumnsMap($pdo, $driver));
            self::seedDefaultAutonumberPrefixes($pdo);
            self::syncMenuTables($pdo);
            $liveCols = TierCatalogTableSyncHelper::loadTableColumnsMap($pdo, $driver);
            $liveMap = array_fill_keys(array_keys($liveCols), true);
            LogModuleOwnershipFieldPruner::prune($pdo, dirname(__DIR__, 4), $liveMap);
            foreach (self::allPrefixes() as $pfx) {
                if (isset($liveMap[$pfx . 'core_action_records'])) {
                    TierCatalogTableSyncHelper::execSafe(
                        $pdo, "UPDATE `{$pfx}core_action_records` SET `is_shared` = 0 WHERE `is_shared` != 0"
                    );
                }
            }
            if ($isMysql) {
                WorkloadDictionarySqlApplier::applyPostSyncProfileCapabilities($pdo, dirname(__DIR__, 4));
            }
        } finally {
            if ($isMysql) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
            }
        }
    }

    /** Upserts 2-step language and record-view package rows from `p_` into workload tier tables. */
    public static function syncExtensionPackageTables(PDO $pdo): void
    {
        self::resetMemoryState();
        $pPfx = AppTier::panel()->prefix();
        foreach (self::workloadPrefixes() as $pfx) {
            foreach (TierCatalogTableSyncHelper::UPSERT_PACKAGE_TABLES as $b) {
                TierCatalogTableSyncHelper::upsertCatalogTable($pdo, $pPfx . $b, $pfx . $b);
            }
        }
    }

    private static function syncMenuTables(PDO $pdo): void
    {
        $pMenu = AppTier::panel()->menuTable();
        foreach (self::workloadPrefixIdMap() as $prefix => $tierId) {
            $tierTable = $prefix . 'core_menu_records';
            $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pMenu, $tierTable);
            if ($cols !== '') {
                TierCatalogTableSyncHelper::execBatch(
                    $pdo, TierCatalogTableSyncHelper::buildWorkloadMenuSyncBatch($tierTable, $cols, $tierId)
                );
            }
        }
        foreach (self::allPrefixes() as $prefix) {
            $tbl = $prefix . 'core_menu_records';
            if (TierCatalogTableSyncHelper::isBaseTable($pdo, $tbl)) {
                WorkloadCompatibleModuleMetaFilter::assignDefaultMenuTemplates($pdo, $tbl);
            }
        }
    }

    private static function normalizeModuleTierLabels(PDO $pdo): void
    {
        [$pPfx, $cPfx] = [AppTier::panel()->prefix(), AppTier::crm()->prefix()];
        [$t, $f] = [AppTier::panel()->coreTable('module_records'), AppTier::panel()->coreTable('field_records')];
        $wkPfx = self::workloadPrefixes();
        $pNames = "`name` IN ('categories', 'shop_pages', 'pages', 'shop_shipping_methods', 'shop_payment_methods')";
        $cLike = str_replace('_', '\_', $cPfx);
        TierCatalogTableSyncHelper::execBatch($pdo, [
            "UPDATE `{$t}` SET `tier` = 'crm' WHERE `tier_id` = 3 AND `tier` = 'user'",
            "UPDATE `{$t}` SET `tier` = 'panel' WHERE `tier_id` = 1 AND `tier` IN ('admin', 'user')",
            ...TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries($t, 'table_name', $pPfx, $wkPfx, $pNames),
            ...TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries($f, 'relation_table', $pPfx, $wkPfx),
            "UPDATE `{$f}` SET `column_expression` = REPLACE(REPLACE(REPLACE(`column_expression`, "
                . "'{$cPfx}rel_users_structure', '{$pPfx}rel_users_structure'), "
                . "'{$cPfx}mod_structure_records', '{$pPfx}mod_structure_records'), "
                . "'{$cPfx}mod_users_records', '{$pPfx}mod_users_records') WHERE `column_expression` LIKE '%{$cLike}%'",
        ]);
    }

    private static function syncTierModules(PDO $pdo, string $prefix, int $tierId): void
    {
        [$pMod, $target] = [AppTier::panel()->coreTable('module_records'), $prefix . 'core_module_records'];
        $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pMod, $target);
        if ($cols === '') {
            return;
        }
        [$tierName, $cpOnly, $excludedSql, $allowedSql] = self::resolveTierModuleSqlClauses($pdo, $cols, $tierId);
        $queries = ["REPLACE INTO `{$target}` ({$cols}) SELECT {$cols} FROM `{$pMod}` "
            . "WHERE (`tier_id` = {$tierId}{$allowedSql}) AND `name` NOT IN ({$excludedSql})"];
        if ($tierId !== 1) {
            if ($cpOnly !== []) {
                $panelOnlySql = implode(', ', array_map(static fn(string $name): string => "'{$name}'", $cpOnly));
                $queries[] = "DELETE FROM `{$target}` WHERE `name` IN ({$panelOnlySql})";
            }
            $queries[] = "UPDATE `{$target}` SET `route_url` = '/notifications' WHERE `name` = 'notifications'";
            if (str_contains($cols, '`has_cards`')) {
                $queries[] = "UPDATE `{$target}` SET `has_cards` = COALESCE((SELECT p.`has_cards` FROM "
                    . "`{$pMod}` p WHERE p.`id` = `{$target}`.`id`), `has_cards`), `cards_config_json` "
                    . "= COALESCE((SELECT p.`cards_config_json` FROM `{$pMod}` p WHERE p.`id` = "
                    . "`{$target}`.`id`), `cards_config_json`) WHERE `name` = 'users'";
            }
        }
        $queries = array_merge(
            $queries,
            TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries(
                $target, 'table_name', $prefix, self::allPrefixes()
            ),
            [
                "DELETE FROM `{$target}` WHERE `tier_id` != {$tierId} AND (`name` IN (SELECT `name` FROM "
                    . "(SELECT `name` FROM `{$target}` WHERE `tier_id` = {$tierId}) AS `e`) OR `id` NOT IN "
                    . "(SELECT `min_id` FROM (SELECT MIN(`id`) AS `min_id` FROM `{$target}` GROUP BY `name`) AS `k`))",
                "DELETE FROM `{$target}` WHERE `tier_id` != {$tierId} AND (`route_url` IN (SELECT `route_url` FROM "
                    . "(SELECT `route_url` FROM `{$target}` WHERE `tier_id` = {$tierId}) AS `er`) OR `id` NOT IN "
                    . "(SELECT `min_id` FROM (SELECT MIN(`id`) AS `min_id` FROM `{$target}` "
                    . "GROUP BY `route_url`) AS `kr`))",
                "UPDATE `{$target}` SET `tier_id` = {$tierId}, `tier` = '{$tierName}' WHERE `tier_id` != {$tierId}",
            ]
        );
        TierCatalogTableSyncHelper::execBatch($pdo, $queries);
    }

    /** @return array{0: string, 1: list<string>, 2: string, 3: string} */
    private static function resolveTierModuleSqlClauses(PDO $pdo, string $cols, int $tierId): array
    {
        $desc = TierRegistry::findById($tierId);
        $resolvedTier = AppTier::tryFromTierId($tierId);
        $tierName = $desc->name ?? $resolvedTier->value ?? 'panel';
        $lookupPdo = str_contains($cols, '`is_control_plane_only`') ? $pdo : null;
        $allowsWf = \App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::allowsModule($desc, 'workflows');
        $cpRaw = array_merge(
            BootstrapModuleCatalogConfig::PANEL_ONLY_MODULES,
            EngineModuleTierGuard::getControlPlaneOnlyModules($lookupPdo)
        );
        $cpOnly = array_values(array_unique(array_filter(
            $cpRaw,
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1 && !($allowsWf && $n === 'workflows')
        )));
        $cfgOnly = array_values(array_filter(
            EngineModuleTierGuard::getConfigurationModules($lookupPdo),
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1
        ));
        $excluded = array_values(array_unique(['users', 'system_users', ...$cpOnly, ...$cfgOnly]));
        $excludedSql = implode(', ', array_map(static fn(string $name): string => "'{$name}'", $excluded));
        $allowedMods = array_values(array_filter(
            \App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::modules($desc),
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1 && !in_array($n, $excluded, true)
        ));
        $inMods = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $allowedMods));

        return [$tierName, $cpOnly, $excludedSql, $allowedMods !== [] ? " OR `name` IN ({$inMods})" : ''];
    }

    private static function ensureModulePhysicalTables(PDO $pdo, string $prefix, bool $isMysql): void
    {
        $modTable = $prefix . 'core_module_records';
        if (!$isMysql || !TierCatalogTableSyncHelper::isBaseTable($pdo, $modTable)) { return; }
        [$names, $hasInventory] = self::detectActiveTierModuleFlags($pdo, $modTable);
        $suffixes = $hasInventory ? ['core_inventory_field_records'] : [];
        foreach (self::MODULE_PHYSICAL_TABLES as $mod => $modSuffixes) {
            if (isset($names[$mod])) { array_push($suffixes, ...$modSuffixes); }
        }
        $templatePfx = [AppTier::crm()->prefix(), AppTier::panel()->prefix(), AppTier::helpdesk()->prefix()];
        foreach (array_unique($suffixes) as $sfx) {
            $dst = $prefix . $sfx;
            foreach (!TierCatalogTableSyncHelper::isBaseTable($pdo, $dst) ? $templatePfx : [] as $srcPfx) {
                if (TierCatalogTableSyncHelper::isBaseTable($pdo, $srcPfx . $sfx)) {
                    $ddl = "CREATE TABLE IF NOT EXISTS `{$dst}` LIKE `{$srcPfx}{$sfx}`";
                    TierCatalogTableSyncHelper::execSafe($pdo, $ddl);
                    TierCatalogTableSyncHelper::registerBaseTable($pdo, $dst);
                    break;
                }
            }
        }
    }

    /** @return array{0: array<string, bool>, 1: bool} */
    private static function detectActiveTierModuleFlags(PDO $pdo, string $modTable): array
    {
        $sel = str_contains(TierCatalogTableSyncHelper::resolveColumnList($pdo, $modTable), '`has_inventory`')
            ? '`name`, `has_inventory`' : '`name`';
        $stmt = $pdo->query("SELECT {$sel} FROM `{$modTable}`");
        [$names, $hasInv] = [[], false];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (($n = (string) ($row['name'] ?? '')) !== '') { $names[$n] = true; }
            $hasInv = $hasInv || (int) ($row['has_inventory'] ?? 0) === 1
                || in_array($n, ['inventory', 'quotes', 'orders', 'carts', 'invoices'], true);
        }
        return [$names, $hasInv];
    }

    private static function syncTierModuleScopedMetadata(PDO $pdo, string $prefix): void
    {
        $modTable = $prefix . 'core_module_records';
        if (!TierCatalogTableSyncHelper::isBaseTable($pdo, $modTable)) { return; }
        $pPfx = AppTier::panel()->prefix();
        $scoped = [
            'core_section_records', 'core_field_records', 'core_filter_records', 'core_prefix_records',
            'core_grid_tab_records', 'core_relation_grid_records',
        ];
        foreach ($scoped as $baseName) {
            [$source, $target] = [$pPfx . $baseName, $prefix . $baseName];
            $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $source, $target);
            $aliasedCols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $source, $target, 's');
            if ($cols === '' || $aliasedCols === '') { continue; }
            TierCatalogTableSyncHelper::execSafe($pdo, "REPLACE INTO `{$target}` ({$cols}) "
                . "SELECT {$aliasedCols} FROM `{$source}` s INNER JOIN `{$modTable}` m ON m.`id` = s.`module_id`");
            if ($baseName === 'core_relation_grid_records') {
                TierCatalogTableSyncHelper::execSafe($pdo, "DELETE FROM `{$target}` WHERE `module_id` "
                    . "NOT IN (SELECT `id` FROM `{$modTable}`)");
            }
        }
        $fldTarget = $prefix . 'core_field_records';
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $fldTarget)) {
            $pLike = str_replace('_', '\_', $pPfx);
            TierCatalogTableSyncHelper::execBatch($pdo, [
                ...TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries(
                    $fldTarget, 'relation_table', $prefix, self::allPrefixes()
                ),
                "UPDATE `{$fldTarget}` SET `column_expression` = REPLACE(REPLACE(REPLACE(`column_expression`, "
                    . "'{$pPfx}rel_users_structure', '{$prefix}rel_users_structure'), "
                    . "'{$pPfx}mod_structure_records', '{$prefix}mod_structure_records'), "
                    . "'{$pPfx}mod_users_records', '{$prefix}mod_users_records') "
                    . "WHERE `column_expression` LIKE '%{$pLike}%'",
            ]);
        }
        [$r1m, $pR1m] = [$prefix . 'core_relation_1m_records', $pPfx . 'core_relation_1m_records'];
        $relCols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pR1m, $r1m);
        $relAliased = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pR1m, $r1m, 'r');
        if ($relCols !== '') {
            TierCatalogTableSyncHelper::execSafe($pdo, "REPLACE INTO `{$r1m}` ({$relCols}) "
                . "SELECT {$relAliased} FROM `{$pR1m}` r WHERE r.`source_module_id` IN "
                . "(SELECT `id` FROM `{$modTable}`) OR r.`target_module_id` IN (SELECT `id` FROM `{$modTable}`)");
        }
    }

    private static function syncCoreCatalogTables(PDO $pdo, string $prefix): void
    {
        $pPfx = AppTier::panel()->prefix();
        foreach (self::CORE_CATALOG_TABLES as $baseName) {
            [$source, $target] = [$pPfx . $baseName, $prefix . $baseName];
            if (in_array($baseName, TierCatalogTableSyncHelper::UPSERT_PACKAGE_TABLES, true)) {
                TierCatalogTableSyncHelper::upsertCatalogTable($pdo, $source, $target);
                continue;
            }
            $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $source, $target);
            if ($cols !== '' && TierCatalogTableSyncHelper::isBaseTable($pdo, $target)) {
                $where = TierCatalogTableSyncHelper::resolveCatalogWhereClause($baseName, $prefix, $cols);
                TierCatalogTableSyncHelper::execSafe(
                    $pdo, "INSERT IGNORE INTO `{$target}` ({$cols}) SELECT {$cols} FROM `{$source}`{$where}"
                );
            }
        }
        $relMmTarget = $prefix . 'core_relation_mm_records';
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $relMmTarget)) {
            TierCatalogTableSyncHelper::execBatch($pdo, TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries(
                $relMmTarget, 'intermediate_table', $prefix, self::allPrefixes()
            ));
        }
    }

    private static function syncTierInstanceRow(PDO $pdo, string $prefix, int $tierId): void
    {
        [$pTiers, $target] = [AppTier::panel()->coreTable('tiers'), $prefix . 'core_tiers'];
        $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pTiers, $target);
        if ($cols !== '' && TierCatalogTableSyncHelper::isBaseTable($pdo, $target)) {
            $sql = "REPLACE INTO `{$target}` ({$cols}) SELECT {$cols} FROM `{$pTiers}` WHERE `id` = {$tierId}";
            TierCatalogTableSyncHelper::execSafe($pdo, $sql);
        }
    }

    private static function syncCrmCatalogTables(PDO $pdo, string $targetPrefix): void
    {
        [$cPfx, $pPfx] = [AppTier::crm()->prefix(), AppTier::panel()->prefix()];
        foreach (self::CRM_CATALOG_TABLES as $base) {
            $src = TierCatalogTableSyncHelper::isBaseTable($pdo, $cPfx . $base) ? $cPfx . $base : $pPfx . $base;
            $dst = $targetPrefix . $base;
            $cols = ($src !== $dst && TierCatalogTableSyncHelper::isBaseTable($pdo, $dst))
                ? TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $src, $dst) : '';
            if ($cols !== '') {
                $sql = "INSERT IGNORE INTO `{$dst}` ({$cols}) SELECT {$cols} FROM `{$src}`";
                TierCatalogTableSyncHelper::execSafe($pdo, $sql);
            }
        }
    }

    private static function seedDefaultAutonumberPrefixes(PDO $pdo): void
    {
        $caseExpr = "CASE m.`name` WHEN 'tickets' THEN 'T' WHEN 'contracts' THEN 'K' WHEN 'quotes' THEN 'O' "
            . "WHEN 'orders' THEN 'Z' WHEN 'opportunities' THEN 'S' WHEN 'products' THEN 'PR' "
            . "WHEN 'services' THEN 'US' WHEN 'digitals' THEN 'CY' WHEN 'sold_items' THEN 'SI' "
            . "WHEN 'inquiries' THEN 'INQ' WHEN 'carts' THEN 'CRT' WHEN 'projects' THEN 'PJ' "
            . "WHEN 'project_tasks' THEN 'ZD' WHEN 'documents' THEN 'D' WHEN 'companies' THEN 'F' "
            . "WHEN 'contacts' THEN 'KT' WHEN 'partners' THEN 'PT' WHEN 'suppliers' THEN 'DS' "
            . "WHEN 'work_time' THEN 'WT' WHEN 'knowledge_base' THEN 'KB' ELSE UPPER(LEFT(m.`name`, 2)) END";
        foreach (self::allPrefixes() as $pfx) {
            [$pT, $fT, $mT] = [$pfx . 'core_prefix_records', $pfx . 'core_field_records', $pfx . 'core_module_records'];
            if (TierCatalogTableSyncHelper::isBaseTable($pdo, $pT) && TierCatalogTableSyncHelper::isBaseTable($pdo, $fT)
                && TierCatalogTableSyncHelper::isBaseTable($pdo, $mT)
            ) {
                TierCatalogTableSyncHelper::execSafe($pdo, "INSERT IGNORE INTO `{$pT}` (`module_id`, `field_id`, "
                    . '`name`, `prefix`, `postfix`, `pattern`, `leading_zeros`, `start_number`, `current_number`, '
                    . '`step`, `reset_frequency`, `is_active`, `status`, `special_access`, `created_by`, `owner`) '
                    . "SELECT f.`module_id`, f.`id`, f.`label`, {$caseExpr}, '', '{PREFIX}{NUMBER}', 5, 1, 1, 1, "
                    . "'never', 1, 'active', 1, 1, 1 FROM `{$fT}` f INNER JOIN `{$mT}` m ON m.`id` = f.`module_id` "
                    . 'WHERE f.`uitype_id` = 1005');
            }
        }
    }

    /** @return array<string, int> */
    private static function workloadPrefixIdMap(): array { return TierRegistry::workloadPrefixIdMap(); }
    /** @return list<string> */
    private static function allPrefixes(): array { return TierRegistry::prefixes(); }
    /** @return list<string> */
    private static function workloadPrefixes(): array { return TierRegistry::workloadPrefixes(); }
}
