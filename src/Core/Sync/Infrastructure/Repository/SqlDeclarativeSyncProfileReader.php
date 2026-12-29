<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Repository\SqlConversionMappingRepository;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;
use App\Core\Sync\Domain\Support\BootstrapSyncCatalogDefaults;
use App\Core\Sync\Infrastructure\Cache\SyncProfileApcuEpochCache;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Reads active synchronized modules, field copy lists, full field mappings, `filter_criteria`,
 * status `picklist_map` dictionaries, UIType studio badges, and built-in script manifests from `#1061`,
 * falling back cleanly to `BootstrapSyncCatalogDefaults` (`config/sync/default_profiles.php`).
 */
final class SqlDeclarativeSyncProfileReader implements ResettableCacheInterface, DeclarativeSyncCatalogReaderInterface
{
    public const string APCU_EPOCH_KEY = SyncProfileApcuEpochCache::APCU_EPOCH_KEY;
    private const string DIR_SOURCE_TO_TARGET = SqlSyncProfileQueryHelper::DIR_SOURCE_TO_TARGET;

    public function __construct(
        private readonly ?PDO $pdo = null,
    ) {
    }

    public static function resetMemoryState(): void
    {
        BootstrapSyncCatalogDefaults::resetCache();
        SyncProfileApcuEpochCache::resetMemoryState();
    }

    public static function bumpApcuEpoch(): void
    {
        BootstrapSyncCatalogDefaults::resetCache();
        SyncProfileApcuEpochCache::bumpEpoch();
    }

    /** {@inheritdoc} */
    public function readAuditTabSupportedModules(): array
    {
        return self::getAuditTabSupportedModules($this->pdo);
    }

    /** {@inheritdoc} */
    public function readBuiltInScriptManifests(): array
    {
        return self::getBuiltInScriptManifests($this->pdo);
    }

    /** {@inheritdoc} */
    public function readPicklistMap(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        string $fieldKey,
        string $direction = self::DIR_SOURCE_TO_TARGET,
        ?string $targetModule = null
    ): array {
        return self::getPicklistMap(
            $sourceTier,
            $targetTier,
            $sourceModule,
            $fieldKey,
            $direction,
            $targetModule,
            $this->pdo
        );
    }

    /** {@inheritdoc} */
    public function readModuleMetadata(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        ?string $targetModule = null
    ): array {
        return self::getModuleMetadata($sourceTier, $targetTier, $sourceModule, $targetModule, $this->pdo);
    }

    public function formatInquiryFallbackNumber(int $sequence): string
    {
        $crmPrefix = AppTier::workspace()->prefix();
        $pfxMeta = SqlNumberingPrefixRepository::findModulePrefixMetadata('inquiries', $this->pdo, $crmPrefix);

        return SqlSyncProfileQueryHelper::formatFromPrefixMetadata($pfxMeta, 'INQ', '{PREFIX}-{NUMBER}', $sequence);
    }

    public function formatCartFallbackNumber(int $sequence): string
    {
        $shopPrefix = AppTier::cms()->prefix();
        $crmPrefix = AppTier::workspace()->prefix();
        $pfxMeta = SqlNumberingPrefixRepository::findModulePrefixMetadata('cms_carts', $this->pdo, $shopPrefix);
        if ($this->pdo !== null && (string) ($pfxMeta['prefix'] ?? 'CRT') === 'CRT') {
            $crmMeta = SqlNumberingPrefixRepository::findModulePrefixMetadata('carts', $this->pdo, $crmPrefix);
            if ((string) ($crmMeta['prefix'] ?? 'CRT') !== 'CRT') {
                $pfxMeta = $crmMeta;
            }
        }

        return SqlSyncProfileQueryHelper::formatFromPrefixMetadata($pfxMeta, 'CRT', '{PREFIX}-{NUMBER}', $sequence);
    }

    public function resolveBaseCurrency(): string
    {
        $crmPrefix = AppTier::workspace()->prefix();
        $settingCode = trim(RuntimeSettingResolver::getString('base_currency', $this->pdo, $crmPrefix, ''));
        if ($settingCode !== '') {
            return strtoupper($settingCode);
        }

        return SqlConversionMappingRepository::resolveBaseCurrency($this->pdo, AppTier::workspace()->prefix());
    }

    /** @return list<string> */
    public static function getActiveSynchronizedModules(?PDO $pdo = null, ?string $tier = null): array
    {
        $cfg = self::loadBootstrapConfig();
        $fallback = is_array($cfg['synchronized_lifecycle_modules'] ?? null)
            ? array_values(array_map('strval', $cfg['synchronized_lifecycle_modules']))
            : [];
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return $fallback;
        }

