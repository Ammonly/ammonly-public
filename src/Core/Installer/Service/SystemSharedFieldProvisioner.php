<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Idempotently provisions the canonical `is_shared` column and `UIType 5001` field metadata
 * across all CRUD entity modules in all registered tiers.
 */
final readonly class SystemSharedFieldProvisioner
{
    private const int BOOLEAN_TOGGLE_UITYPE = 5001;
    private const int SHARED_SORT_ORDER = 955;

    /**
     * @param array<string, array<string, bool>>|null $preloadedSchema Optional preloaded table => columns map.
     */
    public static function synchronize(PDO $pdo, ?array $preloadedSchema = null): int
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $schemaMap = $preloadedSchema ?? TierCatalogTableSyncHelper::loadTableColumnsMap($pdo, $driver);
        $provisioned = 0;

        foreach (TierRegistry::prefixes() as $prefix) {
            $provisioned += self::provisionForPrefix($pdo, $prefix, $driver, $schemaMap);
        }

        return $provisioned;
    }

    /**
     * Builds DDL clauses to add `is_shared` (and index) if missing, or align its default via instant metadata ALTER.
     *
     * @param array<string, bool> $existingCols
     * @return list<string>
     */
    public static function buildColumnAlterClauses(
        string $tableName, array $existingCols, int $defaultVal, string $driver, ?string $existingDefault = null
    ): array {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        if (isset($existingCols[SharedRecordPolicy::FIELD_KEY])) {
            $needsAlign = $driver !== 'sqlite' && $existingDefault !== null && (int) $existingDefault !== $defaultVal;
            return $needsAlign ? [sprintf('ALTER COLUMN `is_shared` SET DEFAULT %d', $defaultVal)] : [];
        }
        if ($driver === 'sqlite') {
            $tpl = 'ALTER TABLE "%s" ADD COLUMN is_shared INTEGER NOT NULL DEFAULT %d';
            return [sprintf($tpl, $safeTable, $defaultVal)];
        }
        $sanitizedIdx = substr(preg_replace('/\W/', '', $safeTable) ?: 'tbl', 0, 40);

        return [
            sprintf('ADD COLUMN `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT %d', $defaultVal),
            sprintf('ADD INDEX `idx_%s_shared` (`is_shared`)', $sanitizedIdx),
        ];
    }

    /**
     * Executes a single combined ALTER TABLE per CRUD/sibling table covering both `is_shared`
     * and ownership (`owner`, `co_owners`, `shared_with`) columns, updating `$schemaMap` in place.
     *
     * @param array<string, array<string, bool>> $schemaMap
     */
    public static function applyCombinedSystemColumns(PDO $pdo, array &$schemaMap, string $driver): void
    {
        if ($schemaMap === []) {
            return;
        }
        $visited = [];
        foreach (TierRegistry::prefixes() as $prefix) {
            $modulesTable = $prefix . 'core_module_records';
            if (!isset($schemaMap[$modulesTable])) {
                continue;
            }
            foreach (self::fetchCrudModules($pdo, $modulesTable) as $mod) {
                $tableName = trim((string) ($mod['table_name'] ?? ''));
                self::alterTableAndSiblings($pdo, $prefix, $tableName, $driver, $schemaMap, $visited);
            }
        }
    }

    /**
     * @param array<string, array<string, bool>> $schemaMap
     * @param array<string, bool>                $visited
     */
    private static function alterTableAndSiblings(
        PDO $pdo, string $prefix, string $tableName, string $driver, array &$schemaMap, array &$visited
    ): void {
        if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return;
        }
        $tblPrefix = TierRegistry::extractTablePrefix($tableName) ?? $prefix;
        $effectiveDefault = SharedRecordPolicy::resolveDefaultForTier($tblPrefix);
        self::alterTableWithCombinedColumns($pdo, $tableName, $effectiveDefault, $driver, $schemaMap, $visited);
        if ($prefix !== AppTier::panel()->prefix() || !str_starts_with($tableName, AppTier::panel()->prefix())) {
            return;
        }
        $baseSuffix = substr($tableName, 2);
        foreach (TierRegistry::workloadPrefixes() as $sibPfx) {
            self::alterTableWithCombinedColumns(
                $pdo, $sibPfx . $baseSuffix, SharedRecordPolicy::resolveDefaultForTier($sibPfx),
                $driver, $schemaMap, $visited
            );
        }
    }

    /**
     * @param array<string, array<string, bool>> $schemaMap
     * @param array<string, bool>                $visited
     */
    private static function alterTableWithCombinedColumns(
        PDO $pdo, string $tableName, int $sharedDefault, string $driver, array &$schemaMap, array &$visited
    ): void {
        if (isset($visited[$tableName]) || !isset($schemaMap[$tableName])) {
            return;
        }
        $visited[$tableName] = true;
        $existing = $schemaMap[$tableName];
        $curDef = TierCatalogTableSyncHelper::getColumnDefault($pdo, $tableName, SharedRecordPolicy::FIELD_KEY);
        $sharedClauses = self::buildColumnAlterClauses($tableName, $existing, $sharedDefault, $driver, $curDef);
        $ownerClauses = SystemOwnershipFieldProvisioner::buildColumnAlterClauses($tableName, $existing, $driver);
        $allClauses = [...$sharedClauses, ...$ownerClauses];
        if ($allClauses === [] || !self::applyAlterClauses($pdo, $tableName, $allClauses, $driver)) {
            return;
        }
        foreach ([SharedRecordPolicy::FIELD_KEY, 'owner', 'co_owners', 'shared_with', 'created_by'] as $col) {
            $schemaMap[$tableName][$col] = true;
        }
    }

    /** @param list<string> $clauses */
    private static function applyAlterClauses(PDO $pdo, string $tableName, array $clauses, string $driver): bool
    {
        if ($driver !== 'sqlite') {
            $quoted = SqlIdentifierValidator::quote($tableName);
            return self::execQuietly($pdo, sprintf('ALTER TABLE %s %s', $quoted, implode(', ', $clauses)));
        }
        $allOk = true;
        foreach ($clauses as $ddl) {
            if (!self::execQuietly($pdo, $ddl)) {
                $allOk = false;
            }
        }

        return $allOk;
    }

    /**
     * @param array<string, array<string, bool>> $schemaMap
     */
    private static function provisionForPrefix(PDO $pdo, string $prefix, string $driver, array &$schemaMap): int
    {
        $modulesTable = $prefix . 'core_module_records';
        $fieldsTable = $prefix . 'core_field_records';
        $sectionsTable = $prefix . 'core_section_records';

        if (!isset($schemaMap[$modulesTable]) || !isset($schemaMap[$fieldsTable])) {
            return 0;
        }

        $defaultVal = SharedRecordPolicy::resolveDefaultForTier($prefix);
        $modules = self::fetchCrudModules($pdo, $modulesTable);
        $existingModules = self::preloadModulesWithSharedField($pdo, $fieldsTable);
        $sectionMap = isset($schemaMap[$sectionsTable]) ? self::preloadSystemSections($pdo, $sectionsTable) : [];

        foreach ($modules as $mod) {
            $tableName = trim((string) ($mod['table_name'] ?? ''));
            if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName) || !isset($schemaMap[$tableName])) {
                continue;
            }
            self::ensurePhysicalColumn($pdo, $tableName, $defaultVal, $driver, $schemaMap);
            self::ensureSiblingTierColumns($pdo, $prefix, $tableName, $driver, $schemaMap);
        }

        $pending = self::collectPendingSharedFields($modules, $schemaMap, $existingModules);
        $inserted = self::insertMissingSharedFields($pdo, $fieldsTable, $pending, $sectionMap, $defaultVal);
        $qFields = SqlIdentifierValidator::quote($fieldsTable);
        TierCatalogTableSyncHelper::execSafe(
            $pdo,
            "UPDATE {$qFields} SET `default_value` = '{$defaultVal}' "
            . "WHERE `field_key` = 'is_shared' AND (`default_value` IS NULL OR `default_value` != '{$defaultVal}')"
        );
        if (isset($schemaMap[$fieldsTable]['is_shared'])) {
            TierCatalogTableSyncHelper::execSafe($pdo, "UPDATE {$qFields} SET `is_shared` = 0 WHERE `is_shared` != 0");
        }

        return $inserted;
    }

    /**
     * @param list<array<string, mixed>>         $modules
     * @param array<string, array<string, bool>> $schemaMap
     * @param array<int, bool>                   $existingModules
     * @return list<array{0: int, 1: string}>
     */
    private static function collectPendingSharedFields(
        array $modules, array $schemaMap, array $existingModules
    ): array {
        $pending = [];
        foreach ($modules as $mod) {
            $tableName = trim((string) ($mod['table_name'] ?? ''));
            $moduleId = (int) ($mod['id'] ?? 0);
            if (
                $moduleId <= 0 || $tableName === '' || !SqlIdentifierValidator::isValid($tableName)
                || !isset($schemaMap[$tableName]) || isset($existingModules[$moduleId])
            ) {
                continue;
            }
            $existingModules[$moduleId] = true;
            $pending[] = [$moduleId, trim((string) ($mod['table_alias'] ?? ''))];
        }

        return $pending;
    }

    /**
     * @param list<array{0: int, 1: string}> $pending
     * @param array<int, int>                $sectionMap
     */
    private static function insertMissingSharedFields(
        PDO $pdo, string $fieldsTable, array $pending, array $sectionMap, int $defaultVal
    ): int {
        if ($pending === []) {
            return 0;
        }
        $quotedFields = SqlIdentifierValidator::quote($fieldsTable);
        $startedTx = false;
        $count = 0;
        try {
            $startedTx = !$pdo->inTransaction() && $pdo->beginTransaction();
            $ins = $pdo->prepare(
                "INSERT INTO {$quotedFields} ("
                . '`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`, '
                . '`is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`, `is_readonly`, '
                . '`sort_order`, `default_value`, `special_access`, `created_by`, `owner`'
                . ') VALUES ('
                . ':mid, :sec, :fkey, :expr, :lbl, :ui, 1, 1, 0, 0, 1, 0, :sort, :def, 1, 1, 1)'
            );
            if ($ins instanceof PDOStatement) {
                foreach ($pending as [$moduleId, $alias]) {
                    $colExpr = ($alias !== '' && SqlIdentifierValidator::isValid($alias))
                        ? "{$alias}.is_shared"
                        : SharedRecordPolicy::FIELD_KEY;
                    $ins->execute([
                        ':mid'  => $moduleId, ':sec'  => $sectionMap[$moduleId] ?? null,
                        ':fkey' => SharedRecordPolicy::FIELD_KEY, ':expr' => $colExpr,
                        ':lbl'  => 'Shared', ':ui'   => self::BOOLEAN_TOGGLE_UITYPE,
                        ':sort' => self::SHARED_SORT_ORDER, ':def'  => (string) $defaultVal,
                    ]);
                    $count++;
                }
            }
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (PDOException $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[SystemSharedFieldProvisioner] Metadata notice: ' . $e->getMessage());
        }

        return $count;
    }

    /** @return list<array<string, mixed>> */
    public static function fetchCrudModules(PDO $pdo, string $modulesTable): array
    {
        $quotedTable = SqlIdentifierValidator::quote($modulesTable);
        try {
            $stmt = $pdo->query(
                "SELECT `id`, `name`, `table_name`, `table_alias` FROM {$quotedTable} WHERE `type` = 'crud'"
            );
            return $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException) {
            try {
                $stmt = $pdo->query("SELECT `id`, `name`, `table_name` FROM {$quotedTable} WHERE `type` = 'crud'");
                return $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            } catch (PDOException $e) {
                error_log('[SystemSharedFieldProvisioner] Module lookup skipped: ' . $e->getMessage());
                return [];
            }
        }
    }

    /** @return array<int, bool> */
    private static function preloadModulesWithSharedField(PDO $pdo, string $fieldsTable): array
    {
        $quotedTable = SqlIdentifierValidator::quote($fieldsTable);
        try {
            $stmt = $pdo->prepare("SELECT `module_id` FROM {$quotedTable} WHERE `field_key` = :fkey");
            if (!$stmt instanceof PDOStatement || !$stmt->execute([':fkey' => SharedRecordPolicy::FIELD_KEY])) {
                return [];
            }
            $ids = [];
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $mid) {
                $ids[(int) $mid] = true;
            }
            return $ids;
        } catch (PDOException $e) {
            error_log('[SystemSharedFieldProvisioner] Field preload skipped: ' . $e->getMessage());
            return [];
        }
    }

    /** @return array<int, int> */
    public static function preloadSystemSections(PDO $pdo, string $sectionsTable): array
    {
        $quotedTable = SqlIdentifierValidator::quote($sectionsTable);
        try {
            $stmt = $pdo->query(
                "SELECT `module_id`, `id` FROM {$quotedTable} "
                . "ORDER BY `module_id` ASC, CASE WHEN `name` = 'system' THEN 0 ELSE 1 END, `sort_order` DESC"
            );
            if (!$stmt instanceof PDOStatement) {
                return [];
            }
            $map = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $mid = (int) ($row['module_id'] ?? 0);
                $sid = (int) ($row['id'] ?? 0);
                if ($mid > 0 && $sid > 0 && !isset($map[$mid])) {
                    $map[$mid] = $sid;
                }
            }
            return $map;
        } catch (PDOException $e) {
            error_log('[SystemSharedFieldProvisioner] Section preload skipped: ' . $e->getMessage());
            return [];
        }
    }

    /** @param array<string, array<string, bool>> $schemaMap */
    private static function ensureSiblingTierColumns(
        PDO $pdo, string $prefix, string $tableName, string $driver, array &$schemaMap
    ): void {
        if ($prefix !== AppTier::panel()->prefix() || !str_starts_with($tableName, AppTier::panel()->prefix())) {
            return;
        }
        $baseSuffix = substr($tableName, 2);
        foreach (TierRegistry::workloadPrefixes() as $siblingPfx) {
            $siblingTable = $siblingPfx . $baseSuffix;
            if (isset($schemaMap[$siblingTable])) {
                $def = SharedRecordPolicy::resolveDefaultForTier($siblingPfx);
                self::ensurePhysicalColumn($pdo, $siblingTable, $def, $driver, $schemaMap);
            }
        }
    }

    /** @param array<string, array<string, bool>> $schemaMap */
    private static function ensurePhysicalColumn(
        PDO $pdo, string $tableName, int $defaultVal, string $driver, array &$schemaMap
    ): void {
        $clauses = self::buildColumnAlterClauses($tableName, $schemaMap[$tableName] ?? [], $defaultVal, $driver);
        if ($clauses === []) {
            return;
        }
        $quoted = SqlIdentifierValidator::quote($tableName);
        $ddl = $driver === 'sqlite' ? $clauses[0] : sprintf('ALTER TABLE %s %s', $quoted, implode(', ', $clauses));
        if (self::execQuietly($pdo, $ddl)) {
            $schemaMap[$tableName][SharedRecordPolicy::FIELD_KEY] = true;
        }
    }

    private static function execQuietly(PDO $pdo, string $ddl): bool
    {
        try {
            $pdo->exec($ddl);
            return true;
        } catch (PDOException $e) {
            error_log('[SystemSharedFieldProvisioner] DDL notice: ' . $e->getMessage());
            return false;
        }
    }
}
