<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Policy\ProfileAllowListMatcher;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use Yiisoft\Di\ServiceProviderInterface;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Unified registry discovering and caching module/extension DI definitions and `ServiceProviderInterface` classes.
 */
final class ModuleDiRegistry implements ResettableCacheInterface
{
    /** @var array<string, array<string, mixed>> */
    private static array $memoryCache = [];
    /** @var array<string, list<class-string<ServiceProviderInterface>>> */
    private static array $providerMemoryCache = [];
    /** @var array<string, array<string, mixed>> */
    private static array $extensionMemoryCache = [];
    /** @var array<string, array<string, mixed>> */
    private static array $manifestCache = [];

    public static function clearCache(): void
    {
        [self::$memoryCache, self::$providerMemoryCache, self::$extensionMemoryCache, self::$manifestCache] = [
            [], [], [], [],
        ];
    }

    public static function resetMemoryState(): void { self::clearCache(); }

    /** Loads extension-layer DI definitions (`release` < `<slug>` < `custom`). @return array<string, mixed> */
    public static function loadExtensionOverrideDefinitions(string $basePath, ?string $activeProfile = null): array
    {
        $effectiveProfile = self::resolveActiveProfile($activeProfile);
        $extKey = hash('sha256', $basePath) . '_' . ($effectiveProfile ?? 'default');
        if (isset(self::$extensionMemoryCache[$extKey])) {
            return self::$extensionMemoryCache[$extKey];
        }
        ExtensionClassOverlayAutoloader::register($basePath);
        $definitions = [];
        $extProviders = ExtensionConfigFileLocator::collectExtensionFiles(
            $basePath, $effectiveProfile, '*ServiceProvider.php'
        );
        foreach ($extProviders as $providerFile) {
            $class = self::resolveAndRequireProviderClass($providerFile, $effectiveProfile, true);
            if ($class !== null) {
                foreach (ModuleDiCacheStore::extractDefinitionsFromClass($class) as $key => $def) {
                    ModuleDiKeyAggregator::mergeEntry($definitions, (string) $key, $def, true, $providerFile);
                }
            }
        }
        self::loadCachedDiFiles(
            ExtensionConfigFileLocator::collectExtensionFiles($basePath, $effectiveProfile, 'di.php'),
            $definitions,
            true
        );
        BoundedLruMap::put(self::$extensionMemoryCache, $extKey, $definitions, 8, self::class);

        return $definitions;
    }

    /** @return array<string, mixed> */
    public static function loadModuleDefinitions(string $basePath, ?string $activeProfile = null): array
    {
        [$memoryKey, $effectiveProfile, $profileSuffix] = self::resolveCacheIdentifiers($basePath, $activeProfile);
        if (isset(self::$memoryCache[$memoryKey])) {
            return self::$memoryCache[$memoryKey];
        }
        $compiled = self::resolveOrDiscoverCorePayload($basePath, $effectiveProfile, $profileSuffix);
        BoundedLruMap::put(self::$memoryCache, $memoryKey, $compiled['definitions'], 8, self::class);

        return $compiled['definitions'];
    }

    /** @return list<class-string<ServiceProviderInterface>> */
    public static function loadModuleProviders(string $basePath, ?string $activeProfile = null): array
    {
        [$memoryKey, $effectiveProfile, $profileSuffix] = self::resolveCacheIdentifiers($basePath, $activeProfile);
        if (isset(self::$providerMemoryCache[$memoryKey])) {
            return self::$providerMemoryCache[$memoryKey];
        }
        $compiled = self::resolveOrDiscoverCorePayload($basePath, $effectiveProfile, $profileSuffix);
        if (!isset(self::$memoryCache[$memoryKey])) {
            BoundedLruMap::put(self::$memoryCache, $memoryKey, $compiled['definitions'], 8, self::class);
        }
        ExtensionClassOverlayAutoloader::register($basePath);
        $providers = [];
        foreach ($compiled['providers'] as $coreProvider) {
            if (class_exists($coreProvider) && is_subclass_of($coreProvider, ServiceProviderInterface::class)) {
                $providers[$coreProvider] = $coreProvider;
            }
        }
        $extFiles = ExtensionConfigFileLocator::collectExtensionFiles(
            $basePath, $effectiveProfile, '*ServiceProvider.php'
        );
        foreach ($extFiles as $file) {
            $class = self::resolveAndRequireProviderClass($file, $effectiveProfile, true);
            if ($class !== null && is_subclass_of($class, ServiceProviderInterface::class)) {
                $providers[$class] = $class;
            }
        }
        $list = array_values($providers);
        BoundedLruMap::put(self::$providerMemoryCache, $memoryKey, $list, 8, self::class);

        return $list;
    }

