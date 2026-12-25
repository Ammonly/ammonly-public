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
        $syncPicklistOwner = $hasOnDup && str_ends_with($table, 'core_picklist_records')
            && preg_match('/`?module_id`?\s*=\s*VALUES\s*\(\s*`?module_id`?\s*\)/i', $trimmed) === 1;
        if ($preserveUpsert) {
            $finalSql = $trimmed;
        } elseif ($syncPicklistOwner) {
            $body = (string) preg_replace('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+.*$/is', '', $trimmed);
            $sql = (string) preg_replace('/^INSERT\s+(?:IGNORE\s+)?INTO\s+/i', 'INSERT INTO ', $body);
            $finalSql = $sql . ' ON DUPLICATE KEY UPDATE `module_id` = VALUES(`module_id`)';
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
