<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\ModuleBuilder\Application\Service\PhysicalTableDdlBuilder;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOStatement;

/**
 * Resolves and optionally ensures dedicated per-module companion tables (`_relations`, `_favorites`, `_shared`,
 * `_reads`) strictly within the active tier prefix with zero cross-tier fallback.
 */
final class RecordCompanionTableResolver implements ResettableCacheInterface
{
    /** @var array<int, array<string, string>> */
    private static array $moduleTableByIdCache = [];
    /** @var array<int, array<string, string>> */
    private static array $moduleTableByNameCache = [];
    /** @var array<int, array<string, int>> */
    private static array $moduleIdByNameCache = [];
    /** @var array<int, array<string, string>> */
    private static array $moduleNameByIdCache = [];

    public static function clearCache(): void
    {
        self::$moduleTableByIdCache = [];
        self::$moduleTableByNameCache = [];
        self::$moduleIdByNameCache = [];
        self::$moduleNameByIdCache = [];
        SqlTableSchemaHelper::resetCache();
    }

    public static function resetMemoryState(): void { self::clearCache(); }

    /**
     * Resolves a module's primary physical records table strictly within `$prefix`.
     */
    public static function resolveModuleRecordsTable(
        PDO $pdo,
        string $prefix,
        ?int $moduleId = null,
        ?string $moduleName = null,
        ?string $explicitRecordsTable = null,
    ): ?string {
        if (!TierRegistry::isValidPrefix($prefix)) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix "%s".', $prefix));
        }

        if (self::isValidScopedExplicitTable($explicitRecordsTable, $prefix)) {
            return $explicitRecordsTable;
        }

        self::preloadTierModulesIfAvailable($pdo, $prefix);
        $pdoId = spl_object_id($pdo);
        $cleanName = self::normalizeModuleSlug($moduleName);
        $cached = ($moduleId !== null && $moduleId > 0)
            ? (self::$moduleTableByIdCache[$pdoId]["{$prefix}{$moduleId}"] ?? null)
            : null;
        if ($cached === null && $cleanName !== '') {
            $cached = self::$moduleTableByNameCache[$pdoId]["{$prefix}{$cleanName}"] ?? null;
        }

