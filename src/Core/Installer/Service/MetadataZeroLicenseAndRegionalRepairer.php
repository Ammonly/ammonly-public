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
 * Reconciles neutral vendor-agnostic field defaults, module/picklist descriptions,
 * and imported template picklist codes during in-place upgrades to `0.0.4+`.
 */
final readonly class MetadataZeroLicenseAndRegionalRepairer
{
    private const array MODULE_DESCRIPTIONS = [
        'layout_widgets' => 'Unified UI plugins and CMS layout widgets assigned to template positions across tiers',
        'view_templates' => 'Universal per-tier shell and view templates '
            . 'with layout slot positions and package importer',
    ];

    private const array PICKLIST_DESCRIPTIONS = [
        1280 => '3-level visibility access control (guest, public, private)',
        1281 => 'Dynamic catalog of menu item target types (CMS, Shop, System)',
        1285 => 'Controls where the intro/lead text (excerpt) is displayed across views',
        1300 => 'Layout module chrome wrapper style (inherited, none, noCard, card, html5, bordered, hero, well)',
        1301 => 'Semantic outer HTML container tag (div, section, aside, nav, article)',
        1302 => 'Layout plugin menu assignment rule (all, none, selected, except)',
        1303 => 'Editorial content lifecycle state (active, draft, archived)',
        1304 => 'Canonical Ammonly template slot positions across Workspace and Storefront',
    ];

    /** @var list<array{module_id: int, field_key: string, updates: array<string, string>}> */
    private const array FIELD_NEUTRALIZATIONS = [
        [
            'module_id' => 128,
            'field_key' => 'language_code',
            'updates'   => ['default_value' => 'en'],
        ],
        [
            'module_id' => 135,
            'field_key' => 'allowed_countries_json',
            'updates'   => ['placeholder' => '["DE","FR","NL"]'],
        ],
        [
            'module_id' => 135,
            'field_key' => 'carrier_name',
            'updates'   => ['placeholder' => 'e.g. DHL / UPS / FedEx'],
        ],
        [
            'module_id' => 135,
            'field_key' => 'tax_rate',
            'updates'   => ['default_value' => '0.00', 'placeholder' => '0.00'],
        ],
        [
            'module_id' => 136,
            'field_key' => 'gateway_driver',
            'updates'   => ['placeholder' => 'manual, bank_transfer, cod, trade_credit, online_gateway'],
        ],
        [
            'module_id' => 136,
            'field_key' => 'provider',
            'updates'   => ['placeholder' => 'manual, bank_transfer, cod, trade_credit, online_gateway'],
        ],
        [
            'module_id' => 70,
            'field_key' => 'currency_table_no',
            'updates'   => ['label' => 'Rate Table Number'],
        ],
        [
            'module_id' => 70,
            'field_key' => 'exchange_rate',
            'updates'   => ['label' => 'Exchange Rate', 'default_value' => '1.00000000'],
        ],
    ];

    private const array STRUCTURE_SEMANTIC_COLORS = [
        'headquarters' => 'primary',
        'branch'       => 'success',
        'affiliate'    => 'purple',
        'department'   => 'info',
        'division'     => 'azure',
        'director'     => 'warning',
        'manager'      => 'danger',
        'team'         => 'primary',
        'employee'     => 'secondary',
    ];

    /** @var array<string, array{0: int, 1: int}> */
    private const array CRM_LEGACY_HELPER_MODULE_IDS = [
        'emails'         => [278, 67],
        'pricing_lookup' => [112, 2114],
        'user_mailboxes' => [1097, 57],
        'inventory'      => [1104, 2115],
        'dav'            => [1105, 2116],
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<string, bool> $existingTables Lowercase map of live tables.
     */
    public function repairTier(string $prefix, string $driver, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');

        return $this->repairModuleDescriptions($safePrefix, $driver, $existingTables)
            + $this->repairWorkloadModuleFlagsAndIds($safePrefix, $driver, $existingTables)
            + $this->repairFieldMetadata($safePrefix, $driver, $existingTables)
            + $this->repairPicklistCatalog($safePrefix, $driver, $existingTables)
            + (new \App\Core\Updater\Service\LegacyColumnMetadataReconciler($this->pdo))
                ->reconcileAll($existingTables, $driver);
    }

    /** @param array<string, bool> $existingTables */
    private function repairModuleDescriptions(string $prefix, string $driver, array $existingTables): int
    {
        $tbl = $prefix . 'core_module_records';
        if (!isset($existingTables[$tbl])) {
            return 0;
        }
        $cols = $this->fetchColumns($tbl, $driver);
        if (!isset($cols['name'], $cols['description'])) {
            return 0;
        }
        $qTbl = SqlIdentifierValidator::quote($tbl);
        $stmt = $this->pdo->prepare(
            "UPDATE {$qTbl} SET `description` = :desc "
            . 'WHERE `name` = :name AND (`description` IS NULL OR `description` != :desc2)'
        );
        $repairs = 0;
        foreach (self::MODULE_DESCRIPTIONS as $name => $desc) {
            $stmt->execute([':desc' => $desc, ':name' => $name, ':desc2' => $desc]);
            $repairs += $stmt->rowCount();
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairWorkloadModuleFlagsAndIds(string $prefix, string $driver, array $existingTables): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $shopPrefix = AppTier::shop()->prefix();
        $tbl = $prefix . 'core_module_records';
        if ($prefix === AppTier::panel()->prefix() || !isset($existingTables[$tbl])) {
            return 0;
        }
        $cols = $this->fetchColumns($tbl, $driver);
        $repairs = 0;
        if (isset($cols['is_configuration'], $cols['is_panel_managed'], $cols['system_key'])) {
            if ($prefix === AppTier::crm()->prefix()) {
                $desc = 'Catalog of content, product, and service categories in the system';
                $repairs += $this->execAffected(
                    "UPDATE `{$crmPrefix}core_module_records` SET `is_configuration` = 0, `is_panel_managed` = 1, "
                    . "`system_key` = 'panel.categories', `allowed_hosts` = '[1]', `description` = '{$desc}' "
                    . "WHERE `id` = 94 AND `name` = 'categories' AND (`is_configuration` != 0 "
                    . "OR `is_panel_managed` != 1 OR `system_key` != 'panel.categories' "
                    . "OR COALESCE(`allowed_hosts`, '') != '[1]' OR COALESCE(`description`, '') != '{$desc}')"
                );
            } elseif ($prefix === AppTier::shop()->prefix()) {
                $repairs += $this->execAffected(
                    "UPDATE `{$shopPrefix}core_module_records` SET `is_configuration` = 0, `is_panel_managed` = 0, "
                    . "`system_key` = '' WHERE `name` IN ('shop_shipping_methods', 'shop_payment_methods') "
                    . "AND (`is_configuration` != 0 OR `is_panel_managed` != 0 OR `system_key` != '')"
                );
            }
        }
        if ($prefix === AppTier::crm()->prefix()) {
            $repairs += $this->migrateCrmHelperModuleIds($driver, $existingTables);
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function migrateCrmHelperModuleIds(string $driver, array $existingTables): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $repairs = 0;
        $ignoreKw = $driver === 'sqlite' ? 'OR IGNORE' : 'IGNORE';
        foreach (self::CRM_LEGACY_HELPER_MODULE_IDS as $modName => [$oldId, $newId]) {
            $moved = $this->execAffected(
                "UPDATE {$ignoreKw} `{$crmPrefix}core_module_records` SET `id` = {$newId} "
                . "WHERE `id` = {$oldId} AND `name` = '{$modName}'"
            );
            if ($moved === 0) {
                continue;
            }
            $repairs += $moved;
            $childSuffixes = ['core_field_records', 'core_section_records',
                'core_filter_records', 'core_prefix_records'];
            foreach ($childSuffixes as $s) {
                $child = AppTier::crm()->prefix() . $s;
                if (isset($existingTables[$child])) {
                    $repairs += $this->execAffected(
                        "UPDATE {$ignoreKw} `{$child}` SET `module_id` = {$newId} WHERE `module_id` = {$oldId}"
                    );
                    $this->execAffected("DELETE FROM `{$child}` WHERE `module_id` = {$oldId}");
                }
            }
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairFieldMetadata(string $prefix, string $driver, array $existingTables): int
    {
        $tbl = $prefix . 'core_field_records';
        if (!isset($existingTables[$tbl])) {
            return 0;
        }
        $cols = $this->fetchColumns($tbl, $driver);
        if (!isset($cols['module_id'], $cols['field_key'])) {
            return 0;
        }
        $qTbl = SqlIdentifierValidator::quote($tbl);
        $repairs = 0;

        foreach (self::FIELD_NEUTRALIZATIONS as $rule) {
            $sets = [];
            $diffs = [];
            $params = [':mid' => $rule['module_id'], ':fkey' => $rule['field_key']];
            foreach ($rule['updates'] as $col => $val) {
                if (!isset($cols[$col])) {
                    continue;
                }
                $qCol = SqlIdentifierValidator::quote($col);
                $sets[] = "{$qCol} = :s_{$col}";
                $diffs[] = "({$qCol} IS NULL OR {$qCol} != :d_{$col})";
                $params[':s_' . $col] = $val;
                $params[':d_' . $col] = $val;
            }
            if ($sets === []) {
                continue;
            }
            $sql = sprintf(
                'UPDATE %s SET %s WHERE `module_id` = :mid AND `field_key` = :fkey AND (%s)',
                $qTbl,
                implode(', ', $sets),
                implode(' OR ', $diffs)
            );
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $repairs += $stmt->rowCount();
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairPicklistCatalog(string $prefix, string $driver, array $existingTables): int
    {
        $repairs = 0;
        $pkTbl = $prefix . 'core_picklist_records';
        if (isset($existingTables[$pkTbl])) {
            $pkCols = $this->fetchColumns($pkTbl, $driver);
            if (isset($pkCols['id'], $pkCols['description'])) {
                $qPk = SqlIdentifierValidator::quote($pkTbl);
                $stmt = $this->pdo->prepare(
                    "UPDATE {$qPk} SET `description` = :d "
                    . 'WHERE `id` = :id AND (`description` IS NULL OR `description` != :d2)'
                );
                foreach (self::PICKLIST_DESCRIPTIONS as $id => $desc) {
                    $stmt->execute([':d' => $desc, ':id' => $id, ':d2' => $desc]);
                    $repairs += $stmt->rowCount();
                }
            }
        }

        $valTbl = $prefix . 'core_picklist_value_records';
        if (!isset($existingTables[$valTbl])) {
            return $repairs;
        }
        $valCols = $this->fetchColumns($valTbl, $driver);
        if (!isset($valCols['id'], $valCols['picklist_id'], $valCols['value'], $valCols['label'])) {
            return $repairs;
        }
        $qVal = SqlIdentifierValidator::quote($valTbl);
        $shortSql = isset($valCols['short_code']) ? ", `short_code` = 'CUSTOM'" : '';
        $repairs += $this->execAffected(
            "UPDATE {$qVal} SET `value` = 'imported_custom', `label` = 'Custom Imported Shell'{$shortSql} "
            . "WHERE `id` = 130509 AND `picklist_id` = 1305 AND `value` != 'imported_custom'"
        );
        $repairs += $this->execAffected(
            "DELETE FROM {$qVal} WHERE `picklist_id` = 1305 AND `id` != 130509 AND `value` NOT IN "
            . "('*', 'tabler', 'wcag', 'shop', 'storefront_pro', 'storefront_atelier', "
            . "'storefront_bento', 'storefront_wcag', 'imported_custom')"
        );

        return $repairs
            + $this->execAffected(
                "UPDATE {$qVal} SET `label` = 'Semantic Container (No Card + Optional Title)' "
                . "WHERE `id` = 130003 AND `picklist_id` = 1300 "
                . "AND `label` != 'Semantic Container (No Card + Optional Title)'"
            )
            + $this->repairPicklistCollisionsAndColors($prefix, $driver, $qVal, $valCols);
    }

    /** @param array<string, bool> $valCols */
    private function repairPicklistCollisionsAndColors(
        string $prefix,
        string $driver,
        string $qVal,
        array $valCols,
    ): int {
        $repairs = 0;
        $ig = $driver === 'sqlite' ? 'OR IGNORE' : 'IGNORE';
        if (isset($valCols['color'], $valCols['icon_class'], $valCols['sort_order'])) {
            $repairs += $this->execAffected(
                "UPDATE {$ig} {$qVal} SET `id` = 606 "
                . "WHERE `id` = 650 AND `picklist_id` = 120 AND `value` = 'sick_leave'"
            );
            $repairs += $this->execAffected(
                "UPDATE {$qVal} SET `label` = 'Active', `sort_order` = 10, `color` = 'success', "
                . "`icon_class` = 'bi bi-check-circle' WHERE `picklist_id` = 130 AND `value` = 'active' "
                . "AND (`sort_order` != 10 OR `label` != 'Active' OR `color` != 'success')"
            );
            if ($prefix === AppTier::panel()->prefix()) {
                $repairs += $this->execAffected(
                    "UPDATE {$qVal} SET `picklist_id` = 130, `value` = 'active', `label` = 'Active', "
                    . "`sort_order` = 10, `color` = 'success', `icon_class` = 'bi bi-check-circle' "
                    . "WHERE `id` = 650 AND (`picklist_id` != 130 OR `value` != 'active' "
                    . "OR `label` != 'Active' OR `color` != 'success' OR `sort_order` != 10)"
                );
                $insVerb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
                $repairs += $this->execAffected(
                    "{$insVerb} {$qVal} (`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, "
                    . "`icon_class`, `is_default`, `is_active`, `created_by`, `owner`) VALUES "
                    . "(606, 120, 'sick_leave', 'Sick Leave', 70, 'danger', 'bi bi-bandaid', 0, 1, 1, 1)"
                );
            }
            if ($prefix === AppTier::crm()->prefix()) {
                $repairs += $this->execAffected(
                    "UPDATE {$qVal} SET `label` = 'License', `icon_class` = 'bi bi-key' "
                    . "WHERE `picklist_id` = 65 AND `value` = 'license' AND `label` = 'Digitals'"
                );
            }
            foreach (self::STRUCTURE_SEMANTIC_COLORS as $val => $color) {
                $repairs += $this->execAffected(
                    "UPDATE {$qVal} SET `color` = '{$color}' "
                    . "WHERE `picklist_id` = 160 AND `value` = '{$val}' AND `color` LIKE '#%'"
                );
            }
        }

        return $repairs;
    }

    private function execAffected(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('MetadataZeroLicenseAndRegionalRepairer SQL error: ' . $e->getMessage());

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
            error_log('MetadataZeroLicenseAndRegionalRepairer column inspect notice: ' . $e->getMessage());

            return [];
        }
    }
}
