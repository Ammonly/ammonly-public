<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Cache\CompiledMetadataFileCleaner;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\RecordView\Domain\Model\RecordViewDefinition;
use App\Core\RecordView\Infrastructure\Repository\SqlModuleViewDefaultsRepository;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Compiled O(1) tier-scoped cache for authoritative module-level default view configurations
 * (`{prefix}core_module_records.view_defaults_json`), supporting zero-SQL runtime reads
 * and deterministic `SystemFallback -> ModuleDefaultCache -> UserOverrideCache` cascade resolution.
 *
 * @package App\Core\RecordView\Application\Service
 */
final class ModuleViewDefaultsCacheService implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 64;

    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $memoryCache = [];

    public static function resetMemoryState(): void
    {
        self::$memoryCache = [];
        Relation360CatalogLoader::resetMemoryState();
    }

    /**
     * Purges both in-memory LRU state and compiled `runtime/cache/view_defaults_{tier}.php` file.
     */
    public static function purgeTier(AppTier $tier, ?string $projectRoot = null): void
    {
        self::$memoryCache = [];
        Relation360CatalogLoader::resetMemoryState();
        $root = $projectRoot ?? dirname(__DIR__, 5);
        $file = self::resolveCompiledCacheFile($tier, $root);
        CompiledMetadataFileCleaner::removeFile($file, true, 'ModuleViewDefaultsCacheService');
    }

    /**
     * Returns the full decoded `view_defaults_json` map for `$moduleName` on `$prefix`.
     *
     * @return array<string, mixed>
     */
    public static function getModuleDefaults(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        ?string $projectRoot = null,
    ): array {
        $cleanMod = strtolower(trim($moduleName));
        if ($cleanMod === '') {
            return [];
        }
        $catalog = self::loadTierDefaultsMap($pdo, $prefix, $projectRoot);
        $shortMod = str_contains($cleanMod, '.')
            ? substr($cleanMod, (int) strpos($cleanMod, '.') + 1)
            : $cleanMod;
        $resolved = $catalog[$cleanMod] ?? $catalog[$shortMod] ?? null;

        return is_array($resolved) ? $resolved : [];
    }

    /**
     * Returns surface-specific field/block defaults (`default`, `summary_360`, `create_form`, `edit_form`, etc.).
     *
     * @return array<string, mixed>
     */
    public static function getSurfaceDefaults(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        string $viewSlug,
        ?string $projectRoot = null,
    ): array {
        $modDefaults = self::getModuleDefaults($pdo, $prefix, $moduleName, $projectRoot);
        $surfaces = is_array($modDefaults['surfaces'] ?? null) ? $modDefaults['surfaces'] : [];
        $safeSlug = RecordViewDefinition::sanitizeSlug($viewSlug);
        $exact = $surfaces[$safeSlug] ?? null;
        if (is_array($exact)) {
            return $exact;
        }
        $canFallback = in_array($safeSlug, ['default', 'summary_360', 'configuration'], true);
        $fallback = $canFallback ? ($surfaces['default'] ?? null) : null;

        return is_array($fallback) ? $fallback : [];
    }

    /**
     * Returns DataGrid defaults (`columns`, `letter_field`, `sort_by`, `sort_order`, `per_page`).
     *
     * @return array<string, mixed>
     */
    public static function getDatagridDefaults(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        ?string $projectRoot = null,
    ): array {
        $modDefaults = self::getModuleDefaults($pdo, $prefix, $moduleName, $projectRoot);

        return is_array($modDefaults['datagrid'] ?? null) ? $modDefaults['datagrid'] : [];
    }

    /**
     * Returns Business Cards defaults (`avatar_field`, `title_fields`, `body_fields`, `density`, etc.).
     *
     * @return array<string, mixed>
     */
    public static function getCardsDefaults(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        ?string $projectRoot = null,
    ): array {
        $modDefaults = self::getModuleDefaults($pdo, $prefix, $moduleName, $projectRoot);

        return is_array($modDefaults['cards'] ?? null) ? $modDefaults['cards'] : [];
    }

    /**
     * Returns collection-mode defaults (`default_view`, `filter_tabs_style`, `per_page`).
     *
     * @return array<string, mixed>
     */
    public static function getCollectionDefaults(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        ?string $projectRoot = null,
    ): array {
        $modDefaults = self::getModuleDefaults($pdo, $prefix, $moduleName, $projectRoot);

        return is_array($modDefaults['collection'] ?? null) ? $modDefaults['collection'] : [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function loadTierDefaultsMap(
        ?PDO $pdo,
        string $prefix,
        ?string $projectRoot = null,
    ): array {
        $safePrefix = self::normalizePrefix($prefix);
        $tier = AppTier::tryFromPrefix($safePrefix) ?? AppTier::panel();
        $pdoKey = $pdo !== null ? (string) spl_object_id($pdo) : 'nopdo';
        $memKey = $pdoKey . ':' . $safePrefix;
        if (BoundedLruMap::has(self::$memoryCache, $memKey)) {
            $cached = BoundedLruMap::get(self::$memoryCache, $memKey);

            return is_array($cached) ? $cached : [];
        }

        $root = $projectRoot ?? dirname(__DIR__, 5);
        $useDiskCache = self::shouldUseDiskCache($pdo);
        $cacheFile = self::resolveCompiledCacheFile($tier, $root);
        if ($useDiskCache && is_file($cacheFile)) {
            $loaded = @include $cacheFile;
            if (is_array($loaded)) {
                BoundedLruMap::put(self::$memoryCache, $memKey, $loaded, self::MAX_CACHE_ENTRIES, self::class);

                return $loaded;
            }
        }

        $warmCatalog = $pdo !== null
            ? Relation360CatalogLoader::tryExtractCachedViewDefaultsMap($pdo, $safePrefix)
            : null;
        $fresh = $warmCatalog
            ?? (new SqlModuleViewDefaultsRepository())->fetchTierDefaultsMap($pdo, $safePrefix, $tier);
        BoundedLruMap::put(self::$memoryCache, $memKey, $fresh, self::MAX_CACHE_ENTRIES, self::class);
        if ($useDiskCache && $pdo !== null) {
            self::writeCompiledCacheFile($cacheFile, $fresh);
        }

        return $fresh;
    }

    private static function shouldUseDiskCache(?PDO $pdo): bool
    {
        $isTest = getenv('APP_ENV') === 'test' || ($_ENV['APP_ENV'] ?? '') === 'test';
        if ($isTest) {
            return false;
        }
        $isMysql = true;
        if ($pdo !== null) {
            try {
                $isMysql = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql';
            } catch (PDOException $e) {
                error_log('[ModuleViewDefaultsCacheService::shouldUseDiskCache] ' . $e->getMessage());
                $isMysql = false;
            }
        }

        return $isMysql;
    }

    private static function resolveCompiledCacheFile(AppTier $tier, string $projectRoot): string
    {
        return (new TierStoragePathResolver())->getRuntimeCachePath($projectRoot)
            . '/view_defaults_' . $tier->value . '.php';
    }

    /**
     * @param array<string, array<string, mixed>> $data
     */
    private static function writeCompiledCacheFile(string $cacheFile, array $data): void
    {
        $dir = dirname($cacheFile);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $tmpFile = $cacheFile . '.tmp.' . bin2hex(random_bytes(4));
        $phpCode = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($data, true) . ";\n";
        if (@file_put_contents($tmpFile, $phpCode, LOCK_EX) !== false) {
            if (!@rename($tmpFile, $cacheFile)) {
                @unlink($tmpFile);
            } elseif (function_exists('opcache_invalidate')) {
                @opcache_invalidate($cacheFile, true);
            }
        }
    }

    private static function normalizePrefix(string $prefix): string
    {
        $trimmed = strtolower(trim($prefix));
        $candidate = $trimmed !== '' ? rtrim($trimmed, '_') . '_' : AppTier::panel()->prefix();

        return TierRegistry::isValidPrefix($candidate) ? $candidate : AppTier::panel()->prefix();
    }
}
