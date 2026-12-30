<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Policy\ProfileAllowListMatcher;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Process-cached O(1) lookup of merged `'assets'` declarations (`Config/module.php` + `Config/module.extend.php`)
 * for active tier modules, consumed by `EngineWebResponseOrchestrator`, `PageAssetCollector`,
 * and `ViewAssetCapabilities`.
 */
final class ModuleManifestAssetLookup implements ResettableCacheInterface
{
    private const int MAX_SCOPE_CACHE = 12;
    private const array EXT_SUBDIRS = ['/overlay/Modules', '/src/Modules', '/Modules', '/tiers/*/Modules'];
    private const array DEPTH_GLOBS = ['/*/*/*/Config/', '/*/*/Config/', '/*/Config/'];

    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $coreAssetsByRoot = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $assetsByScope = [];

    public static function resetMemoryState(): void
    {
        self::$coreAssetsByRoot = [];
        self::$assetsByScope = [];
    }

    /**
     * Returns the merged `'assets'` configuration array for `$moduleName` on `$profile`, or `[]` if none.
     *
     * @return array<string, mixed>
     */
    public static function findForModule(string $projectRoot, string $profile, string $moduleName): array
    {
        $cleanMod = strtolower(trim($moduleName));
        if ($cleanMod === '' || $projectRoot === '' || !is_dir($projectRoot)) {
            return [];
        }
        $map = self::getOrCompileScopeMap($projectRoot, strtolower(trim($profile)) ?: 'workspace');

        return $map[$cleanMod] ?? [];
    }

    /**
     * Resolves all module-declared `shell_scripts` eligible for `$tier` (including custom modules & `.extend.php`).
     *
     * @return list<string>
     */
    public static function resolveShellScriptsForTier(
        string $projectRoot,
        AppTier $tier,
        bool $isWorkloadShell,
    ): array {
        if ($projectRoot === '' || !is_dir($projectRoot)) {
            return [];
        }
        $catalog = self::getOrCompileScopeMap($projectRoot, $tier->value);
        $scripts = [];
        foreach ($catalog as $modKey => $assets) {
            if (!self::isModuleShellAssetEligible($modKey, $assets, $tier, $isWorkloadShell)) {
                continue;
            }
            $shellList = is_array($assets['shell_scripts'] ?? null) ? $assets['shell_scripts'] : [];
            foreach ($shellList as $scriptPath) {
                if (is_string($scriptPath) && trim($scriptPath) !== '') {
                    $scripts[] = trim($scriptPath);
                }
            }
        }

        return array_values(array_unique($scripts));
    }

