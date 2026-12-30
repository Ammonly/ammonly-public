<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;

/**
 * Prepends an extension-first PSR-4 class overlay autoloader ahead of Composer's production classmap.
 *
 * Enforces the 5-tier priority cascade (`extensions/custom/` -> `extensions/<slug>/` -> `extensions/release/` -> Core)
 * while rejecting symlinks and path traversal vectors.
 */
final class ExtensionClassOverlayAutoloader implements ResettableCacheInterface
{
    public const string EXTENSIONS_SUBDIR = '/extensions';
    public const string SLUG_CUSTOM = 'custom';
    public const string SLUG_RELEASE = 'release';
    public const string ENV_SAFE_MODE = 'AMMONLY_EXTENSION_SAFE_MODE';

    private const string APP_PREFIX = 'App\\';
    private const string APP_MODULES_PREFIX = 'App\\Modules\\';
    private const string APP_PLUGINS_PREFIX = 'App\\Plugins\\';
    private const string APP_CUSTOM_PREFIX = 'App\\Custom\\';
    private const string SAFE_FQCN_PATTERN =
        '/\AApp\\\(?:[A-Za-z_\x80-\xff]\w*\\\)*[A-Za-z_\x80-\xff]\w*\z/';

    /** @var array<string, list<string>> */
    private static array $orderedDirsCache = [];

    /** @var array<string, list<array{prefix: string, dir: string, real_dir: string}>> */
    private static array $psr4RootsByBase = [];

    private static bool $autoloaderRegistered = false;

    private static ?\Closure $autoloadCallback = null;

    public static function resetMemoryState(): void
    {
        self::$orderedDirsCache = [];
    }

    /**
     * Clears cached roots and unregisters the SPL autoloader hook (used in isolated unit tests).
     */
    public static function unregister(): void
    {
        if (self::$autoloaderRegistered && self::$autoloadCallback !== null) {
            spl_autoload_unregister(self::$autoloadCallback);
            self::$autoloaderRegistered = false;
        }
        self::$psr4RootsByBase = [];
        self::$orderedDirsCache = [];
    }

    /**
     * Registers `basePath` extension source roots ahead of Composer's classmap autoloader when present.
     */
    public static function register(string $basePath): void
    {
        $normBase = self::normalizePath($basePath);
        $cacheKey = self::buildExtCacheKey($normBase);
        if (!isset(self::$psr4RootsByBase[$cacheKey])) {
            self::$psr4RootsByBase[$cacheKey] = self::discoverSourceRoots($normBase);
        }
        if (self::$psr4RootsByBase[$cacheKey] === []) {
            return;
        }
        RuntimeMemoryRegistry::register(self::class);
        if (!self::$autoloaderRegistered) {
            self::$autoloadCallback ??= static function (string $class): void {
                self::loadClass($class);
            };
            spl_autoload_register(self::$autoloadCallback, true, true);
            self::$autoloaderRegistered = true;
        }
    }

    /**
     * Returns true when `AMMONLY_EXTENSION_SAFE_MODE=1` disables `extensions/custom` and third-party overlays
     * so broken custom code never prevents administrative recovery in `panel`.
     */
    public static function isSafeModeEnabled(): bool
    {
        $raw = getenv(self::ENV_SAFE_MODE);
        if ($raw === false || $raw === '') {
            $raw = $_ENV[self::ENV_SAFE_MODE] ?? ($_SERVER[self::ENV_SAFE_MODE] ?? '');
        }
        $norm = strtolower(trim((string) $raw));

        return in_array($norm, ['1', 'true', 'yes', 'on'], true);
    }

    private static function buildExtCacheKey(string $normBase): string
    {
        $safeFlag = self::isSafeModeEnabled() ? ':safe1' : ':safe0';
        $extRoot = $normBase . self::EXTENSIONS_SUBDIR;
        if (is_link($extRoot) || !is_dir($extRoot)) {
            return $normBase . ':0' . $safeFlag;
        }
        $mtime = @filemtime($extRoot);

        return $normBase . ':' . (string) ($mtime !== false ? $mtime : 1) . $safeFlag;
    }

    /**
     * Returns existing extension directories ordered from highest priority (`custom`) to lowest (`release`).
     *
     * @return list<string>
     */
    public static function orderedExtensionDirs(string $basePath): array
    {
        $normBase = self::normalizePath($basePath);
        $extRoot = $normBase . self::EXTENSIONS_SUBDIR;
        if (is_link($extRoot) || !is_dir($extRoot)) {
            return [];
        }
        $safeMode = self::isSafeModeEnabled();
        $cacheKey = $normBase . ':' . (string) (@filemtime($extRoot) ?: 1) . ($safeMode ? ':safe1' : ':safe0');
        if (isset(self::$orderedDirsCache[$cacheKey])) {
            return self::$orderedDirsCache[$cacheKey];
        }

        return self::$orderedDirsCache[$cacheKey] = self::scanOrderedExtensionSubdirs($extRoot, $safeMode);
    }

