<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Infrastructure\Source;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;

/**
 * Fingerprint of every translation source file of one tier (global, module, extension and override catalogs).
 *
 * Compiled catalogs and the static JS bundle are valid exactly as long as this stamp does not change. Computing it
 * means listing the source files, so the result is shared between PHP-FPM workers through APCu for a short time;
 * every writer of a translation file calls invalidate(), which makes all workers recompute on their next request.
 * Without APCu (CLI, tests) the stamp is computed once per process.
 *
 * @package App\Core\Translation\Infrastructure\Source
 */
final class TranslationSourceStamp
{
    public const int SHARED_TTL_SECONDS = 60;
    public const int VERIFIED_TTL_SECONDS = 300;
    private const string EPOCH_KEY = 'ammonly_i18n_source_epoch';
    private const string DIR_PREFIX = 'src-';

    /** @var array<string, string> */
    private static array $memo = [];

    public function __construct(
        private readonly string $globalTranslationsDir,
        private readonly string $overridesDir = '',
        private readonly string $modulesBasePath = '',
    ) {
    }

    /** Returns the current fingerprint (16 hex characters). */
    public function current(): string
    {
        $dirs = [$this->globalTranslationsDir, $this->overridesDir, $this->modulesBasePath];
        $scope = hash('xxh3', implode('|', $dirs));
        $key = 'ammonly_i18n_source_stamp:' . self::epoch() . ':' . $scope;
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        $shared = self::sharedCacheAvailable() ? apcu_fetch($key) : false;
        if (!is_string($shared) || $shared === '') {
            $shared = $this->compute();
            if (self::sharedCacheAvailable()) {
                apcu_store($key, $shared, self::SHARED_TTL_SECONDS);
            }
        }

        return self::$memo[$key] = $shared;
    }

    /**
     * Returns the compiled-catalog directory that belongs to the current stamp and safely prunes older stamp
     * directories under a non-blocking lock without emitting PHP warnings when concurrent PHP-FPM workers race.
     */
    public function compiledCatalogDir(string $cacheBaseDir): string
    {
        $base = rtrim($cacheBaseDir, '/' . chr(92));
        $current = $base . '/' . self::DIR_PREFIX . $this->current();
        if (!is_dir($current)) {
            self::pruneStaleDirectoriesUnderLock($base, $current);
        }

        return $current;
    }

    private static function pruneStaleDirectoriesUnderLock(string $base, string $current): void
    {
        set_error_handler(static fn(): bool => true);
        try {
            $lockFp = is_dir($base) ? fopen($base . '/.stamp_prune.lock', 'cb') : false;
            if ($lockFp !== false && !flock($lockFp, LOCK_EX | LOCK_NB)) {
                fclose($lockFp);
                return;
            }
            try {
                foreach (glob($base . '/' . self::DIR_PREFIX . '*', GLOB_ONLYDIR) ?: [] as $stale) {
                    if ($stale !== $current) {
                        self::pruneDirectoryQuietly($stale);
                    }
                }
            } finally {
                if ($lockFp !== false) {
                    flock($lockFp, LOCK_UN);
                    fclose($lockFp);
                }
            }
        } finally {
            restore_error_handler();
        }
    }