    /**
     * @param array<string, mixed> $assets
     */
    private static function isModuleShellAssetEligible(
        string $modKey,
        array $assets,
        AppTier $tier,
        bool $isWorkloadShell,
    ): bool {
        if (!empty($assets['workload_only']) && !$isWorkloadShell) {
            return false;
        }
        $altCap = is_string($assets['also_when_capability'] ?? null) ? trim($assets['also_when_capability']) : '';
        $directMatch = $tier->allowsOperationalModule($modKey)
            || (!empty($assets['include_on_control_plane']) && $tier->hasCapability('control_plane'))
            || ($altCap !== '' && $tier->hasCapability($altCap));
        if ($directMatch) {
            return true;
        }

        $altMods = is_array($assets['also_when_modules'] ?? null) ? $assets['also_when_modules'] : [];

        return array_any(
            $altMods,
            static fn(mixed $m): bool => is_string($m) && $m !== '' && $tier->allowsOperationalModule($m),
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function getOrCompileScopeMap(string $projectRoot, string $profile): array
    {
        $normRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $safeTag = ExtensionClassOverlayAutoloader::isSafeModeEnabled() ? 'safe1' : 'safe0';
        $scopeKey = hash('sha256', $normRoot) . ':' . $profile . ':' . $safeTag;
        $map = BoundedLruMap::get(self::$assetsByScope, $scopeKey);
        if (!is_array($map)) {
            $map = self::compileAssetsMap($normRoot, $profile);
            RuntimeMemoryRegistry::register(self::class);
            BoundedLruMap::put(self::$assetsByScope, $scopeKey, $map, self::MAX_SCOPE_CACHE, self::class);
        }

        return $map;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function compileAssetsMap(string $projectRoot, string $profile): array
    {
        $coreRoot = is_dir($projectRoot . '/src/Modules')
            ? $projectRoot
            : TierRegistry::defaultRepositoryRoot();
        $map = self::getCoreBaseAssets($coreRoot);

        $roots = $coreRoot === $projectRoot ? [$projectRoot] : [$coreRoot, $projectRoot];
        foreach ($roots as $extHostRoot) {
            foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($extHostRoot) as $extDir) {
                self::overlaySingleExtensionDir($map, $extDir, $profile);
            }
        }

        return $map;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function getCoreBaseAssets(string $coreRoot): array
    {
        if (isset(self::$coreAssetsByRoot[$coreRoot])) {
            return self::$coreAssetsByRoot[$coreRoot];
        }
        $files = [
            ...(glob($coreRoot . '/src/Modules/*/*/*/Config/module.php') ?: []),
            ...(glob($coreRoot . '/profiles/*/Modules/*/Config/module.php') ?: []),
        ];
        natsort($files);
        $map = [];
        foreach ($files as $file) {
            $raw = (static fn(string $f): mixed => include $f)($file);
            if (!is_array($raw) || !is_array($raw['assets'] ?? null) || $raw['assets'] === []) {
                continue;
            }
            $modKey = strtolower(trim((string) ($raw['name'] ?? '')));
            $normAssets = self::normalizeAssocAssets($raw['assets']);
            if ($modKey !== '' && $normAssets !== []) {
                $map[$modKey] = isset($map[$modKey])
                    ? self::mergeAssetConfig($map[$modKey], $normAssets)
                    : $normAssets;
            }
        }

        return self::$coreAssetsByRoot[$coreRoot] = $map;
    }

    /**
     * @param array<string, array<string, mixed>> $map
     */
    private static function overlaySingleExtensionDir(array &$map, string $extDir, string $profile): void
    {
        foreach (['module.php', 'module.extend.php'] as $filename) {
            foreach (self::globExtensionConfigFiles($extDir, $filename) as $file) {
                self::applyExtensionConfigFile($map, $file, $profile);
            }
        }
    }

    /** @return list<string> */
    private static function globExtensionConfigFiles(string $extDir, string $filename): array
    {
        $found = [];
        foreach (self::EXT_SUBDIRS as $sub) {
            foreach (self::DEPTH_GLOBS as $depth) {
                foreach (glob($extDir . $sub . $depth . $filename) ?: [] as $candidate) {
                    if (!is_link(dirname($candidate)) && !is_link($candidate) && is_file($candidate)) {
                        $found[$candidate] = true;
                    }
                }
            }
        }
        $list = array_keys($found);
        natsort($list);

        return array_values($list);
    }

    /**
     * @param array<string, array<string, mixed>> $map
     */
    private static function applyExtensionConfigFile(array &$map, string $file, string $profile): void
    {
        $raw = (static fn(string $f): mixed => include $f)($file);
        if (!is_array($raw) || !is_array($raw['assets'] ?? null) || $raw['assets'] === []) {
            return;
        }
        $allowed = (array) ($raw['profiles'] ?? ($raw['allowed_profiles'] ?? []));
        if ($profile !== '' && $allowed !== [] && !ProfileAllowListMatcher::isAllowed($allowed, $profile, false)) {
            return;
        }
        $inferred = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', basename(dirname($file, 2))));
        $modKey = strtolower(trim((string) ($raw['extends'] ?? $raw['name'] ?? $inferred)));
        $normAssets = self::normalizeAssocAssets($raw['assets']);
        if ($modKey !== '' && $normAssets !== []) {
            $map[$modKey] = isset($map[$modKey])
                ? self::mergeAssetConfig($map[$modKey], $normAssets)
                : $normAssets;
        }
    }

    /**
     * @param array<mixed> $rawAssets
     * @return array<string, mixed>
     */
    private static function normalizeAssocAssets(array $rawAssets): array
    {
        $out = [];
        foreach ($rawAssets as $key => $val) {
            if (is_string($key) && $key !== '') {
                $out[$key] = $val;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function mergeAssetConfig(array $base, array $extra): array
    {
        $merged = array_replace($base, $extra);
        foreach (['styles', 'scripts', 'shell_scripts', 'also_when_modules'] as $listKey) {
            $combined = array_merge(
                is_array($base[$listKey] ?? null) ? $base[$listKey] : [],
                is_array($extra[$listKey] ?? null) ? $extra[$listKey] : [],
            );
            $clean = array_values(array_unique(array_filter(
                array_map(static fn(mixed $v): string => is_string($v) ? trim($v) : '', $combined),
                static fn(string $v): bool => $v !== '',
            )));
            if ($clean !== []) {
                $merged[$listKey] = $clean;
            }
        }

        return $merged;
    }
}