    /** @return list<string> */
    private static function scanOrderedExtensionSubdirs(string $extRoot, bool $safeMode = false): array
    {
        $entries = scandir($extRoot);
        if (!is_array($entries)) {
            return [];
        }

        $customDir = null;
        $releaseDir = null;
        $middleDirs = [];
        foreach ($entries as $entry) {
            $candidate = $extRoot . '/' . $entry;
            if (!self::isValidSubdirEntry($entry, $candidate)) {
                continue;
            }
            if ($safeMode && $entry !== self::SLUG_RELEASE) {
                continue;
            }
            match ($entry) {
                self::SLUG_CUSTOM  => $customDir = $candidate,
                self::SLUG_RELEASE => $releaseDir = $candidate,
                default            => $middleDirs[$entry] = $candidate,
            };
        }
        ksort($middleDirs, SORT_STRING);

        return array_values(array_filter([
            $customDir,
            ...array_values($middleDirs),
            $releaseDir,
        ]));
    }

    private static function isValidSubdirEntry(string $entry, string $candidate): bool
    {
        return $entry !== '.' && $entry !== '..' && !str_starts_with($entry, '.')
            && !is_link($candidate) && is_dir($candidate);
    }

    /**
     * Returns extension directories ordered from lowest priority (`release`) to highest (`custom`) for `array_replace`.
     *
     * @return list<string>
     */
    public static function mergeOrderedExtensionDirs(string $basePath): array
    {
        return array_reverse(self::orderedExtensionDirs($basePath));
    }

    /**
     * Attempts to load an `App\*` class from registered extension overlay roots.
     */
    public static function loadClass(string $class): bool
    {
        if (!str_starts_with($class, self::APP_PREFIX) || preg_match(self::SAFE_FQCN_PATTERN, $class) !== 1) {
            return false;
        }

        foreach (self::$psr4RootsByBase as $roots) {
            $resolved = self::resolveClassFileInRoots($class, $roots);
            if ($resolved !== null) {
                require_once $resolved;

                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{prefix: string, dir: string, real_dir: string}> $roots
     */
    private static function resolveClassFileInRoots(string $class, array $roots): ?string
    {
        foreach ($roots as $mapping) {
            if (!str_starts_with($class, $mapping['prefix'])) {
                continue;
            }
            $relClass = substr($class, strlen($mapping['prefix']));
            if ($relClass === '') {
                continue;
            }
            $candidate = $mapping['dir'] . '/' . str_replace('\\', '/', $relClass) . '.php';
            if (is_link($candidate) || !is_file($candidate)) {
                continue;
            }
            $realCandidate = realpath($candidate);
            if ($realCandidate !== false && self::isInsideRealRoot($realCandidate, $mapping['real_dir'])) {
                return $realCandidate;
            }
        }

        return null;
    }

    /**
     * @return list<array{prefix: string, dir: string, real_dir: string}>
     */
    private static function discoverSourceRoots(string $normBase): array
    {
        $roots = [];
        foreach (self::orderedExtensionDirs($normBase) as $extDir) {
            self::appendCandidateMapping($roots, self::APP_PREFIX, $extDir . '/overlay/src');
            self::appendCandidateMapping($roots, self::APP_PREFIX, $extDir . '/src');
            self::appendCandidateMapping($roots, self::APP_MODULES_PREFIX, $extDir . '/overlay/Modules');
            self::appendCandidateMapping($roots, self::APP_MODULES_PREFIX, $extDir . '/Modules');
            self::appendCandidateMapping($roots, self::APP_PLUGINS_PREFIX, $extDir . '/overlay/Plugins');
            self::appendCandidateMapping($roots, self::APP_PLUGINS_PREFIX, $extDir . '/Plugins');
            if (basename($extDir) === self::SLUG_CUSTOM) {
                self::appendCandidateMapping($roots, self::APP_CUSTOM_PREFIX, $extDir);
            }
        }

        return $roots;
    }

    /**
     * @param list<array{prefix: string, dir: string, real_dir: string}> $roots
     */
    private static function appendCandidateMapping(array &$roots, string $prefix, string $candidateDir): void
    {
        if (is_link($candidateDir) || !is_dir($candidateDir)) {
            return;
        }
        $realDir = realpath($candidateDir);
        if ($realDir === false) {
            return;
        }
        if ($prefix === self::APP_CUSTOM_PREFIX && !self::hasPhpFilesShallow($candidateDir)) {
            return;
        }
        $roots[] = ['prefix' => $prefix, 'dir' => $candidateDir, 'real_dir' => $realDir];
    }

    private static function hasPhpFilesShallow(string $dir): bool
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) || str_ends_with(strtolower($entry), '.php')) {
                return true;
            }
        }

        return false;
    }

    private static function isInsideRealRoot(string $realCandidate, string $realRoot): bool
    {
        $cand = str_replace('\\', '/', $realCandidate);
        $root = rtrim(str_replace('\\', '/', $realRoot), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $cand = strtolower($cand);
            $root = strtolower($root);
        }

        return str_starts_with($cand, $root . '/');
    }

    private static function normalizePath(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
