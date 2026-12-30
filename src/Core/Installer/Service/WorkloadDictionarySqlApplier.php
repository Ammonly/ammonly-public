<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Applies Panel-owned dictionary SQL to a workload tier in missing-only mode.
 *
 * Only `INSERT` statements targeting the tier's `core_picklist_records` / `core_picklist_value_records` are executed,
 * rewritten to `INSERT IGNORE` (SQLite: `INSERT OR IGNORE`) without `ON DUPLICATE KEY UPDATE`, so options shipped by
 * an update are added while labels, colors and other operator customizations on the tier stay untouched.
 */
final readonly class WorkloadDictionarySqlApplier
{
    private const array DICTIONARY_SUFFIXES = [
        'core_picklist_records', 'core_picklist_value_records', 'core_action_records', 'core_record_view_records',
    ];

    public function __construct(
        private PDO $pdo,
        private SqlPrefixTransformerService $prefixTransformer = new SqlPrefixTransformerService(),
    ) {
    }

    /**
     * @param list<string>        $files          Canonical SQL files resolved by `HostedModulePicklistSqlResolver`.
     * @param array<string, bool> $existingTables Lower-cased live tables visible to the active connection.
     */
    public function apply(array $files, string $prefix, string $driver, array $existingTables): int
    {
        $allowed = [];
        foreach (self::DICTIONARY_SUFFIXES as $suffix) {
            if (isset($existingTables[$prefix . $suffix])) {
                $allowed[$prefix . $suffix] = true;
            }
        }
        $applied = 0;
        foreach ($allowed !== [] ? $files : [] as $file) {
            $raw = is_file($file) && is_readable($file) ? (string) file_get_contents($file) : '';
            foreach (SqlStatementSplitter::split(SqlStatementSplitter::cleanComments($raw)) as $stmt) {
                $sql = $this->toMissingOnlyInsert($this->prefixTransformer->transform($stmt, $prefix), $driver);
                if ($sql === null || !isset($allowed[$sql['table']])) {
                    continue;
                }
                TierDmlPrefixGuard::assertAllowed($sql['sql'], $prefix, basename($file));
                $applied += $this->execAffected($sql['sql']);
            }
        }

        return $applied;
    }

    /**
     * Applies synthesized archetype `core_section_records`, `core_field_records`, and `core_filter_records` SQL
     * blocks in missing-only mode (`INSERT IGNORE`) for upgraded tiers.
     *
     * @param list<string>        $sqlBlocks      Synthesized SQL strings from `ModuleDatasetResolver`.
     * @param array<string, bool> $existingTables Lower-cased live tables visible to the active connection.
     */
    public function applySynthesizedMetas(array $sqlBlocks, string $prefix, string $driver, array $existingTables): int
    {
        $allowed = [];
        foreach (['core_section_records', 'core_field_records', 'core_filter_records'] as $suffix) {
            if (isset($existingTables[$prefix . $suffix])) {
                $allowed[$prefix . $suffix] = true;
            }
        }
        $applied = 0;
        foreach ($allowed !== [] ? $sqlBlocks : [] as $rawSql) {
            foreach (SqlStatementSplitter::split(SqlStatementSplitter::cleanComments($rawSql)) as $stmt) {
                $sql = $this->toMissingOnlyInsert($this->prefixTransformer->transform($stmt, $prefix), $driver);
                if ($sql === null || !isset($allowed[$sql['table']])) {
                    continue;
                }
                TierDmlPrefixGuard::assertAllowed($sql['sql'], $prefix, 'synthesized_archetype_meta');
                $applied += $this->execAffected($sql['sql']);
            }
        }

        return $applied;
    }

    /** @param array<string, bool> $existingTables */
    public function upsertCustomTiersPicklist191(string $prefix, string $projectRoot, array $existingTables): int
    {
        [$pkTbl, $valTbl] = [$prefix . 'core_picklist_records', $prefix . 'core_picklist_value_records'];
        if (!isset($existingTables[$pkTbl], $existingTables[$valTbl])) {
            return 0;
        }
        [$qPk, $qVal] = [SqlIdentifierValidator::quote($pkTbl), SqlIdentifierValidator::quote($valTbl)];
        try {
            $added = 0;
            $cntStmt = $this->pdo->query("SELECT COUNT(*) FROM {$qPk} WHERE `id` = 191");
            if ($cntStmt !== false && (int) $cntStmt->fetchColumn() > 0) {
                $chk = $this->pdo->prepare("SELECT `id` FROM {$qVal} WHERE `picklist_id` = 191 AND `value` = :v");
                $ins = $this->pdo->prepare("INSERT INTO {$qVal} (`picklist_id`, `value`, `label`, `sort_order`, "
                    . "`color`, `icon_class`, `is_default`, `is_active`, `created_by`, `owner`) VALUES "
                    . "(191, :v, :l, :s, 'azure', 'bi bi-layers', 0, 1, 1, 1)");
                foreach (TierRegistry::all($projectRoot) as $desc) {
                    $chk->execute([':v' => $desc->name]);
                    if ($chk->fetchColumn() === false) {
                        $ins->execute([':v' => $desc->name, ':l' => $desc->label, ':s' => $desc->id * 10]);
                        $added += $ins->rowCount();
                    }
                }
            }

            return $added;
        } catch (PDOException $e) {
            error_log('WorkloadDictionarySqlApplier picklist 191 upsert skipped: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Applies declarative `05b_module_capabilities.sql` and `05c_module_ui_capabilities.sql` UPDATE rules after
     * cross-tier module/field catalog population so multi-tier fresh installs, upgrades, and isolated workload nodes
     * converge to identical `is_title`, `is_subtitle`, and capability JSON columns.
     */
    public static function applyPostSyncProfileCapabilities(
        PDO $pdo, string $projectRoot, ?string $onlyProfile = null,
    ): void {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return;
        }
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $transformer = new SqlPrefixTransformerService();
        foreach (TierRegistry::all($projectRoot) as $profile => $desc) {
            if ($onlyProfile !== null && $onlyProfile !== '' && $profile !== $onlyProfile) {
                continue;
            }
            self::applyProfileCapabilityFilesForTier($pdo, $root, $profile, $desc->prefix, $transformer);
        }
    }

    private static function applyProfileCapabilityFilesForTier(
        PDO $pdo, string $root, string $profile, string $pfx, SqlPrefixTransformerService $transformer,
    ): void {
        if (!TierCatalogTableSyncHelper::isBaseTable($pdo, $pfx . 'core_module_records')) {
            return;
        }
        foreach (['05b_module_capabilities.sql', '05c_module_ui_capabilities.sql'] as $fileName) {
            $path = $root . '/profiles/' . $profile . '/sql/' . $fileName;
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $raw = SqlStatementSplitter::cleanComments((string) file_get_contents($path));
            foreach (SqlStatementSplitter::split($raw) as $stmt) {
                $sql = trim($transformer->transform($stmt, $pfx));
                if (preg_match('/^UPDATE\s+`?\w+_core_(?:module|field)_records`?\b/i', $sql) === 1) {
                    TierDmlPrefixGuard::assertAllowed($sql, $pfx, $fileName);
                    TierCatalogTableSyncHelper::execSafe($pdo, $sql);
                }
            }
        }
    }

    /** @return array{table: string, sql: string}|null */
    private function toMissingOnlyInsert(string $statement, string $driver): ?array
    {
        $trimmed = trim($statement);
        $mutatedTable = $this->matchDictionaryMutationTable($trimmed);
        if ($mutatedTable !== null) {
            return [
                'table' => $mutatedTable,
                'sql'   => $driver === 'sqlite' ? str_replace("\\'", "''", $trimmed) : $trimmed,
            ];
        }
        if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?/i', $trimmed, $m) !== 1) {
            return null;
        }
        $table = strtolower($m[1]);
        $hasOnDup = $driver !== 'sqlite' && preg_match('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+/is', $trimmed) === 1;
        $preserveUpsert = $hasOnDup && str_ends_with($table, 'core_record_view_records');
        if ($preserveUpsert) {
            $finalSql = $trimmed;
        } else {
            $body = (string) preg_replace('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+.*$/is', '', $trimmed);
            $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO ' : 'INSERT IGNORE INTO ';
            $sql = (string) preg_replace('/^INSERT\s+(?:IGNORE\s+)?INTO\s+/i', $verb, $body);
            $finalSql = $driver === 'sqlite' ? str_replace("\\'", "''", $sql) : $sql;
        }

        return ['table' => $table, 'sql' => $finalSql];
    }

    private function matchDictionaryMutationTable(string $trimmed): ?string
    {
        $delRx = '/^DELETE\s+FROM\s+`?(\w+_core_(?:picklist_value|record_view)_records)`?\s+WHERE\s+\S/is';
        if (preg_match($delRx, $trimmed, $dm) === 1) {
            return strtolower($dm[1]);
        }
        $valUpdRx = '/^UPDATE\s+`?(\w+_core_picklist_value_records)`?\s+SET\b/i';
        $isSafeValueUpdate = preg_match($valUpdRx, $trimmed, $um) === 1
            && preg_match('/\b(?:locks_record_edit|short_code)\b/i', $trimmed) === 1
            && preg_match('/`?(?:label|color|icon_class)`?\s*=/i', $trimmed) !== 1;
        if ($isSafeValueUpdate) {
            return strtolower($um[1]);
        }
        $isSafePk = preg_match('/^UPDATE\s+`?(\w+_core_picklist_records)`?\s+SET\b/i', $trimmed, $pm) === 1
            && preg_match('/`?label`?\s*=/i', $trimmed) !== 1;

        return $isSafePk ? strtolower($pm[1]) : null;
    }

    /**
     * Synchronizes core manifest `assets_json` for a single tier across fresh installs and upgrades.
     */
    public function syncCoreManifestAssets(string $prefix, string $profile, string $projectRoot): int
    {
        $modTbl = $prefix . 'core_module_records';
        $qMod = SqlIdentifierValidator::quote($modTbl);
        $repairs = 0;
        foreach (\App\Core\Module\Application\Service\ModuleAutoRegistrar::discoverModulePackages(
            $projectRoot, $profile
        ) as $pkg) {
            $assets = $pkg['manifest']->getAssets();
            if ($assets === []) {
                continue;
            }
            $json = json_encode($assets, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                continue;
            }
            $stmt = $this->pdo->prepare(
                "UPDATE {$qMod} SET `assets_json` = :assets WHERE `name` = :name "
                . 'AND (`assets_json` IS NULL OR `assets_json` != :assets_cmp)'
            );
            $stmt->execute([':assets' => $json, ':assets_cmp' => $json, ':name' => $pkg['manifest']->getName()]);
            $repairs += $stmt->rowCount();
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    public function syncCoreManifestAssetsAndPicklists(
        string $prefix, string $profile, string $projectRoot, array $existingTables,
    ): int {
        $repairs = isset($existingTables[$prefix . 'core_module_records'])
            ? $this->syncCoreManifestAssets($prefix, $profile, $projectRoot) : 0;
        if (isset($existingTables[$prefix . 'core_picklist_records'])) {
            $qPk = SqlIdentifierValidator::quote($prefix . 'core_picklist_records');
            $repairs += $this->execAffected(
                "UPDATE {$qPk} SET `description` = 'Document origin type: internal, external, or link' "
                . "WHERE `id` = 121 AND `name` = 'document_type' "
                . "AND `description` = 'Entry type: document, note, or file'"
            );
        }
        if (isset($existingTables[$prefix . 'core_picklist_value_records'])) {
            $qPkv = SqlIdentifierValidator::quote($prefix . 'core_picklist_value_records');
            $updates = [
                "SET `value`='internal',`label`='Internal',`icon_class`='bi bi-file-earmark-lock' "
                . "WHERE `id`=620 AND `picklist_id`=121 AND `value`='document'",
                "SET `value`='external',`label`='External',`icon_class`='bi bi-file-earmark-arrow-up' "
                . "WHERE `id`=621 AND `picklist_id`=121 AND `value`='note'",
                "SET `value`='link',`label`='External Link',`color`='purple',`icon_class`='bi bi-link-45deg' "
                . "WHERE `id`=622 AND `picklist_id`=121 AND `value`='file'",
                "SET `icon_class`='bi bi-envelope-arrow-down' "
                . "WHERE `id`=16501 AND `picklist_id`=165 AND `icon_class`='bi bi-arrow-down-left'",
                "SET `icon_class`='bi bi-envelope-arrow-up' "
                . "WHERE `id`=16502 AND `picklist_id`=165 AND `icon_class`='bi bi-arrow-up-right'",
            ];
            foreach ($updates as $u) { $repairs += $this->execAffected("UPDATE {$qPkv} {$u}"); }
            $repairs += $this->reconcileWorkTimeTypePicklist120($qPkv);
        }
        return $repairs + $this->reconcileRelocatedLockoutAndCalendarWidgets($prefix, $existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileRelocatedLockoutAndCalendarWidgets(string $prefix, array $existingTables): int
    {
        $wdgTbl = $prefix . 'core_widget_records';
        if (!isset($existingTables[$wdgTbl])) {
            return 0;
        }
        $qWdg = SqlIdentifierValidator::quote($wdgTbl);
        $qRel = isset($existingTables[$prefix . 'core_relation_grid_records'])
            ? SqlIdentifierValidator::quote($prefix . 'core_relation_grid_records') : null;
        $repairs = 0;
        $moves = [
            [1, 70, 'lockout_security_kpi_summary'], [2, 71, 'lockout_incidents_timeline_chart'],
            [3, 72, 'lockout_status_breakdown_chart'], [4, 73, 'lockout_active_threats_list'],
        ];
        foreach ($moves as [$oldId, $newId, $name]) {
            $repairs += $this->relocateLegacyWidgetRow($qWdg, $qRel, $oldId, $newId, $name);
        }
        $hasAllowed = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::hasColumn(
            $this->pdo, $wdgTbl, 'allowed_modules'
        );
        $amCol = $hasAllowed ? ', `allowed_modules`' : '';
        $amVal = $hasAllowed ? ", '[\"calendar\"]'" : '';
        $repairs += $this->execAffected(
            "INSERT IGNORE INTO {$qWdg} (`id`, `name`, `label`, `category`, `handler_class`, "
            . "`default_w`, `default_h`, `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, "
            . "`is_active`, `is_system`, `target_tier`{$amCol}, `description`, `default_params`, "
            . "`created_by`, `owner`) VALUES "
            . "(1, 'current_calendar_events', 'Current events', 'list', "
            . "'App\\\\Modules\\\\Workspace\\\\Desk\\\\Calendar\\\\Infrastructure\\\\Widget\\\\"
            . "CurrentEventsWidgetRenderer', 6, 5, 4, 12, 3, 10, 1, 1, 1, 1, 'all'{$amVal}, "
            . "'Scheduled and ongoing meetings and tasks in the calendar', "
            . "'{\"icon\":\"bi bi-calendar-check\",\"badge_class\":\"bg-primary text-white\","
            . "\"default_active\":true}', 1, 1), "
            . "(2, 'overdue_calendar_events', 'Overdue events', 'list', "
            . "'App\\\\Modules\\\\Workspace\\\\Desk\\\\Calendar\\\\Infrastructure\\\\Widget\\\\"
            . "OverdueEventsWidgetRenderer', 6, 5, 4, 12, 3, 10, 1, 1, 1, 1, 'all'{$amVal}, "
            . "'Overdue tasks and events past their deadline', "
            . "'{\"icon\":\"bi bi-exclamation-triangle-fill\",\"badge_class\":\"bg-danger text-white\","
            . "\"default_active\":true}', 1, 1)"
        );
        return $repairs + ($hasAllowed ? $this->execAffected(
            "UPDATE {$qWdg} SET `allowed_modules` = '[\"calendar\"]' "
            . "WHERE `name` IN ('current_calendar_events', 'overdue_calendar_events') "
            . 'AND `allowed_modules` IS NULL'
        ) : 0);
    }

    private function relocateLegacyWidgetRow(string $qWdg, ?string $qRel, int $oldId, int $newId, string $name): int
    {
        $chk = $this->pdo->query("SELECT `id` FROM {$qWdg} WHERE `name` = '{$name}' LIMIT 1");
        $curId = $chk !== false ? (int) $chk->fetchColumn() : 0;
        if ($curId === 0) {
            return 0;
        }
        if ($curId !== $oldId || $curId === $newId) {
            return $this->execAffected(
                "UPDATE {$qWdg} SET `allowed_modules` = NULL WHERE `id` = {$curId} "
                . "AND `allowed_modules` = '[\"calendar\"]'"
            );
        }
        $targetChk = $this->pdo->query("SELECT COUNT(*) FROM {$qWdg} WHERE `id` = {$newId}");
        $destId = $newId;
        if ($targetChk !== false && (int) $targetChk->fetchColumn() !== 0) {
            $maxStmt = $this->pdo->query("SELECT COALESCE(MAX(`id`), 70) + 1 FROM {$qWdg}");
            $destId = $maxStmt !== false ? (int) $maxStmt->fetchColumn() : 0;
        }
        $moved = 0;
        if ($destId > 4) {
            $moved = $this->execAffected(
                "UPDATE {$qWdg} SET `id` = {$destId}, `allowed_modules` = NULL WHERE `id` = {$oldId}"
            );
            if ($qRel !== null) {
                $this->execAffected("UPDATE {$qRel} SET `widget_id` = {$destId} WHERE `widget_id` = {$oldId}");
            }
        }
        return $moved;
    }

    private function reconcileWorkTimeTypePicklist120(string $qPkv): int
    {
        $rows = [
            ['implementation', 'Implementation', 15, 'primary', 'bi bi-box-arrow-in-down', 'Implementation / Dev'],
            ['consultation', 'Consultation', 16, 'info', 'bi bi-chat-dots', 'IT Consultation'],
            ['analysis_audit', 'Analysis & Audit', 17, 'azure', 'bi bi-search', 'Analysis & Security Audit'],
            ['maintenance_sla', 'SLA Maintenance', 18, 'teal', 'bi bi-shield-check', 'SLA Maintenance'],
            ['emergency_24_7', 'Emergency 24/7', 25, 'danger', 'bi bi-lightning-charge', 'Emergency 24/7 Intervention'],
            ['training', 'Training', 28, 'purple', 'bi bi-mortarboard', 'Customer Training'],
        ];
        $stmt = $this->pdo->prepare(
            "UPDATE {$qPkv} SET `label` = :lbl, `sort_order` = :ord, `color` = :clr, `icon_class` = :ico "
            . 'WHERE `picklist_id` = 120 AND `value` = :val AND (`label` = :old_lbl OR `icon_class` != :ico_cmp)'
        );
        if ($stmt === false) {
            return 0;
        }
        $count = 0;
        foreach ($rows as [$val, $lbl, $ord, $clr, $ico, $oldLbl]) {
            $stmt->execute([
                ':lbl' => $lbl, ':ord' => $ord, ':clr' => $clr, ':ico' => $ico,
                ':val' => $val, ':old_lbl' => $oldLbl, ':ico_cmp' => $ico,
            ]);
            $count += $stmt->rowCount();
        }
        return $count;
    }

    private function execAffected(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('WorkloadDictionarySqlApplier SQL error: ' . $e->getMessage());

            return 0;
        }
    }
}
