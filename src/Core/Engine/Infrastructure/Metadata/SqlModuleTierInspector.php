<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Metadata;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Inspects multi-tier module allowances and `is_control_plane_only` constraints across
 * `*_core_module_records` tables with bounded LRU caching.
 */
final class SqlModuleTierInspector implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 256;

    /** @var array<string, list<int>> */
    private static array $allowedTiersCache = [];

    /** @var array<string, list<string>> */
    private static array $controlPlaneCache = [];

    /** @var array<string, list<string>> */
    private static array $configurationCache = [];

    /** @var array<string, list<array<string, mixed>>> */
    private static array $tableRowsCache = [];

    public static function resetMemoryState(): void
    {
        self::$allowedTiersCache = [];
        self::$controlPlaneCache = [];
        self::$configurationCache = [];
        self::$tableRowsCache = [];
    }

    /** @return list<array<string, mixed>> */
    public static function loadActiveModuleTableRows(PDO $pdo, string $table): array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);
        $cacheKey = spl_object_id($pdo) . ':' . $safeTable;
        $cached = BoundedLruMap::get(self::$tableRowsCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTable);
        if (!isset($cols['name'])) {
            BoundedLruMap::put(self::$tableRowsCache, $cacheKey, [], self::MAX_CACHE_ENTRIES, self::class);

            return [];
        }
        $wanted = [
            'id', 'name', 'system_key', 'tier', 'tier_id',
            'table_name', 'is_panel_managed', 'is_control_plane_only', 'is_configuration',
        ];
        $selectCols = array_values(array_intersect($wanted, array_keys($cols)));
        $colSql = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $selectCols));
        $whereSql = isset($cols['is_active']) ? 'WHERE `is_active` = 1' : '';
        $orderSql = isset($cols['id']) ? 'ORDER BY `id` ASC' : '';
        $rows = [];
        try {
            $stmt = $pdo->query("SELECT {$colSql} FROM `{$safeTable}` {$whereSql} {$orderSql}");
            $fetched = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : false;
            $rows = is_array($fetched) ? $fetched : [];
        } catch (PDOException $e) {
            error_log('[SqlModuleTierInspector::loadActiveModuleTableRows] ' . $e->getMessage());
        }
        BoundedLruMap::put(self::$tableRowsCache, $cacheKey, $rows, self::MAX_CACHE_ENTRIES, self::class);

        return $rows;
    }

    /** @return list<string> */
    public static function getControlPlaneOnlyModules(?PDO $pdo = null): array
    {
        $effectivePdo = SqlModuleCatalogReader::resolveEffectivePdo($pdo);
        $fallback = BootstrapModuleCatalogConfig::getStringList('control_plane_only');
        if ($effectivePdo === null || !SqlModuleCatalogReader::isRealDriver($effectivePdo)) {
            return $fallback;
        }

        $cacheKey = (string) spl_object_id($effectivePdo);
        $cached = BoundedLruMap::get(self::$controlPlaneCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $cols = SqlTableSchemaHelper::getTableColumns($effectivePdo, AppTier::panel()->coreTable('module_records'));
        $names = isset($cols['name'], $cols['is_control_plane_only'])
            ? self::queryControlPlaneNames($effectivePdo)
            : [];
        $resolved = $names !== [] ? $names : $fallback;
        BoundedLruMap::put(self::$controlPlaneCache, $cacheKey, $resolved, self::MAX_CACHE_ENTRIES, self::class);

        return $resolved;
    }

    /** @return list<string> */
    public static function getConfigurationModules(?PDO $pdo = null): array
    {
        $effectivePdo = SqlModuleCatalogReader::resolveEffectivePdo($pdo);
        $fallback = BootstrapModuleCatalogConfig::getStringList('configuration_modules');
        if ($effectivePdo === null || !SqlModuleCatalogReader::isRealDriver($effectivePdo)) {
            return $fallback;
        }

        $cacheKey = (string) spl_object_id($effectivePdo);
        $cached = BoundedLruMap::get(self::$configurationCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $cols = SqlTableSchemaHelper::getTableColumns($effectivePdo, AppTier::panel()->coreTable('module_records'));
        $names = isset($cols['name'], $cols['is_configuration'])
            ? self::queryFlaggedModuleNames($effectivePdo, 'is_configuration')
            : [];
        $resolved = array_values(array_unique(array_merge($fallback, $names)));
        BoundedLruMap::put(self::$configurationCache, $cacheKey, $resolved, self::MAX_CACHE_ENTRIES, self::class);

        return $resolved;
    }

    /** @return list<int> */
    public static function resolveAllowedTiers(
        string $cleanModuleName,
        ?PDO $pdo = null,
        ?string $safePrefix = null
    ): array {
        $resolvedPrefix = $safePrefix ?? AppTier::panel()->prefix();
        $effectivePdo = $cleanModuleName !== '' ? SqlModuleCatalogReader::resolveEffectivePdo($pdo) : null;
        if ($cleanModuleName === '' || $effectivePdo === null) {
            return $cleanModuleName === '' ? [] : BootstrapModuleCatalogConfig::resolveAllowedTiers($cleanModuleName);
        }

        $cacheKey = spl_object_id($effectivePdo) . ':' . $resolvedPrefix . ':' . $cleanModuleName;
        $cached = BoundedLruMap::get(self::$allowedTiersCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $tiers = SqlModuleCatalogReader::isRealDriver($effectivePdo)
            ? self::queryRealDriverAllowedTiers($effectivePdo, $resolvedPrefix, $cleanModuleName)
            : self::queryMockDriverAllowedTiers(
                $effectivePdo,
                $resolvedPrefix . 'core_module_records',
                $cleanModuleName
            );

        BoundedLruMap::put(self::$allowedTiersCache, $cacheKey, $tiers, self::MAX_CACHE_ENTRIES, self::class);

        return $tiers;
    }

    /** @return list<int> */
    private static function queryRealDriverAllowedTiers(PDO $pdo, string $safePrefix, string $clean): array
    {
        $isSqlite = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $tables = $isSqlite
            ? array_values(array_unique([
                $safePrefix . 'core_module_records',
                ...array_map(static fn(string $p): string => $p . 'core_module_records', TierRegistry::prefixes()),
            ]))
            : [$safePrefix . 'core_module_records'];
        $anyTableFound = false;
        $tiers = [];
        $isPanelManaged = false;

        foreach ($tables as $table) {
            $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
            if (!isset($cols['name'], $cols['tier_id'])) {
                continue;
            }
            $anyTableFound = true;
            $info = self::inspectModuleTierRows($pdo, $table, $clean);
            if ($info['control_plane_only']) {
                return [1];
            }
            $isPanelManaged = $isPanelManaged || $info['panel_managed'];
            $tiers = array_merge($tiers, $info['tiers']);
        }

        if (!$anyTableFound) {
            return BootstrapModuleCatalogConfig::resolveAllowedTiers($clean);
        }
        $bootstrapTiers = BootstrapModuleCatalogConfig::resolveAllowedTiers($clean);
        if ($isPanelManaged || $tiers === [] || $tiers === [1]) {
            $tiers = array_merge($tiers, $bootstrapTiers);
        }

        $unique = array_values(array_unique($tiers));
        sort($unique);

        return $unique;
    }

    /**
     * @return array{tiers: list<int>, panel_managed: bool, control_plane_only: bool}
     */
    private static function inspectModuleTierRows(PDO $pdo, string $table, string $clean): array
    {
        $alt = str_starts_with($clean, 'system_') ? substr($clean, 7) : 'system_' . $clean;
        $tiers = [];
        $panelManaged = false;
        $tableTier = AppTier::tryFromPrefix($table);

        foreach (self::loadActiveModuleTableRows($pdo, $table) as $row) {
            $rowName = strtolower(trim((string) ($row['name'] ?? '')));
            if ($rowName !== $clean && $rowName !== $alt) {
                continue;
            }
            if (self::isControlPlaneIsolatedRow($row)) {
                return ['tiers' => [1], 'panel_managed' => false, 'control_plane_only' => true];
            }
            $panelManaged = $panelManaged || !empty($row['is_panel_managed']);
            if (isset($row['tier_id']) && is_numeric($row['tier_id'])) {
                $tiers[] = (int) $row['tier_id'];
            }
            if ($tableTier !== null && !$tableTier->isControlPlane()) {
                $tiers[] = $tableTier->tierId();
            }
        }

        return ['tiers' => $tiers, 'panel_managed' => $panelManaged, 'control_plane_only' => false];
    }

    /** @param array<string, mixed> $row */
    private static function isControlPlaneIsolatedRow(array $row): bool
    {
        return !empty($row['is_control_plane_only']) || !empty($row['is_configuration']);
    }

    /** @return list<int> */
    private static function queryMockDriverAllowedTiers(PDO $pdo, string $table, string $clean): array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);
        try {
            $stmt = $pdo->prepare(
                "SELECT `tier_id` FROM `{$safeTable}` WHERE LOWER(`name`) = :name AND `is_active` = 1"
            );
            if (!$stmt instanceof \PDOStatement) {
                return BootstrapModuleCatalogConfig::resolveAllowedTiers($clean);
            }
            $stmt->execute([':name' => $clean]);
            $raw = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $tiers = [];
            if ($raw !== []) {
                foreach ($raw as $col) {
                    if (is_numeric($col)) {
                        $tiers[] = (int) $col;
                    }
                }
            } else {
                $col = $stmt->fetchColumn();
                if ($col !== false && $col !== null && is_numeric($col)) {
                    $tiers[] = (int) $col;
                }
            }
            $stmt->closeCursor();
            $tiers = array_merge($tiers, BootstrapModuleCatalogConfig::resolveMultiTierIds($clean));
            if ($tiers === [] || $tiers === [1]) {
                $tiers = array_merge($tiers, BootstrapModuleCatalogConfig::resolveAllowedTiers($clean));
            }

            $unique = array_values(array_unique($tiers));
            sort($unique);

            return $unique;
        } catch (PDOException) {
            return BootstrapModuleCatalogConfig::resolveAllowedTiers($clean);
        }
    }

    /** @return list<string> */
    private static function queryControlPlaneNames(PDO $pdo): array
    {
        return self::queryFlaggedModuleNames($pdo, 'is_control_plane_only');
    }

    /** @return list<string> */
    private static function queryFlaggedModuleNames(PDO $pdo, string $flagColumn): array
    {
        $names = [];
        foreach (self::loadActiveModuleTableRows($pdo, AppTier::panel()->coreTable('module_records')) as $row) {
            if (!empty($row[$flagColumn])) {
                $name = trim((string) ($row['name'] ?? ''));
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique($names));
    }

    public static function persistConfigurationFlagIfSupported(
        PDO $pdo,
        string $quotedTable,
        string $name,
        int $tierId
    ): void {
        if (!SqlModuleCatalogReader::isRealDriver($pdo)) {
            return;
        }
        try {
            $stmt = $pdo->prepare(
                "UPDATE {$quotedTable} SET `is_configuration` = 1 WHERE `name` = :name AND `tier_id` = :tier_id"
            );
            $stmt->execute([':name' => $name, ':tier_id' => $tierId]);
            self::resetMemoryState();
        } catch (PDOException $e) {
            error_log('[SqlModuleTierInspector::persistConfigurationFlagIfSupported] ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $assets */
    public static function persistAssetsJsonIfSupported(
        PDO $pdo,
        string $quotedTable,
        string $name,
        int $tierId,
        array $assets
    ): void {
        if ($assets === [] || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return;
        }
        try {
            $curStmt = $pdo->prepare(
                "SELECT `assets_json` FROM {$quotedTable} WHERE `name` = :name AND `tier_id` = :tier_id LIMIT 1"
            );
            $curStmt->execute([':name' => $name, ':tier_id' => $tierId]);
            $raw = $curStmt->fetchColumn();
            $existing = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
            $merged = is_array($existing) ? array_replace($existing, $assets) : $assets;
            $encoded = (string) json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $upd = $pdo->prepare(
                "UPDATE {$quotedTable} SET `assets_json` = :aj WHERE `name` = :name AND `tier_id` = :tier_id"
            );
            $upd->execute([':aj' => $encoded, ':name' => $name, ':tier_id' => $tierId]);
            self::resetMemoryState();
        } catch (PDOException $e) {
            error_log('[SqlModuleTierInspector::persistAssetsJsonIfSupported] ' . $e->getMessage());
        }
    }
}
