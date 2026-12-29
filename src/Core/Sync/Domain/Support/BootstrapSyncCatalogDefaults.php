<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;

/**
 * Pure PHP Domain fallback reader loading declarative `config/sync/default_profiles.php`
 * and `config/engine/prefixes.php` catalogs when no Infrastructure reader is injected.
 */
final class BootstrapSyncCatalogDefaults implements DeclarativeSyncCatalogReaderInterface
{
    /** @var array<string, mixed>|null */
    private static ?array $syncConfig = null;

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $prefixConfig = null;

    /** @var array<string, mixed>|null */
    private static ?array $limitsConfig = null;

    public static function resetCache(): void
    {
        self::$syncConfig = null;
        self::$prefixConfig = null;
        self::$limitsConfig = null;
    }

    /** {@inheritdoc} */
    public function readAuditTabSupportedModules(): array
    {
        $cfg = self::loadSyncConfig();
        $list = $cfg['audit_tab_modules'] ?? [];

        return is_array($list) ? array_values(array_map('strval', $list)) : [];
    }

    /** {@inheritdoc} */
    public function readBuiltInScriptManifests(): array
    {
        $cfg = self::loadSyncConfig();

        return is_array($cfg['script_manifests'] ?? null) ? $cfg['script_manifests'] : [];
    }

    /** {@inheritdoc} */
    public function readPicklistMap(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        string $fieldKey,
        string $direction = 'source_to_target',
        ?string $targetModule = null
    ): array {
        $spec = self::findModuleSpec($sourceTier, $targetTier, $sourceModule, $targetModule);
        $maps = $spec['picklist_maps'][$fieldKey][$direction] ?? null;

        return is_array($maps) ? array_map('strval', $maps) : [];
    }

    /** {@inheritdoc} */
    public function readModuleMetadata(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        ?string $targetModule = null
    ): array {
        $spec = self::findModuleSpec($sourceTier, $targetTier, $sourceModule, $targetModule);

        return is_array($spec['metadata'] ?? null) ? $spec['metadata'] : [];
    }

    public function formatInquiryFallbackNumber(int $sequence): string
    {
        $meta = self::loadPrefixConfig()['inquiries'] ?? [];

        return self::formatPrefixNumber($meta, 'INQ', '{PREFIX}-{NUMBER}', $sequence);
    }

    public function formatCartFallbackNumber(int $sequence): string
    {
        $prefixes = self::loadPrefixConfig();
        $meta = $prefixes['cms_cart'] ?? ($prefixes['cms_carts'] ?? ($prefixes['carts'] ?? []));

        return self::formatPrefixNumber($meta, 'CRT', '{PREFIX}-{NUMBER}', $sequence);
    }

    public function resolveBaseCurrency(): string
    {
        $cfg = self::loadLimitsConfig();
        $code = trim((string) ($cfg['base_currency'] ?? ($cfg['default_currency'] ?? '')));

        return $code !== '' ? strtoupper($code) : '';
    }

    /** @param array<string, mixed> $meta */
    private static function formatPrefixNumber(array $meta, string $defPfx, string $defPat, int $sequence): string
    {
        $pfx = (string) ($meta['prefix'] ?? $defPfx);
        $zeros = max(1, (int) ($meta['leading_zeros'] ?? 5));
        $pattern = (string) ($meta['pattern'] ?? $defPat);
        $seq = str_pad((string) max(1, $sequence), $zeros, '0', STR_PAD_LEFT);

        return str_replace(['{PREFIX}', '{NUMBER}', '{SEQ}'], [$pfx, $seq, $seq], $pattern);
    }

    /** @return array<string, mixed> */
    private static function loadLimitsConfig(): array
    {
        if (self::$limitsConfig === null) {
            $file = dirname(__DIR__, 5) . '/config/engine/limits.php';
            $loaded = is_file($file) ? require $file : [];
            self::$limitsConfig = is_array($loaded) ? $loaded : [];
        }

        return self::$limitsConfig;
    }

    /** @return array<string, mixed> */
    public static function loadSyncConfig(): array
    {
        if (self::$syncConfig === null) {
            $file = dirname(__DIR__, 5) . '/config/sync/default_profiles.php';
            $loaded = is_file($file) ? require $file : [];
            self::$syncConfig = is_array($loaded) ? $loaded : [];
        }

        return self::$syncConfig;
    }

    /** @return array<string, array<string, mixed>> */
    private static function loadPrefixConfig(): array
    {
        if (self::$prefixConfig === null) {
            $file = dirname(__DIR__, 5) . '/config/engine/prefixes.php';
            $loaded = is_file($file) ? require $file : [];
            self::$prefixConfig = is_array($loaded) ? $loaded : [];
        }

        return self::$prefixConfig;
    }

    /** @return array<string, mixed>|null */
    public static function findProfile(string $srcTier, string $tgtTier): ?array
    {
        $norm = static fn(string $t): string => match (strtolower(trim($t))) {
            'crm'  => 'workspace',
            'shop' => 'cms',
            default => strtolower(trim($t)),
        };
        $sNorm = $norm($srcTier);
        $tNorm = $norm($tgtTier);
        foreach ((array) (self::loadSyncConfig()['profiles'] ?? []) as $profile) {
            if (!is_array($profile)) {
                continue;
            }
            $st = $norm((string) ($profile['source_tier'] ?? ''));
            $tt = $norm((string) ($profile['target_tier'] ?? ''));
            if (($st === $sNorm && $tt === $tNorm) || ($st === $tNorm && $tt === $sNorm)) {
                return $profile;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public static function findModuleSpec(
        string $srcTier,
        string $tgtTier,
        string $srcMod,
        ?string $tgtMod
    ): ?array {
        $matchedProfile = self::findProfile($srcTier, $tgtTier);
        $modules = is_array($matchedProfile['modules'] ?? null) ? $matchedProfile['modules'] : [];
        $tgt = $tgtMod ?? $srcMod;
        $direct = $modules[$tgt] ?? ($modules[$srcMod] ?? null);
        if (is_array($direct)) {
            return $direct;
        }
        $found = null;
        foreach ($modules as $spec) {
            if (!is_array($spec)) {
                continue;
            }
            $sm = (string) ($spec['source_module'] ?? '');
            $tm = (string) ($spec['target_module'] ?? '');
            if (($sm === $srcMod && $tm === $tgt) || ($sm === $tgt && $tm === $srcMod)) {
                $found = $spec;
                break;
            }
        }

        return $found;
    }
}
