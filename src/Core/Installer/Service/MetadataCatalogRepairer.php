<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;
use PDOException;

/** Applies deterministic structural catalog repairs on upgraded live databases. */
final class MetadataCatalogRepairer
{
    private const string OPPORTUNITIES_PROCESS_CONFIG =
        '{"stage_field":"opportunity_status","pipeline_type_field":"opportunity_type",'
        . '"amount_field":"value","currency_field":"currency","cost_field":"estimated_cost",'
        . '"margin_field":"estimated_margin","billing_interval_field":"billing_interval",'
        . '"probability_field":"probability","probability_mode":"checklist_or_stage",'
        . '"weighted_amount_field":"weighted_value","close_date_field":"end_date",'
        . '"stage_entered_at_field":"stage_entered_at","transition_reason_field":"status_reason"}';

    private const string USERS_CARDS_CONFIG =
        '{"avatar_field":"avatar_url","title_fields":["first_name","last_name"],'
        . '"subtitle_field":"job_title","badge_field":"status",'
        . '"body_fields":["email","phone","username","locale","timezone"],'
        . '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}';

    private const string CONTACTS_CARDS_CONFIG =
        '{"avatar_field":null,"title_fields":["first_name","last_name"],'
        . '"subtitle_field":"job_title","badge_field":"helpdesk_role",'
        . '"body_fields":["organizations","email","phone","address_city","tags","owner"],'
        . '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}';

    private const string SHOP_CONTACTS_CARDS_CONFIG =
        '{"avatar_field":null,"title_fields":["first_name","last_name"],'
        . '"subtitle_field":"job_title","badge_field":"status",'
        . '"body_fields":["email","phone","address_city"],'
        . '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}';

