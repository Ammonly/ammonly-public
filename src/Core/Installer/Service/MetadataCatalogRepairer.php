<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/** Applies deterministic structural catalog repairs on upgraded live databases. */
final class MetadataCatalogRepairer
{
    public const array PANEL_ONLY_MODULES = [
        'settings_parameters', 'system_clusters', 'system_api', 'server_instances', 'system_record_views',
    ];
    private const string OPPORTUNITIES_PROCESS_CONFIG =
        '{"stage_field":"opportunity_status","pipeline_type_field":"opportunity_type","amount_field":"value",'
        . '"currency_field":"currency","cost_field":"estimated_cost","margin_field":"estimated_margin",'
        . '"billing_interval_field":"billing_interval","probability_field":"probability",'
        . '"probability_mode":"checklist_or_stage","weighted_amount_field":"weighted_value",'
        . '"close_date_field":"end_date","stage_entered_at_field":"stage_entered_at",'
        . '"transition_reason_field":"status_reason"}';
    private const string USERS_CARDS_CONFIG =
        '{"avatar_field":"avatar_url","title_fields":["first_name","last_name"],"subtitle_field":"job_title",'
        . '"badge_field":"status","body_fields":["email","phone","username","locale","timezone"],'
        . '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}';
    private const string CONTACTS_CARDS_CONFIG =
        '{"avatar_field":null,"title_fields":["first_name","last_name"],"subtitle_field":"job_title",'
        . '"badge_field":"helpdesk_role","body_fields":["organizations","email","phone","address_city","tags","owner"],'
        . '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}';
    private const string SHOP_CONTACTS_CARDS_CONFIG =
        '{"avatar_field":null,"title_fields":["first_name","last_name"],"subtitle_field":"job_title",'
        . '"badge_field":"status","body_fields":["email","phone","address_city"],'
        . '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}';
    private const array SALES_MENU_LAYOUT = [
        3305 => ['parent' => 3700, 'module' => 'carts', 'sort' => 10, 'active' => 1],
        3308 => ['parent' => 3700, 'module' => 'inquiries', 'sort' => 20, 'active' => 1],
        3310 => ['parent' => 3300, 'module' => 'opportunities', 'sort' => 10, 'active' => 1],
        3320 => ['parent' => 3300, 'module' => 'quotes', 'sort' => 20, 'active' => 1],
        3330 => ['parent' => 3300, 'module' => 'orders', 'sort' => 30, 'active' => 1],
    ];
    /** @var list<array{modules: string, field: string, from: int, to: int}> */
    private const array PICKLIST_MIGRATIONS = [
        ['modules' => '86', 'field' => 'opportunity_status', 'from' => 86, 'to' => 286],
        ['modules' => '86', 'field' => 'opportunity_type', 'from' => 87, 'to' => 287],
        ['modules' => '86', 'field' => 'status_reason', 'from' => 170, 'to' => 288],
        ['modules' => '86', 'field' => 'billing_interval', 'from' => 171, 'to' => 289],
        ['modules' => '109, 2109', 'field' => 'metric_type', 'from' => 172, 'to' => 290],
        ['modules' => '109, 2109', 'field' => 'period_type', 'from' => 173, 'to' => 291],
    ];

    public function __construct(private readonly PDO $pdo) {}