    public static function resolveActiveProfile(?string $activeProfile = null): ?string
    {
        $profile = $activeProfile
            ?? (getenv('APP_PROFILE') ?: ($_ENV['APP_PROFILE']
                ?? (getenv('AMMONLY_APP_PROFILE') ?: ($_ENV['AMMONLY_APP_PROFILE'] ?? null))));

        return ($profile !== null && trim((string) $profile) !== '') ? trim((string) $profile) : null;
    }

    public static function isModuleAllowedForProfile(string $configDir, ?string $activeProfile): bool
    {
        $isExtension = self::isExtensionConfigPath($configDir);
        if ($activeProfile === null || $activeProfile === '') {
            return !$isExtension;
        }

        return self::checkManifestAllowed($configDir, $activeProfile, $isExtension)
            ?? (!$isExtension && self::isCorePathAllowedForProfile($configDir, $activeProfile));
    }

    /** @return array{0: string, 1: ?string, 2: string} */
    private static function resolveCacheIdentifiers(string $basePath, ?string $activeProfile): array
    {
        $effectiveProfile = self::resolveActiveProfile($activeProfile);
        $profileSuffix = $effectiveProfile ?? 'default';
        if (preg_match('/^[\w-]+$/', $profileSuffix) !== 1) {
            throw new InvalidArgumentException('Invalid DI profile suffix.');
        }

        return [hash('sha256', $basePath) . '_' . $profileSuffix, $effectiveProfile, $profileSuffix];
    }

    /** @return array{definitions: array<string, mixed>, providers: list<class-string>} */
    private static function resolveOrDiscoverCorePayload(
        string $basePath, ?string $effectiveProfile, string $profileSuffix,
    ): array {
        $cacheDir = $basePath . '/storage/runtime/cache';
        $cacheFile = ModuleDiCacheStore::resolveCacheFile($basePath, $profileSuffix);
        if ($cacheFile !== null && is_file($cacheFile)) {
            $fromCache = self::loadFromCompiledCache($cacheFile, $basePath);
            if ($fromCache !== null) {
                return $fromCache;
            }
        }
        $result = self::discoverAndLoadDefinitions($basePath, $effectiveProfile);
        if ($cacheFile !== null && is_dir($cacheDir) && is_writable($cacheDir)) {
            ModuleDiCacheStore::write($cacheFile, $result['di_files'], $result['providers'], $basePath);
        }
        self::$manifestCache = [];

        return ['definitions' => $result['definitions'], 'providers' => $result['providers']];
    }

    /** @return array{definitions: array<string, mixed>, providers: list<class-string>}|null */
    private static function loadFromCompiledCache(string $cacheFile, string $basePath): ?array
    {
        $meta = ModuleDiCacheStore::read($cacheFile, $basePath);
        if ($meta === null) {
            return null;
        }
        try {
            $definitions = [];
            self::loadCachedDiFiles($meta['di_files'], $definitions);
            self::loadCachedProviders($meta['providers'], $definitions);

            return ['definitions' => $definitions, 'providers' => $meta['providers']];
        } catch (\Exception $e) {
            error_log('[ModuleDiRegistry] Failed to load compiled cache: ' . $e->getMessage());
            return null;
        }
    }

