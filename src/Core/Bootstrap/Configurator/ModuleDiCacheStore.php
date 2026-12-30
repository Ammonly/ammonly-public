<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use JsonException;
use ReflectionMethod;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persists and validates compiled module DI discovery metadata as non-executable JSON.
 */
final class ModuleDiCacheStore
{
    private const int CACHE_FILE_MODE = 0640;
    private const int CACHE_DIR_MODE = 0750;
    private const int JSON_MAX_DEPTH = 16;

    /** @var list<string> Allowed relative directory prefixes under base path for cached DI files. */
    private const array ALLOWED_DI_PREFIXES = ['src/Modules/', 'src/Plugins/', 'extensions/'];

    /** Strict allowlist for cached ServiceProvider class names. */
    private const string ALLOWED_PROVIDER_REGEX =
        '/\AApp\\\\(?:Modules|Plugins|Custom|Extensions|Core)\\\\(?:[A-Za-z_]\w*\\\\)*[A-Za-z_]\w*ServiceProvider\z/';

    public static function resolveCacheFile(string $basePath, string $profileSuffix): ?string
    {
        $cacheDir = $basePath . '/storage/runtime/cache';

        return SafeStoragePathResolver::resolveWritable($cacheDir, 'module_di_' . $profileSuffix . '.json');
    }