        return SyncProfileApcuEpochCache::remember(
            $pdo,
            'active_mods:' . (string) $tier,
            static function () use ($pdo, $tier, $fallback): array {
                $dbModules = SqlSyncProfileQueryHelper::queryActiveModuleNames($pdo, $tier);

                return $dbModules !== [] ? $dbModules : $fallback;
            }
        );
    }

    /** @return list<string> */
    public static function getAuditTabSupportedModules(?PDO $pdo = null): array
    {
        $fallback = (new BootstrapSyncCatalogDefaults())->readAuditTabSupportedModules();
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return $fallback;
        }
        $dbModules = SqlSyncProfileQueryHelper::queryActiveModuleNames($pdo, null);

        return $dbModules !== [] ? array_values(array_unique([...$fallback, ...$dbModules])) : $fallback;
    }

    public static function isModuleSynchronized(string $moduleName, ?PDO $pdo = null, ?string $tier = null): bool
    {
        $clean = strtolower(trim($moduleName));

        return $clean !== '' && in_array($clean, self::getActiveSynchronizedModules($pdo, $tier), true);
    }

    public static function findProfileIdForModulePair(
        string $sourceTier, string $targetTier, string $sourceModule, ?string $targetModule = null, ?PDO $pdo = null
    ): int {
        $row = SqlSyncProfileQueryHelper::findDbModuleRow($pdo, $sourceTier, $targetTier, $sourceModule, $targetModule);
        if ($row !== null && (int) ($row['profile_id'] ?? 0) > 0) {
            return (int) $row['profile_id'];
        }
        $defaultProfile = BootstrapSyncCatalogDefaults::findProfile($sourceTier, $targetTier);

        return (int) ($defaultProfile['id'] ?? ($targetTier === 'shop' || $sourceTier === 'shop' ? 2 : 1));
    }

    public static function isModulePairActive(
        string $sourceTier, string $targetTier, string $sourceModule, ?string $targetModule = null, ?PDO $pdo = null
    ): bool {
        $row = SqlSyncProfileQueryHelper::findDbModuleRow($pdo, $sourceTier, $targetTier, $sourceModule, $targetModule);

        return $row !== null
            ? ((int) ($row['is_active'] ?? 1)) === 1
            : BootstrapSyncCatalogDefaults::findModuleSpec($sourceTier, $targetTier, $sourceModule, $targetModule)
                !== null;
    }

    /** @return list<string> */
    public static function getFieldCopyList(
        string $sourceTier, string $targetTier, string $sourceModule, ?string $targetModule = null, ?PDO $pdo = null
    ): array {
        $spec = BootstrapSyncCatalogDefaults::findModuleSpec($sourceTier, $targetTier, $sourceModule, $targetModule);
        $fallback = is_array($spec['copy_fields'] ?? null)
            ? array_values(array_map('strval', $spec['copy_fields']))
            : [];
        $modRow = SqlSyncProfileQueryHelper::findDbModuleRow(
            $pdo, $sourceTier, $targetTier, $sourceModule, $targetModule
        );
        if ($pdo === null || $modRow === null) {
            return $fallback;
        }
        $allDbFields = SqlSyncProfileQueryHelper::queryAllModuleFields($pdo, (int) $modRow['id']);
        if ($allDbFields === []) {
            return $fallback;
        }
        $enabledSourceKeys = [];
        foreach ($allDbFields as $r) {
            if (((int) ($r['is_enabled'] ?? 1)) === 1 && trim((string) ($r['source_field'] ?? '')) !== '') {
                $enabledSourceKeys[] = trim((string) $r['source_field']);
            }
        }

        return array_values(array_unique($enabledSourceKeys));
    }

    /**
     * @return list<array{
     *     source_field: string, target_field: string, field_direction: string,
     *     transformation_type: string, transform_rule: ?string, picklist_map: array<string, string>
     * }>
     */
    public static function getFieldMappings(
        string $sourceTier, string $targetTier, string $sourceModule,
        ?string $targetModule = null, ?PDO $pdo = null, string $direction = self::DIR_SOURCE_TO_TARGET
    ): array {
        $modRow = SqlSyncProfileQueryHelper::findDbModuleRow(
            $pdo, $sourceTier, $targetTier, $sourceModule, $targetModule
        );
        $allDbFields = ($pdo !== null && $modRow !== null)
            ? SqlSyncProfileQueryHelper::queryAllModuleFields($pdo, (int) $modRow['id'])
            : [];
        if ($allDbFields !== []) {
            return SqlSyncProfileQueryHelper::buildDbFieldMappings(
                $allDbFields, $sourceTier, $targetTier, $sourceModule, $targetModule, $direction
            );
        }

        return SqlSyncProfileQueryHelper::buildFallbackFieldMappings(
            $sourceTier, $targetTier, $sourceModule, $targetModule, $direction
        );
    }

    /** @return array<string, mixed> */
    public static function getFilterCriteria(
        string $sourceTier, string $targetTier, string $sourceModule, ?string $targetModule = null, ?PDO $pdo = null
    ): array {
        $spec = BootstrapSyncCatalogDefaults::findModuleSpec($sourceTier, $targetTier, $sourceModule, $targetModule);
        $defaults = is_array($spec['filter_criteria'] ?? null) ? $spec['filter_criteria'] : [];
        $modRow = SqlSyncProfileQueryHelper::findDbModuleRow(
            $pdo, $sourceTier, $targetTier, $sourceModule, $targetModule
        );
        if ($modRow !== null && !empty($modRow['filter_criteria'])) {
            $decoded = json_decode((string) $modRow['filter_criteria'], true);
            if (is_array($decoded)) {
                $defaults = array_merge($defaults, $decoded);
            }
        }

        return $defaults;
    }

    /** @return array<string, string> */
    public static function getPicklistMap(
        string $sourceTier, string $targetTier, string $sourceModule, string $fieldKey,
        string $direction = self::DIR_SOURCE_TO_TARGET, ?string $targetModule = null, ?PDO $pdo = null
    ): array {
        $defaultMaps = (new BootstrapSyncCatalogDefaults())->readPicklistMap(
            $sourceTier, $targetTier, $sourceModule, $fieldKey, $direction, $targetModule
        );
        $modRow = SqlSyncProfileQueryHelper::findDbModuleRow(
            $pdo, $sourceTier, $targetTier, $sourceModule, $targetModule
        );
        if ($pdo === null || $modRow === null) {
            return $defaultMaps;
        }
        foreach (SqlSyncProfileQueryHelper::queryEnabledModuleFields($pdo, (int) $modRow['id']) as $fRow) {
            $matches = ($fRow['source_field'] ?? '') === $fieldKey || ($fRow['target_field'] ?? '') === $fieldKey;
            if (!$matches || ($fRow['transformation_type'] ?? '') !== 'picklist_map') {
                continue;
            }
            $parsed = SqlSyncProfileQueryHelper::parsePicklistRuleJson(
                (string) ($fRow['transformation_rule'] ?? ''), $direction
            );
            if ($parsed !== []) {
                return array_merge($defaultMaps, $parsed);
            }
        }

        return $defaultMaps;
    }

    /** @return array<string, mixed> */
    public static function getModuleMetadata(
        string $sourceTier, string $targetTier, string $sourceModule, ?string $targetModule = null, ?PDO $pdo = null
    ): array {
        $defaults = (new BootstrapSyncCatalogDefaults())->readModuleMetadata(
            $sourceTier, $targetTier, $sourceModule, $targetModule
        );
        $defaults = array_merge(
            $defaults,
            self::getFilterCriteria($sourceTier, $targetTier, $sourceModule, $targetModule, $pdo)
        );
        $modRow = SqlSyncProfileQueryHelper::findDbModuleRow(
            $pdo, $sourceTier, $targetTier, $sourceModule, $targetModule
        );
        if ($modRow !== null && !empty($modRow['special_mechanisms_json'])) {
            $decoded = json_decode((string) $modRow['special_mechanisms_json'], true);
            if (is_array($decoded)) {
                $defaults = array_merge($defaults, $decoded);
            }
        }

        return $defaults;
    }

    /** @return array<string, mixed> */
    public static function getOwnershipPolicy(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        ?string $targetModule = null,
        ?PDO $pdo = null,
    ): array {
        $spec = BootstrapSyncCatalogDefaults::findModuleSpec($sourceTier, $targetTier, $sourceModule, $targetModule);
        $defaults = is_array($spec['ownership_policy'] ?? null) ? $spec['ownership_policy'] : [];
        $modRow = SqlSyncProfileQueryHelper::findDbModuleRow(
            $pdo,
            $sourceTier,
            $targetTier,
            $sourceModule,
            $targetModule
        );
        if ($modRow !== null && !empty($modRow['ownership_policy_json'])) {
            $decoded = json_decode((string) $modRow['ownership_policy_json'], true);
            if (is_array($decoded)) {
                $defaults = array_replace_recursive($defaults, $decoded);
            }
        }

        return $defaults;
    }

    /** @return array<string, array<string, mixed>> */
    public static function getBuiltInScriptManifests(?PDO $pdo = null): array
    {
        $manifests = (new BootstrapSyncCatalogDefaults())->readBuiltInScriptManifests();
        if ($pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return $manifests;
        }
        $profiles = SqlSyncProfileQueryHelper::queryProfileRows($pdo);
        if ($profiles === []) {
            return $manifests;
        }
        foreach ($manifests as $key => $manifest) {
            $manifests[$key] = SqlSyncProfileQueryHelper::overlayManifestWithDb($pdo, $manifest, $profiles);
        }

        return $manifests;
    }

    public static function resolveUiTypeBadge(int $uitypeId, ?string $category = null, ?string $name = null): string
    {
        $cfg = self::loadBootstrapConfig();
        $cleanName = strtolower(trim((string) ($name ?? '')));
        if ($cleanName !== '' && isset($cfg['uitype_name_badges'][$cleanName])) {
            return (string) $cfg['uitype_name_badges'][$cleanName];
        }
        $cleanCat = strtolower(trim((string) ($category ?? '')));
        if ($cleanCat !== '' && isset($cfg['uitype_category_badges'][$cleanCat])) {
            return (string) $cfg['uitype_category_badges'][$cleanCat];
        }

        return isset($cfg['uitype_id_fallback_badges'][$uitypeId])
            ? (string) $cfg['uitype_id_fallback_badges'][$uitypeId]
            : 'Field';
    }

    /** @return array<string, mixed> */
    public static function loadBootstrapConfig(): array
    {
        return BootstrapSyncCatalogDefaults::loadSyncConfig();
    }
}