    private static function pruneDirectoryQuietly(string $dir): void
    {
        foreach (glob($dir . '/*.{php,tmp}', GLOB_BRACE) ?: [] as $entry) {
            if (is_file($entry)) {
                unlink($entry);
            }
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }

    /** Called by every writer of a translation source file. */
    public static function invalidate(): void
    {
        self::$memo = [];
        if (self::sharedCacheAvailable()) {
            apcu_add(self::EPOCH_KEY, 1);
            apcu_inc(self::EPOCH_KEY);
        }
    }

    /** Monotonic counter bumped by invalidate(); lets other caches (the JS bundle) notice a source change. */
    public static function epoch(): int
    {
        $epoch = self::sharedCacheAvailable() ? apcu_fetch(self::EPOCH_KEY) : false;

        return is_int($epoch) ? $epoch : 1;
    }

    /**
     * Tells whether a derived artifact (for example the static JS bundle at a given mtime) was already verified
     * against the translation sources by any worker since the last invalidate().
     */
    public static function isVerified(string $artifact, int $version): bool
    {
        return self::sharedCacheAvailable() && apcu_fetch(self::verifiedKey($artifact)) === $version;
    }

    public static function rememberVerified(string $artifact, int $version): void
    {
        if (self::sharedCacheAvailable()) {
            apcu_store(self::verifiedKey($artifact), $version, self::VERIFIED_TTL_SECONDS);
        }
    }

    private static function verifiedKey(string $artifact): string
    {
        return 'ammonly_i18n_verified:' . self::epoch() . ':' . hash('xxh3', $artifact);
    }

    public static function resetMemoryState(): void
    {
        self::$memo = [];
    }

    public static function sharedCacheAvailable(): bool
    {
        return PHP_SAPI !== 'cli' && function_exists('apcu_enabled') && apcu_enabled();
    }

    private function compute(): string
    {
        $state = [];
        foreach ($this->sourceFilePatterns() as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if (is_file($file)) {
                    $state[] = $file . ':' . (int) filemtime($file) . ':' . (int) filesize($file);
                }
            }
        }
        sort($state);

        return hash('xxh3', implode("\n", $state));
    }

    /**
     * Discovers modular and independent-plugin translation files across Core and `extensions` for a category/locale.
     *
     * @return list<string>
     */
    public static function discoverComponentTranslationFiles(
        string $modulesBasePath,
        string $category,
        string $locale,
    ): array {
        if ($modulesBasePath === '' || !is_dir($modulesBasePath)) {
            return [];
        }
        $tail = "/Resources/translations/{$locale}/{$category}.php";
        $files = [];
        foreach (self::buildComponentPatterns($modulesBasePath, $tail) as $pattern) {
            array_push($files, ...(glob($pattern) ?: []));
        }

        return array_values(array_unique($files));
    }

    /** @return list<string> */
    private static function buildComponentPatterns(string $modulesBasePath, string $tail): array
    {
        $depths = ['/*/*/*', '/*/*', '/*'];
        $projectRoot = dirname($modulesBasePath, 2);
        $patterns = array_map(static fn(string $d): string => $modulesBasePath . $d . $tail, $depths);
        $patterns[] = $projectRoot . '/src/Plugins/*/*' . $tail;

        foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($projectRoot) as $extDir) {
            foreach (['/src/Modules', '/overlay/Modules', '/Modules'] as $modSub) {
                foreach ($depths as $d) {
                    $patterns[] = $extDir . $modSub . $d . $tail;
                }
            }
            foreach (['/src/Plugins', '/overlay/Plugins', '/Plugins'] as $plugSub) {
                $patterns[] = $extDir . $plugSub . '/*/*' . $tail;
            }
        }

        return $patterns;
    }

    /** @return list<string> */
    private function sourceFilePatterns(): array
    {
        $patterns = [$this->globalTranslationsDir . '/*/*.php'];
        if ($this->overridesDir !== '') {
            $patterns[] = $this->overridesDir . '/*/*.php';
        }
        if ($this->modulesBasePath === '' || !is_dir($this->modulesBasePath)) {
            return $patterns;
        }
        $projectRoot = dirname($this->modulesBasePath, 2);
        array_push(
            $patterns,
            ...self::buildComponentPatterns($this->modulesBasePath, '/Resources/translations/*/*.php')
        );
        foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($projectRoot) as $ext) {
            $patterns[] = $ext . '/resources/translations/*/*.php';
            $patterns[] = $ext . '/overlay/resources/translations/*/*.php';
        }

        return $patterns;
    }
}
