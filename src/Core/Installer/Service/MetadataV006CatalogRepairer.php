<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Reconciles `0.0.5 -> 0.0.6` declarative catalog updates across Panel, CRM, Helpdesk, and Shop
 * (9-section CRM navigation, Virtual Desk, KSeF Logs, 4-tier Mail Reputation governance, and Shop footer).
 */
final readonly class MetadataV006CatalogRepairer
{
    private const string EMAILS_ASSETS_JSON =
        '{"supports_email_preview":true,"detail_styles":["/assets/css/email-preview.css"],'
        . '"detail_scripts":["/assets/engine/mail/email-viewer-preview.js"]}';
    private const string MAIL_REP_EVENTS_PANEL_DESC =
        'Audit and security telemetry events linked 1:M to mail reputation domains and IPs';
    private const string MAIL_REP_CRM_DESC =
        'Domain and IP email reputation and trusted senders registry';
    private const string MAIL_REP_EVENTS_CRM_DESC =
        'Telemetry and trust events linked 1:M to mail reputation targets';
    private const string MAIL_REP_VISIBLE_FIELDS =
        '["name","target_type","target_value","effective_status","computed_status",'
        . '"admin_override","incidents_window_count","last_incident_at","special_access"]';

    /** @var array<int, array{parent: int, mod: string, label: string, sort: int}> */
    private const array CRM_V006_MENU_LAYOUT = [
        3100 => ['parent' => 3010, 'mod' => 'group_desktop', 'label' => 'Virtual Desk', 'sort' => 100],
        3150 => ['parent' => 3100, 'mod' => 'webmail', 'label' => 'Mail', 'sort' => 40],
        3140 => ['parent' => 3100, 'mod' => 'documents', 'label' => 'Documents', 'sort' => 50],
        3200 => ['parent' => 3010, 'mod' => 'group_companies', 'label' => 'Companies & Contacts', 'sort' => 200],
        3700 => ['parent' => 3010, 'mod' => 'group_marketing', 'label' => 'Marketing', 'sort' => 300],
        3305 => ['parent' => 3700, 'mod' => 'carts', 'label' => 'Carts', 'sort' => 10],
        3308 => ['parent' => 3700, 'mod' => 'inquiries', 'label' => 'Inquiries', 'sort' => 20],
        3710 => ['parent' => 3700, 'mod' => 'newsletter', 'label' => 'Newsletter', 'sort' => 30],
        3300 => ['parent' => 3010, 'mod' => 'group_sales', 'label' => 'Sales', 'sort' => 400],
        3310 => ['parent' => 3300, 'mod' => 'opportunities', 'label' => 'Opportunities', 'sort' => 10],
        3320 => ['parent' => 3300, 'mod' => 'quotes', 'label' => 'Quotes', 'sort' => 20],
        3330 => ['parent' => 3300, 'mod' => 'orders', 'label' => 'Orders', 'sort' => 30],
        3400 => ['parent' => 3010, 'mod' => 'group_delivery', 'label' => 'Execution', 'sort' => 500],
        3500 => ['parent' => 3010, 'mod' => 'group_support', 'label' => 'Support', 'sort' => 600],
        3550 => ['parent' => 3010, 'mod' => 'group_accounting', 'label' => 'Accounting', 'sort' => 700],
        3335 => ['parent' => 3550, 'mod' => 'invoices', 'label' => 'Invoices', 'sort' => 10],
        3338 => ['parent' => 3550, 'mod' => 'cost_invoices', 'label' => 'Purchase Invoices', 'sort' => 20],
        3600 => ['parent' => 3010, 'mod' => 'group_catalog', 'label' => 'Products & Services', 'sort' => 800],
        3900 => ['parent' => 3010, 'mod' => 'group_tools', 'label' => 'Tools', 'sort' => 900],
        3160 => ['parent' => 3900, 'mod' => 'maps', 'label' => 'Map', 'sort' => 10],
        3170 => ['parent' => 3900, 'mod' => 'notifications', 'label' => 'Notifications', 'sort' => 20],
        3175 => ['parent' => 3900, 'mod' => 'user_mailboxes', 'label' => 'Mailboxes', 'sort' => 30],
        3180 => ['parent' => 3900, 'mod' => 'comments', 'label' => 'Comments', 'sort' => 40],
        3185 => ['parent' => 3900, 'mod' => 'emails', 'label' => 'Emails', 'sort' => 50],
        3340 => ['parent' => 3900, 'mod' => 'process_targets', 'label' => 'Sales Targets', 'sort' => 60],
    ];

    public function __construct(private PDO $pdo) {}

    /** @param array<string, bool> $existingTables Lowercase map of live tables. */
    public function repairTier(string $prefix, string $driver, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');

        return $this->repairPanelCatalog($safePrefix, $driver, $existingTables)
            + $this->repairCrmCatalog($safePrefix, $driver, $existingTables)
            + $this->repairShopCatalog($safePrefix, $driver, $existingTables)
            + $this->repairMenus($safePrefix, $driver, $existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function repairPanelCatalog(string $prefix, string $driver, array $existingTables): int
    {
        $crmEmailsTable = AppTier::crm()->moduleTable('emails');
        if ($prefix !== AppTier::panel()->prefix()) {
            return 0;
        }
        $repairs = 0;
        if (isset($existingTables[AppTier::panel()->coreTable('module_records')])) {
            $cols = $this->fetchColumns(AppTier::panel()->coreTable('module_records'), $driver);
            $repairs += $this->updateIfChanged(AppTier::panel()->coreTable('module_records'), $cols,
                ['allowed_hosts' => '[1,3]', 'is_panel_managed' => 1, 'is_configuration' => 0],
                "`id` = 57 AND `name` = 'user_mailboxes'");
            $repairs += $this->updateIfChanged(AppTier::panel()->coreTable('module_records'), $cols,
                ['allowed_hosts' => '[1,2,3,4]', 'is_panel_managed' => 1, 'is_configuration' => 1,
                    'description' => null],
                "`id` = 58 AND `name` = 'mail_reputation'");
            $repairs += $this->updateIfChanged(AppTier::panel()->coreTable('module_records'), $cols,
                ['allowed_hosts' => '[1,2,3,4]', 'is_panel_managed' => 1, 'is_configuration' => 1,
                    'description' => self::MAIL_REP_EVENTS_PANEL_DESC],
                "`id` = 59 AND `name` = 'mail_reputation_events'");
            $repairs += $this->updateIfChanged(AppTier::panel()->coreTable('module_records'), $cols,
                ['label' => 'KSeF Logs', 'is_configuration' => 1, 'is_panel_managed' => 0],
                "`id` = 71 AND `name` = 'ksef_sync_logs'");
            $repairs += $this->updateIfChanged(AppTier::panel()->coreTable('module_records'), $cols,
                ['label' => 'KSeF Logs', 'is_configuration' => 1, 'is_panel_managed' => 1,
                    'allowed_hosts' => '[1,2,3,4]'],
                "`id` = 1063 AND `name` = 'ksef_sync_logs'");
            $repairs += $this->updateIfChanged(AppTier::panel()->coreTable('module_records'), $cols,
                ['is_panel_managed' => 0, 'is_configuration' => 0, 'table_name' => $crmEmailsTable,
                    'assets_json' => self::EMAILS_ASSETS_JSON],
                "`name` = 'emails'");
            $repairs += $this->updateIfChanged(AppTier::panel()->coreTable('module_records'), $cols,
                ['has_tree' => 0, 'is_panel_managed' => 0], "`id` = 122 AND `name` = 'shop_categories'");
            $repairs += $this->updateIfChanged(AppTier::panel()->coreTable('module_records'), $cols,
                ['has_grid' => 1, 'has_tree' => 0], "`id` IN (1061, 1080)");
            $repairs += $this->updateIfChanged(AppTier::panel()->coreTable('module_records'), $cols,
                ['has_grid' => 1], "`id` IN (83, 295)");
        }
        $repairs += $this->repairPanelMailReputationAndServerFields($existingTables);

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairPanelMailReputationAndServerFields(array $existingTables): int
    {
        $panelPrefix = AppTier::panel()->prefix();
        $repairs = 0;
        if (isset($existingTables[AppTier::panel()->coreTable('section_records')])) {
            $repairs += $this->execAffected(
                "UPDATE `{$panelPrefix}core_section_records` SET `label` = 'Reputation & Policy', "
                . "`icon_class` = 'bi bi-shield-check' WHERE `id` = 5801 AND `module_id` = 58 "
                . "AND (`label` != 'Reputation & Policy' OR `icon_class` != 'bi bi-shield-check')"
            );
            $repairs += $this->execAffected(
                "UPDATE `{$panelPrefix}core_section_records` SET `label` = 'System & Audit' "
                . "WHERE `id` = 5802 AND `module_id` = 58 AND `label` != 'System & Audit'"
            );
        }
        if (isset($existingTables[AppTier::panel()->coreTable('filter_records')])) {
            $vis = self::MAIL_REP_VISIBLE_FIELDS;
            $repairs += $this->execAffected(
                "UPDATE `{$panelPrefix}core_filter_records` SET `label` = 'All Reputation Rules', "
                . "`icon_class` = 'bi bi-shield-check', `visible_fields` = '{$vis}', "
                . "`default_sort` = 'updated_at', `default_order` = 'DESC', `per_page` = 25 "
                . "WHERE `module_id` = 58 AND `name` = 'all' AND `label` != 'All Reputation Rules'"
            );
            $repairs += $this->execAffected(
                "DELETE FROM `{$panelPrefix}core_filter_records` WHERE `module_id` = 58 AND `name` = 'active'"
            );
        }
        if (isset($existingTables[AppTier::panel()->coreTable('field_records')])) {
            $repairs += $this->execAffected(
                "UPDATE `{$panelPrefix}core_field_records` SET `placeholder` = 'e.g. Corporate Mail Server' "
                . "WHERE `module_id` = 53 AND `field_key` = 'name' AND `placeholder` = 'e.g. Ammonly Mail Cloud'"
            );
            $repairs += $this->execAffected(
                "UPDATE `{$panelPrefix}core_field_records` SET `placeholder` = 'e.g. corporate_mail' "
                . "WHERE `module_id` = 53 AND `field_key` = 'code' AND `placeholder` = 'e.g. ammonly_cloud'"
            );
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairCrmCatalog(string $prefix, string $driver, array $existingTables): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $crmCoreModuleRecordsTable = AppTier::crm()->coreTable('module_records');
        if ($prefix !== $crmPrefix || !isset($existingTables[$crmCoreModuleRecordsTable])) {
            return 0;
        }
        $repairs = 0;
        $ignoreKw = $driver === 'sqlite' ? 'OR IGNORE' : 'IGNORE';
        $idMigrations = [
            'emails' => [2114, 67], 'user_mailboxes' => [2116, 57],
            'pricing_lookup' => [2115, 2114], 'inventory' => [2117, 2115], 'dav' => [2118, 2116],
        ];
        foreach ($idMigrations as $modName => [$oldId, $newId]) {
            $moved = $this->execAffected(
                "UPDATE {$ignoreKw} `{$crmPrefix}core_module_records` SET `id` = {$newId} "
                . "WHERE `id` = {$oldId} AND `name` = '{$modName}'"
            );
            if ($moved === 0) {
                continue;
            }
            $repairs += $moved;
            foreach (['core_field_records', 'core_section_records', 'core_filter_records',
                'core_prefix_records', 'core_access_modules'] as $sfx) {
                if (isset($existingTables[AppTier::crm()->prefix() . $sfx])) {
                    $repairs += $this->execAffected(
                        "UPDATE {$ignoreKw} `c_{$sfx}` SET `module_id` = {$newId} WHERE `module_id` = {$oldId}"
                    );
                    $this->execAffected("DELETE FROM `c_{$sfx}` WHERE `module_id` = {$oldId}");
                }
            }
        }
        $cols = $this->fetchColumns(AppTier::crm()->coreTable('module_records'), $driver);
        $repairs += $this->updateIfChanged(AppTier::crm()->coreTable('module_records'), $cols,
            ['assets_json' => self::EMAILS_ASSETS_JSON], "`id` = 67 AND `name` = 'emails'");
        $repairs += $this->updateIfChanged(AppTier::crm()->coreTable('module_records'), $cols,
            ['label' => 'KSeF Logs', 'system_key' => ''], "`id` = 71 AND `name` = 'ksef_sync_logs'");
        $repairs += $this->updateIfChanged(AppTier::crm()->coreTable('module_records'), $cols,
            ['is_panel_managed' => 0, 'system_key' => '', 'allowed_hosts' => '[]',
                'description' => self::MAIL_REP_CRM_DESC],
            "`id` = 58 AND `name` = 'mail_reputation'");

        return $repairs + $this->updateIfChanged(AppTier::crm()->coreTable('module_records'), $cols,
            ['is_panel_managed' => 0, 'system_key' => '', 'allowed_hosts' => '[]',
                'description' => self::MAIL_REP_EVENTS_CRM_DESC],
            "`id` = 59 AND `name` = 'mail_reputation_events'");
    }

    /** @param array<string, bool> $existingTables */
    private function repairMenus(string $prefix, string $driver, array $existingTables): int
    {
        $panelPrefix = AppTier::panel()->prefix();
        $crmPrefix = AppTier::crm()->prefix();
        $menuTable = $prefix . 'core_menu_records';
        if (!isset($existingTables[$menuTable]) || ($prefix !== $panelPrefix && $prefix !== $crmPrefix)) {
            return 0;
        }
        $qMenu = SqlIdentifierValidator::quote($menuTable);
        $repairs = 0;
        if ($prefix === AppTier::panel()->prefix()) {
            $repairs += $this->execAffected(
                "UPDATE {$qMenu} SET `label` = 'KSeF Logs' "
                . "WHERE `id` = 1063 AND `module_name` = 'ksef_sync_logs' AND `label` != 'KSeF Logs'"
            );
            $repairs += $this->execAffected(
                "DELETE FROM {$qMenu} WHERE `id` = 9901 AND `module_name` = 'mail_reputation_events'"
            );
            $repairs += $this->execAffected(
                "UPDATE {$qMenu} SET `id` = 9901 WHERE `id` = 9902 AND `module_name` = 'webmail'"
            );
        }
        $cols = $this->fetchColumns($menuTable, $driver);
        $tierFilter = ($prefix === $panelPrefix && isset($cols['target_tier_id'])) ? '`target_tier_id` = 3 AND ' : '';
        $repairs += $this->execAffected(
            "DELETE FROM {$qMenu} WHERE {$tierFilter}(`id` IN "
            . '(3155, 3315, 3339, 3800, 3820, 3825, 3826, 3827, 3828, 3829, 3832, 3833) '
            . "OR `module_name` IN ('group_shop', 'group_inventory', 'shop_products', 'shop_categories', "
            . "'mail_reputation', 'mail_reputation_events', 'ksef_sync_logs', 'users'))"
        );
        if (isset($cols['icon_class'])) {
            $repairs += $this->execAffected(
                "UPDATE {$qMenu} SET `icon_class` = 'bi bi-chat-dots' "
                . "WHERE {$tierFilter}`id` = 3180 AND `module_name` = 'comments' AND `icon_class` != 'bi bi-chat-dots'"
            );
        }
        if (!isset($cols['parent_id'], $cols['label'], $cols['sort_order'], $cols['is_active'])) {
            return $repairs;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE {$qMenu} SET `parent_id` = :pid, `label` = :lbl, `sort_order` = :sort, `is_active` = 1 "
            . "WHERE {$tierFilter}`id` = :id AND `module_name` = :mod "
            . 'AND (`parent_id` != :pid2 OR `label` != :lbl2 OR `sort_order` != :sort2 OR `is_active` != 1)'
        );
        foreach (self::CRM_V006_MENU_LAYOUT as $id => $spec) {
            $stmt->execute([
                ':pid' => $spec['parent'], ':lbl' => $spec['label'], ':sort' => $spec['sort'],
                ':id' => $id, ':mod' => $spec['mod'],
                ':pid2' => $spec['parent'], ':lbl2' => $spec['label'], ':sort2' => $spec['sort'],
            ]);
            $repairs += $stmt->rowCount();
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairShopCatalog(string $prefix, string $driver, array $existingTables): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($prefix !== AppTier::shop()->prefix()) {
            return 0;
        }
        $repairs = 0;
        if (isset($existingTables[AppTier::shop()->coreTable('module_records')])) {
            $cols = $this->fetchColumns(AppTier::shop()->coreTable('module_records'), $driver);
            $repairs += $this->updateIfChanged(AppTier::shop()->coreTable('module_records'), $cols,
                ['has_tree' => 0, 'is_panel_managed' => 0], "`id` = 122 AND `name` = 'shop_categories'");
        }
        if (isset($existingTables[AppTier::shop()->coreTable('layout_widgets')])) {
            $repairs += $this->execAffected(
                "UPDATE `{$shopPrefix}core_layout_widgets` "
                . "SET `params_json` = REPLACE(`params_json`, '{{ store.contact_block }}', '') "
                . "WHERE `widget_key` = 'storefront_footer_about_en' "
                . "AND `params_json` LIKE '%{{ store.contact_block }}%'"
            );
        }

        return $repairs + $this->repairShopNewsletterPicklist($existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function repairShopNewsletterPicklist(array $existingTables): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        $repairs = isset($existingTables[AppTier::shop()->coreTable('picklist_records')]) ? $this->execAffected(
            "UPDATE `{$shopPrefix}core_picklist_records` "
            . "SET `description` = 'Multi-channel newsletter topic and consent categories dictionary' "
            . "WHERE `id` = 221 AND `description` = 'Multi-storefront and CRM newsletter topic categories'"
        ) : 0;
        if (!isset($existingTables[AppTier::shop()->coreTable('picklist_value_records')])) {
            return $repairs;
        }
        foreach ([22101 => ['blue', 'primary'], 22102 => ['green', 'success'], 22103 => ['cyan', 'info'],
            22104 => ['purple', 'indigo'], 22105 => ['indigo', 'teal']] as $id => [$old, $new]) {
            $repairs += $this->execAffected("UPDATE `{$shopPrefix}core_picklist_value_records` SET `color` = '{$new}' "
                . "WHERE `id` = {$id} AND `picklist_id` = 221 AND `color` = '{$old}'");
        }

        return $repairs;
    }

    /**
     * @param array<string, bool>  $availableCols
     * @param array<string, mixed> $values
     */
    private function updateIfChanged(
        string $tableName,
        array $availableCols,
        array $values,
        string $whereSql,
    ): int {
        $qTable = SqlIdentifierValidator::quote($tableName);
        [$sets, $diffs, $params] = [[], [], []];
        foreach ($values as $col => $val) {
            if (!isset($availableCols[$col])) {
                continue;
            }
            $qCol = SqlIdentifierValidator::quote($col);
            if ($val === null) {
                $sets[] = "{$qCol} = NULL";
                $diffs[] = "{$qCol} IS NOT NULL";
            } else {
                $sets[] = "{$qCol} = :s_{$col}";
                $diffs[] = "({$qCol} IS NULL OR {$qCol} != :d_{$col})";
                $params[':s_' . $col] = $val;
                $params[':d_' . $col] = $val;
            }
        }
        if ($sets === []) {
            return 0;
        }
        $sql = sprintf(
            'UPDATE %s SET %s WHERE (%s) AND (%s)',
            $qTable,
            implode(', ', $sets),
            $whereSql,
            implode(' OR ', $diffs)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    private function execAffected(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('MetadataV006CatalogRepairer SQL error: ' . $e->getMessage());

            return 0;
        }
    }

    /** @return array<string, bool> */
    private function fetchColumns(string $tableName, string $driver): array
    {
        $qTable = SqlIdentifierValidator::quote($tableName);
        $sql = $driver === 'sqlite' ? "PRAGMA table_info({$qTable})" : "SHOW COLUMNS FROM {$qTable}";
        try {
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
        } catch (PDOException $e) {
            error_log('MetadataV006CatalogRepairer column inspect notice: ' . $e->getMessage());

            return [];
        }
    }
}