    /**
     * @param list<string>       $diFiles
     * @param list<class-string> $providers
     */
    public static function write(string $cacheFile, array $diFiles, array $providers, string $basePath): void
    {
        $safeFiles = array_values(array_filter(
            $diFiles,
            static fn(string $file): bool => self::isAllowedDiFile($file, $basePath)
        ));
        $safeProviders = array_values(array_filter(
            $providers,
            static fn(string $class): bool => self::isAllowedProviderClass($class)
        ));

        try {
            $content = json_encode(
                ['di_files' => $safeFiles, 'providers' => $safeProviders],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException $e) {
            error_log('[ModuleDiCacheStore] Failed to encode compiled DI cache: ' . $e->getMessage());

            return;
        }

        if (!SafeDirectory::writeFileAtomically($cacheFile, $content, self::CACHE_FILE_MODE, self::CACHE_DIR_MODE)) {
            error_log('[ModuleDiCacheStore] Failed to promote compiled DI cache file: ' . $cacheFile);
        }
    }

    /**
     * Reads and validates JSON DI cache entries, failing closed (null) on tamper or corruption.
     *
     * @return array{di_files: list<string>, providers: list<class-string>}|null
     */
    public static function read(string $cacheFile, string $basePath): ?array
    {
        if ($cacheFile === '' || is_link($cacheFile) || !is_file($cacheFile)) {
            return null;
        }
        $apcuKey = self::buildApcuCacheKey($cacheFile, $basePath);
        $cached = self::fetchFromApcu($apcuKey);
        if ($cached !== null) {
            return $cached;
        }

        $raw = SafeDirectory::readFileQuietly($cacheFile);
        $meta = ($raw !== null && $raw !== '') ? self::decodeJsonMeta($raw) : null;
        $diFiles = $meta !== null ? self::validateDiFiles($meta['di_files'], $basePath) : null;
        $providers = $meta !== null ? self::validateProviders($meta['providers']) : null;
        $validated = ($diFiles !== null && $providers !== null)
            ? ['di_files' => $diFiles, 'providers' => $providers]
            : null;
        if ($validated !== null && $apcuKey !== null) {
            apcu_store($apcuKey, $validated, 300);
        }

        return $validated;
    }

    /** @return array{di_files: list<string>, providers: list<class-string>}|null */
    private static function fetchFromApcu(?string $apcuKey): ?array
    {
        if ($apcuKey === null) {
            return null;
        }
        $hit = false;
        $cached = apcu_fetch($apcuKey, $hit);

        /** @var array{di_files: list<string>, providers: list<class-string>}|null */
        return ($hit && is_array($cached) && is_array($cached['di_files'] ?? null)) ? $cached : null;
    }

    private static function buildApcuCacheKey(string $cacheFile, string $basePath): ?string
    {
        $enabled = PHP_SAPI !== 'cli'
            && function_exists('apcu_fetch')
            && function_exists('apcu_store')
            && (function_exists('apcu_enabled')
                ? apcu_enabled()
                : filter_var((string) ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN));
        if (!$enabled) {
            return null;
        }
        $mtime = (int) (filemtime($cacheFile) ?: 0);
        $fsize = (int) (filesize($cacheFile) ?: 0);

        return 'ammonly:mod_di:v1:' . hash('sha256', $basePath . '|' . $cacheFile) . ':' . $mtime . ':' . $fsize;
    }

    /** @return array{di_files: array<mixed>, providers: array<mixed>}|null */
    private static function decodeJsonMeta(string $raw): ?array
    {
        try {
            $decoded = json_decode($raw, true, self::JSON_MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            error_log('[ModuleDiCacheStore] Failed to decode compiled DI cache: ' . $e->getMessage());

            return null;
        }

        return (is_array($decoded) && is_array($decoded['di_files'] ?? null) && is_array($decoded['providers'] ?? null))
            ? ['di_files' => $decoded['di_files'], 'providers' => $decoded['providers']]
            : null;
    }

    public static function isAllowedDiFile(string $file, string $basePath): bool
    {
        $normFile = str_replace('\\', '/', $file);
        $basicValid = $file !== ''
            && !str_contains($file, "\0")
            && preg_match('#(?:^|/)\.\.(?:/|$)#', $normFile) !== 1
            && basename($normFile) === 'di.php'
            && !is_link($file)
            && is_file($file);

        return $basicValid && self::isDiFileWithinAllowlist($file, $normFile, $basePath);
    }

    private static function isDiFileWithinAllowlist(string $file, string $normFile, string $basePath): bool
    {
        $realBase = realpath($basePath);
        $realFile = realpath($file);
        if ($realBase === false || $realFile === false) {
            return false;
        }

        $basePrefix = rtrim(str_replace('\\', '/', $realBase), '/') . '/';
        $realFileNorm = str_replace('\\', '/', $realFile);
        $normBasePrefix = rtrim(str_replace('\\', '/', $basePath), '/') . '/';
        $fileCmp = DIRECTORY_SEPARATOR === '\\' ? strtolower($normFile) : $normFile;
        $baseCmp = DIRECTORY_SEPARATOR === '\\' ? strtolower($normBasePrefix) : $normBasePrefix;

        return self::hasAllowedPrefix($realFileNorm, $basePrefix)
            && str_starts_with($fileCmp, $baseCmp)
            && !self::hasSymlinkSegment(substr($normFile, strlen($normBasePrefix)), $basePath);
    }

    public static function isAllowedProviderClass(string $class): bool
    {
        return preg_match(self::ALLOWED_PROVIDER_REGEX, $class) === 1;
    }

    /**
     * @param array<mixed> $entries
     * @return list<string>|null
     */
    private static function validateDiFiles(array $entries, string $basePath): ?array
    {
        $valid = [];
        foreach ($entries as $entry) {
            if (!is_string($entry) || !self::isAllowedDiFile($entry, $basePath)) {
                return null;
            }
            $valid[] = $entry;
        }

        return $valid;
    }

    /**
     * @param array<mixed> $entries
     * @return list<class-string>|null
     */
    private static function validateProviders(array $entries): ?array
    {
        $valid = [];
        foreach ($entries as $entry) {
            if (!is_string($entry) || !self::isAllowedProviderClass($entry)) {
                return null;
            }
            /** @var class-string $entry */
            $valid[] = $entry;
        }

        return $valid;
    }

    private static function hasAllowedPrefix(string $realFileNorm, string $basePrefix): bool
    {
        $fileCmp = DIRECTORY_SEPARATOR === '\\' ? strtolower($realFileNorm) : $realFileNorm;
        $baseCmp = DIRECTORY_SEPARATOR === '\\' ? strtolower($basePrefix) : $basePrefix;

        foreach (self::ALLOWED_DI_PREFIXES as $prefix) {
            $prefixCmp = DIRECTORY_SEPARATOR === '\\' ? strtolower($prefix) : $prefix;
            if (str_starts_with($fileCmp, $baseCmp . $prefixCmp)) {
                return true;
            }
        }

        return false;
    }

    private static function hasSymlinkSegment(string $relativePath, string $basePath): bool
    {
        $cursor = rtrim(str_replace('\\', '/', $basePath), '/');
        foreach (explode('/', ltrim($relativePath, '/')) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $cursor .= '/' . $segment;
            if (is_link($cursor)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extracts definitions from a `ServiceProviderInterface` or legacy provider class.
     *
     * @param class-string $class
     * @return array<string, mixed>
     */
    public static function extractDefinitionsFromClass(string $class): array
    {
        $result = null;
        if (method_exists($class, 'definitions')) {
            $result = $class::definitions();
        } elseif (method_exists($class, 'getDefinitions')) {
            $ref = new ReflectionMethod($class, 'getDefinitions');
            if ($ref->isStatic()) {
                $result = $class::getDefinitions();
            } elseif ($ref->isPublic() && $ref->getNumberOfRequiredParameters() === 0) {
                $result = (new $class())->getDefinitions();
            }
        }

        return is_array($result) ? $result : [];
    }

    /** @return class-string|null */
    public static function resolveClassFromFile(string $filePath): ?string
    {
        $content = SafeDirectory::readFileQuietly($filePath);
        if ($content === null || $content === '') {
            return null;
        }
        $ns = preg_match('/namespace\s+([^;]+);/', $content, $mNs) === 1 ? trim($mNs[1]) : null;
        $cls = preg_match('/(?:final\s+)?class\s+(\w+)/', $content, $mCls) === 1 ? trim($mCls[1]) : null;

        /** @var class-string|null */
        return ($ns !== null && $cls !== null) ? ($ns . '\\' . $cls) : null;
    }
}