    /** @param list<string> $files @param array<string, mixed> $definitions */
    private static function loadCachedDiFiles(array $files, array &$definitions, bool $isExtension = false): void
    {
        foreach ($files as $file) {
            $defs = (!is_link($file) && is_file($file)) ? (static fn(string $f): mixed => include $f)($file) : null;
            if (is_array($defs)) {
                $ext = $isExtension || self::isExtensionConfigPath(dirname($file));
                foreach ($defs as $key => $def) {
                    ModuleDiKeyAggregator::mergeEntry($definitions, (string) $key, $def, $ext, $file);
                }
            }
        }
    }

    /** @param list<class-string> $providers @param array<string, mixed> $definitions */
    private static function loadCachedProviders(array $providers, array &$definitions): void
    {
        foreach ($providers as $class) {
            if (class_exists($class)) {
                foreach (ModuleDiCacheStore::extractDefinitionsFromClass($class) as $key => $def) {
                    ModuleDiKeyAggregator::mergeEntry($definitions, (string) $key, $def, false, $class);
                }
            }
        }
    }

    private static function isCorePathAllowedForProfile(string $configDir, string $activeProfile): bool
    {
        $tier = AppTier::tryFromProfile($activeProfile);
        $norm = str_replace('\\', '/', $configDir);
        $isWorkspace = $tier !== null
            ? ($tier->hasCapability('workspace') || $tier->value === 'workspace')
            : ($activeProfile === 'workspace' || $activeProfile === 'user');
        $isPanel = $tier !== null
            ? $tier->isControlPlane()
            : ($activeProfile === 'panel' || $activeProfile === 'admin');
        $isCms = $tier !== null
            ? ($tier->hasCapability('cms') || $tier->hasCapability('storefront'))
            : $activeProfile === 'cms';

        return !((str_contains($norm, '/Modules/Workspace/') || str_contains($norm, '/Modules/User/')) && !$isWorkspace)
            && !((str_contains($norm, '/Modules/Panel/') || str_contains($norm, '/Modules/Admin/')) && !$isPanel)
            && !(str_contains($norm, '/Modules/Cms/') && !$isCms);
    }

    private static function isExtensionConfigPath(string $configDir): bool
    {
        $norm = '/' . ltrim(str_replace('\\', '/', $configDir), '/');
        return str_contains($norm, '/extensions/') || str_contains($norm, '/overlay/');
    }

    private static function checkManifestAllowed(
        string $configDir, string $activeProfile, bool $isExtension = false,
    ): ?bool {
        $manifestPath = self::resolveProfileManifestPath($configDir);
        if ($manifestPath === null) {
            return $isExtension ? false : null;
        }
        if (!array_key_exists($manifestPath, self::$manifestCache)) {
            $loaded = (static fn(string $f): mixed => include $f)($manifestPath);
            BoundedLruMap::put(self::$manifestCache, $manifestPath, is_array($loaded) ? $loaded : [], 256, self::class);
        }
        $allowed = (array) (self::$manifestCache[$manifestPath]['profiles']
            ?? self::$manifestCache[$manifestPath]['allowed_profiles'] ?? []);
        if ($allowed === []) {
            return $isExtension ? false : null;
        }

        return ProfileAllowListMatcher::isAllowed($allowed, $activeProfile, !$isExtension);
    }

    private static function resolveProfileManifestPath(string $configDir): ?string
    {
        $cands = [$configDir . '/module.php', $configDir . '/extension.php'];
        if (strtolower(basename($configDir)) === 'config') {
            $cands[] = dirname($configDir) . '/extension.php';
        }
        foreach ($cands as $cand) {
            if (!is_link($cand) && is_file($cand)) {
                return $cand;
            }
        }
        return null;
    }

    /** @return array{definitions: array<string, mixed>, di_files: list<string>, providers: list<class-string>} */
    private static function discoverAndLoadDefinitions(string $basePath, ?string $effectiveProfile): array
    {
        [$definitions, $validDiFiles, $validProviders] = [[], [], []];
        self::discoverCoreDiFiles($basePath, $effectiveProfile, $definitions, $validDiFiles);
        self::discoverCoreProviderFiles($basePath, $effectiveProfile, $definitions, $validProviders);
        RuntimeMemoryRegistry::register(self::class);
        return [
            'definitions' => $definitions, 'di_files' => array_values($validDiFiles),
            'providers' => array_values($validProviders),
        ];
    }

