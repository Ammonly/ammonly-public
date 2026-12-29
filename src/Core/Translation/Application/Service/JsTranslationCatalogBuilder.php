<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use App\Core\Translation\Infrastructure\Source\TranslationSourceStamp;
use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;

/**
 * Builds a flat key-value translation catalog for frontend JavaScript consumption.
 */
final class JsTranslationCatalogBuilder implements ResettableCacheInterface
{
    public const string SURFACE_ADMIN = 'admin';
    public const string SURFACE_CMS = 'cms';

    /** @var list<string> Categories included in the CMS (`cms`) static JS dictionary. */
    public const array CMS_STATIC_CATEGORIES = [
        'cms', 'auth', 'inquiries', 'ai_copilot', 'msg', 'message',
    ];

    private const int MAX_LOCALE_CACHE = 8;
    private const int MAX_SCRIPT_KEYS = 512;
    private const int HEADER_PROBE_BYTES = 4096;
    private const string REL_TRANSLATIONS_DIR = '/resources/translations';

    /** @var array<string, array<string, string>> */
    private static array $cache = [];
    /** @var array<string, true> */
    private static array $registeredScriptKeys = [];
    /** @var array<string, int> */
    private static array $verifiedBundleMtimes = [];

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /** @var list<string> Categories included in the Panel/Workspace frontend JS dictionary. */
    private const array JS_CATEGORIES = [
        'app', 'menu', 'module', 'field', 'action', 'msg', 'message',
        'builder', 'shortcuts', 'security', 'profile', 'access',
        'calendar', 'picklist', 'section', 'filter', 'engine',
        'auth', 'dashboard', 'mapping', 'settings', 'inquiries', 'ai_copilot',
    ];

    /** Registers one or more translation keys required by client-side JavaScript on the current page. */
    public static function registerScriptKey(string ...$keys): void
    {
        foreach ($keys as $key) {
            $trimmed = trim($key);
            if ($trimmed !== '') {
                BoundedLruMap::put(self::$registeredScriptKeys, $trimmed, true, self::MAX_SCRIPT_KEYS, self::class);
            }
        }
    }

    /** @return list<string> */
    public static function getRegisteredScriptKeys(): array
    {
        return array_keys(self::$registeredScriptKeys);
    }

    /**
     * @param list<string> $categories
     * @return array<string, string>
     */
    public static function buildForCategories(
        string $locale, array $categories, ?string $translationsDir = null
    ): array {
        $full = self::build($locale, $translationsDir);
        if ($categories === [] && self::$registeredScriptKeys === []) {
            return $full;
        }

        $normCats = array_values(array_filter(array_map(
            static fn(string $c): string => strtolower(trim($c)), $categories
        )));
        $baseDir = $translationsDir ?? dirname(__DIR__, 5) . self::REL_TRANSLATIONS_DIR;
        if (is_dir($baseDir)) {
            $storage = new SafeTranslationFileStorage();
            $normLoc = self::normalizeLocale($locale);
            foreach (array_diff($normCats, self::JS_CATEGORIES) as $extraCat) {
                if (TranslationSecurityValidator::isValidCategory($extraCat)) {
                    self::mergeCategoryIntoDictionary($storage, $baseDir, $normLoc, $extraCat, $full);
                }
            }
        }
        $scoped = [];
        foreach ($full as $key => $val) {
            if (isset(self::$registeredScriptKeys[$key])) {
                $scoped[$key] = $val;
                continue;
            }
            $dotPos = strpos($key, '.');
            if ($dotPos !== false && in_array(substr($key, 0, $dotPos), $normCats, true)) {
                $scoped[$key] = $val;
                $shortKey = substr($key, $dotPos + 1);
                $scoped[$shortKey] ??= $val;
            }
        }

        return $scoped;
    }

    /** @return array<string, string> */
    public static function build(
        string $locale, ?string $translationsDir = null, string $surface = self::SURFACE_ADMIN
    ): array {
        $normLocale = self::normalizeLocale($locale);
        $normSurface = self::normalizeSurface($surface);
        $baseDir = $translationsDir ?? dirname(__DIR__, 5) . self::REL_TRANSLATIONS_DIR;
        $cacheKey = $normLocale . '|' . $normSurface . '|' . $baseDir;
        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }
        if (!is_dir($baseDir)) {
            return [];
        }

        $storage = new SafeTranslationFileStorage();
        $dictionary = [];
        $categories = $normSurface === self::SURFACE_CMS ? self::CMS_STATIC_CATEGORIES : self::JS_CATEGORIES;
        foreach ($categories as $cat) {
            self::mergeCategoryIntoDictionary($storage, $baseDir, $normLocale, $cat, $dictionary);
        }

        BoundedLruMap::put(self::$cache, $cacheKey, $dictionary, self::MAX_LOCALE_CACHE, self::class);