        return $cached ?? self::probeCandidateRecordsTable($pdo, $prefix, $cleanName);
    }

    private static function isValidScopedExplicitTable(?string $table, string $prefix): bool
    {
        return $table !== null
            && $table !== ''
            && SqlIdentifierValidator::isValid($table)
            && TierRegistry::extractTablePrefix(strtolower($table)) === $prefix;
    }

    private static function probeCandidateRecordsTable(PDO $pdo, string $prefix, string $cleanName): ?string
    {
        if ($cleanName === '' || !SqlIdentifierValidator::isValid($cleanName)) {
            return null;
        }
        foreach (["{$prefix}mod_{$cleanName}_records", "{$prefix}core_{$cleanName}_records"] as $candidate) {
            if (
                SqlTableSchemaHelper::tableExists($pdo, $candidate)
                || SqlTableSchemaHelper::tableExists($pdo, $candidate . '_relations')
                || SqlTableSchemaHelper::tableExists($pdo, $candidate . '_favorites')
                || SqlTableSchemaHelper::tableExists($pdo, $candidate . '_reads')
                || SqlTableSchemaHelper::tableExists($pdo, $candidate . '_shared')
            ) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Resolves dedicated `{records_table}_relations` table (zero global fallback).
     */
    public static function resolveRelationsTable(
        PDO $pdo,
        string $prefix,
        int $moduleId,
        ?string $moduleName = null,
        ?string $recordsTable = null,
        bool $autoCreateIfBaseExists = false,
    ): ?string {
        $resolved = null;
        $base = self::resolveModuleRecordsTable($pdo, $prefix, $moduleId, $moduleName, $recordsTable);
        if ($base !== null) {
            $dedicated = $base . '_relations';
            if (SqlIdentifierValidator::isValid($dedicated) && SqlTableSchemaHelper::tableExists($pdo, $dedicated)) {
                $resolved = $dedicated;
            } elseif (
                $autoCreateIfBaseExists
                && strlen($base) <= PhysicalTableDdlBuilder::MAX_BASE_TABLE_NAME_LENGTH
                && SqlTableSchemaHelper::tableExists($pdo, $base)
            ) {
                $resolved = self::ensureCompanionDdl(
                    $pdo,
                    $dedicated,
                    static fn(bool $sq, string $pk): string => (new PhysicalTableDdlBuilder())
                        ->buildCreateRelationsTableDdl($base, $sq, $pk),
                    $base
                );
            }
        }
        if ($resolved === null && $moduleId > 0) {
            $synthetic = "{$prefix}mod_m{$moduleId}_records_relations";
            $resolved = SqlTableSchemaHelper::tableExists($pdo, $synthetic) ? $synthetic : null;
        }

        return $resolved;
    }

    /** @return array{table: string|null, isDedicated: bool} */
    public static function resolveFavoritesTarget(
        PDO $pdo, string $prefix, string $moduleName, ?string $recordsTable = null, bool $autoCreateIfBaseExists = false
    ): array {
        $base = self::resolveModuleRecordsTable($pdo, $prefix, null, $moduleName, $recordsTable);

        return self::resolveOptionalCompanionWithFallback(
            $pdo, $prefix, $base, '_favorites', 'core_record_favorites', $autoCreateIfBaseExists,
            static fn(bool $sq, string $pk, string $tbl): string => (new PhysicalTableDdlBuilder())
                ->buildCreateFavoritesTableDdl($tbl, $sq, $pk)
        );
    }

    /** @return array{table: string|null, isDedicated: bool} */
    public static function resolveReadsTarget(
        PDO $pdo, string $prefix, string $moduleName, ?string $recordsTable = null, bool $autoCreateIfBaseExists = false
    ): array {
        $base = self::resolveModuleRecordsTable($pdo, $prefix, null, $moduleName, $recordsTable);

        return self::resolveOptionalCompanionWithFallback(
            $pdo, $prefix, $base, '_reads', 'core_record_reads', $autoCreateIfBaseExists,
            static fn(bool $sq, string $pk, string $tbl): string => (new PhysicalTableDdlBuilder())
                ->buildCreateReadsTableDdl($tbl, $sq, $pk)
        );
    }

    /** @return array{table: string|null, isDedicated: bool} */
    public static function resolveSharedEmailsTarget(
        PDO $pdo, string $prefix, string $moduleName, ?string $recordsTable = null, bool $autoCreateIfBaseExists = false
    ): array {
        if (!TierRegistry::isValidPrefix($prefix)) {
            return ['table' => null, 'isDedicated' => false];
        }
        $base = self::resolveModuleRecordsTable($pdo, $prefix, null, $moduleName, $recordsTable);

        return self::resolveOptionalCompanionWithFallback(
            $pdo, $prefix, $base, '_shared', 'core_record_shared_emails', $autoCreateIfBaseExists,
            static fn(bool $sq, string $pk, string $tbl): string => (new PhysicalTableDdlBuilder())
                ->buildCreateSharedEmailsTableDdl($tbl, $sq, $pk)
        );
    }

    /**
     * @param callable(bool, string, string): string $ddlBuilder
     * @return array{table: string|null, isDedicated: bool}
     */
    private static function resolveOptionalCompanionWithFallback(
        PDO $pdo,
        string $prefix,
        ?string $base,
        string $suffix,
        string $fallbackSuffix,
        bool $autoCreateIfBaseExists,
        callable $ddlBuilder,
    ): array {
        if ($base !== null) {
            $dedicated = $base . $suffix;
            if (SqlIdentifierValidator::isValid($dedicated) && SqlTableSchemaHelper::tableExists($pdo, $dedicated)) {
                return ['table' => $dedicated, 'isDedicated' => true];
            }
            if (
                $autoCreateIfBaseExists
                && strlen($base) <= PhysicalTableDdlBuilder::MAX_BASE_TABLE_NAME_LENGTH
                && SqlTableSchemaHelper::tableExists($pdo, $base)
            ) {
                $created = self::ensureCompanionDdl(
                    $pdo,
                    $dedicated,
                    static fn(bool $sq, string $pk): string => $ddlBuilder($sq, $pk, $base),
                    $base
                );
                if ($created !== null) {
                    return ['table' => $created, 'isDedicated' => true];
                }
            }
        }
        $legacy = $prefix . $fallbackSuffix;

        return ['table' => SqlTableSchemaHelper::tableExists($pdo, $legacy) ? $legacy : null, 'isDedicated' => false];
    }

    private static function normalizeModuleSlug(?string $moduleName): string
    {
        $raw = strtolower(trim((string) $moduleName));
        if ($raw === '') {
            return '';
        }

        return str_contains($raw, '.') ? explode('.', $raw, 2)[1] : $raw;
    }

    private static function preloadTierModulesIfAvailable(PDO $pdo, string $prefix): void
    {
        $pdoId = spl_object_id($pdo);
        $sentinel = "{$prefix}__loaded";
        if (isset(self::$moduleTableByNameCache[$pdoId][$sentinel])) {
            return;
        }
        self::$moduleTableByNameCache[$pdoId][$sentinel] = '1';
        RuntimeMemoryRegistry::register(self::class);

        $modTable = $prefix . 'core_module_records';
        if (!SqlTableSchemaHelper::tableExists($pdo, $modTable)) {
            return;
        }

        try {
            $quoted = SqlIdentifierValidator::quote($modTable);
            $stmt = $pdo->query("SELECT `id`, `name`, `table_name` FROM {$quoted}");
            if (!$stmt instanceof PDOStatement) {
                return;
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                self::cachePreloadedModuleRow($pdoId, $prefix, $row);
            }
        } catch (Exception $e) {
            error_log('[RecordCompanionTableResolver] Module preload skipped: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $row */
    private static function cachePreloadedModuleRow(int $pdoId, string $prefix, array $row): void
    {
        $id = (int) ($row['id'] ?? 0);
        $name = strtolower(trim((string) ($row['name'] ?? '')));
        $tbl = trim((string) ($row['table_name'] ?? ''));
        if ($tbl === '' || !SqlIdentifierValidator::isValid($tbl)) {
            return;
        }
        $tierTbl = TierRegistry::extractTablePrefix(strtolower($tbl)) !== null
            ? TierRegistry::replaceTablePrefix($tbl, $prefix) : $tbl;
        if ($id > 0) {
            self::$moduleTableByIdCache[$pdoId]["{$prefix}{$id}"] = $tierTbl;
            if ($name !== '') {
                self::$moduleNameByIdCache[$pdoId]["{$prefix}{$id}"] = $name;
                self::$moduleIdByNameCache[$pdoId]["{$prefix}{$name}"] = $id;
            }
        }
        if ($name !== '') {
            self::$moduleTableByNameCache[$pdoId]["{$prefix}{$name}"] = $tierTbl;
        }
    }

    /**
     * @param callable(bool, string): string $ddlFactory
     */
    private static function ensureCompanionDdl(
        PDO $pdo,
        string $companionTable,
        callable $ddlFactory,
        string $baseTable,
    ): ?string {
        $isSqlite = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        if (!SqlIdentifierValidator::isValid($companionTable) || (!$isSqlite && $pdo->inTransaction())) {
            return null;
        }

        try {
            $pkType = $isSqlite ? 'INT UNSIGNED' : self::detectMysqlPkType($pdo, $baseTable);
            $pdo->exec($ddlFactory($isSqlite, $pkType));
            SqlTableSchemaHelper::resetCache();

            return SqlTableSchemaHelper::tableExists($pdo, $companionTable) ? $companionTable : null;
        } catch (Exception $e) {
            error_log('[RecordCompanionTableResolver] Companion DDL notice: ' . $e->getMessage());

            return null;
        }
    }

    public static function resolveModuleIdByName(PDO $pdo, string $prefix, string $moduleName): ?int
    {
        if (!TierRegistry::isValidPrefix($prefix)) {
            return null;
        }
        self::preloadTierModulesIfAvailable($pdo, $prefix);
        $clean = self::normalizeModuleSlug($moduleName);

        return $clean !== '' ? (self::$moduleIdByNameCache[spl_object_id($pdo)]["{$prefix}{$clean}"] ?? null) : null;
    }

    public static function resolveModuleNameById(PDO $pdo, string $prefix, int $moduleId): ?string
    {
        if ($moduleId <= 0 || !TierRegistry::isValidPrefix($prefix)) {
            return null;
        }
        self::preloadTierModulesIfAvailable($pdo, $prefix);

        return self::$moduleNameByIdCache[spl_object_id($pdo)]["{$prefix}{$moduleId}"] ?? null;
    }

    /** @param array<string, mixed> $scopeParams */
    public static function updateScopedSlotColumn(
        PDO $pdo, string $table, string $slotKey, ?string $refVal, int $recordId, string $scopeSql, array $scopeParams,
    ): void {
        if (!SqlIdentifierValidator::isValid($table) || !SqlIdentifierValidator::isValid($slotKey)) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $quotedSlot = SqlIdentifierValidator::quote($slotKey);
        $stmt = $pdo->prepare("UPDATE {$quotedTable} SET {$quotedSlot} = :val WHERE `id` = :id{$scopeSql}");
        $stmt->execute([':val' => $refVal, ':id' => $recordId] + $scopeParams);
    }

    /** @return list<array<string, mixed>> */
    public static function fetchPolymorphicFieldRows(PDO $pdo, string $fldTable, string $modTable, string $where): array
    {
        $sql = sprintf(
            'SELECT m.`id`, m.`name`, m.`table_name`, m.`label`, m.`route_url`, '
            . 'm.`icon_class`, f.`relation_module` '
            . 'FROM %s f INNER JOIN %s m ON m.`id` = f.`module_id` WHERE %s',
            SqlIdentifierValidator::quote($fldTable),
            SqlIdentifierValidator::quote($modTable),
            $where
        );
        $stmt = $pdo->query($sql);

        return $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    private static function detectMysqlPkType(PDO $pdo, string $baseTable): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $baseTable);
        $colType = strtoupper((string) ($cols['id']['type'] ?? ''));

        return str_contains($colType, 'BIGINT') ? 'BIGINT UNSIGNED' : 'INT UNSIGNED';
    }
}