    /** @param array<string, bool> $existingTables Lowercase map of live tables. */
    public function repairTier(string $prefix, string $driver, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
        $iso = new MetadataWorkloadIsolationRepairer($this->pdo);
        $zero = new MetadataZeroLicenseAndRegionalRepairer($this->pdo);
        $v006 = new MetadataV006CatalogRepairer($this->pdo);
        $decollide = new MetadataPicklistIdCollisionRepairer($this->pdo);

        return $decollide->repairTier($safePrefix, $driver, $existingTables)
            + $this->repairFieldsAndSections($safePrefix, $driver, $existingTables)
            + $this->repairModuleCapabilities($safePrefix, $driver, $existingTables)
            + $v006->repairTier($safePrefix, $driver, $existingTables)
            + $iso->repairTier($safePrefix, $driver, $existingTables)
            + $this->repairSalesMenu($safePrefix, $existingTables)
            + $this->repairLegacyViewTemplatesAndCopilotSlot($safePrefix, $driver, $existingTables)
            + $zero->repairTier($safePrefix, $driver, $existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function repairLegacyViewTemplatesAndCopilotSlot(string $pfx, string $drv, array $existingTables): int
    {
        $repairs = $this->migrateLegacyViewTemplates($pfx, $existingTables);
        $desc = TierRegistry::findByPrefix($pfx);
        $isShop = $pfx === AppTier::shop()->prefix() || ($desc !== null && $desc->hasCapability('storefront'));
        $widgetsTable = $pfx . 'core_layout_widgets';
        if ($isShop || !isset($existingTables[$widgetsTable])) {
            return $repairs;
        }
        $wCols = $this->fetchTableColumns($widgetsTable, $drv);
        $posCol = null;
        if (isset($wCols['position_code'])) {
            $posCol = 'position_code';
        } elseif (isset($wCols['position_name'])) {
            $posCol = 'position_name';
        }
        if ($posCol === null) {
            return $repairs;
        }
        [$qW, $qPos] = [SqlIdentifierValidator::quote($widgetsTable), SqlIdentifierValidator::quote($posCol)];

        return $repairs
            + $this->execAffected(
                "UPDATE {$qW} SET {$qPos} = 'search', `sort_order` = 20 "
                . "WHERE `widget_key` = 'ui_shell_ai_copilot' AND {$qPos} = 'status'"
            )
            + $this->execAffected(
                "DELETE FROM {$qW} WHERE `widget_key` = 'ui_shell_user_profile' AND {$qPos} = 'status'"
            );
    }

    /** @param array<string, bool> $existingTables */
    private function migrateLegacyViewTemplates(string $prefix, array $existingTables): int
    {
        $tplTable = $prefix . 'core_view_template_records';
        if (!isset($existingTables[$tplTable])) {
            return 0;
        }
        $qTpl = SqlIdentifierValidator::quote($tplTable);
        $stmt = $this->pdo->query(
            "SELECT `id`, `code`, `package_code`, `twig_template` FROM {$qTpl} "
            . "WHERE `twig_template` LIKE '@tier_templates/%' "
            . "AND (`code` NOT LIKE 'imported_%' OR `package_code` NOT LIKE 'imported_%')"
        );
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $repairs = 0;
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            [$code, $pkg] = [(string) ($row['code'] ?? ''), (string) ($row['package_code'] ?? '')];
            $tplPath = (string) ($row['twig_template'] ?? '');
            $slug = explode('/', substr($tplPath, strlen('@tier_templates/')))[0] ?? '';
            if ($id <= 0 || $slug === '') {
                continue;
            }
            $canonical = 'imported_' . $slug;
            if ($canonical === $code && $canonical === $pkg) {
                continue;
            }
            $repairs += $this->applyMigratedTemplateRow($qTpl, $id, $code, $canonical, $canonical);
        }

        return $repairs;
    }

    private function applyMigratedTemplateRow(string $qTpl, int $id, string $old, string $code, string $pkg): int
    {
        if ($code !== $old) {
            $dup = $this->pdo->prepare("SELECT COUNT(*) FROM {$qTpl} WHERE `code` = :c AND `id` != :id");
            $dup->execute([':c' => $code, ':id' => $id]);
            if ((int) $dup->fetchColumn() > 0) {
                $del = $this->pdo->prepare("DELETE FROM {$qTpl} WHERE `id` = :id");
                $del->execute([':id' => $id]);

                return $del->rowCount();
            }
        }
        $upd = $this->pdo->prepare("UPDATE {$qTpl} SET `code` = :c, `package_code` = :p WHERE `id` = :id");
        $upd->execute([':c' => $code, ':p' => $pkg, ':id' => $id]);

        return $upd->rowCount();
    }

    /** @param array<string, bool> $existingTables */
    private function repairFieldsAndSections(string $prefix, string $driver, array $existingTables): int
    {
        $repairs = 0;
        $fieldsTable = $prefix . 'core_field_records';
        if (isset($existingTables[$fieldsTable])) {
            $qF = SqlIdentifierValidator::quote($fieldsTable);
            $repairs += $this->execAffected("UPDATE {$qF} SET `uitype_id` = 6010, `label` = 'Special Access' "
                . "WHERE `module_id` IN (86, 66, 69, 80, 109, 2109) AND `field_key` = 'special_access' "
                . "AND (`uitype_id` = 6001 OR `label` = 'Access')")
                + $this->execAffected("UPDATE {$qF} SET `label` = 'Status' WHERE `module_id` IN (86, 66, 69) "
                    . "AND `field_key` = 'status' AND `label` = 'Access'")
                + $this->execAffected("DELETE FROM {$qF} WHERE (`module_id` = 1083 AND `field_key` = 'is_active') "
                    . "OR (`module_id` = 83 AND `field_key` = 'code')");
            $fCols = $this->fetchTableColumns($fieldsTable, $driver);
            $repairs += isset($fCols['picklist_id']) ? $this->repairCollidedFieldPicklists($fieldsTable) : 0;
            if (isset($fCols['is_system'], $fCols['is_readonly'])) {
                $repairs += $this->execAffected("UPDATE {$qF} SET `is_system` = 0, `is_readonly` = 0 WHERE `module_id`"
                    . " IN (29, 33) AND `field_key` = 'name' AND (`is_system` = 1 OR `is_readonly` = 1)")
                    + $this->execAffected("UPDATE {$qF} SET `is_system` = 0 WHERE `module_id` = 11 "
                        . "AND `field_key` = 'module_id' AND `is_system` = 1");
            }
            if (isset($fCols['default_value'])) {
                $repairs += $this->execAffected("UPDATE {$qF} SET `default_value` = '0' WHERE `module_id` IN (29, 33) "
                    . "AND `field_key` = 'is_system' AND `default_value` = '1'");
            }
        }
        $repairs += $this->repairWidgetCategoryPicklistValues($prefix, $driver, $existingTables);
        $sectionsTable = $prefix . 'core_section_records';
        if (isset($existingTables[$sectionsTable])) {
            $qS = SqlIdentifierValidator::quote($sectionsTable);
            $repairs += $this->execAffected("UPDATE {$qS} SET `label` = 'Parties & Partners' WHERE `module_id` = 86 "
                . "AND `id` = 8602 AND `label` = 'Kontrahent i Partner'");
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairWidgetCategoryPicklistValues(string $prefix, string $driver, array $existingTables): int
    {
        [$pkTable, $valTable] = [$prefix . 'core_picklist_records', $prefix . 'core_picklist_value_records'];
        if (!isset($existingTables[$pkTable], $existingTables[$valTable])) {
            return 0;
        }
        $qPk = SqlIdentifierValidator::quote($pkTable);
        if ((int) $this->pdo->query("SELECT COUNT(*) FROM {$qPk} WHERE `id` = 181")->fetchColumn() === 0) {
            return 0;
        }
        $qVal = SqlIdentifierValidator::quote($valTable);
        $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';

        return $this->execAffected("{$verb} {$qVal} (`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, "
            . "`icon_class`, `is_default`, `is_active`, `created_by`, `owner`) VALUES "
            . "(18101, 181, 'kpi', 'KPI Summary Card', 25, 'teal', 'bi bi-graph-up-arrow', 0, 1, 1, 1), "
            . "(18102, 181, 'list', 'Record List', 35, 'indigo', 'bi bi-list-ul', 0, 1, 1, 1), "
            . "(18103, 181, 'map', 'Interactive Map', 45, 'cyan', 'bi bi-geo-alt', 0, 1, 1, 1)");
    }

    private function repairCollidedFieldPicklists(string $fieldsTable): int
    {
        $qFields = SqlIdentifierValidator::quote($fieldsTable);
        $repairs = 0;
        foreach (self::PICKLIST_MIGRATIONS as $m) {
            $sql = "UPDATE {$qFields} SET `picklist_id` = {$m['to']} "
                . "WHERE `module_id` IN ({$m['modules']}) AND `field_key` = '{$m['field']}' "
                . "AND `picklist_id` = {$m['from']}";
            $repairs += $this->execAffected($sql);
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairModuleCapabilities(string $prefix, string $driver, array $existingTables): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        $modulesTable = $prefix . 'core_module_records';
        if (!isset($existingTables[$modulesTable])) {
            return 0;
        }
        $qModules = SqlIdentifierValidator::quote($modulesTable);
        $cols = $this->fetchTableColumns($modulesTable, $driver);
        $repairs = 0;
        $desc = TierRegistry::findByPrefix($prefix);
        if ($prefix === AppTier::panel()->prefix() || ($desc !== null && $desc->hasCapability('control_plane'))) {
            $repairs += $this->updateColumns($modulesTable, $cols,
                ['has_list' => 1, 'has_grid' => 1, 'has_tree' => 0, 'default_view' => 'list'],
                "(`id` = 65 OR `name` = 'workflows')");
            $repairs += $this->updateColumns($modulesTable, $cols,
                ['tier_id' => 1, 'tier' => 'panel', 'is_panel_managed' => 1,
                    'is_configuration' => 0, 'has_tree' => 1, 'has_nested_set' => 1],
                "(`id` = 94 AND `name` = 'categories')");
            $repairs += $this->updateColumns($modulesTable, $cols,
                ['label' => 'KSeF Logs'], "(`name` = 'ksef_sync_logs' AND `label` = 'KSeF Sync Logs')");
        } else {
            $prune = self::PANEL_ONLY_MODULES;
            if (!\App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::allowsModule($desc, 'workflows')) {
                $prune[] = 'workflows';
            }
            $pruneSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $prune));
            $repairs += $this->execAffected("DELETE FROM {$qModules} WHERE `name` IN ({$pruneSql})");
        }
        if ($prefix === AppTier::crm()->prefix() || $prefix === AppTier::panel()->prefix()) {
            $repairs += $this->repairCrmModules($modulesTable, $cols);
        }
        if ($prefix === AppTier::helpdesk()->prefix() || $prefix === AppTier::panel()->prefix()) {
            $repairs += $this->updateColumns($modulesTable, $cols,
                ['route_url' => '/process-targets', 'has_list' => 1, 'is_active' => 1], '`id` = 2109');
        }
        if ($prefix === AppTier::shop()->prefix() || $prefix === AppTier::panel()->prefix()) {
            $repairs += $this->updateColumns($modulesTable, $cols,
                ['name' => 'shop_inquiries', 'has_list' => 0, 'has_grid' => 0, 'is_active' => 1],
                "(`id` = 129 OR `name` = 'shop_chat' OR `table_name` = '{$shopPrefix}mod_product_chats_records')");
        }
        $repairs += $this->updateColumns($modulesTable, $cols,
            ['has_cards' => 1, 'cards_config_json' => self::USERS_CARDS_CONFIG], "`name` IN ('users', 'system_users')");
        $repairs += $this->updateColumns($modulesTable, $cols,
            ['has_cards' => 1, 'cards_config_json' => self::CONTACTS_CARDS_CONFIG], "`name` = 'contacts'");

        return $repairs + $this->updateColumns($modulesTable, $cols,
            ['has_cards' => 1, 'cards_config_json' => self::SHOP_CONTACTS_CARDS_CONFIG], "`name` = 'shop_contacts'");
    }

    /** @param array<string, bool> $cols */
    private function repairCrmModules(string $modulesTable, array $cols): int
    {
        $repairs = $this->updateColumns($modulesTable, $cols,
            ['has_kanban' => 1, 'kanban_field_name' => 'inquiry_status', 'route_url' => '/inquiries'],
            "(`id` = 102 OR `name` = 'inquiries')");
        $repairs += $this->updateColumns($modulesTable, $cols,
            ['has_inventory' => 1, 'has_kanban' => 1, 'kanban_field_name' => 'cart_status', 'route_url' => '/carts'],
            "(`id` = 103 OR `name` = 'carts')");
        $repairs += $this->updateColumns($modulesTable, $cols,
            ['has_kanban' => 1, 'kanban_field_name' => 'opportunity_status',
                'process_config_json' => self::OPPORTUNITIES_PROCESS_CONFIG],
            "(`id` = 86 OR `name` = 'opportunities')");

        return $repairs + $this->updateColumns($modulesTable, $cols,
            ['route_url' => '/process-targets', 'has_list' => 1, 'is_active' => 1], '`id` = 109');
    }

    /** @param array<string, bool> $existingTables */
    private function repairSalesMenu(string $prefix, array $existingTables): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $panelPrefix = AppTier::panel()->prefix();
        $menuTable = $prefix . 'core_menu_records';
        if (!isset($existingTables[$menuTable]) || ($prefix !== $crmPrefix && $prefix !== $panelPrefix)) {
            return 0;
        }
        $qMenu = SqlIdentifierValidator::quote($menuTable);
        $tierScope = $prefix === AppTier::panel()->prefix() ? '`target_tier_id` = 3 AND ' : '';
        $repairs = $this->execAffected(
            "UPDATE {$qMenu} SET `is_active` = 0 "
            . "WHERE ((`id` IN (3840, 3880) AND `module_name` IN ('abandoned_carts', 'product_chats')) "
            . "OR (`id` = 3810 AND `module_name` = 'shop_orders')) AND `is_active` != 0"
        );
        $repairs += $this->execAffected(
            "DELETE FROM {$qMenu} WHERE {$tierScope}(`id` IN (3155, 3315, 3339, 3800, 3820, 3825) "
            . "OR `module_name` IN ('group_shop', 'group_inventory', 'shop_products', 'shop_categories', "
            . "'mail_reputation', 'mail_reputation_events', 'ksef_sync_logs'))"
        );
        $cols = $this->fetchTableColumns($menuTable, (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $hasParent = isset($cols['parent_id']);
        $stmt = $this->pdo->prepare(
            "UPDATE {$qMenu} SET " . ($hasParent ? '`parent_id` = COALESCE(:pid, `parent_id`), ' : '')
            . '`sort_order` = :sort, `is_active` = :active '
            . 'WHERE `id` = :id AND `module_name` = :mod AND (`sort_order` != :sort2 OR `is_active` != :active2)'
        );
        foreach (self::SALES_MENU_LAYOUT as $id => $spec) {
            $params = [':sort' => $spec['sort'], ':active' => $spec['active'], ':id' => $id,
                ':mod' => $spec['module'], ':sort2' => $spec['sort'], ':active2' => $spec['active']];
            if ($hasParent) {
                $params[':pid'] = $spec['parent'];
            }
            $stmt->execute($params);
            $repairs += $stmt->rowCount();
        }

        return $repairs;
    }

    /**
     * @param array<string, bool>  $availableCols
     * @param array<string, mixed> $values
     */
    private function updateColumns(string $tableName, array $availableCols, array $values, string $whereSql): int
    {
        $qTable = SqlIdentifierValidator::quote($tableName);
        [$sets, $params] = [[], []];
        foreach ($values as $col => $val) {
            if (isset($availableCols[$col])) {
                $sets[] = SqlIdentifierValidator::quote($col) . ' = :v_' . $col;
                $params[':v_' . $col] = $val;
            }
        }
        if ($sets === []) {
            return 0;
        }
        $stmt = $this->pdo->prepare('UPDATE ' . $qTable . ' SET ' . implode(', ', $sets) . ' WHERE ' . $whereSql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    private function execAffected(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('MetadataCatalogRepairer SQL error: ' . $e->getMessage());

            return 0;
        }
    }

    /** @return array<string, bool> */
    private function fetchTableColumns(string $tableName, string $driver): array
    {
        $qTable = SqlIdentifierValidator::quote($tableName);
        $sql = $driver === 'sqlite' ? "PRAGMA table_info({$qTable})" : "SHOW COLUMNS FROM {$qTable}";
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return [];
        }
        [$cols, $key] = [[], $driver === 'sqlite' ? 'name' : 'Field'];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row) && isset($row[$key]) && is_string($row[$key])) {
                $cols[strtolower($row[$key])] = true;
            }
        }

        return $cols;
    }
}
