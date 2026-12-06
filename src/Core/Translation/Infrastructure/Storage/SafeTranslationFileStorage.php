<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Infrastructure\Storage;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use App\Core\Translation\Infrastructure\Source\TranslationSourceStamp;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;
use UnexpectedValueException;

/**
 * Enterprise Safe Translation File Storage Adapter.
 *
 * Enforces strict sandbox path resolution via SafeStoragePathResolver, dedicated lockfile
 * serialization for override read-modify-write mutations, and atomic temp-file + fflush + rename()
 * writes to prevent partial-file PHP ParseErrors under concurrent FPM traffic.
 *
 * @package App\Core\Translation\Infrastructure\Storage
 */
final class SafeTranslationFileStorage implements ResettableCacheInterface
{
    private const int MAX_FILE_CACHE = 48;

    /** @var array<string, array<string, string>> Bounded in-memory cached file catalogs. */
    private static array $fileCache = [];

    public static function resetMemoryState(): void
    {
        self::clearFileCache();
    }

    /**
     * Safely loads an associative translation catalog array from a sandboxed base directory.
     *
     * @return array<string, string>
     */
    public function loadCatalog(string $baseDir, string $locale, string $category): array
    {
        TranslationSecurityValidator::assertValidLocale($locale);
        TranslationSecurityValidator::assertValidCategory($category);

        $candidateBase = SafeStoragePathResolver::resolveWritable($baseDir, "{$locale}/{$category}.php");
        if ($candidateBase === null) {
            return [];
        }

        $localeDir = dirname($candidateBase);
        $cacheKey = "{$localeDir}/{$category}";
        if (isset(self::$fileCache[$cacheKey])) {
            return self::$fileCache[$cacheKey];
        }

        $merged = $this->readCatalogFromDisk($baseDir, $locale, $category, $localeDir);
        BoundedLruMap::put(self::$fileCache, $cacheKey, $merged, self::MAX_FILE_CACHE, self::class);

        return $merged;
    }

    /**
     * Safely persists key-value entry into an override catalog file using exclusive lockfile + atomic rename.
     */
    public function writeOverrideKey(
        string $overridesDir,
        string $locale,
        string $category,
        string $key,
        string $value
    ): void {
        TranslationSecurityValidator::assertValidLocale($locale);
        TranslationSecurityValidator::assertValidCategory($category);
        TranslationSecurityValidator::assertValidMessageKey($key);

        $this->ensureLocaleDirectoryExists($overridesDir, $locale);
        $relativePath = "{$locale}/{$category}.php";
        $safePath = SafeStoragePathResolver::resolveWritable($overridesDir, $relativePath);
        if ($safePath === null) {
            throw new UnexpectedValueException("Unsafe translation destination path for '{$relativePath}'.");
        }

        $this->withCategoryLock($safePath, $category, function () use (
            $overridesDir,
            $locale,
            $category,
            $safePath,
            $key,
            $value
        ): void {
            $localeDir = dirname($safePath);
            $catalog = $this->readCatalogFromDisk($overridesDir, $locale, $category, $localeDir);
            $catalog[$key] = $value;
            ksort($catalog);

            $this->persistArrayToFile($safePath, $catalog);
            TranslationSourceStamp::invalidate();
            BoundedLruMap::put(
                self::$fileCache,
                "{$localeDir}/{$category}",
                $catalog,
                self::MAX_FILE_CACHE,
                self::class
            );
        });
    }

    /**
     * Safely removes a key from an override catalog file using exclusive lockfile + atomic rename.
     */
    public function removeOverrideKey(string $overridesDir, string $locale, string $category, string $key): void
    {
        TranslationSecurityValidator::assertValidLocale($locale);
        TranslationSecurityValidator::assertValidCategory($category);
        TranslationSecurityValidator::assertValidMessageKey($key);

        $relativePath = "{$locale}/{$category}.php";
        $safePath = SafeStoragePathResolver::resolve($overridesDir, $relativePath);
        if ($safePath === null) {
            return;
        }
        $writablePath = SafeStoragePathResolver::resolveWritable($overridesDir, $relativePath);
        if ($writablePath === null) {
            return;
        }

        $this->withCategoryLock($writablePath, $category, function () use (
            $overridesDir,
            $locale,
            $category,
            $writablePath,
            $key
        ): void {
            $localeDir = dirname($writablePath);
            $catalog = $this->readCatalogFromDisk($overridesDir, $locale, $category, $localeDir);
            if (!isset($catalog[$key])) {
                return;
            }
            unset($catalog[$key]);

            $this->persistArrayToFile($writablePath, $catalog);
            TranslationSourceStamp::invalidate();
            BoundedLruMap::put(
                self::$fileCache,
                "{$localeDir}/{$category}",
                $catalog,
                self::MAX_FILE_CACHE,
                self::class
            );
        });
    }

    /**
     * Loads a pre-compiled flat translation dictionary from the cache directory if present.
     *
     * @return array<string, string>|null
     */
    public function loadCompiledCache(string $cacheDir, string $locale, string $category): ?array
    {
        if ($cacheDir === '' || !is_dir($cacheDir)) {
            return null;
        }

        TranslationSecurityValidator::assertValidLocale($locale);
        TranslationSecurityValidator::assertValidCategory($category);

        $safePath = SafeStoragePathResolver::resolve($cacheDir, "{$locale}_{$category}.php");
        if ($safePath === null || !is_file($safePath)) {
            return null;
        }

        if (!isset(self::$fileCache[$safePath])) {
            set_error_handler(static fn(): bool => true);
            try {
                /** @var mixed $data */
                $data = (static fn(string $file): mixed => include $file)($safePath);
            } finally {
                restore_error_handler();
            }
            if (is_array($data)) {
                BoundedLruMap::put(self::$fileCache, $safePath, $data, self::MAX_FILE_CACHE, self::class);
            }
        }

        return self::$fileCache[$safePath] ?? null;
    }

