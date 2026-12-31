<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/** Synchronizes physical per-tier metadata and configuration tables across all registered tiers. */
final class TierPhysicalTableSynchronizer implements ResettableCacheInterface
{
    private const array CORE_CATALOG_TABLES = [
        'core_picklist_records', 'core_picklist_value_records', 'core_tag_records', 'core_tag_value_records',
        'core_uitype_records', 'core_relation_mm_records', 'core_widget_records', 'core_record_view_records',
        'core_action_records', 'mod_access_records', 'core_access_modules', 'core_access_rules', 'mod_cron_records',
        'mod_integrations_records', 'mod_mail_template_records', 'core_language_records', 'core_language_associations',
        'core_system_requirements', 'core_api_methods', 'core_tier_api_methods', 'core_data_mapping_records',
        'mod_currencies_records', 'mod_discounts_records',
    ];
    private const array CRM_CATALOG_TABLES = [
        'core_picklist_records', 'core_picklist_value_records', 'core_tag_records', 'core_tag_value_records',
        'mod_currencies_records', 'mod_discounts_records', 'mod_tax_rates_records', 'mod_tax_groups_records',
        'mod_tax_group_items', 'mod_tax_rules_records', 'mod_pdf_template_records', 'mod_workflows_records',
        'mod_checklist_records', 'core_line_item_field_records',
    ];
    private const array MODULE_PHYSICAL_TABLES = [
        'workflows' => ['mod_workflows_records', 'mod_workflow_runs_records'],
        'checklist' => ['mod_checklist_records', 'rel_checklist_records'],
        'pdf_templates' => ['mod_pdf_template_records', 'mod_pdf_template_versions_records',
            'mod_pdf_queue_records', 'mod_pdf_verification_records'],
        'documents' => ['mod_document_folders_records', 'mod_documents_records',
            'mod_documents_records_relations', 'mod_document_files_records', 'mod_document_versions_records'],
        'quotes' => ['mod_quotes_line_items'], 'orders' => ['mod_orders_line_items'],
        'carts' => ['mod_carts_line_items'], 'invoices' => ['mod_invoices_line_items'],
        'cost_invoices' => ['mod_cost_invoices_line_items'],
        'warehouses' => ['mod_warehouse_stock_records', 'logs_stock_ledger_records'],
        'goods_receipts' => ['mod_goods_receipts_line_items', 'rel_goods_receipts_contacts_records'],
        'goods_issues' => ['mod_goods_issues_line_items', 'mod_goods_issues_records_relations',
            'rel_goods_issues_contacts_records'],
        'internal_receipts' => ['mod_internal_receipts_line_items', 'rel_internal_receipts_contacts_records'],
        'internal_issues' => ['mod_internal_issues_line_items', 'rel_internal_issues_contacts_records'],
        'warehouse_returns' => ['mod_warehouse_returns_line_items', 'mod_warehouse_returns_records_relations',
            'rel_warehouse_returns_contacts_records'],
        'warehouse_transfers_out' => ['mod_warehouse_transfers_out_line_items', 'rel_transfers_out_contacts_records'],
        'warehouse_transfers_in' => ['mod_warehouse_transfers_in_line_items', 'rel_transfers_in_contacts_records'],
        'purchase_orders' => ['mod_purchase_orders_line_items', 'mod_purchase_orders_records_relations',
            'rel_purchase_orders_contacts_records', 'rel_purchase_orders_payments_records'],
    ];
    public static function resetMemoryState(): void { TierCatalogTableSyncHelper::resetMemoryState(); }

