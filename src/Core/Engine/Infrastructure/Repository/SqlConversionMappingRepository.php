<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Resolves declarative `#1019 data_mapping` conversion transitions, field rules, target defaults,
 * post-conversion updates, and base currency from `{prefix}core_data_mapping_records`, degrading
 * cleanly to `config/engine/conversion_mappings.php` when PDO or schema tables are absent.
 */
final class SqlConversionMappingRepository implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 128;
    private const string SUFFIX_MAPPING_TABLE = 'core_data_mapping_records';
    private const string SUFFIX_CURRENCIES_TABLE = 'mod_currencies_records';

    /** @var array<string, mixed>|null */
    private static ?array $bootstrapConfig = null;

    /** @var array<string, array<string, mixed>|null> */
    private static array $transitionCache = [];

    public static function resetMemoryState(): void
    {
        self::$bootstrapConfig = null;
        self::$transitionCache = [];
    }

    /** @return array<string, mixed>|null */
    public static function findTransition(
        string $sourceModule, string $targetModule, ?PDO $pdo = null, ?string $prefix = null
    ): ?array {
        $src = strtolower(trim($sourceModule));
        $dst = strtolower(trim($targetModule));
        $key = $src . '->' . $dst;
        $effectivePrefix = self::normalizePrefix($prefix);
        $defaults = self::loadTransitionsConfig()[$key] ?? null;
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return is_array($defaults) ? self::normalizeSpec($defaults, $pdo, $effectivePrefix) : null;
        }
        $cacheKey = spl_object_id($pdo) . ':' . $effectivePrefix . ':' . $key;
        if (BoundedLruMap::has(self::$transitionCache, $cacheKey)) {
            return BoundedLruMap::get(self::$transitionCache, $cacheKey);
        }
        $dbRow = self::queryTransitionRow($pdo, $effectivePrefix, $src, $dst, $defaults);
        $merged = self::mergeDbRowWithDefaults($dbRow, $defaults, $pdo, $effectivePrefix);
        BoundedLruMap::put(self::$transitionCache, $cacheKey, $merged, self::MAX_CACHE_ENTRIES, self::class);

        return $merged;
    }

    /** @return array<string, array<string, mixed>> */
    public static function findTransitionsFromSource(
        string $sourceModule, ?PDO $pdo = null, ?string $prefix = null
    ): array {
        $src = strtolower(trim($sourceModule));
        $effectivePrefix = self::normalizePrefix($prefix);
        $results = [];
        foreach (self::loadTransitionsConfig() as $spec) {
            if (!is_array($spec) || strtolower((string) ($spec['source_module_name'] ?? '')) !== $src) {
                continue;
            }
            $target = strtolower((string) ($spec['target_module_name'] ?? ''));
            $resolved = self::findTransition($src, $target, $pdo, $effectivePrefix);
            if ($resolved !== null) {
                $results[$target] = $resolved;
            }
        }
        if ($pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo)) {
            foreach (self::querySourceTransitionsFromDb($pdo, $effectivePrefix, $src) as $target => $row) {
                $results[$target] ??= self::normalizeSpec($row, $pdo, $effectivePrefix);
            }
        }

        return $results;
    }

    /** @return list<string> */
    public static function getEmailAllowedOverrideFields(): array
    {
        $list = self::loadBootstrapConfig()['email_allowed_override_fields'] ?? [];

        return is_array($list) ? array_values(array_map('strval', $list)) : [];
    }

    /** @return array<string, mixed> */
    public static function getEmailPriorityKeywords(?PDO $pdo = null, ?string $prefix = null): array
    {
        $cfg = self::loadBootstrapConfig();
        $fallback = is_array($cfg['email_priority_keywords'] ?? null) ? $cfg['email_priority_keywords'] : [];

        return RuntimeSettingResolver::getJson('mail.smart_extract_priority_keywords', $pdo, $prefix, $fallback);
    }

    public static function resolveBaseCurrency(?PDO $pdo = null, ?string $prefix = null): string
    {
        $effectivePrefix = self::normalizePrefix($prefix);
        if ($pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo)) {
            $dbCode = self::queryBaseCurrencyFromTables($pdo, $effectivePrefix);
            if ($dbCode !== null) {
                return $dbCode;
            }
        }

        return strtoupper(RuntimeSettingResolver::getString('default_currency', $pdo, $effectivePrefix, 'PLN'));
    }

    private static function queryBaseCurrencyFromTables(PDO $pdo, string $effectivePrefix): ?string
    {
        $tables = array_unique([
            $effectivePrefix . self::SUFFIX_CURRENCIES_TABLE,
            AppTier::panel()->prefix() . self::SUFFIX_CURRENCIES_TABLE,
        ]);
        foreach ($tables as $tbl) {
            $cols = SqlTableSchemaHelper::getTableColumns($pdo, $tbl);
            if (!isset($cols['code'], $cols['is_base'])) {
                continue;
            }
            $quotedTbl = SqlIdentifierValidator::quote($tbl);
            $where = isset($cols['special_access'])
                ? 'WHERE `is_base` = 1 AND `special_access` = 1'
                : 'WHERE `is_base` = 1';
            $stmt = $pdo->query("SELECT `code` FROM {$quotedTbl} {$where} ORDER BY `id` ASC LIMIT 1");
            $code = $stmt !== false ? trim((string) $stmt->fetchColumn()) : '';
            if ($code !== '') {
                return strtoupper($code);
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function loadBootstrapConfig(): array
    {
        if (self::$bootstrapConfig === null) {
            $file = dirname(__DIR__, 5) . '/config/engine/conversion_mappings.php';
            $loaded = is_file($file) ? require $file : [];
            self::$bootstrapConfig = is_array($loaded) ? $loaded : [];
        }

        return self::$bootstrapConfig;
    }

    /** @return array<string, mixed> */
    private static function loadTransitionsConfig(): array
    {
        $cfg = self::loadBootstrapConfig();

        return is_array($cfg['transitions'] ?? null) ? $cfg['transitions'] : [];
    }

    /**
     * @param array<string, mixed>|null $defaults
     * @return array<string, mixed>|null
     */
    private static function queryTransitionRow(
        PDO $pdo, string $effectivePrefix, string $src, string $dst, ?array $defaults
    ): ?array {
        $panelPrefix = AppTier::panel()->prefix();
        $srcId = SqlNumberingPrefixRepository::resolveModuleId($src, $pdo, $effectivePrefix, false)
            ?? (isset($defaults['source_module_id']) ? (int) $defaults['source_module_id'] : 0);
        $dstId = SqlNumberingPrefixRepository::resolveModuleId($dst, $pdo, $effectivePrefix, false)
            ?? (isset($defaults['target_module_id']) ? (int) $defaults['target_module_id'] : 0);
        $tables = array_unique([$effectivePrefix . self::SUFFIX_MAPPING_TABLE, $panelPrefix
            . self::SUFFIX_MAPPING_TABLE]);
        foreach ($tables as $tbl) {
            $cols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $tbl));
            if ($cols === []) {
                continue;
            }
            $row = self::fetchMappingFromTable($pdo, $tbl, $cols, $src, $dst, $srcId, $dstId);
            if ($row !== null) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param list<string> $cols
     * @return array<string, mixed>|null
     */
    private static function fetchMappingFromTable(
        PDO $pdo, string $table, array $cols, string $src, string $dst, int $srcId, int $dstId
    ): ?array {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $colSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $activeSql = (in_array('is_active', $cols, true) ? ' AND `is_active` = 1' : '')
            . (in_array('special_access', $cols, true) ? ' AND `special_access` = 1' : '');
        try {
            if (in_array('source_module_name', $cols, true) && in_array('target_module_name', $cols, true)) {
                $stmt = $pdo->prepare(
                    "SELECT {$colSql} FROM {$quotedTable} WHERE `source_module_name` = :sm "
                    . "AND `target_module_name` = :tm{$activeSql} LIMIT 1"
                );
                $stmt->execute([':sm' => $src, ':tm' => $dst]);
                $byName = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($byName)) {
                    return $byName;
                }
            }
            if ($srcId > 0 && $dstId > 0 && in_array('source_module_id', $cols, true)) {
                $stmt = $pdo->prepare(
                    "SELECT {$colSql} FROM {$quotedTable} WHERE `source_module_id` = :sid "
                    . "AND `target_module_id` = :tid{$activeSql} LIMIT 1"
                );
                $stmt->execute([':sid' => $srcId, ':tid' => $dstId]);
                $byId = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($byId)) {
                    return $byId;
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlConversionMappingRepository] query failed: ' . $e->getMessage());
        }

        return null;
    }

    /** @return array<string, array<string, mixed>> */
    private static function querySourceTransitionsFromDb(PDO $pdo, string $effectivePrefix, string $src): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        $found = [];
        $tables = array_unique([$effectivePrefix . self::SUFFIX_MAPPING_TABLE, $panelPrefix
            . self::SUFFIX_MAPPING_TABLE]);
        foreach ($tables as $tbl) {
            $cols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $tbl));
            if (!in_array('source_module_name', $cols, true) || !in_array('target_module_name', $cols, true)) {
                continue;
            }
            $quotedTbl = SqlIdentifierValidator::quote($tbl);
            $colSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
            $activeSql = (in_array('is_active', $cols, true) ? ' AND `is_active` = 1' : '')
                . (in_array('special_access', $cols, true) ? ' AND `special_access` = 1' : '');
            $stmt = $pdo->prepare(
                "SELECT {$colSql} FROM {$quotedTbl} WHERE `source_module_name` = :sm{$activeSql} ORDER BY `id` ASC"
            );
            $stmt->execute([':sm' => $src]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $target = strtolower(trim((string) ($row['target_module_name'] ?? '')));
                if ($target !== '' && !isset($found[$target])) {
                    $found[$target] = $row;
                }
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed>|null $dbRow
     * @param array<string, mixed>|null $defaults
     * @return array<string, mixed>|null
     */
    private static function mergeDbRowWithDefaults(
        ?array $dbRow, ?array $defaults, PDO $pdo, string $effectivePrefix
    ): ?array {
        if ($dbRow === null && $defaults === null) {
            return null;
        }
        $base = $defaults ?? [];
        if ($dbRow !== null) {
            self::applyDbRowOverrides($base, $dbRow);
            $base['_loaded_from_db'] = true;
        }

        return self::normalizeSpec($base, $pdo, $effectivePrefix);
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $dbRow */
    private static function applyDbRowOverrides(array &$base, array $dbRow): void
    {
        $rules = self::decodeJsonField($dbRow['mapping_rules'] ?? null);
        $defaultsJson = self::decodeJsonField($dbRow['default_target_values_json'] ?? null);
        $postJson = self::decodeJsonField($dbRow['source_post_update_json'] ?? null);
        $base['source_module_id'] = (int) ($dbRow['source_module_id'] ?? ($base['source_module_id'] ?? 0));
        $base['target_module_id'] = (int) ($dbRow['target_module_id'] ?? ($base['target_module_id'] ?? 0));
        $base['source_module_name'] = (string) ($dbRow['source_module_name'] ?? ($base['source_module_name'] ?? ''));
        $base['target_module_name'] = (string) ($dbRow['target_module_name'] ?? ($base['target_module_name'] ?? ''));
        if (!empty($dbRow['action_code'])) {
            $base['action_code'] = (string) $dbRow['action_code'];
        }
        if (isset($dbRow['duplicate_guard_field'])) {
            $base['duplicate_guard_field'] = (string) $dbRow['duplicate_guard_field'];
        }
        if (array_key_exists('copy_inventory_items', $dbRow)) {
            $base['copy_inventory_items'] = ((int) $dbRow['copy_inventory_items']) === 1
                || !empty($rules['copy_inventory_items']);
        }
        $base['mapping_rules'] = $rules !== [] ? $rules : ($base['mapping_rules'] ?? []);
        $base['default_target_values'] = array_merge((array) ($base['default_target_values'] ?? []), $defaultsJson);
        $base['source_post_update'] = array_merge((array) ($base['source_post_update'] ?? []), $postJson);
    }

    /** @param array<string, mixed> $spec @return array<string, mixed> */
    private static function normalizeSpec(array $spec, ?PDO $pdo, string $effectivePrefix): array
    {
        $targetMod = (string) ($spec['target_module_name'] ?? '');
        $srcMod = (string) ($spec['source_module_name'] ?? '');
        $targetMeta = $targetMod !== ''
            ? SqlNumberingPrefixRepository::findModulePrefixMetadata($targetMod, $pdo, $effectivePrefix)
            : [];
        $srcId = $srcMod !== ''
            ? (SqlNumberingPrefixRepository::resolveModuleId($srcMod, $pdo, $effectivePrefix, true)
                ?? (int) ($spec['source_module_id'] ?? 0))
            : (int) ($spec['source_module_id'] ?? 0);
        $metaTargetId = (int) ($targetMeta['module_id'] ?? 0);
        $dstId = ($targetMod !== '' && $metaTargetId > 0) ? $metaTargetId : (int) ($spec['target_module_id'] ?? 0);
        $redirectBase = !empty($targetMeta['route_url'])
            ? rtrim((string) $targetMeta['route_url'], '/')
            : (string) ($spec['redirect_base'] ?? ('/' . str_replace('_', '-', $targetMod)));

        return [
            'action'              => (string) ($spec['action_code'] ?? 'convert'),
            'actionCode'          => (string) ($spec['action_code'] ?? 'convert'),
            'sourceModuleId'      => $srcId,
            'targetModuleId'      => $dstId,
            'sourceModuleName'    => $srcMod,
            'targetModuleName'    => $targetMod,
            'targetLabel'         => (string) ($targetMeta['label'] ?? ucfirst($targetMod)),
            'redirectBase'        => $redirectBase,
            'duplicateGuardField' => isset($spec['duplicate_guard_field']) && $spec['duplicate_guard_field'] !== ''
                ? (string) $spec['duplicate_guard_field']
                : null,
            'copyInventoryItems'  => !empty($spec['copy_inventory_items']),
            'loadedFromDb'        => !empty($spec['_loaded_from_db']),
            'mappingRules'        => is_array($spec['mapping_rules'] ?? null) ? $spec['mapping_rules'] : [],
            'defaultTargetValues' => is_array($spec['default_target_values'] ?? null)
                ? $spec['default_target_values']
                : [],
            'sourcePostUpdate'    => is_array($spec['source_post_update'] ?? null) ? $spec['source_post_update'] : [],
        ];
    }

    /** @return array<string, mixed> */
    private static function decodeJsonField(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private static function normalizePrefix(?string $prefix): string
    {
        $trimmed = trim((string) ($prefix ?? ''));
        $candidate = $trimmed !== '' ? rtrim($trimmed, '_') . '_' : (new TierPrefixResolver())->resolvePrefix('crm');

        return TierRegistry::isValidPrefix((string) ($candidate)) ? $candidate : AppTier::crm()->prefix();
    }
}
