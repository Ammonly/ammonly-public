<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Registry for discovering and aggregating Dependency Injection definitions from domain modules.
 */
final class ModuleDiRegistry implements ResettableCacheInterface
{
    /** @var array<string, array<string, mixed>> In-memory cache for resolved definitions. */
    private static array $memoryCache = [];

    /** @var array<string, array<string, mixed>> Bounded cache of parsed module.php manifests. */
    private static array $manifestCache = [];

    public static function clearCache(): void
    {
        self::$memoryCache = [];
        self::$manifestCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /**
     * Loads aggregated DI definitions from all discovered module configuration files and providers.
     *
     * @return array<string, mixed>
     */
    public static function loadModuleDefinitions(string $basePath, ?string $activeProfile = null): array
    {
        $profile = $activeProfile ?? (getenv('APP_PROFILE') ?: ($_ENV['APP_PROFILE'] ?? null));
        $effectiveProfile = $profile !== null && $profile !== '' ? (string) $profile : null;
        $profileSuffix = $effectiveProfile ?? 'default';
        if (preg_match('/^[a-z0-9_-]+$/i', $profileSuffix) !== 1) {
            throw new InvalidArgumentException('Invalid DI profile suffix.');
        }
        $memoryKey = hash('sha256', $basePath) . '_' . $profileSuffix;

        if (isset(self::$memoryCache[$memoryKey])) {
            return self::$memoryCache[$memoryKey];
        }

        $cacheDir = $basePath . '/storage/runtime/cache';
        $cacheFileName = 'module_di_' . $profileSuffix . '.php';
        $cacheFile = SafeStoragePathResolver::resolveWritable($cacheDir, $cacheFileName);

        if ($cacheFile !== null && is_file($cacheFile)) {
            $definitions = self::loadFromCompiledCache($cacheFile);
            if ($definitions !== null) {
                BoundedLruMap::put(self::$memoryCache, $memoryKey, $definitions, 8, self::class);
                return $definitions;
            }
        }

        $result = self::discoverAndLoadDefinitions($basePath, $effectiveProfile);

        if ($cacheFile !== null && is_dir($cacheDir) && is_writable($cacheDir)) {
            self::writeCompiledCacheAtomically($cacheFile, $result['di_files'], $result['providers']);
        }

        self::$manifestCache = [];
        BoundedLruMap::put(self::$memoryCache, $memoryKey, $result['definitions'], 8, self::class);

        return $result['definitions'];
    }

    /**
     * @param list<string> $diFiles
     * @param list<class-string> $providers
     */
    private static function writeCompiledCacheAtomically(string $cacheFile, array $diFiles, array $providers): void
    {
        $meta = ['di_files' => $diFiles, 'providers' => $providers];
        $content = "<?php\n\nreturn " . var_export($meta, true) . ";\n";
        $tmpFile = $cacheFile . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $written = file_put_contents($tmpFile, $content, LOCK_EX);
        if ($written === false) {
            error_log('[ModuleDiRegistry] Failed to write temporary DI cache file: ' . $tmpFile);
            return;
        }
        if (!rename($tmpFile, $cacheFile)) {
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
            error_log('[ModuleDiRegistry] Failed to promote compiled DI cache file: ' . $cacheFile);
        }
    }

    /** @return array<string, mixed>|null */
    private static function loadFromCompiledCache(string $cacheFile): ?array
    {
        try {
            /** @var mixed $meta */
            $meta = (static fn(string $f): mixed => include $f)($cacheFile);
            if (!is_array($meta) || !isset($meta['di_files'], $meta['providers'])) {
                return null;
            }

            $definitions = [];
            self::loadCachedDiFiles($meta['di_files'], $definitions);
            self::loadCachedProviders($meta['providers'], $definitions);

            return $definitions;
        } catch (\Exception $e) {
            error_log('[ModuleDiRegistry] Failed to load compiled cache: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @param list<string> $files
     * @param array<string, mixed> $definitions
     * @param-out array<string, mixed> $definitions
     */
    private static function loadCachedDiFiles(array $files, array &$definitions): void
    {
        foreach ($files as $file) {
            if (!file_exists($file)) {
                continue;
            }
            /** @var mixed $defs */
            $defs = (static fn(string $f): mixed => include $f)($file);
            if (is_array($defs)) {
                foreach ($defs as $key => $def) {
                    $definitions[(string) $key] = $def;
                }
            }
        }
    }

    /**
     * @param list<class-string> $providers
     * @param array<string, mixed> $definitions
     */
    private static function loadCachedProviders(array $providers, array &$definitions): void
    {
        foreach ($providers as $class) {
            if (!class_exists($class)) {
                continue;
            }
            foreach (self::extractDefinitionsFromClass($class) as $key => $def) {
                $definitions[$key] = $def;
            }
        }
    }

    public static function isModuleAllowedForProfile(string $configDir, ?string $activeProfile): bool
    {
        if ($activeProfile === null || $activeProfile === '') {
            return true;
        }

        $manifestAllowed = self::checkManifestAllowed($configDir, $activeProfile);
        if ($manifestAllowed !== null) {
            return $manifestAllowed;
        }

        $tier = AppTier::tryFromProfile($activeProfile);
        $norm = str_replace('\\', '/', $configDir);
        $isCrm = $tier !== null ? $tier->isCrm() : $activeProfile === 'user';
        $isPanel = $tier !== null ? $tier->isPanel() : $activeProfile === 'admin';
        $userDisallowed = str_contains($norm, '/Modules/User/') && !$isCrm;
        $adminDisallowed = str_contains($norm, '/Modules/Admin/') && !$isPanel;

        return !$userDisallowed && !$adminDisallowed;
    }

    private static function checkManifestAllowed(string $configDir, string $activeProfile): ?bool
    {
        $manifestPath = $configDir . '/module.php';
        if (!file_exists($manifestPath)) {
            return null;
        }

        if (!array_key_exists($manifestPath, self::$manifestCache)) {
            $loaded = (static fn(string $f): mixed => include $f)($manifestPath);
            BoundedLruMap::put(self::$manifestCache, $manifestPath, is_array($loaded) ? $loaded : [], 256, self::class);
        }

        $manifest = self::$manifestCache[$manifestPath];
        $allowed = (array) ($manifest['profiles'] ?? $manifest['allowed_profiles'] ?? []);
        if (!empty($allowed)) {
            return in_array($activeProfile, $allowed, true);
        }

        return null;
    }

    /**
     * @return array{definitions: array<string, mixed>, di_files: list<string>, providers: list<class-string>}
     */
    private static function discoverAndLoadDefinitions(string $basePath, ?string $effectiveProfile): array
    {
        $definitions = [];
        $validDiFiles = [];
        $validProviders = [];

        self::discoverDiFiles($basePath, $effectiveProfile, $definitions, $validDiFiles);
        self::discoverProviderFiles($basePath, $effectiveProfile, $definitions, $validProviders);
        RuntimeMemoryRegistry::register(self::class);

        return [
            'definitions' => $definitions,
            'di_files'    => array_values($validDiFiles),
            'providers'   => array_values($validProviders),
        ];
    }

    /**
     * @param array<string, mixed> $definitions
     * @param-out array<string, mixed> $definitions
     * @param list<string> $validDiFiles
     * @param-out list<string> $validDiFiles
     */
    private static function discoverDiFiles(
        string $basePath,
        ?string $effectiveProfile,
        array &$definitions,
        array &$validDiFiles
    ): void {
        $diFiles = array_unique([
            ...(glob($basePath . '/src/Modules/*/*/Config/di.php') ?: []),
            ...(glob($basePath . '/src/Modules/*/Config/di.php') ?: []),
            ...self::globExtensionModuleConfigFiles($basePath, $effectiveProfile, 'di.php'),
        ]);
        natsort($diFiles);

        foreach ($diFiles as $file) {
            if (!self::isModuleAllowedForProfile(dirname($file), $effectiveProfile)) {
                continue;
            }
            /** @var mixed $defs */
            $defs = (static fn(string $f): mixed => include $f)($file);
            if (is_array($defs)) {
                foreach ($defs as $key => $def) {
                    $definitions[(string) $key] = $def;
                }
                $validDiFiles[] = $file;
            }
        }
    }

    /**
     * @param array<string, mixed> $definitions
     * @param list<class-string> $validProviders
     */
    private static function discoverProviderFiles(
        string $basePath,
        ?string $effectiveProfile,
        array &$definitions,
        array &$validProviders
    ): void {
        $providerFiles = array_unique([
            ...(glob($basePath . '/src/Modules/*/*/Config/*ServiceProvider.php') ?: []),
            ...(glob($basePath . '/src/Modules/*/Config/*ServiceProvider.php') ?: []),
            ...self::globExtensionModuleConfigFiles($basePath, $effectiveProfile, '*ServiceProvider.php'),
        ]);
        natsort($providerFiles);

        foreach ($providerFiles as $file) {
            if (!self::isModuleAllowedForProfile(dirname($file), $effectiveProfile)) {
                continue;
            }
            $class = self::resolveClassFromFile($file);
            if ($class !== null && !class_exists($class, false)) {
                require_once $file;
            }
            if ($class !== null && class_exists($class, false)) {
                $validProviders[] = $class;
                foreach (self::extractDefinitionsFromClass($class) as $key => $def) {
                    $definitions[$key] = $def;
                }
            }
        }
    }

    /** @return list<string> */
    private static function globExtensionModuleConfigFiles(
        string $basePath,
        ?string $effectiveProfile,
        string $filenamePattern,
    ): array {
        $roots = [
            ...TierRegistry::extensionTierModuleDirs($basePath, $effectiveProfile),
            ...(glob($basePath . '/extensions/*/overlay/Modules', GLOB_ONLYDIR) ?: []),
        ];
        $found = [];
        foreach ($roots as $modRoot) {
            array_push(
                $found,
                ...(glob($modRoot . '/*/*/Config/' . $filenamePattern) ?: []),
                ...(glob($modRoot . '/*/Config/' . $filenamePattern) ?: []),
            );
        }

        return $found;
    }

    /**
     * @param class-string $class
     * @return array<string, mixed>
     */
    private static function extractDefinitionsFromClass(string $class): array
    {
        if (method_exists($class, 'definitions')) {
            $res = $class::definitions();
            return is_array($res) ? $res : [];
        }

        if (method_exists($class, 'getDefinitions')) {
            return self::invokeGetDefinitions($class);
        }

        return [];
    }

    /**
     * @param class-string $class
     * @return array<string, mixed>
     */
    private static function invokeGetDefinitions(string $class): array
    {
        $reflection = new \ReflectionMethod($class, 'getDefinitions');
        if ($reflection->isStatic()) {
            $res = $class::getDefinitions();
            return is_array($res) ? $res : [];
        }

        if ($reflection->isPublic() && $reflection->getNumberOfRequiredParameters() === 0) {
            $instance = new $class();
            $res = $instance->getDefinitions();
            return is_array($res) ? $res : [];
        }

        return [];
    }

    /**
     * Resolves fully qualified class name from PHP source file path.
     *
     * @param string $filePath Absolute file path.
     * @return class-string|null
     */
    private static function resolveClassFromFile(string $filePath): ?string
    {
        $content = file_get_contents($filePath);
        if ($content === false) {
            return null;
        }

        $namespace = null;
        if (preg_match('/namespace\s+([^;]+);/', $content, $matches)) {
            $namespace = trim($matches[1]);
        }

        $className = null;
        if (preg_match('/(?:final\s+)?class\s+(\w+)/', $content, $matches)) {
            $className = trim($matches[1]);
        }

        if ($namespace !== null && $className !== null) {
            /** @var class-string */
            return $namespace . '\\' . $className;
        }

        return null;
    }
}
