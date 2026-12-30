<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use PDOException;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\Support\BootstrapSyncCatalogDefaults;
use App\Core\Sync\Infrastructure\Cache\SyncProfileApcuEpochCache;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Low-level SQL query and JSON rule helper for `#1061 sync_profiles` and `#88 tax_rates`
 * used by `SqlDeclarativeSyncProfileReader` and `WorkflowCmsTierReplicator`.
 */
final class SqlSyncProfileQueryHelper
{
    public const string TABLE_PROFILES = 'mod_sync_profiles_records';
    public const string TABLE_MODULES = 'core_sync_profile_modules';
    public const string TABLE_FIELDS = 'core_sync_profile_fields';
    public const string DIR_SOURCE_TO_TARGET = 'source_to_target';
    public const string DIR_TARGET_TO_SOURCE = 'target_to_source';
    private const string TAX_RATES_SUFFIX = 'mod_tax_rates_records';

    /** @return list<string> */
    public static function queryActiveModuleNames(PDO $pdo, ?string $tier): array
    {
        $modTable = SyncTierTableResolver::resolveAccessibleTable($pdo, self::TABLE_MODULES);
        $profTable = SyncTierTableResolver::resolveAccessibleTable($pdo, self::TABLE_PROFILES);
        $cols = $modTable !== null ? SqlTableSchemaHelper::getTableColumns($pdo, $modTable) : [];
        $profCols = $profTable !== null ? SqlTableSchemaHelper::getTableColumns($pdo, $profTable) : [];
        if ($profTable === null || !isset($cols['source_module'], $cols['target_module'], $cols['profile_id'])) {
            return [];
        }
        $pActive = isset($profCols['special_access']) ? 'p.`special_access` = 1' : 'p.`is_active` = 1';
        $mActive = isset($cols['special_access']) ? 'm.`special_access` = 1' : 'm.`is_active` = 1';
        try {
            $sql = 'SELECT m.`source_module`, m.`target_module`, m.`source_tier`, m.`target_tier` '
                . "FROM `{$modTable}` m INNER JOIN `{$profTable}` p ON p.`id` = m.`profile_id` "
                . "WHERE {$pActive} AND {$mActive}";
            $stmt = $pdo->query($sql);
            $names = [];
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                if ($tier === null || ($r['source_tier'] ?? '') === $tier) {
                    $names[] = strtolower((string) $r['source_module']);
                }
                if ($tier === null || ($r['target_tier'] ?? '') === $tier) {
                    $names[] = strtolower((string) $r['target_module']);
                }
            }

            return array_values(array_unique(array_filter($names)));
        } catch (PDOException $e) {
            error_log('[SqlSyncProfileQueryHelper] queryActiveModuleNames failed: ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    public static function queryProfileRows(PDO $pdo): array
    {
        if (!SqlModuleCatalogReader::isRealDriver($pdo)) {
            return [];
        }

        return SyncProfileApcuEpochCache::remember($pdo, 'profile_rows', static function () use ($pdo): array {
            $profTable = SyncTierTableResolver::resolveAccessibleTable($pdo, self::TABLE_PROFILES);
            $cols = $profTable !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $profTable)) : [];
            if ($profTable === null || !in_array('id', $cols, true)) {
                return [];
            }
            $colSql = '`' . implode('`, `', $cols) . '`';
            $where = in_array('special_access', $cols, true) ? ' WHERE `special_access` = 1' : '';
            try {
                $stmt = $pdo->query("SELECT {$colSql} FROM `{$profTable}`{$where} ORDER BY `id` ASC");

                return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            } catch (PDOException $e) {
                error_log('[SqlSyncProfileQueryHelper] queryProfileRows failed: ' . $e->getMessage());

                return [];
            }
        });
    }

