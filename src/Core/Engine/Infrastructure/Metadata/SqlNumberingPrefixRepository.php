<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Metadata;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;

/**
 * Resolves module autonumber prefixes, routes, and sequential codes from `#34 system_prefixes`
 * (`{prefix}core_prefix_records` joined with `{prefix}core_module_records`), degrading cleanly
 * to `config/engine/prefixes.php` via `NumberingPrefixCatalogHelper`.
 */
final class SqlNumberingPrefixRepository implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 128;
    private const string SUFFIX_PREFIX_TABLE = 'core_prefix_records';
    private const string SUFFIX_MODULE_TABLE = 'core_module_records';
    private const string SQL_AND_IS_ACTIVE = ' AND `is_active` = 1';

    /** @var array<string, array<string, mixed>> */
    private static array $metadataCache = [];

    public static function resetMemoryState(): void
    {
        NumberingPrefixCatalogHelper::resetCache();
        self::$metadataCache = [];
    }

    /** @return array<string, mixed> */
    public static function findModulePrefixMetadata(string $moduleName, ?PDO $pdo = null, ?string $prefix = null): array
    {
        $clean = strtolower(trim($moduleName));
        $pfx = NumberingPrefixCatalogHelper::normalizePrefix($prefix);
        $defaults = self::loadBootstrapDefaults()[$clean] ?? NumberingPrefixCatalogHelper::buildFallbackEntry($clean);
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return NumberingPrefixCatalogHelper::enrichWithResolvedTierModuleId($defaults, $pfx, $clean);
        }
        $cacheKey = spl_object_id($pdo) . ':' . $pfx . ':' . $clean;
        $cached = BoundedLruMap::get(self::$metadataCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $resolved = self::queryJoinedModulePrefix($pdo, $pfx, $clean, $defaults);
        BoundedLruMap::put(self::$metadataCache, $cacheKey, $resolved, self::MAX_CACHE_ENTRIES, self::class);

        return $resolved;
    }

    /**
     * @param list<string> $customFallbacks
     * @return list<string>
     */
    public static function findActivePrefixesForModule(
        string $moduleName, ?PDO $pdo = null, ?string $prefix = null, array $customFallbacks = []
    ): array {
        $clean = strtolower(trim($moduleName));
        $pfx = NumberingPrefixCatalogHelper::normalizePrefix($prefix);
        $moduleId = self::resolveModuleId($clean, $pdo, $pfx, false);
        if ($moduleId !== null && $pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo)) {
            $dbPrefixes = NumberingPrefixCatalogHelper::queryActivePrefixStrings($pdo, $pfx, $moduleId);
            if ($dbPrefixes !== []) {
                $aliases = NumberingPrefixCatalogHelper::collectLegacyAliases($clean);

                return array_values(array_unique([...$dbPrefixes, ...$aliases]));
            }
        }

        return $customFallbacks !== []
            ? $customFallbacks
            : NumberingPrefixCatalogHelper::collectDefaultPrefixes($clean);
    }

    /**
     * @param list<string> $customFallbacks
     * @return list<string>
     */
    public static function findConfiguredPrefixesByModuleId(
        int $moduleId, ?PDO $pdo = null, ?string $prefix = null, array $customFallbacks = []
    ): array {
        $pfx = NumberingPrefixCatalogHelper::normalizePrefix($prefix);
        if ($moduleId > 0 && $pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo)) {
            $dbPrefixes = NumberingPrefixCatalogHelper::queryActivePrefixStrings($pdo, $pfx, $moduleId);
            if ($dbPrefixes !== []) {
                return $dbPrefixes;
            }
        }

        return $customFallbacks;
    }

    public static function resolveModuleId(
        string $moduleName, ?PDO $pdo = null, ?string $prefix = null, bool $useBootstrapFallback = true
    ): ?int {
        $clean = strtolower(trim($moduleName));
        $pfx = NumberingPrefixCatalogHelper::normalizePrefix($prefix);
        if ($pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo)) {
            $modRow = self::fetchModuleRow($pdo, $pfx, $clean);
            if ($modRow !== null && (int) ($modRow['id'] ?? 0) > 0) {
                return (int) $modRow['id'];
            }
        }
        if (!$useBootstrapFallback) {
            return null;
        }
        $defaults = self::loadBootstrapDefaults()[$clean] ?? null;
        $enriched = is_array($defaults)
            ? NumberingPrefixCatalogHelper::enrichWithResolvedTierModuleId($defaults, $pfx, $clean)
            : [];
        $id = (int) ($enriched['module_id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    /** @return list<array<string, mixed>> */
    public static function listAllActiveModulePrefixes(?PDO $pdo = null, ?string $prefix = null): array
    {
        $pfx = NumberingPrefixCatalogHelper::normalizePrefix($prefix);
        $dbModules = ($pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo))
            ? NumberingPrefixCatalogHelper::queryActivePrefixModuleNames($pdo, $pfx)
            : [];
        $moduleNames = array_values(array_unique([...$dbModules, ...array_keys(self::loadBootstrapDefaults())]));
        $result = [];
        foreach ($moduleNames as $modName) {
            $cleanName = (string) $modName;
            $meta = self::findModulePrefixMetadata($cleanName, $pdo, $pfx);
            $meta['name'] = $cleanName;
            $meta['prefixes'] = self::findActivePrefixesForModule($cleanName, $pdo, $pfx);
            $result[] = $meta;
        }

        return $result;
    }

    public static function formatSampleNumber(string $moduleName, ?PDO $pdo = null, ?string $prefix = null): string
    {
        $m = self::findModulePrefixMetadata($moduleName, $pdo, $prefix);

        return NumberingPrefixCatalogHelper::formatCode(
            (string) ($m['prefix'] ?? 'REC'),
            (string) ($m['pattern'] ?? NumberingPrefixCatalogHelper::DEFAULT_PATTERN),
            (int) ($m['leading_zeros'] ?? 5),
            1,
            (string) ($m['postfix'] ?? '')
        );
    }

    /**
     * Atomically locks, increments, and reads the next sequence value for the active tier prefix.
     *
     * @return array{prefix: string, leading_zeros: int, pattern: string, current_number: int, postfix?: string}|null
     */
    public static function claimNextSequenceForModule(string $moduleName, PDO $pdo, ?string $prefix = null): ?array
    {
        if (!SqlModuleCatalogReader::isRealDriver($pdo)) {
            return null;
        }
        $pfx = NumberingPrefixCatalogHelper::normalizePrefix($prefix);
        $moduleId = self::resolveModuleId($moduleName, $pdo, $pfx, true);
        $table = $pfx . self::SUFFIX_PREFIX_TABLE;
        $cols = $moduleId !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table)) : [];
        if (
            $moduleId === null
            || !in_array('id', $cols, true)
            || !in_array('module_id', $cols, true)
            || !in_array('prefix', $cols, true)
        ) {
            return null;
        }

        return self::claimSequenceRowInTransaction($pdo, $table, $cols, $moduleId);
    }

    /**
     * @param list<string> $cols
     * @return array{prefix: string, leading_zeros: int, pattern: string, current_number: int, postfix?: string}|null
     */
    private static function claimSequenceRowInTransaction(PDO $pdo, string $table, array $cols, int $moduleId): ?array
    {
        $isSqlite = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $row = self::fetchPrefixTableRow($pdo, $table, $cols, $moduleId, !$isSqlite);
            $result = null;
            if ($row !== null) {
                $nextNumber = self::incrementAndReadPrefixRow($pdo, $table, (int) $row['id']);
                $result = [
                    'prefix'         => (string) ($row['prefix'] ?? ''),
                    'postfix'        => (string) ($row['postfix'] ?? ''),
                    'leading_zeros'  => (int) ($row['leading_zeros'] ?? 5),
                    'pattern'        => (string) ($row['pattern'] ?? ''),
                    'current_number' => $nextNumber,
                ];
            }
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return $result;
        } catch (\Exception $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function allocateNextNumberForModule(
        string $moduleName, ?PDO $pdo = null, ?string $prefix = null, ?string $fallbackTableName = null
    ): string {
        $pfx = NumberingPrefixCatalogHelper::normalizePrefix($prefix);
        if ($pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo)) {
            $claimed = self::claimNextSequenceForModule($moduleName, $pdo, $pfx);
            if ($claimed !== null) {
                return self::formatSequenceFromRow($claimed);
            }
        }
        $m = self::findModulePrefixMetadata($moduleName, $pdo, $pfx);

        return NumberingPrefixCatalogHelper::formatCode(
            (string) ($m['prefix'] ?? 'REC'),
            (string) ($m['pattern'] ?? NumberingPrefixCatalogHelper::DEFAULT_PATTERN),
            (int) ($m['leading_zeros'] ?? 5),
            self::resolveNextFallbackId($pdo, $fallbackTableName),
            (string) ($m['postfix'] ?? '')
        );
    }

    /** @param array{prefix: string, leading_zeros: int, pattern: string, current_number: int} $seqData */
    public static function formatSequenceFromRow(array $seqData): string
    {
        return NumberingPrefixCatalogHelper::formatSequenceFromRow($seqData);
    }

    public static function resolveFallbackOwnerId(?PDO $pdo = null, ?string $prefix = null, int $preferredId = 0): int
    {
        if ($preferredId > 0 || $pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return max(0, $preferredId);
        }
        $pfx = NumberingPrefixCatalogHelper::normalizePrefix($prefix);
        $userTable = $pfx . 'mod_users_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $userTable);
        if (!isset($cols['id'])) {
            return 0;
        }
        $quotedTable = SqlIdentifierValidator::quote($userTable);
        $where = isset($cols['special_access']) ? 'WHERE `special_access` = 1' : '';
        $stmt = $pdo->query("SELECT MIN(`id`) FROM {$quotedTable} {$where}");
        $id = $stmt !== false ? (int) $stmt->fetchColumn() : 0;

        return max(0, $id);
    }

    /** @return array<string, array<string, mixed>> */
    public static function loadBootstrapDefaults(): array
    {
        return NumberingPrefixCatalogHelper::loadBootstrapDefaults();
    }

    /**
     * @param array<string, mixed> $defaults
     * @return array<string, mixed>
     */
    private static function queryJoinedModulePrefix(PDO $pdo, string $pfx, string $name, array $defaults): array
    {
        $res = NumberingPrefixCatalogHelper::enrichWithResolvedTierModuleId($defaults, $pfx, $name);
        $modRow = self::fetchModuleRow($pdo, $pfx, $name);
        if ($modRow !== null) {
            $res['module_id'] = (int) ($modRow['id'] ?? $res['module_id']);
            if (!empty($modRow['route_url'])) {
                $res['route_url'] = rtrim((string) $modRow['route_url'], '/');
            }
            $res['table_name'] = !empty($modRow['table_name']) ? (string) $modRow['table_name'] : $res['table_name'];
            $res['label'] = !empty($modRow['label']) ? (string) $modRow['label'] : $res['label'];
        }
        $mid = (int) $res['module_id'];
        $found = $mid > 0 ? self::findFirstPrefixTableRow($pdo, $pfx, $mid) : null;
        if ($found !== null) {
            $row = $found[1];
            $res['prefix'] = (string) ($row['prefix'] ?? $res['prefix']);
            $res['postfix'] = (string) ($row['postfix'] ?? '');
            $res['pattern'] = !empty($row['pattern']) ? (string) $row['pattern'] : (string) $res['pattern'];
            $res['leading_zeros'] = (int) ($row['leading_zeros'] ?? $res['leading_zeros']);
        }

        return $res;
    }

    /** @return array<string, mixed>|null */
    private static function fetchModuleRow(PDO $pdo, string $pfx, string $moduleName): ?array
    {
        $safePfx = NumberingPrefixCatalogHelper::assertValidPrefix($pfx);
        $tier = NumberingPrefixCatalogHelper::tierFromPrefix($safePfx);
        $t = $safePfx . self::SUFFIX_MODULE_TABLE;
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $t));
        if (!in_array('id', $cols, true) || !in_array('name', $cols, true)) {
            return null;
        }
        $wanted = array_values(array_intersect(
            ['id', 'name', 'label', 'route_url', 'table_name', 'tier', 'is_active'],
            $cols
        ));
        $sel = implode(', ', array_map(SqlIdentifierValidator::quote(...), $wanted));
        $quotedTable = SqlIdentifierValidator::quote($t);
        $activeCond = in_array('is_active', $cols, true) ? self::SQL_AND_IS_ACTIVE : '';
        $hasTier = in_array('tier', $cols, true);
        $orderSql = $hasTier
            ? 'ORDER BY CASE WHEN `tier` = :tier THEN 0 ELSE 1 END, `id` ASC'
            : 'ORDER BY `id` ASC';
        $sql = "SELECT {$sel} FROM {$quotedTable} WHERE `name` = :name{$activeCond} {$orderSql} LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($hasTier ? [':name' => $moduleName, ':tier' => $tier] : [':name' => $moduleName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array{0: string, 1: array<string, mixed>}|null */
    private static function findFirstPrefixTableRow(PDO $pdo, string $pfx, int $moduleId): ?array
    {
        $safePfx = NumberingPrefixCatalogHelper::assertValidPrefix($pfx);
        $table = $safePfx . self::SUFFIX_PREFIX_TABLE;
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table));
        if (!in_array('module_id', $cols, true) || !in_array('prefix', $cols, true)) {
            return null;
        }
        $row = self::fetchPrefixTableRow($pdo, $table, $cols, $moduleId, false);

        return $row !== null ? [$table, $row] : null;
    }

    /**
     * @param list<string> $cols
     * @return array<string, mixed>|null
     */
    private static function fetchPrefixTableRow(
        PDO $pdo,
        string $table,
        array $cols,
        int $moduleId,
        bool $forUpdate
    ): ?array {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $colSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $activeCond = (in_array('is_active', $cols, true) ? self::SQL_AND_IS_ACTIVE : '')
            . (in_array('special_access', $cols, true) ? ' AND `special_access` = 1' : '');
        $lockSql = $forUpdate ? ' FOR UPDATE' : '';
        $sql = "SELECT {$colSql} FROM {$quotedTable} "
            . "WHERE `module_id` = :mid{$activeCond} ORDER BY `id` ASC LIMIT 1{$lockSql}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':mid' => $moduleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private static function incrementAndReadPrefixRow(PDO $pdo, string $table, int $pfxId): int
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $pdo->prepare("UPDATE {$quotedTable} SET `current_number` = `current_number` + 1 WHERE `id` = :id")
            ->execute([':id' => $pfxId]);
        $numStmt = $pdo->prepare("SELECT `current_number` FROM {$quotedTable} WHERE `id` = :id");
        $numStmt->execute([':id' => $pfxId]);

        return (int) ($numStmt->fetchColumn() ?: 1);
    }

    private static function resolveNextFallbackId(?PDO $pdo, ?string $tableName): int
    {
        $isValid = $pdo !== null && $tableName !== null
            && SqlIdentifierValidator::isValid($tableName) && SqlModuleCatalogReader::isRealDriver($pdo);
        $cols = $isValid ? SqlTableSchemaHelper::getTableColumns($pdo, (string) $tableName) : [];
        if (!isset($cols['id'])) {
            return 1;
        }
        $quotedTable = SqlIdentifierValidator::quote((string) $tableName);
        $isMysqlTx = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql'
            && $pdo->inTransaction();
        $lockSuffix = $isMysqlTx ? ' FOR UPDATE' : '';
        $stmt = $pdo->query("SELECT COALESCE(MAX(`id`), 0) + 1 FROM {$quotedTable}{$lockSuffix}");

        return max(1, $stmt !== false ? (int) $stmt->fetchColumn() : 1);
    }
}