    /**
     * Writes a merged, pre-compiled translation dictionary into the cache directory atomically.
     *
     * @param array<string, string> $catalog
     */
    public function writeCompiledCache(string $cacheDir, string $locale, string $category, array $catalog): void
    {
        if ($cacheDir === '') {
            return;
        }

        TranslationSecurityValidator::assertValidLocale($locale);
        TranslationSecurityValidator::assertValidCategory($category);

        if (!is_dir($cacheDir)) {
            SafeDirectory::ensure($cacheDir, 0775);
        }

        $safePath = SafeStoragePathResolver::resolveWritable($cacheDir, "{$locale}_{$category}.php");
        if ($safePath === null) {
            return;
        }

        $this->persistArrayToFile($safePath, $catalog);
        BoundedLruMap::put(self::$fileCache, $safePath, $catalog, self::MAX_FILE_CACHE, self::class);
    }

    /**
     * Safely invalidates and unlinks a compiled translation cache file within cache directory.
     */
    public function deleteCompiledCache(string $cacheDir, string $locale, string $category): void
    {
        if ($cacheDir === '' || !is_dir($cacheDir)) {
            return;
        }

        TranslationSecurityValidator::assertValidLocale($locale);
        TranslationSecurityValidator::assertValidCategory($category);

        $safePath = SafeStoragePathResolver::resolve($cacheDir, "{$locale}_{$category}.php");
        if ($safePath !== null && is_file($safePath)) {
            unset(self::$fileCache[$safePath]);
            if (!unlink($safePath)) {
                error_log('[SafeTranslationFileStorage] Failed to unlink compiled cache: ' . $safePath);
            }
        }
    }

    /** Clears internal static array cache. */
    public static function clearFileCache(): void
    {
        self::$fileCache = [];
    }

    /** @return array<string, string> */
    private function readCatalogFromDisk(string $baseDir, string $locale, string $category, string $localeDir): array
    {
        $merged = [];
        $safePath = SafeStoragePathResolver::resolve($baseDir, "{$locale}/{$category}.php");
        if ($safePath !== null) {
            /** @var mixed $data */
            $data = (static fn(string $file): mixed => include $file)($safePath);
            $merged = is_array($data) ? $data : [];
        }

        $partFiles = glob("{$localeDir}/{$category}_part*.php") ?: [];
        natsort($partFiles);
        foreach ($partFiles as $partCandidate) {
            $baseName = basename($partCandidate);
            if (preg_match('/^' . preg_quote($category, '/') . '_part([2-9]|1\d|2[0-5])\.php$/', $baseName) !== 1) {
                continue;
            }
            $partPath = SafeStoragePathResolver::resolve($baseDir, "{$locale}/{$baseName}");
            if ($partPath === null) {
                continue;
            }
            /** @var mixed $partData */
            $partData = (static fn(string $file): mixed => include $file)($partPath);
            if (is_array($partData)) {
                $merged = array_replace($merged, $partData);
            }
        }

        return $merged;
    }

    private function ensureLocaleDirectoryExists(string $overridesDir, string $locale): void
    {
        if (!is_dir($overridesDir)) {
            SafeDirectory::ensure($overridesDir, 0775);
        }

        $realBase = realpath($overridesDir);
        if ($realBase === false) {
            throw new UnexpectedValueException("Overrides base directory does not exist: {$overridesDir}");
        }

        $localeDir = $realBase . DIRECTORY_SEPARATOR . $locale;
        if (!is_dir($localeDir)) {
            SafeDirectory::ensure($localeDir, 0775);
        }
    }

    private function withCategoryLock(string $targetFilePath, string $category, callable $callback): void
    {
        $lockPath = dirname($targetFilePath) . DIRECTORY_SEPARATOR . '.' . $category . '.lock';
        $handle = fopen($lockPath, 'cb');
        if ($handle === false) {
            throw new SafeFilesystemException("Unable to open translation lock file: {$lockPath}");
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new SafeFilesystemException("Unable to acquire exclusive lock on: {$lockPath}");
            }
            $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Atomically writes a PHP catalog array via sibling temp file + fflush + rename().
     *
     * @param array<string, string> $data
     */
    private function persistArrayToFile(string $filePath, array $data): void
    {
        $exported = var_export($data, true);
        $content = "<?php\n\ndeclare(strict_types=1);\n\n"
            . "/** @license For full copyright and license information, please see the LICENSE.md file. */\n\n"
            . "defined('AMMONLY_APP') || exit('Direct script access is forbidden.');\n\n"
            . "return {$exported};\n";

        $tmpPath = $filePath . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = fopen($tmpPath, 'wb');
        if ($handle === false) {
            throw new SafeFilesystemException("Unable to open temp translation file for writing: {$tmpPath}");
        }

        $written = false;
        try {
            $bytes = fwrite($handle, $content);
            $flushed = fflush($handle);
            $written = $bytes !== false && $bytes === strlen($content) && $flushed;
        } finally {
            fclose($handle);
        }

        if (!$written || !rename($tmpPath, $filePath)) {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
            throw new SafeFilesystemException("Failed to atomically persist translation catalog: {$filePath}");
        }

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($filePath, true);
        }
    }
}