    /** @return array<string, mixed>|null */
    public static function findDbModuleRow(
        ?PDO $pdo,
        string $srcTier,
        string $tgtTier,
        string $srcMod,
        ?string $tgtMod
    ): ?array {
        $modTable = ($pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo))
            ? SyncTierTableResolver::resolveAccessibleTable($pdo, self::TABLE_MODULES)
            : null;
        $cols = $modTable !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $modTable)) : [];
        if (!in_array('source_module', $cols, true) || !in_array('target_module', $cols, true)) {
            return null;
        }
        $colSql = '`' . implode('`, `', $cols) . '`';
        $tgt = $tgtMod ?? $srcMod;
        $hasTiers = in_array('source_tier', $cols, true) && in_array('target_tier', $cols, true);
        $where = $hasTiers
            ? 'WHERE ((`source_tier` = :st AND `target_tier` = :tt AND `source_module` = :sm AND `target_module` = :tm)'
              . ' OR (`source_tier` = :tt2 AND `target_tier` = :st2'
              . ' AND `source_module` = :tm2 AND `target_module` = :sm2))'
            : 'WHERE (`source_module` = :sm AND `target_module` = :tm)';
        $params = $hasTiers
            ? [
                ':st' => $srcTier, ':tt' => $tgtTier, ':sm' => $srcMod, ':tm' => $tgt,
                ':tt2' => $tgtTier, ':st2' => $srcTier, ':tm2' => $tgt, ':sm2' => $srcMod,
            ]
            : [':sm' => $srcMod, ':tm' => $tgt];
        try {
            $stmt = $pdo->prepare("SELECT {$colSql} FROM `{$modTable}` {$where} ORDER BY `id` ASC LIMIT 1");
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlSyncProfileQueryHelper] findDbModuleRow failed: ' . $e->getMessage());

            return null;
        }
    }

    /** @return list<array<string, mixed>> */
    public static function queryAllModuleFields(PDO $pdo, int $profileModuleId): array
    {
        $fieldTable = $profileModuleId > 0
            ? SyncTierTableResolver::resolveAccessibleTable($pdo, self::TABLE_FIELDS)
            : null;
        $cols = $fieldTable !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $fieldTable)) : [];
        if (!in_array('profile_module_id', $cols, true) || !in_array('source_field', $cols, true)) {
            return [];
        }
        $colSql = '`' . implode('`, `', $cols) . '`';
        try {
            $sql = "SELECT {$colSql} FROM `{$fieldTable}` WHERE `profile_module_id` = :pmid ORDER BY `id` ASC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':pmid' => $profileModuleId]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlSyncProfileQueryHelper] queryAllModuleFields failed: ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    public static function queryEnabledModuleFields(PDO $pdo, int $profileModuleId): array
    {
        return array_values(array_filter(
            self::queryAllModuleFields($pdo, $profileModuleId),
            static fn(array $r): bool => ((int) ($r['is_enabled'] ?? 1)) === 1
        ));
    }

    /** @return array<string, string> */
    public static function parsePicklistRuleJson(string $rawJson, string $direction): array
    {
        $decoded = trim($rawJson) !== '' ? json_decode($rawJson, true) : null;
        if (!is_array($decoded)) {
            return [];
        }
        $hasDirectionalKeys = isset($decoded[self::DIR_SOURCE_TO_TARGET])
            || isset($decoded[self::DIR_TARGET_TO_SOURCE]);
        if ($hasDirectionalKeys) {
            return is_array($decoded[$direction] ?? null) ? array_map('strval', $decoded[$direction]) : [];
        }
        $flat = [];
        foreach ($decoded as $k => $v) {
            if (is_scalar($v)) {
                $flat[(string) $k] = (string) $v;
            }
        }

        return $direction === self::DIR_TARGET_TO_SOURCE ? array_flip($flat) : $flat;
    }

    /**
     * Resolves `#88` active tax rates (`id => rate_percent`, `id => tax_class`) and default VAT rate.
     *
     * @return array{rates_by_id: array<int, float>, classes_by_id: array<int, string>, default_rate: float}
     */
    public static function resolveCatalogTaxContext(?PDO $pdo): array
    {
        $empty = ['rates_by_id' => [], 'classes_by_id' => [], 'default_rate' => 0.0];
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return $empty;
        }
        $ratesById = [];
        $classesById = [];
        $tableDefault = null;
        foreach ([AppTier::workspace()->prefix(), AppTier::panel()->prefix()] as $pfx) {
            $found = self::queryTaxRatesForPrefix($pdo, $pfx);
            if ($found['rates'] !== []) {
                $ratesById = $found['rates'];
                $classesById = $found['classes'];
                $tableDefault = $found['default'];
                break;
            }
        }
        $settingTaxId = RuntimeSettingResolver::getInt('default_tax_rate_id', $pdo, AppTier::workspace()->prefix(), 0);
        $defaultRate = ($settingTaxId > 0 && isset($ratesById[$settingTaxId]))
            ? $ratesById[$settingTaxId]
            : ($tableDefault ?? 0.0);

        return ['rates_by_id' => $ratesById, 'classes_by_id' => $classesById, 'default_rate' => $defaultRate];
    }

    /**
     * @param list<array<string, mixed>> $allDbFields
     * @return list<array<string, mixed>>
     */
    public static function buildDbFieldMappings(
        array $allDbFields, string $sTier, string $tTier, string $sMod, ?string $tMod, string $direction
    ): array {
        $defaults = new BootstrapSyncCatalogDefaults();
        $result = [];
        foreach ($allDbFields as $r) {
            $mapped = self::buildSingleDbFieldMapping($defaults, $r, $sTier, $tTier, $sMod, $tMod, $direction);
            if ($mapped !== null) {
                $result[] = $mapped;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>|null
     */
    private static function buildSingleDbFieldMapping(
        BootstrapSyncCatalogDefaults $defaults,
        array $r,
        string $sTier,
        string $tTier,
        string $sMod,
        ?string $tMod,
        string $direction,
    ): ?array {
        if (((int) ($r['is_enabled'] ?? 1)) !== 1) {
            return null;
        }
        $rawDir = strtolower(trim((string) ($r['field_direction'] ?? 'bidirectional')));
        $fDir = $rawDir !== '' ? $rawDir : 'bidirectional';
        if ($fDir !== 'bidirectional' && $fDir !== $direction) {
            return null;
        }
        $src = trim((string) ($r['source_field'] ?? ''));
        $dst = trim((string) ($r['target_field'] ?? $src));
        $rawType = trim((string) ($r['transformation_type'] ?? 'direct'));
        $type = $rawType !== '' ? $rawType : 'direct';
        $rule = isset($r['transformation_rule']) ? (string) $r['transformation_rule'] : null;
        $baseMap = $defaults->readPicklistMap($sTier, $tTier, $sMod, $src, $direction, $tMod);
        $dbMap = $type === 'picklist_map' ? self::parsePicklistRuleJson((string) ($rule ?? ''), $direction) : [];

        return [
            'source_field'        => $src,
            'target_field'        => $dst !== '' ? $dst : $src,
            'field_direction'     => $fDir,
            'transformation_type' => $type,
            'transform_rule'      => $rule,
            'picklist_map'        => array_merge($baseMap, $dbMap),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function buildFallbackFieldMappings(
        string $sTier, string $tTier, string $sMod, ?string $tMod, string $direction
    ): array {
        $spec = BootstrapSyncCatalogDefaults::findModuleSpec($sTier, $tTier, $sMod, $tMod);
        $copyFields = is_array($spec['copy_fields'] ?? null) ? array_map('strval', $spec['copy_fields']) : [];
        $defaults = new BootstrapSyncCatalogDefaults();
        $result = [];
        foreach ($copyFields as $field) {
            $map = $defaults->readPicklistMap($sTier, $tTier, $sMod, $field, $direction, $tMod);
            $result[] = [
                'source_field' => $field, 'target_field' => $field, 'field_direction' => 'bidirectional',
                'transformation_type' => $map !== [] ? 'picklist_map' : 'direct',
                'transform_rule' => null, 'picklist_map' => $map,
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed>       $manifest
     * @param list<array<string, mixed>> $profiles
     * @return array<string, mixed>
     */
    public static function overlayManifestWithDb(PDO $pdo, array $manifest, array $profiles): array
    {
        $sTier = (string) ($manifest['source_tier'] ?? 'workspace');
        $tTier = (string) ($manifest['target_tier'] ?? 'cms');
        $matched = null;
        foreach ($profiles as $prof) {
            $pst = (string) ($prof['source_tier'] ?? '');
            $ptt = (string) ($prof['target_tier'] ?? '');
            if (($pst === $sTier && $ptt === $tTier) || ($pst === $tTier && $ptt === $sTier)) {
                $matched = $prof;
                break;
            }
        }
        if ($matched === null) {
            return $manifest;
        }
        $manifest['profile_id'] = (int) $matched['id'];
        $manifest['profile_name'] = (string) ($matched['name'] ?? '');
        $activeVal = isset($matched['special_access'])
            ? (int) $matched['special_access']
            : (int) ($matched['is_active'] ?? 1);
        $manifest['special_access'] = $activeVal;
        $manifest['is_active'] = $activeVal === 1;
        $manifest['direction'] = (string) ($matched['direction'] ?? 'bidirectional');
        $manifest['conflict_resolution'] = (string) ($matched['conflict_resolution'] ?? 'workspace_wins');
        $manifest['sync_interval_minutes'] = (int) ($matched['sync_interval_minutes'] ?? 15);
        $modRow = self::findDbModuleRow(
            $pdo, $sTier, $tTier, (string) $manifest['source_module'], (string) $manifest['target_module']
        );
        if ($modRow !== null) {
            $modActive = isset($modRow['special_access'])
                ? (int) $modRow['special_access']
                : (int) ($modRow['is_active'] ?? 1);
            $manifest['is_active'] = $manifest['is_active'] && $modActive === 1;
            $manifest['special_access'] = $manifest['is_active'] ? 1 : 0;
        }

        return $manifest;
    }

    /** @param array<string, mixed> $meta */
    public static function formatFromPrefixMetadata(array $meta, string $defPfx, string $defPat, int $seq): string
    {
        $pfx = (string) ($meta['prefix'] ?? $defPfx);
        $zeros = max(1, (int) ($meta['leading_zeros'] ?? 5));
        $pattern = (string) ($meta['pattern'] ?? $defPat);
        $num = str_pad((string) max(1, $seq), $zeros, '0', STR_PAD_LEFT);

        return str_replace(['{PREFIX}', '{NUMBER}', '{SEQ}'], [$pfx, $num, $num], $pattern);
    }

    /** @return array{rates: array<int, float>, classes: array<int, string>, default: ?float} */
    private static function queryTaxRatesForPrefix(PDO $pdo, string $pfx): array
    {
        $table = SqlIdentifierValidator::assertIdentifier($pfx . self::TAX_RATES_SUFFIX);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['id'], $cols['rate_percent'])) {
            return ['rates' => [], 'classes' => [], 'default' => null];
        }
        $defCol = isset($cols['is_default']) ? '`is_default`' : '0 AS `is_default`';
        $clsCol = isset($cols['tax_class']) ? '`tax_class`' : "'standard' AS `tax_class`";
        $whereParts = [];
        if (isset($cols['is_active'])) {
            $whereParts[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $whereParts[] = '`special_access` = 1';
        }
        $whereSql = $whereParts !== [] ? (' WHERE ' . implode(' AND ', $whereParts)) : '';
        try {
            $sql = "SELECT `id`, `rate_percent`, {$defCol}, {$clsCol} FROM `{$table}`{$whereSql} ORDER BY `id` ASC";
            $stmt = $pdo->query($sql);
            [$rates, $classes, $default] = [[], [], null];
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                $id = (int) $r['id'];
                $rates[$id] = (float) ($r['rate_percent'] ?? 0.0);
                $classes[$id] = strtolower(trim((string) ($r['tax_class'] ?? 'standard'))) ?: 'standard';
                if ($default === null && !empty($r['is_default'])) {
                    $default = $rates[$id];
                }
            }

            return ['rates' => $rates, 'classes' => $classes, 'default' => $default];
        } catch (PDOException $e) {
            error_log('[SqlSyncProfileQueryHelper] queryTaxRatesForPrefix failed: ' . $e->getMessage());

            return ['rates' => [], 'classes' => [], 'default' => null];
        }
    }
}
