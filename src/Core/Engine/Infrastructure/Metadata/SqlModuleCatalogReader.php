<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Metadata;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Cached database-driven reader for `*_core_module_records` and `*_core_field_records` ownership,
 * panel-managed scope, scoped system_key resolution, title/picklist metadata, and dynamic SELECT projection.
 */
final class SqlModuleCatalogReader implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 256;

    /** @var array<string, string> */
    private static array $moduleTierCache = [];

    /** @var array<string, bool> */
    private static array $panelManagedCache = [];

    private static ?PDO $cachedDefaultPdo = null;
    private static bool $defaultPdoProbed = false;

    public static function resetMemoryState(): void
    {
        self::$moduleTierCache = [];
        self::$panelManagedCache = [];
        self::$cachedDefaultPdo = null;
        self::$defaultPdoProbed = false;
        SqlModuleTierInspector::resetMemoryState();
        BootstrapModuleCatalogConfig::resetMemoryState();
    }

    public static function resolveEffectivePdo(?PDO $pdo = null): ?PDO
    {
        if ($pdo !== null) {
            return $pdo;
        }
        if (!self::$defaultPdoProbed) {
            self::$defaultPdoProbed = true;
            self::$cachedDefaultPdo = FallbackPdoResolver::resolveDefaultConnection();
        }

        return self::$cachedDefaultPdo;
    }

    public static function isCommonModule(string $moduleName): bool
    {
        return in_array(
            self::normalizeModuleName($moduleName),
            BootstrapModuleCatalogConfig::getStringList('common_modules'),
            true
        );
    }

    public static function isControlPlaneOnlyModule(string $moduleName, ?PDO $pdo = null): bool
    {
        $clean = self::normalizeModuleName($moduleName);

        return $clean !== '' && in_array($clean, self::getControlPlaneOnlyModules($pdo), true);
    }

    /** @return list<string> */
    public static function getControlPlaneOnlyModules(?PDO $pdo = null): array
    {
        return SqlModuleTierInspector::getControlPlaneOnlyModules($pdo);
    }

    public static function isConfigurationModule(string $moduleName, ?PDO $pdo = null): bool
    {
        $clean = self::normalizeModuleName($moduleName);
        if (str_contains($clean, '.')) {
            $clean = substr($clean, (int) strpos($clean, '.') + 1);
        }

        return $clean !== '' && in_array($clean, self::getConfigurationModules($pdo), true);
    }

    /** @return list<string> */
    public static function getConfigurationModules(?PDO $pdo = null): array
    {
        return SqlModuleTierInspector::getConfigurationModules($pdo);
    }

    /** @return list<int> */
    public static function resolveAllowedTiersForModule(
        string $moduleName, ?PDO $pdo = null, ?string $prefix = null
    ): array {
        return SqlModuleTierInspector::resolveAllowedTiers(
            self::normalizeModuleName($moduleName),
            $pdo,
            self::normalizePrefix($prefix)
        );
    }

    public static function findModuleTier(string $moduleName, ?PDO $pdo = null): ?AppTier
    {
        $clean = self::normalizeModuleName($moduleName);
        if ($clean === '') {
            return null;
        }
        $effectivePdo = self::resolveEffectivePdo($pdo);
        $dbTier = ($effectivePdo !== null && self::isRealDriver($effectivePdo))
            ? self::resolveCachedModuleTier($effectivePdo, $clean)
            : null;

        return $dbTier ?? BootstrapModuleCatalogConfig::findModuleTier($clean);
    }

    public static function isPanelManagedModule(string $moduleName, ?PDO $pdo = null, ?string $prefix = null): bool
    {
        $clean = self::normalizeModuleName($moduleName);
        if ($clean === '') {
            return false;
        }
        $effectivePdo = self::resolveEffectivePdo($pdo);
        $dbResult = ($effectivePdo !== null && self::isRealDriver($effectivePdo))
            ? self::resolveCachedPanelManaged($effectivePdo, self::normalizePrefix($prefix), $clean)
            : null;

        return $dbResult
            ?? in_array($clean, BootstrapModuleCatalogConfig::getStringList('panel_managed_modules'), true);
    }

    public static function resolveScopedSystemKey(
        string $moduleName, ?string $effectiveLevel, ?PDO $pdo = null, ?string $prefix = null
    ): string {
        $tier = AppTier::tryFromProfile(trim((string) ($effectiveLevel ?? '')));
        if ($tier === null) {
            return $moduleName;
        }
        $canonical = self::normalizeModuleName(BootstrapModuleCatalogConfig::resolveCanonicalAlias($moduleName));
        if (str_contains($canonical, '.')) {
            $canonical = substr($canonical, (int) strpos($canonical, '.') + 1);
        }
        $candidateKey = $tier->value . '.' . $canonical;
        $effectivePdo = self::resolveEffectivePdo($pdo);
        if ($effectivePdo !== null && self::isRealDriver($effectivePdo)) {
            $table = self::normalizePrefix($prefix) . 'core_module_records';
            $cols = SqlTableSchemaHelper::getTableColumns($effectivePdo, $table);
            if (isset($cols['system_key'], $cols['name'])) {
                return self::hasSystemKeyWithSharedName($effectivePdo, $table, $canonical, $candidateKey)
                    ? $candidateKey
                    : $moduleName;
            }
        }

        return BootstrapModuleCatalogConfig::hasCapability($canonical, 'identity') ? $candidateKey : $moduleName;
    }

    /** @return list<string> */
    public static function getBootstrapRouteAliases(string $moduleName): array
    {
        return BootstrapModuleCatalogConfig::getRouteAliases($moduleName);
    }

    public static function buildModuleSelectSql(PDO $pdo, string $table, string $fallbackClause): string
    {
        if (!self::isRealDriver($pdo)) {
            return $fallbackClause;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);

        return $cols === []
            ? $fallbackClause
            : 'SELECT ' . implode(', ', array_map(SqlIdentifierValidator::quote(...), array_keys($cols)));
    }

    public static function queryPrimaryTitleField(?PDO $pdo, string $fieldTable, int $moduleId): ?string
    {
        $cols = ($pdo !== null && self::isRealDriver($pdo))
            ? SqlTableSchemaHelper::getTableColumns($pdo, $fieldTable)
            : [];
        if ($pdo === null || !isset($cols['module_id'], $cols['field_key'], $cols['is_title'])) {
            return null;
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT `field_key` FROM ' . SqlIdentifierValidator::quote($fieldTable)
                . ' WHERE `module_id` = :mid AND `is_title` = 1 ORDER BY `sort_order` ASC, `id` ASC LIMIT 1'
            );
            $stmt->execute([':mid' => $moduleId]);
            $val = $stmt->fetchColumn();

            return is_string($val) && trim($val) !== '' ? trim($val) : null;
        } catch (PDOException $e) {
            error_log('[SqlModuleCatalogReader::queryPrimaryTitleField] ' . $e->getMessage());

            return null;
        }
    }

    public static function queryFieldPicklistId(PDO $pdo, string $fieldTable, int $moduleId, string $fieldKey): int
    {
        try {
            $safeTable = SqlIdentifierValidator::quote($fieldTable);
            $stmt = $pdo->prepare(
                "SELECT `picklist_id` FROM {$safeTable} WHERE `module_id` = :mid AND `field_key` = :fkey LIMIT 1"
            );
            $stmt->execute([':mid' => $moduleId, ':fkey' => $fieldKey]);

            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[SqlModuleCatalogReader::queryFieldPicklistId] ' . $e->getMessage());

            return 0;
        }
    }

    /** @param list<string> $titleKeys */
    public static function detectModuleNameColumn(
        PDO $pdo, string $fieldTable, int $moduleId, array $titleKeys
    ): string {
        $explicit = self::queryPrimaryTitleField($pdo, $fieldTable, $moduleId);
        if ($explicit !== null || $titleKeys === []) {
            return $explicit ?? 'name';
        }
        try {
            $safeTable = SqlIdentifierValidator::quote($fieldTable);
            $ph = implode(', ', array_fill(0, count($titleKeys), '?'));
            $stmt = $pdo->prepare(
                "SELECT `field_key` FROM {$safeTable} WHERE `module_id` = ? "
                . "AND `field_key` IN ({$ph}) ORDER BY `sort_order` ASC LIMIT 1"
            );
            $stmt->execute(array_merge([$moduleId], $titleKeys));
            $col = $stmt->fetchColumn();

            return is_string($col) && $col !== '' ? $col : 'name';
        } catch (PDOException $e) {
            error_log('[SqlModuleCatalogReader::detectModuleNameColumn] ' . $e->getMessage());

            return 'name';
        }
    }

    public static function isRealDriver(PDO $pdo): bool
    {
        try {
            return in_array(strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)), ['mysql', 'sqlite'], true);
        } catch (PDOException $e) {
            error_log('[SqlModuleCatalogReader::isRealDriver] ' . $e->getMessage());

            return false;
        }
    }

    private static function resolveCachedModuleTier(PDO $pdo, string $clean): ?AppTier
    {
        $cacheKey = spl_object_id($pdo) . ':' . $clean;
        $cached = BoundedLruMap::get(self::$moduleTierCache, $cacheKey);
        if (is_string($cached)) {
            return $cached !== '' ? AppTier::tryFromProfile($cached) : null;
        }
        $dbTier = self::queryPrimaryTierFromDb($pdo, $clean);
        if ($dbTier !== null) {
            BoundedLruMap::put(self::$moduleTierCache, $cacheKey, $dbTier->value, self::MAX_CACHE_ENTRIES, self::class);
        }

        return $dbTier;
    }

    private static function resolveCachedPanelManaged(PDO $pdo, string $safePrefix, string $clean): ?bool
    {
        $cacheKey = spl_object_id($pdo) . ':' . $safePrefix . ':' . $clean;
        if (BoundedLruMap::has(self::$panelManagedCache, $cacheKey)) {
            return (bool) BoundedLruMap::get(self::$panelManagedCache, $cacheKey);
        }
        $dbResult = self::queryIsPanelManaged($pdo, $safePrefix, $clean);
        if ($dbResult !== null) {
            BoundedLruMap::put(self::$panelManagedCache, $cacheKey, $dbResult, self::MAX_CACHE_ENTRIES, self::class);
        }

        return $dbResult;
    }

    private static function queryPrimaryTierFromDb(PDO $pdo, string $clean): ?AppTier
    {
        $matched = [];
        $panelTable = AppTier::panel()->coreTable('module_records');
        foreach (SqlModuleTierInspector::loadActiveModuleTableRows($pdo, $panelTable) as $row) {
            if (strtolower(trim((string) ($row['name'] ?? ''))) === $clean) {
                if (!empty($row['is_panel_managed']) && empty($row['is_control_plane_only'])) {
                    return null;
                }
                $tier = self::extractTierFromModuleRow($row);
                if ($tier !== null) {
                    $matched[$tier->value] = $tier;
                }
            }
        }

        return count($matched) === 1 ? reset($matched) : null;
    }

    /** @param array<string, mixed> $row */
    private static function extractTierFromModuleRow(array $row): ?AppTier
    {
        $byId = isset($row['tier_id']) && is_numeric($row['tier_id'])
            ? AppTier::tryFromTierId((int) $row['tier_id'])
            : null;

        return AppTier::tryFromPrefix((string) ($row['table_name'] ?? ''))
            ?? AppTier::tryFromProfile((string) ($row['tier'] ?? ''))
            ?? $byId;
    }

    private static function queryIsPanelManaged(PDO $pdo, string $safePrefix, string $clean): ?bool
    {
        $alt = str_starts_with($clean, 'system_') ? substr($clean, 7) : 'system_' . $clean;
        $panelTable = AppTier::panel()->coreTable('module_records');
        $tables = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite'
            ? array_unique([$safePrefix . 'core_module_records', $panelTable])
            : [$safePrefix . 'core_module_records'];

        foreach ($tables as $table) {
            $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
            if (!isset($cols['name'], $cols['is_panel_managed'])) {
                continue;
            }
            $matched = false;
            $maxFlag = 0;
            foreach (SqlModuleTierInspector::loadActiveModuleTableRows($pdo, $table) as $row) {
                $rowName = strtolower(trim((string) ($row['name'] ?? '')));
                if ($rowName === $clean || $rowName === $alt) {
                    $matched = true;
                    $maxFlag = max($maxFlag, (int) ($row['is_panel_managed'] ?? 0));
                }
            }
            if ($matched && ($maxFlag === 1 || $table === $panelTable)) {
                return $maxFlag === 1;
            }
        }

        return null;
    }

    private static function hasSystemKeyWithSharedName(PDO $pdo, string $table, string $name, string $sysKey): bool
    {
        $nameCount = 0;
        $hasKey = false;
        foreach (SqlModuleTierInspector::loadActiveModuleTableRows($pdo, $table) as $row) {
            if ((string) ($row['name'] ?? '') === $name) {
                $nameCount++;
                if ((string) ($row['system_key'] ?? '') === $sysKey) {
                    $hasKey = true;
                }
            }
        }

        return $hasKey && $nameCount > 1;
    }

    private static function normalizeModuleName(string $moduleName): string
    {
        return str_replace('-', '_', strtolower(trim($moduleName)));
    }

    private static function normalizePrefix(?string $prefix): string
    {
        $trimmed = strtolower(trim((string) ($prefix ?? '')));
        $candidate = $trimmed !== '' ? rtrim($trimmed, '_') . '_' : AppTier::panel()->prefix();

        return TierRegistry::isValidPrefix($candidate) ? $candidate : AppTier::panel()->prefix();
    }
}
