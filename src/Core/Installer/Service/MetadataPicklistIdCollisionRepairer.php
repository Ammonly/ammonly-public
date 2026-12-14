<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;
use PDOException;

/**
 * Migrates legacy `0.0.8` collided `core_picklist_value_records.id` primary keys to their canonical de-collided IDs
 * before `INSERT IGNORE` dictionary sync runs, guaranteeing `1:1` Fresh-vs-Upgrade catalog parity across all tiers.
 */
final readonly class MetadataPicklistIdCollisionRepairer
{
    /**
     * Ordered reverse-chain `(oldId, newId, picklistId, value)` tuples matching exact legacy collided rows.
     *
     * @var list<array{0: int, 1: int, 2: int, 3: string}>
     */
    private const array RENUMBERED_OPTIONS = [
        [323, 7204, 72, 'gold'],
        [322, 7204, 72, 'gold'],
        [322, 7203, 72, 'silver'],
        [321, 7203, 72, 'silver'],
        [321, 7202, 72, 'bronze'],
        [320, 7202, 72, 'bronze'],
        [320, 7201, 72, 'no_sla'],
        [332, 7303, 73, 'extended_7_19'],
        [331, 7303, 73, 'extended_7_19'],
        [331, 7302, 73, 'business_8_16'],
        [330, 7302, 73, 'business_8_16'],
        [330, 7301, 73, 'none'],
        [342, 7401, 74, 'semi_annual'],
        [252, 6531, 65, 'digital'],
        [264, 6651, 66, 'api_monitoring'],
        [651, 13001, 130, 'inactive'],
        [652, 13002, 130, 'testing'],
        [653, 13003, 130, 'error'],
    ];

    /** @var list<string> */
    private const array DYNAMIC_RECLASSIFIED_MODULES = ['maps', 'pricing_lookup', 'shop_catalog', 'shop_cart'];
    /** @var list<string> */
    private const array ENGINE_CREATE_DISABLED_MODULES = [
        'automation_queue', 'data_mapping', 'server_instances', 'dav', 'inventory',
        'shop_companies', 'shop_contacts', 'shop_orders', 'shop_inquiries', 'shop_tickets',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /** @param array<string, bool> $existingTables Lowercase map of live tables. */
    public function repairTier(string $prefix, string $driver, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
        $updated = $this->repairHelpdeskMailReputationIds($safePrefix, $driver, $existingTables)
            + $this->repairEngineCreateAndDynamicTypes($safePrefix, $existingTables);
        $tableName = strtolower($safePrefix . 'core_picklist_value_records');
        if (!isset($existingTables[$tableName])) {
            return $updated;
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $ignoreVerb = $driver === 'sqlite' ? 'UPDATE OR IGNORE' : 'UPDATE IGNORE';
        $sql = "{$ignoreVerb} {$quotedTable} SET `id` = :new_id "
            . 'WHERE `id` = :old_id AND `picklist_id` = :picklist_id AND `value` = :val';

        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt === false) {
                return $updated;
            }
            foreach (self::RENUMBERED_OPTIONS as [$oldId, $newId, $picklistId, $val]) {
                $stmt->execute([
                    ':new_id'      => $newId,
                    ':old_id'      => $oldId,
                    ':picklist_id' => $picklistId,
                    ':val'         => $val,
                ]);
                $updated += $stmt->rowCount();
            }
            $updated += $this->healCorruptedLegacyContractOptions($quotedTable);
        } catch (PDOException $e) {
            error_log('MetadataPicklistIdCollisionRepairer SQL error: ' . $e->getMessage());
        }

        return $updated;
    }

    /** @param array<string, bool> $existingTables */
    private function repairHelpdeskMailReputationIds(string $pfx, string $driver, array $existingTables): int
    {
        $modTbl = strtolower($pfx . 'core_module_records');
        if ($pfx !== \App\Core\Tier\Domain\Model\AppTier::helpdesk()->prefix() || !isset($existingTables[$modTbl])) {
            return 0;
        }
        $ignoreKw = $driver === 'sqlite' ? 'OR IGNORE' : 'IGNORE';
        $repairs = 0;
        foreach (['mail_reputation' => [2058, 58], 'mail_reputation_events' => [2059, 59]] as $mod => [$old, $new]) {
            $moved = $this->execSafe(
                "UPDATE {$ignoreKw} `{$pfx}core_module_records` SET `id` = {$new} "
                . "WHERE `id` = {$old} AND `name` = '{$mod}'"
            );
            $deleted = $moved === 0 ? $this->execSafe(
                "DELETE FROM `{$pfx}core_module_records` WHERE `id` = {$old} AND `name` = '{$mod}'"
            ) : 0;
            if ($moved === 0 && $deleted === 0) {
                continue;
            }
            $repairs += $moved + $deleted;
            foreach (['core_field_records', 'core_section_records', 'core_filter_records',
                'core_prefix_records', 'core_access_modules'] as $sfx) {
                if (isset($existingTables[strtolower($pfx . $sfx)])) {
                    $repairs += $this->execSafe(
                        "UPDATE {$ignoreKw} `{$pfx}{$sfx}` SET `module_id` = {$new} WHERE `module_id` = {$old}"
                    );
                    $this->execSafe("DELETE FROM `{$pfx}{$sfx}` WHERE `module_id` = {$old}");
                }
            }
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function repairEngineCreateAndDynamicTypes(string $pfx, array $existingTables): int
    {
        $modTbl = strtolower($pfx . 'core_module_records');
        if (!isset($existingTables[$modTbl])) {
            return 0;
        }
        $qMod = SqlIdentifierValidator::quote($modTbl);
        $cols = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns($this->pdo, $modTbl);
        $dynSql = implode(
            ', ',
            array_map(static fn(string $n): string => "'{$n}'", self::DYNAMIC_RECLASSIFIED_MODULES)
        );
        $repairs = isset($cols['type']) ? $this->execSafe(
            "UPDATE {$qMod} SET `type` = 'dynamic' WHERE `name` IN ({$dynSql}) AND `type` != 'dynamic'"
        ) : 0;
        if (isset($cols['has_list'], $cols['has_grid'])) {
            $repairs += $this->execSafe(
                "UPDATE {$qMod} SET `has_list` = 0, `has_grid` = 0 "
                . "WHERE `name` = 'shop_cart' AND (`has_list` != 0 OR `has_grid` != 0)"
            );
            $repairs += $this->execSafe(
                "UPDATE {$qMod} SET `has_list` = 0, `default_view` = 'grid' "
                . "WHERE `name` = 'shop_catalog' AND (`has_list` != 0 OR `default_view` != 'grid')"
            );
        }
        $repairs += $this->pruneObsoleteSynthesizedAndDynamicRows($pfx, $existingTables);
        if (!isset($cols['assets_json'])) {
            return $repairs;
        }
        $disSql = implode(
            ', ',
            array_map(static fn(string $n): string => "'{$n}'", self::ENGINE_CREATE_DISABLED_MODULES)
        );
        try {
            $stmt = $this->pdo->query("SELECT `id`, `assets_json` FROM {$qMod} WHERE `name` IN ({$disSql})");
            $upd = $this->pdo->prepare("UPDATE {$qMod} SET `assets_json` = :aj WHERE `id` = :id");
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                $raw = is_string($row['assets_json'] ?? null) ? trim($row['assets_json']) : '';
                $decoded = $raw !== '' ? json_decode($raw, true) : [];
                $bag = is_array($decoded) ? $decoded : [];
                $bag['disable_engine_create'] = true;
                $compact = (string) json_encode($bag, JSON_UNESCAPED_SLASHES);
                if ($raw !== $compact) {
                    $upd->execute([':aj' => $compact, ':id' => (int) $row['id']]);
                    $repairs += $upd->rowCount();
                }
            }
        } catch (PDOException $e) {
            error_log('MetadataPicklistIdCollisionRepairer assets repair skipped: ' . $e->getMessage());
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function pruneObsoleteSynthesizedAndDynamicRows(string $pfx, array $existingTables): int
    {
        $pruned = 0;
        foreach (['core_section_records', 'core_field_records', 'core_filter_records'] as $sfx) {
            $tbl = strtolower($pfx . $sfx);
            if (isset($existingTables[$tbl])) {
                $qTbl = SqlIdentifierValidator::quote($tbl);
                $pruned += $this->execSafe("DELETE FROM {$qTbl} WHERE `module_id` = 999");
            }
        }
        $fldTbl = strtolower($pfx . 'core_field_records');
        if (isset($existingTables[$fldTbl])) {
            $qFld = SqlIdentifierValidator::quote($fldTbl);
            $pruned += $this->execSafe(
                "DELETE FROM {$qFld} WHERE `module_id` IN (36, 124, 1087, 2110, 2114) "
                . "AND `field_key` IN ('owner', 'co_owners', 'shared_with', 'created_by', 'is_shared')"
            );
            $pruned += $this->execSafe(
                "UPDATE {$qFld} SET `is_global_search` = 1 "
                . "WHERE `module_id` = 58 AND `field_key` = 'name' AND `is_global_search` = 0"
            );
            $pruned += $this->execSafe(
                "UPDATE {$qFld} SET `uitype_id` = 8001, `picklist_id` = 189 "
                . "WHERE `module_id` = 7 AND `field_key` = 'last_status' "
                . "AND (`uitype_id` != 8001 OR COALESCE(`picklist_id`, 0) != 189)"
            );
            $pruned += $this->execSafe(
                "UPDATE {$qFld} SET `uitype_id` = 8001 "
                . "WHERE `module_id` = 7 AND `field_key` = 'is_running' AND `uitype_id` != 8001"
            );
            $pruned += $this->execSafe(
                "UPDATE {$qFld} SET `is_mandatory` = 1 "
                . "WHERE `module_id` = 127 AND `field_key` IN ('first_name', 'last_name') AND `is_mandatory` = 0"
            );
        }
        $wdgTbl = strtolower($pfx . 'core_widget_records');
        if (isset($existingTables[$wdgTbl]) && $pfx === \App\Core\Tier\Domain\Model\AppTier::shop()->prefix()) {
            $qWdg = SqlIdentifierValidator::quote($wdgTbl);
            $sysForecast = '{"module":"system_modules","mode":"weighted_forecast"}';
            $pruned += $this->execSafe(
                "UPDATE {$qWdg} SET `default_params` = '{$sysForecast}' "
                . "WHERE `name` = 'process_analytics_chart' "
                . "AND COALESCE(`default_params`, '') != '{$sysForecast}'"
            );
        }

        return $pruned;
    }

    private function healCorruptedLegacyContractOptions(string $quotedTable): int
    {
        $fixes = [
            [72, 'bronze', 'Hidden SLA (Standard / Best Effort)',
                'Bronze (Business Days 8-16, NBD)', 20, 'warning', 'bi bi-award', 0],
            [72, 'silver', 'Bronze (Business Days 8-16, NBD)',
                'Silver (Business Days 7-19, 4h)', 30, 'info', 'bi bi-award-fill', 0],
            [72, 'gold', 'Silver (Business Days 7-19, 4h)',
                'Gold (24/7 Support, 2h Response)', 40, 'yellow', 'bi bi-star-fill', 0],
            [73, 'business_8_16', 'No Guaranteed Window',
                'Business Days 8:00 - 16:00', 20, 'azure', 'bi bi-sun', 0],
            [73, 'extended_7_19', 'Business Days 8:00 - 16:00',
                'Business Days 7:00 - 19:00', 30, 'info', 'bi bi-clock', 0],
            [74, 'yearly', 'Semi-annually', 'Annually', 35, 'success', 'bi bi-calendar-check', 0],
        ];
        $upd = $this->pdo->prepare(
            "UPDATE {$quotedTable} SET `label` = :nl, `sort_order` = :so, `color` = :co, "
            . "`icon_class` = :ic, `is_default` = :df "
            . 'WHERE `picklist_id` = :pid AND `value` = :val AND `label` = :ol'
        );
        $healed = 0;
        foreach ($fixes as [$pid, $val, $oldLbl, $newLbl, $sort, $color, $icon, $def]) {
            $upd->execute([
                ':nl' => $newLbl, ':so' => $sort, ':co' => $color, ':ic' => $icon,
                ':df' => $def, ':pid' => $pid, ':val' => $val, ':ol' => $oldLbl,
            ]);
            $healed += $upd->rowCount();
        }

        return $healed;
    }

    private function execSafe(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('MetadataPicklistIdCollisionRepairer SQL notice: ' . $e->getMessage());

            return 0;
        }
    }
}