    private const array SALES_MENU_LAYOUT = [
        3305 => ['module' => 'carts', 'sort' => 10, 'active' => 1],
        3308 => ['module' => 'inquiries', 'sort' => 20, 'active' => 1],
        3310 => ['module' => 'opportunities', 'sort' => 30, 'active' => 1],
        3315 => ['module' => 'group_sales_divider', 'sort' => 35, 'active' => 1],
        3320 => ['module' => 'quotes', 'sort' => 40, 'active' => 1],
        3330 => ['module' => 'orders', 'sort' => 50, 'active' => 1],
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

    /**
     * Executes idempotent structural repairs for a single tier prefix.
     *
     * @param array<string, bool> $existingTables Lowercase map of live tables.
     */
    public function repairTier(string $prefix, string $driver, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
        $repairs = 0;
        $repairs += $this->repairFieldsAndSections($safePrefix, $driver, $existingTables);
        $repairs += $this->repairModuleCapabilities($safePrefix, $driver, $existingTables);
        $repairs += (new MetadataWorkloadIsolationRepairer($this->pdo))->repairTier(
            $safePrefix,
            $driver,
            $existingTables
        );
        $repairs += $this->repairSalesMenu($safePrefix, $existingTables);

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairFieldsAndSections(string $prefix, string $driver, array $existingTables): int
    {
        $repairs = 0;
        $fieldsTable = $prefix . 'core_field_records';
        if (isset($existingTables[$fieldsTable])) {
            $qFields = SqlIdentifierValidator::quote($fieldsTable);
            $repairs += $this->execAffected(
                "UPDATE {$qFields} SET `uitype_id` = 6010, `label` = 'Special Access' "
                . "WHERE `module_id` IN (86, 66, 69, 80, 109, 2109) AND `field_key` = 'special_access' "
                . "AND (`uitype_id` = 6001 OR `label` = 'Access')"
            );
            $repairs += $this->execAffected(
                "UPDATE {$qFields} SET `label` = 'Status' "
                . "WHERE `module_id` IN (86, 66, 69) AND `field_key` = 'status' AND `label` = 'Access'"
            );
            $repairs += $this->execAffected(
                "DELETE FROM {$qFields} WHERE (`module_id` = 1083 AND `field_key` = 'is_active') "
                . "OR (`module_id` = 83 AND `field_key` = 'code')"
            );
            $fieldCols = $this->fetchTableColumns($fieldsTable, $driver);
            if (isset($fieldCols['picklist_id'])) {
                $repairs += $this->repairCollidedFieldPicklists($fieldsTable);
            }
            if (isset($fieldCols['is_system'], $fieldCols['is_readonly'])) {
                $repairs += $this->execAffected(
                    "UPDATE {$qFields} SET `is_system` = 0, `is_readonly` = 0 "
                    . "WHERE `module_id` IN (29, 33) AND `field_key` = 'name' "
                    . 'AND (`is_system` = 1 OR `is_readonly` = 1)'
                );
                $repairs += $this->execAffected(
                    "UPDATE {$qFields} SET `is_system` = 0 "
                    . "WHERE `module_id` = 11 AND `field_key` = 'module_id' AND `is_system` = 1"
                );
            }
            if (isset($fieldCols['default_value'])) {
                $repairs += $this->execAffected(
                    "UPDATE {$qFields} SET `default_value` = '0' "
                    . "WHERE `module_id` IN (29, 33) AND `field_key` = 'is_system' AND `default_value` = '1'"
                );
            }
        }
        $repairs += $this->repairWidgetCategoryPicklistValues($prefix, $driver, $existingTables);

        $sectionsTable = $prefix . 'core_section_records';
        if (isset($existingTables[$sectionsTable])) {
            $qSections = SqlIdentifierValidator::quote($sectionsTable);
            $repairs += $this->execAffected(
                "UPDATE {$qSections} SET `label` = 'Parties & Partners' "
                . "WHERE `module_id` = 86 AND `id` = 8602 AND `label` = 'Kontrahent i Partner'"
            );
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairWidgetCategoryPicklistValues(string $prefix, string $driver, array $existingTables): int
    {
        $pkTable = $prefix . 'core_picklist_records';
        $valTable = $prefix . 'core_picklist_value_records';
        if (!isset($existingTables[$pkTable], $existingTables[$valTable])) {
            return 0;
        }
        $qPk = SqlIdentifierValidator::quote($pkTable);
        $has181 = (int) $this->pdo->query("SELECT COUNT(*) FROM {$qPk} WHERE `id` = 181")->fetchColumn() > 0;
        if (!$has181) {
            return 0;
        }
        $qVal = SqlIdentifierValidator::quote($valTable);
        $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';

        return $this->execAffected(
            "{$verb} {$qVal} (`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, "
            . '`icon_class`, `is_default`, `is_active`, `created_by`, `owner`) VALUES '
            . "(18101, 181, 'kpi', 'KPI Summary Card', 25, 'teal', 'bi bi-graph-up-arrow', 0, 1, 1, 1), "
            . "(18102, 181, 'list', 'Record List', 35, 'indigo', 'bi bi-list-ul', 0, 1, 1, 1), "
            . "(18103, 181, 'map', 'Interactive Map', 45, 'cyan', 'bi bi-geo-alt', 0, 1, 1, 1)"
        );
    }

    private function repairCollidedFieldPicklists(string $fieldsTable): int
    {
        $qFields = SqlIdentifierValidator::quote($fieldsTable);
        $repairs = 0;
        foreach (self::PICKLIST_MIGRATIONS as $m) {
            $repairs += $this->execAffected(sprintf(
                "UPDATE %s SET `picklist_id` = %d WHERE `module_id` IN (%s) "
                . "AND `field_key` = '%s' AND `picklist_id` = %d",
                $qFields,
                $m['to'],
                $m['modules'],
                $m['field'],
                $m['from']
            ));
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairModuleCapabilities(string $prefix, string $driver, array $existingTables): int
    {
        $modulesTable = $prefix . 'core_module_records';
        if (!isset($existingTables[$modulesTable])) {
            return 0;
        }

        $qModules = SqlIdentifierValidator::quote($modulesTable);
        $cols = $this->fetchTableColumns($modulesTable, $driver);
        $repairs = 0;

        if ($prefix === 'p_') {
            $repairs += $this->updateColumns(
                $modulesTable,
                $cols,
                ['has_list' => 1, 'has_grid' => 1, 'has_tree' => 0, 'default_view' => 'list'],
                "(`id` = 65 OR `name` = 'workflows')"
            );
            $repairs += $this->updateColumns(
                $modulesTable,
                $cols,
                [
                    'tier_id' => 1, 'tier' => 'panel', 'is_panel_managed' => 1,
                    'is_configuration' => 1, 'has_tree' => 1, 'has_nested_set' => 1,
                ],
                "(`id` = 94 AND `name` = 'categories')"
            );
        } else {
            $repairs += $this->execAffected(
                "DELETE FROM {$qModules} WHERE `name` IN ('workflows', 'system_record_views')"
            );
        }

        if ($prefix === 'c_' || $prefix === 'p_') {
            $repairs += $this->repairCrmModules($modulesTable, $cols);
        }
        if ($prefix === 'h_' || $prefix === 'p_') {
            $repairs += $this->updateColumns(
                $modulesTable,
                $cols,
                ['route_url' => '/process-targets', 'has_list' => 1, 'is_active' => 1],
                '`id` = 2109'
            );
        }
        if ($prefix === 's_' || $prefix === 'p_') {
            $repairs += $this->updateColumns(
                $modulesTable,
                $cols,
                ['name' => 'shop_inquiries', 'has_list' => 0, 'has_grid' => 0, 'is_active' => 1],
                "(`id` = 129 OR `name` = 'shop_chat' OR `table_name` = 's_mod_product_chats_records')"
            );
        }
        $repairs += $this->updateColumns(
            $modulesTable,
            $cols,
            ['has_cards' => 1, 'cards_config_json' => self::USERS_CARDS_CONFIG],
            "`name` IN ('users', 'system_users')"
        );
        $repairs += $this->updateColumns(
            $modulesTable,
            $cols,
            ['has_cards' => 1, 'cards_config_json' => self::CONTACTS_CARDS_CONFIG],
            "`name` = 'contacts'"
        );
        $repairs += $this->updateColumns(
            $modulesTable,
            $cols,
            ['has_cards' => 1, 'cards_config_json' => self::SHOP_CONTACTS_CARDS_CONFIG],
            "`name` = 'shop_contacts'"
        );

        return $repairs;
    }

    /** @param array<string, bool> $cols */
    private function repairCrmModules(string $modulesTable, array $cols): int
    {
        $repairs = $this->updateColumns(
            $modulesTable, $cols,
            ['has_kanban' => 1, 'kanban_field_name' => 'inquiry_status', 'route_url' => '/inquiries'],
            "(`id` = 102 OR `name` = 'inquiries')"
        );
        $repairs += $this->updateColumns(
            $modulesTable, $cols,
            ['has_inventory' => 1, 'has_kanban' => 1, 'kanban_field_name' => 'cart_status', 'route_url' => '/carts'],
            "(`id` = 103 OR `name` = 'carts')"
        );
        $repairs += $this->updateColumns(
            $modulesTable,
            $cols,
            [
                'has_kanban' => 1,
                'kanban_field_name' => 'opportunity_status',
                'process_config_json' => self::OPPORTUNITIES_PROCESS_CONFIG,
            ],
            "(`id` = 86 OR `name` = 'opportunities')"
        );

        return $repairs + $this->updateColumns(
            $modulesTable, $cols, ['route_url' => '/process-targets', 'has_list' => 1, 'is_active' => 1], '`id` = 109'
        );
    }

    /** @param array<string, bool> $existingTables */
    private function repairSalesMenu(string $prefix, array $existingTables): int
    {
        $menuTable = $prefix . 'core_menu_records';
        if (!isset($existingTables[$menuTable]) || ($prefix !== 'c_' && $prefix !== 'p_')) {
            return 0;
        }

        $qMenu = SqlIdentifierValidator::quote($menuTable);
        $repairs = $this->execAffected(
            "UPDATE {$qMenu} SET `is_active` = 0 "
            . "WHERE ((`id` IN (3840, 3880) AND `module_name` IN ('abandoned_carts', 'product_chats')) "
            . "OR (`id` = 3810 AND `module_name` = 'shop_orders')) "
            . 'AND `is_active` != 0'
        );

        foreach (self::SALES_MENU_LAYOUT as $id => $spec) {
            $stmt = $this->pdo->prepare(
                "UPDATE {$qMenu} SET `sort_order` = :sort, `is_active` = :active "
                . 'WHERE `id` = :id AND `module_name` = :mod AND (`sort_order` != :sort2 OR `is_active` != :active2)'
            );
            $stmt->execute([
                ':sort' => $spec['sort'],
                ':active' => $spec['active'],
                ':id' => $id,
                ':mod' => $spec['module'],
                ':sort2' => $spec['sort'],
                ':active2' => $spec['active'],
            ]);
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
        $sets = [];
        $params = [];
        foreach ($values as $col => $val) {
            if (!isset($availableCols[$col])) {
                continue;
            }
            $qCol = SqlIdentifierValidator::quote($col);
            $param = ':v_' . $col;
            $sets[] = "{$qCol} = {$param}";
            $params[$param] = $val;
        }

        if ($sets === []) {
            return 0;
        }

        $stmt = $this->pdo->prepare(sprintf(
            'UPDATE %s SET %s WHERE %s',
            $qTable,
            implode(', ', $sets),
            $whereSql
        ));
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    private function execAffected(string $sql): int
    {
        try {
            $affected = $this->pdo->exec($sql);

            return $affected === false ? 0 : $affected;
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

        $cols = [];
        $key = $driver === 'sqlite' ? 'name' : 'Field';
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row) && isset($row[$key]) && is_string($row[$key])) {
                $cols[strtolower($row[$key])] = true;
            }
        }

        return $cols;
    }
}