    public static function synchronize(PDO $pdo): void
    {
        self::resetMemoryState();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $isMysql = $driver === 'mysql';
        if ($isMysql) { $pdo->exec('SET FOREIGN_KEY_CHECKS = 0;'); }
        try {
            if ($isMysql) { TierCatalogTableSyncHelper::preloadMysqlColumns($pdo); }
            self::normalizeModuleTierLabels($pdo);
            [$panelPfx, $crmPfx] = [AppTier::controlPlane()->prefix(), AppTier::workspace()->prefix()];
            ProfilePermissionsPostInstallHook::backfillCatalogPermissions($pdo, $panelPfx, null);
            foreach (TierRegistry::workloadPrefixIdMap() as $prefix => $tierId) {
                self::syncTierModules($pdo, $prefix, $tierId);
                self::ensureModulePhysicalTables($pdo, $prefix, $isMysql);
                self::syncTierModuleScopedMetadata($pdo, $prefix);
                ProfilePermissionsPostInstallHook::backfillCatalogPermissions($pdo, $prefix, $tierId);
                self::syncCoreCatalogTables($pdo, $prefix);
                self::syncTierInstanceRow($pdo, $prefix, $tierId);
            }
            foreach (TierRegistry::prefixes() as $pfx) {
                if ($pfx !== $crmPfx) { self::syncCrmCatalogTables($pdo, $pfx); }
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
            foreach (TierRegistry::prefixes() as $pfx) {
                if (isset($liveMap[$pfx . 'core_action_records'])) {
                    $q = "UPDATE `{$pfx}core_action_records` SET `is_shared` = 0 WHERE `is_shared` != 0";
                    TierCatalogTableSyncHelper::execSafe($pdo, $q);
                }
            }
            if ($isMysql) { self::applyPostSyncAssetsAndCapabilities($pdo, $liveCols); }
        } finally {
            if ($isMysql) { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;'); }
        }
    }
    /** @param array<string, array<string, bool>> $liveCols */
    private static function applyPostSyncAssetsAndCapabilities(PDO $pdo, array $liveCols): void
    {
        [$rootDir, $applier] = [dirname(__DIR__, 4), new WorkloadDictionarySqlApplier($pdo)];
        foreach (TierRegistry::all($rootDir) as $tName => $tDesc) {
            if (isset($liveCols[$tDesc->prefix . 'core_module_records']['assets_json'])) {
                $applier->syncCoreManifestAssets($tDesc->prefix, $tName, $rootDir);
            }
        }
        WorkloadDictionarySqlApplier::applyPostSyncProfileCapabilities($pdo, $rootDir);
    }
    /** Upserts 2-step language and record-view package rows from Control Plane into workload tier tables. */
    public static function syncExtensionPackageTables(PDO $pdo): void
    {
        self::resetMemoryState();
        $pPfx = AppTier::controlPlane()->prefix();
        foreach (TierRegistry::workloadPrefixes() as $pfx) {
            foreach (TierCatalogTableSyncHelper::UPSERT_PACKAGE_TABLES as $b) {
                TierCatalogTableSyncHelper::upsertCatalogTable($pdo, $pPfx . $b, $pfx . $b);
            }
        }
    }

    private static function syncMenuTables(PDO $pdo): void
    {
        $pMenu = AppTier::controlPlane()->menuTable();
        foreach (TierRegistry::workloadPrefixIdMap() as $prefix => $tierId) {
            $tTbl = $prefix . 'core_menu_records';
            if (($cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pMenu, $tTbl)) !== '') {
                TierCatalogTableSyncHelper::execBatch(
                    $pdo, TierCatalogTableSyncHelper::buildWorkloadMenuSyncBatch($tTbl, $cols, $tierId)
                );
            }
        }
        foreach (TierRegistry::prefixes() as $prefix) {
            if (TierCatalogTableSyncHelper::isBaseTable($pdo, $prefix . 'core_menu_records')) {
                WorkloadCompatibleModuleMetaFilter::assignDefaultMenuTemplates($pdo, $prefix . 'core_menu_records');
            }
        }
    }

    private static function normalizeModuleTierLabels(PDO $pdo): void
    {
        [$pPfx, $cPfx] = [AppTier::controlPlane()->prefix(), AppTier::workspace()->prefix()];
        [$t, $f] = [$pPfx . 'core_module_records', $pPfx . 'core_field_records'];
        $wkPfx = TierRegistry::workloadPrefixes();
        $pNames = "`name` IN ('categories', 'cms_pages', 'pages', 'cms_shipping_methods', 'cms_payment_methods')";
        $cLike = str_replace('_', '\_', $cPfx);
        $tierLabelUpdates = [];
        foreach (TierRegistry::all() as $d) {
            if (preg_match('/^[a-z0-9_-]+$/', $d->name) === 1) {
                $tierLabelUpdates[] = "UPDATE `{$t}` SET `tier` = '{$d->name}' "
                    . "WHERE `tier_id` = {$d->id} AND `tier` != '{$d->name}'";
            }
        }
        TierCatalogTableSyncHelper::execBatch($pdo, [
            ...$tierLabelUpdates,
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
        [$pMod, $target] = [AppTier::controlPlane()->coreTable('module_records'), $prefix . 'core_module_records'];
        $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pMod, $target);
        if ($cols === '') { return; }
        [$tierName, $cpOnly, $excludedSql, $allowedSql] = self::resolveTierModuleSqlClauses($pdo, $cols, $tierId);
        $isControlPlane = AppTier::tryFromTierId($tierId)?->isControlPlane() ?? false;
        $queries = ["REPLACE INTO `{$target}` ({$cols}) SELECT {$cols} FROM `{$pMod}` "
            . "WHERE (`tier_id` = {$tierId}{$allowedSql}) AND `name` NOT IN ({$excludedSql})"];
        if (!$isControlPlane) {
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
                $target, 'table_name', $prefix, TierRegistry::prefixes()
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
        $tierName = $desc->name ?? AppTier::tryFromTierId($tierId)->value ?? AppTier::controlPlane()->value;
        $lookupPdo = str_contains($cols, '`is_control_plane_only`') ? $pdo : null;
        $allowsWf = $desc !== null && $desc->allowsOperationalModule('workflows');
        $cpRaw = [...BootstrapModuleCatalogConfig::PANEL_ONLY_MODULES,
            ...EngineModuleTierGuard::getControlPlaneOnlyModules($lookupPdo)];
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
            $desc !== null ? $desc->modules : [],
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1 && !in_array($n, $excluded, true)
        ));
        $inMods = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $allowedMods));
        return [$tierName, $cpOnly, $excludedSql, $allowedMods !== [] ? " OR `name` IN ({$inMods})" : ''];
    }

    private static function ensureModulePhysicalTables(PDO $pdo, string $prefix, bool $isMysql): void
    {
        $modTable = $prefix . 'core_module_records';
        if (!$isMysql || !TierCatalogTableSyncHelper::isBaseTable($pdo, $modTable)) { return; }
        [$names, $hasLineItems] = self::detectActiveTierModuleFlags($pdo, $modTable);
        $suffixes = $hasLineItems ? ['core_line_item_field_records'] : [];
        foreach (self::MODULE_PHYSICAL_TABLES as $mod => $modSuffixes) {
            if (isset($names[$mod])) { array_push($suffixes, ...$modSuffixes); }
        }
        $tplPfx = array_values(array_unique([
            AppTier::workspace()->prefix(), AppTier::panel()->prefix(), ...TierRegistry::prefixes(),
        ]));
        foreach (array_unique($suffixes) as $sfx) {
            $dst = $prefix . $sfx;
            foreach (!TierCatalogTableSyncHelper::isBaseTable($pdo, $dst) ? $tplPfx : [] as $srcPfx) {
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
        $sel = str_contains(TierCatalogTableSyncHelper::resolveColumnList($pdo, $modTable), '`has_line_items`')
            ? '`name`, `has_line_items`' : '`name`';
        $stmt = $pdo->query("SELECT {$sel} FROM `{$modTable}`");
        [$names, $hasInv] = [[], false];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (($n = (string) ($row['name'] ?? '')) !== '') { $names[$n] = true; }
            $hasInv = $hasInv || (int) ($row['has_line_items'] ?? 0) === 1
                || in_array($n, ['line_items', 'quotes', 'orders', 'carts', 'invoices'], true);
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
                    $fldTarget, 'relation_table', $prefix, TierRegistry::prefixes()
                ),
                "UPDATE `{$fldTarget}` SET `column_expression` = REPLACE(REPLACE(REPLACE(`column_expression`, "
                    . "'{$pPfx}rel_users_structure', '{$prefix}rel_users_structure'), "
                    . "'{$pPfx}mod_structure_records', '{$prefix}mod_structure_records'), "
                    . "'{$pPfx}mod_users_records', '{$prefix}mod_users_records') "
                    . "WHERE `column_expression` LIKE '%{$pLike}%'",
            ]);
        }
        [$r1m, $pR1m] = [$prefix . 'core_relation_1m_records', $pPfx . 'core_relation_1m_records'];
        if (($relCols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pR1m, $r1m)) !== '') {
            $relAliased = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pR1m, $r1m, 'r');
            TierCatalogTableSyncHelper::execSafe($pdo, "REPLACE INTO `{$r1m}` ({$relCols}) "
                . "SELECT {$relAliased} FROM `{$pR1m}` r WHERE r.`source_module_id` IN "
                . "(SELECT `id` FROM `{$modTable}`) OR r.`target_module_id` IN (SELECT `id` FROM `{$modTable}`)");
        }
    }

    private static function syncCoreCatalogTables(PDO $pdo, string $prefix): void
    {
        $pPfx = AppTier::controlPlane()->prefix();
        foreach (self::CORE_CATALOG_TABLES as $baseName) {
            [$source, $target] = [$pPfx . $baseName, $prefix . $baseName];
            if (in_array($baseName, TierCatalogTableSyncHelper::UPSERT_PACKAGE_TABLES, true)) {
                TierCatalogTableSyncHelper::upsertCatalogTable($pdo, $source, $target);
            } elseif (($cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $source, $target)) !== ''
                && TierCatalogTableSyncHelper::isBaseTable($pdo, $target)
            ) {
                $where = TierCatalogTableSyncHelper::resolveCatalogWhereClause($baseName, $prefix, $cols);
                TierCatalogTableSyncHelper::execSafe(
                    $pdo, "INSERT IGNORE INTO `{$target}` ({$cols}) SELECT {$cols} FROM `{$source}`{$where}"
                );
            }
        }
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $prefix . 'core_relation_mm_records')) {
            TierCatalogTableSyncHelper::execBatch($pdo, TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries(
                $prefix . 'core_relation_mm_records', 'intermediate_table', $prefix, TierRegistry::prefixes()
            ));
        }
    }

    private static function syncTierInstanceRow(PDO $pdo, string $prefix, int $tierId): void
    {
        [$pTiers, $target] = [AppTier::controlPlane()->coreTable('tiers'), $prefix . 'core_tiers'];
        $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($pdo, $pTiers, $target);
        if ($cols !== '' && TierCatalogTableSyncHelper::isBaseTable($pdo, $target)) {
            TierCatalogTableSyncHelper::execSafe(
                $pdo, "REPLACE INTO `{$target}` ({$cols}) SELECT {$cols} FROM `{$pTiers}` WHERE `id` = {$tierId}"
            );
        }
    }

    private static function syncCrmCatalogTables(PDO $pdo, string $targetPrefix): void
    {
        [$cPfx, $pPfx] = [AppTier::workspace()->prefix(), AppTier::controlPlane()->prefix()];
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
            . "WHEN 'goods_receipts' THEN 'PZ' WHEN 'goods_issues' THEN 'WZ' WHEN 'internal_receipts' THEN 'PW' "
            . "WHEN 'warehouse_returns' THEN 'ZW' WHEN 'warehouse_transfers_out' THEN 'MW' "
            . "WHEN 'warehouse_transfers_in' THEN 'MP' WHEN 'purchase_orders' THEN 'PO' "
            . "WHEN 'work_time' THEN 'WT' WHEN 'knowledge_base' THEN 'KB' ELSE UPPER(LEFT(m.`name`, 2)) END";
        foreach (TierRegistry::prefixes() as $pfx) {
            [$pT, $fT, $mT] = [$pfx . 'core_prefix_records', $pfx . 'core_field_records', $pfx . 'core_module_records'];
            if (TierCatalogTableSyncHelper::isBaseTable($pdo, $pT)
                && TierCatalogTableSyncHelper::isBaseTable($pdo, $fT)
                && TierCatalogTableSyncHelper::isBaseTable($pdo, $mT)) {
                TierCatalogTableSyncHelper::execSafe($pdo, "INSERT IGNORE INTO `{$pT}` (`module_id`, `field_id`, "
                    . '`name`, `prefix`, `postfix`, `pattern`, `leading_zeros`, `start_number`, `current_number`, '
                    . '`step`, `reset_frequency`, `is_active`, `status`, `special_access`, `created_by`, `owner`) '
                    . "SELECT f.`module_id`, f.`id`, f.`label`, {$caseExpr}, '', '{PREFIX}{NUMBER}', 5, 1, 1, 1, "
                    . "'never', 1, 'active', 1, 1, 1 FROM `{$fT}` f INNER JOIN `{$mT}` m ON m.`id` = f.`module_id` "
                    . 'WHERE f.`uitype_id` = 1005');
            }
        }
    }
}