    /** @param array<string, mixed> $definitions @param list<string> $validDiFiles */
    private static function discoverCoreDiFiles(
        string $basePath, ?string $effectiveProfile, array &$definitions, array &$validDiFiles,
    ): void {
        $diFiles = array_unique([
            ...(glob($basePath . '/src/Modules/*/*/*/Config/di.php') ?: []),
            ...(glob($basePath . '/src/Modules/*/*/Config/di.php') ?: []),
            ...(glob($basePath . '/src/Modules/*/Config/di.php') ?: []),
        ]);
        natsort($diFiles);
        foreach ($diFiles as $file) {
            if (is_link($file) || !is_file($file)) {
                continue;
            }
            $defs = (static fn(string $f): mixed => include $f)($file);
            if (!is_array($defs) || !self::isCoreDiAllowed($file, $defs, $effectiveProfile)) {
                continue;
            }
            foreach ($defs as $key => $def) {
                ModuleDiKeyAggregator::mergeEntry($definitions, (string) $key, $def, false, $file);
            }
            $validDiFiles[] = $file;
        }
    }

    /** @param array<string, mixed> $defs */
    private static function isCoreDiAllowed(string $file, array $defs, ?string $effectiveProfile): bool
    {
        if ($effectiveProfile === null || $effectiveProfile === '') {
            return true;
        }
        if (array_key_exists(ModuleDiKeyAggregator::DI_PROFILES_KEY, $defs)) {
            return ProfileAllowListMatcher::isAllowed(
                (array) $defs[ModuleDiKeyAggregator::DI_PROFILES_KEY], $effectiveProfile, false
            );
        }
        return self::isModuleAllowedForProfile(dirname($file), $effectiveProfile);
    }

    /** @param array<string, mixed> $definitions @param list<class-string> $validProviders */
    private static function discoverCoreProviderFiles(
        string $basePath, ?string $effectiveProfile, array &$definitions, array &$validProviders,
    ): void {
        $providerFiles = array_unique([
            ...(glob($basePath . '/src/Modules/*/*/*/Config/*ServiceProvider.php') ?: []),
            ...(glob($basePath . '/src/Modules/*/*/Config/*ServiceProvider.php') ?: []),
            ...(glob($basePath . '/src/Modules/*/Config/*ServiceProvider.php') ?: []),
        ]);
        natsort($providerFiles);
        foreach ($providerFiles as $file) {
            $class = self::resolveAndRequireProviderClass($file, $effectiveProfile, false);
            if ($class !== null) {
                $validProviders[] = $class;
                foreach (ModuleDiCacheStore::extractDefinitionsFromClass($class) as $key => $def) {
                    ModuleDiKeyAggregator::mergeEntry($definitions, (string) $key, $def, false, $file);
                }
            }
        }
    }

    /** @return class-string|null */
    private static function resolveAndRequireProviderClass(
        string $file, ?string $effectiveProfile, bool $isExtension,
    ): ?string {
        if (is_link($file) || !is_file($file)
            || ($isExtension && !self::isModuleAllowedForProfile(dirname($file), $effectiveProfile))
        ) {
            return null;
        }
        $class = ModuleDiCacheStore::resolveClassFromFile($file);
        if ($class !== null && !class_exists($class, false)) {
            require_once $file;
        }
        if ($class === null || !class_exists($class, false)) {
            return null;
        }

        return self::isProviderClassAllowed(dirname($file), $class, $effectiveProfile, $isExtension) ? $class : null;
    }

    /** @param class-string $class */
    private static function isProviderClassAllowed(
        string $configDir, string $class, ?string $effectiveProfile, bool $isExtension,
    ): bool {
        if ($effectiveProfile === null || $effectiveProfile === '') {
            return !$isExtension;
        }
        if (defined($class . '::PROVIDER_PROFILES')) {
            return ProfileAllowListMatcher::isAllowed(
                (array) constant($class . '::PROVIDER_PROFILES'), $effectiveProfile, false
            );
        }

        return self::isModuleAllowedForProfile($configDir, $effectiveProfile);
    }
}