        return $dictionary;
    }

    private static function normalizeSurface(string $surface): string
    {
        return strtolower(trim($surface)) === self::SURFACE_CMS ? self::SURFACE_CMS : self::SURFACE_ADMIN;
    }

    private static function normalizeLocale(string $locale): string
    {
        $normLocale = TranslationSecurityValidator::normalizeLocale($locale);
        return ($normLocale !== '' && TranslationSecurityValidator::isValidLocale($normLocale)) ? $normLocale : 'en';
    }

    /** @param array<string, string> $dictionary */
    private static function mergeCategoryIntoDictionary(
        SafeTranslationFileStorage $storage,
        string $baseDir,
        string $normLocale,
        string $cat,
        array &$dictionary
    ): void {
        $enCatalog = $storage->loadCatalog($baseDir, 'en', $cat);
        $locCatalog = $normLocale === 'en' ? $enCatalog : $storage->loadCatalog($baseDir, $normLocale, $cat);

        foreach ($enCatalog as $key => $enText) {
            $strKey = (string) $key;
            $translated = (string) ($locCatalog[$strKey] ?? $enText);
            if ($translated === '' || self::hasInterpolation($strKey, $enText, $translated)) {
                continue;
            }
            $dictionary[$strKey] ??= $translated;
            $dictionary["{$cat}.{$strKey}"] = $translated;
            if ($enText !== '') {
                $dictionary[$enText] ??= $translated;
                $dictionary[self::asciiLower($enText)] ??= $translated;
            }
        }

        foreach ($locCatalog as $key => $locText) {
            $strKey = (string) $key;
            if ($locText === '' || self::hasInterpolation($strKey, $locText)) {
                continue;
            }
            $dictionary[$strKey] ??= $locText;
            $dictionary["{$cat}.{$strKey}"] = $locText;
        }
    }

    private static function hasInterpolation(string ...$values): bool
    {
        return array_any($values, static fn(string $value): bool => str_contains($value, '{{'));
    }

    public static function ensureStaticBundle(
        string $locale, string|bool|null $translationsDir = null, ?string $publicRoot = null,
        string $surface = self::SURFACE_ADMIN, bool $allowWrite = true
    ): ?string {
        if (is_bool($translationsDir)) {
            $allowWrite = $translationsDir;
            $translationsDir = null;
            if (
                $publicRoot !== null
                && in_array(strtolower(trim($publicRoot)), [self::SURFACE_ADMIN, self::SURFACE_CMS], true)
            ) {
                $surface = $publicRoot;
                $publicRoot = null;
            }
        }
        $normLocale = self::normalizeLocale($locale);
        $normSurface = self::normalizeSurface($surface);
        $baseDir = $translationsDir ?? dirname(__DIR__, 5) . self::REL_TRANSLATIONS_DIR;
        $pubDir = $publicRoot ?? dirname(__DIR__, 5) . '/public';
        $prefix = $normSurface === self::SURFACE_CMS ? 'i18n-cms-' : 'i18n-';
        $relPath = '/assets/vendor/ammonly/' . $prefix . $normLocale . '.min.js';
        $absFile = $pubDir . $relPath;

        if (self::isStaticBundleFresh($absFile, $baseDir, $normLocale)) {
            return $relPath;
        }
        $targetDir = dirname($absFile);
        if (!$allowWrite || !is_dir($targetDir) || !is_writable($targetDir)) {
            return self::isUsableExistingBundle($absFile) ? $relPath : null;
        }

        return self::writeBundleFile($normLocale, $normSurface, $baseDir, $absFile) ? $relPath : null;
    }

    private static function writeBundleFile(
        string $normLocale, string $normSurface, string $baseDir, string $absFile
    ): bool {
        $cacheKey = $normLocale . '|' . $normSurface . '|' . $baseDir;
        $hadCachedLocale = isset(self::$cache[$cacheKey]);
        $dictionary = self::build($normLocale, $baseDir, $normSurface);
        if ($dictionary === []) {
            return false;
        }
        $compacted = self::compactStaticDictionary($dictionary);
        unset($dictionary);

        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $json = json_encode($compacted, $flags);
        unset($compacted);
        if (!is_string($json)) {
            return false;
        }
        $banner = "/*! For full copyright and license information, please see the LICENSE.md file. */\n";
        $written = self::atomicWriteFile($absFile, $banner . "\"use strict\";\nglobalThis.__AMMONLY_I18N__={$json};\n");
        unset($json);
        if (!$hadCachedLocale) {
            unset(self::$cache[$cacheKey]);
            SafeTranslationFileStorage::clearFileCache();
        }
        if ($written) {
            clearstatcache(true, $absFile);
            BoundedLruMap::put(self::$verifiedBundleMtimes, $absFile, self::safeFileMtime($absFile), 16, self::class);
        }
        return $written;
    }

    private static function atomicWriteFile(string $absFile, string $payload): bool
    {
        $tmpFile = $absFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = fopen($tmpFile, 'wb');
        if ($handle === false) {
            error_log('[JsTranslationCatalogBuilder] Failed to open temp bundle file: ' . $tmpFile);
            return false;
        }
        $ok = false;
        try {
            $bytes = fwrite($handle, $payload);
            $ok = $bytes !== false && $bytes === strlen($payload) && fflush($handle);
        } finally {
            fclose($handle);
        }
        $renamed = $ok && SafeDirectory::chmodQuietly($tmpFile, 0644) && rename($tmpFile, $absFile);
        if (!$renamed) {
            error_log('[JsTranslationCatalogBuilder] Failed to atomically write bundle: ' . $absFile);
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
            return false;
        }
        SafeDirectory::chmodQuietly($absFile, 0644);
        return true;
    }

    private static function asciiLower(string $value): string
    {
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /** @param array<string, string> $dictionary @return array<string, string> */
    private static function compactStaticDictionary(array $dictionary): array
    {
        $out = [];
        foreach ($dictionary as $key => $val) {
            $strKey = (string) $key;
            $lower = self::asciiLower($strKey);
            $lowerVal = $dictionary[$lower] ?? null;
            $isRedundantMixedCase = $lower !== $strKey && $lowerVal === $val;
            $isRedundantIdentity = (
                $strKey === $val || (str_contains($strKey, ' ') && $lower === self::asciiLower($val))
            ) && ($lowerVal === null || $lowerVal === $val);
            $dotPos = strpos($strKey, '.');
            $rawKey = ($dotPos !== false && $dotPos > 0) ? substr($strKey, $dotPos + 1) : '';
            $rawVal = $rawKey !== '' ? ($dictionary[$rawKey] ?? $dictionary[self::asciiLower($rawKey)] ?? null) : null;
            if (!$isRedundantMixedCase && !$isRedundantIdentity && !($rawKey !== '' && $rawVal === $val)) {
                $out[$strKey] = $val;
            }
        }
        return $out;
    }

    private static function isUsableExistingBundle(string $absFile): bool
    {
        return is_file($absFile) && is_readable($absFile)
            && (filesize($absFile) ?: 0) > 64 && self::hasValidBundleHeader($absFile);
    }

    private static function isStaticBundleFresh(string $absFile, string $baseDir, string $locale): bool
    {
        if (!is_file($absFile) || !is_readable($absFile) || (filesize($absFile) ?: 0) <= 64) {
            return false;
        }
        $bundleMtime = self::safeFileMtime($absFile);
        $alreadyVerified = (self::$verifiedBundleMtimes[$absFile] ?? -1) === $bundleMtime
            || TranslationSourceStamp::isVerified($absFile, $bundleMtime);
        $appEnv = strtolower((string) ($_ENV['APP_ENV'] ?? (getenv('APP_ENV') ?: 'prod')));
        $skipSourceScan = $alreadyVerified && ($appEnv === 'prod' || $appEnv === 'production');
        $headerValid = $alreadyVerified || self::hasValidBundleHeader($absFile);
        if (!$headerValid || (!$skipSourceScan && self::hasNewerCatalogSource($baseDir, $locale, $bundleMtime))) {
            return false;
        }
        BoundedLruMap::put(self::$verifiedBundleMtimes, $absFile, $bundleMtime, 8, self::class);
        TranslationSourceStamp::rememberVerified($absFile, $bundleMtime);
        return true;
    }

    private static function hasNewerCatalogSource(string $baseDir, string $locale, int $bundleMtime): bool
    {
        foreach (array_unique(['en', $locale]) as $loc) {
            $locDir = $baseDir . '/' . $loc;
            if (is_dir($locDir) && self::hasNewerPhpFileInDir($locDir, $bundleMtime)) {
                return true;
            }
        }

        return false;
    }

    private static function hasNewerPhpFileInDir(string $locDir, int $bundleMtime): bool
    {
        return array_any(
            glob($locDir . '/*.php') ?: [],
            static fn(string $catFile): bool => is_file($catFile) && self::safeFileMtime($catFile) > $bundleMtime
        );
    }

    private static function hasValidBundleHeader(string $absFile): bool
    {
        if (!is_file($absFile) || !is_readable($absFile)) {
            return false;
        }
        $handle = fopen($absFile, 'rb');
        if ($handle === false) {
            error_log('[JsTranslationCatalogBuilder] Failed to open bundle for header check: ' . $absFile);
            return false;
        }
        try {
            $probe = fread($handle, self::HEADER_PROBE_BYTES);
            $text = is_string($probe) ? $probe : '';
        } finally {
            fclose($handle);
        }
        return str_contains($text, 'globalThis.__AMMONLY_I18N__=')
            && !str_contains($text, '<<<<<<<') && !str_contains($text, '=======') && !str_contains($text, '>>>>>>>');
    }

    private static function safeFileMtime(string $path): int
    {
        $mtime = file_exists($path) ? filemtime($path) : false;
        return $mtime !== false ? $mtime : 0;
    }

    public static function clearCache(): void
    {
        self::$cache = [];
        self::$registeredScriptKeys = [];
        self::$verifiedBundleMtimes = [];
    }
}
