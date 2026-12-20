<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cache\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\ClusterAwareTierApiClient;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Memory\Application\Service\RuntimeMemoryCleaner;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\LocalHostingTierResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Deterministic runtime cache and memory purge barrier across all 4 architectural tiers.
 *
 * Cleans tier-scoped compiled metadata, Module DI registries, Twig templates, translation caches,
 * PSR-16 file caches, anchored tier-prefix APCu entries, OPcache bytecode, and in-process PHP state.
 * Self-contained with zero dependency on `src/Core/Installer/*` and zero `@` error suppression.
 */
final class RuntimeCachePurgerService
{
    private const string RUNTIME_CACHE_REL = '/runtime/cache/';
    private const string STORAGE_CACHE_REL = '/storage/cache/';

    private static int $lastOpcacheStamp = 0;

    /**
     * Purges all filesystem, shared-memory, and in-process caches strictly for a single tier.
     *
     * @return array{tier: string, removed_files: int, memory_reclaimed: array<string, int>}
     */
    public static function purgeTier(
        string $rootDir,
        AppTier $tier,
        bool $resetProcessMemory = true,
        bool $touchOpcacheFlag = true
    ): array {
        $base = rtrim(str_replace('\\', '/', $rootDir), '/');
        $pathResolver = new TierStoragePathResolver();
        $profile = $tier->profileName();
        $workerSeg = self::resolveWorkerCacheSegment($base);
        $removed = 0;

        $dirsToClean = [
            $pathResolver->getRuntimeCachePath($base, $tier),
            $pathResolver->getTwigCachePath($base, $tier, $profile),
            $pathResolver->getTranslationsCachePath($base, $tier),
            $base . self::RUNTIME_CACHE_REL . $workerSeg . $profile,
        ];

        foreach ($dirsToClean as $dir) {
            $removed += self::cleanDirectoryContents($dir);
        }

        $singleFiles = [
            $base . self::STORAGE_CACHE_REL . $workerSeg . 'module_di_' . $profile . '.json',
            $base . self::STORAGE_CACHE_REL . $workerSeg . 'module_di_' . $profile . '.php',
            $base . self::RUNTIME_CACHE_REL . $workerSeg . 'metadata_' . $profile . '.php',
        ];
        foreach ($singleFiles as $file) {
            if (is_file($file)) {
                self::invalidateOpcacheFile($file);
                if (self::unlinkSafely($file)) {
                    $removed++;
                }
            }
        }

        self::purgeApcuForPrefix($tier->prefix());

        if ($touchOpcacheFlag) {
            self::touchOpcacheResetFlag($base);
        }

        $memStats = $resetProcessMemory
            ? RuntimeMemoryCleaner::collectAndReset(true)
            : ['reset_classes' => 0, 'callbacks_run' => 0, 'collected_cycles' => 0, 'reclaimed_bytes' => 0];

        return [
            'tier'             => $profile,
            'removed_files'    => $removed,
            'memory_reclaimed' => $memStats,
        ];
    }

    /**
     * Purges caches across all 4 tiers plus shared storage/cache directories and OPcache/APCu.
     *
     * @return array{removed_files: int, tiers: array<string, int>, memory_reclaimed: array<string, int>}
     */
    public static function purgeAll(string $rootDir, bool $resetProcessMemory = true): array
    {
        $base = rtrim(str_replace('\\', '/', $rootDir), '/');
        $removedTotal = 0;
        $perTier = [];

        foreach (LocalHostingTierResolver::resolveLocallyHostedTiers() as $tier) {
            $res = self::purgeTier($base, $tier, false, false);
            $perTier[$tier->profileName()] = $res['removed_files'];
            $removedTotal += $res['removed_files'];
        }

        $workerSeg = rtrim(self::resolveWorkerCacheSegment($base), '/');
        $sharedDirs = $workerSeg !== ''
            ? [
                $base . self::STORAGE_CACHE_REL . $workerSeg,
                $base . '/storage/cache/twig/' . $workerSeg,
                $base . '/storage/cache/translations/' . $workerSeg,
                $base . '/storage/runtime/cache/' . $workerSeg,
                $base . self::RUNTIME_CACHE_REL . $workerSeg,
            ]
            : [
                $base . '/storage/cache',
                $base . '/storage/cache/twig',
                $base . '/storage/cache/translations',
                $base . '/storage/runtime/cache',
                $base . '/runtime/cache',
            ];
        foreach ($sharedDirs as $dir) {
            $removedTotal += self::cleanDirectoryContents($dir);
        }

        if (self::isApcuEnabled() && function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }

        self::touchOpcacheResetFlag($base);

        $memStats = $resetProcessMemory
            ? RuntimeMemoryCleaner::collectAndReset(true)
            : ['reset_classes' => 0, 'callbacks_run' => 0, 'collected_cycles' => 0, 'reclaimed_bytes' => 0];

        return [
            'removed_files'    => $removedTotal,
            'tiers'            => $perTier,
            'memory_reclaimed' => $memStats,
        ];
    }

    /**
     * Purges local caches and dispatches signed `/api/v1/{tier}/system/cache/purge` calls to paired remote nodes.
     *
     * @return array{local: array<string, mixed>, remote: array<string, int>}
     */
    public static function purgeCluster(
        string $rootDir,
        ?TierApiClientInterface $apiClient = null,
        ?TierTopologyService $topology = null,
    ): array {
        $base = rtrim(str_replace('\\', '/', $rootDir), '/');
        $localStats = self::purgeAll($base);
        $localTier = (new TierPrefixResolver())->resolveTier();
        if (!$localTier->isControlPlane()) {
            return ['local' => $localStats, 'remote' => []];
        }

        $topo = $topology ?? new TierTopologyService();
        $client = $apiClient ?? new ClusterAwareTierApiClient(
            $localTier,
            null,
            $topo,
            new ClusterPeerKeyStore($base),
            new TierCryptographicSigner(),
            $base
        );

        $remoteStatuses = [];
        foreach ($topo->listTiers() as $dto) {
            if ($dto->topologyMode !== 'remote' || !$dto->isActive) {
                continue;
            }
            $tier = AppTier::tryFromProfile($dto->code) ?? AppTier::tryFromTierId($dto->tierId);
            if ($tier !== null && !$tier->isControlPlane()) {
                $res = $client->post($tier, '/system/cache/purge', [], ApiPlane::System);
                $remoteStatuses[$tier->value] = $res->statusCode;
            }
        }

        return ['local' => $localStats, 'remote' => $remoteStatuses];
    }

    /**
     * Writes an updated monotonic microsecond timestamp to `storage/runtime/.opcache_reset`
     * so FPM workers deterministically flush bytecode even across sub-second consecutive purges.
     */
    public static function touchOpcacheResetFlag(string $rootDir): void
    {
        $runtimeDir = rtrim(str_replace('\\', '/', $rootDir), '/') . '/storage/runtime';
        if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0770, true) && !is_dir($runtimeDir)) {
            error_log('[RuntimeCachePurgerService] Failed to create runtime directory: ' . $runtimeDir);

            return;
        }
        if (is_dir($runtimeDir) && is_writable($runtimeDir)) {
            $stamp = max((int) round(microtime(true) * 1_000_000), self::$lastOpcacheStamp + 1);
            self::$lastOpcacheStamp = $stamp;
            $flagFile = $runtimeDir . '/.opcache_reset';
            if (file_put_contents($flagFile, (string) $stamp, LOCK_EX) === false) {
                error_log('[RuntimeCachePurgerService] Failed to update OPcache reset flag: ' . $flagFile);
            }
        }
    }

    /**
     * Checks whether an APCu cache key belongs to the target tier prefix using anchored regex rules.
     *
     * Prevents substring false positives (e.g. `shop_` or `app_` remain untouched when purging `p_`).
     */
    public static function matchesTierApcuKey(string $key, string $prefix): bool
    {
        if (preg_match('/^ammonly:[0-9a-f]{32}$/i', $key) === 1) {
            return true;
        }

        $escaped = preg_quote($prefix, '/');
        $anchoredPattern = '/^(?:'
            . '(?:ammonly(?:_[a-z0-9_]*)?:)?__tier_v_' . $escaped . '$'
            . '|(?:ammonly(?:_[a-z0-9_]*)?:)?' . $escaped
            . '|ammonly:[a-z0-9_]+_' . $escaped . '$'
            . ')/i';

        return preg_match($anchoredPattern, $key) === 1;
    }

    private static function cleanDirectoryContents(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        $removed = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if ($item->getFilename() === '.gitkeep') {
                continue;
            }
            if ($item->isDir() && !$item->isLink()) {
                self::removeDirIfEmpty($path);
                continue;
            }
            if (str_ends_with($path, '.php')) {
                self::invalidateOpcacheFile($path);
            }
            if (self::unlinkSafely($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    private static function unlinkSafely(string $path): bool
    {
        if (!is_file($path) && !is_link($path)) {
            return false;
        }
        if (!unlink($path)) {
            error_log('[RuntimeCachePurgerService] Failed to unlink cache artifact: ' . $path);

            return false;
        }

        return true;
    }

    private static function removeDirIfEmpty(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if ($entries !== false && count($entries) <= 2 && !rmdir($dir)) {
            error_log('[RuntimeCachePurgerService] Failed to remove empty cache directory: ' . $dir);
        }
    }

    private static function invalidateOpcacheFile(string $filePath): void
    {
        if (function_exists('opcache_invalidate') && is_file($filePath)) {
            opcache_invalidate($filePath, true);
        }
    }

    private static function isApcuEnabled(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    private static function resolveWorkerCacheSegment(string $base): string
    {
        $raw = $_ENV['AMMONLY_TEST_WORKER']
            ?? ($_SERVER['AMMONLY_TEST_WORKER']
            ?? (getenv('AMMONLY_TEST_WORKER') ?: ''));
        if (!is_string($raw) || preg_match('/^[a-zA-Z0-9_-]{1,24}$/', $raw) !== 1) {
            return '';
        }
        $seg = '_w_' . $raw;
        $appRoot = rtrim(str_replace('\\', '/', dirname(__DIR__, 4)), '/');
        if (
            strcasecmp($base, $appRoot) !== 0
            && !is_dir($base . self::STORAGE_CACHE_REL . $seg)
            && !is_dir($base . self::RUNTIME_CACHE_REL . $seg)
        ) {
            return '';
        }

        return $seg . '/';
    }

    private static function purgeApcuForPrefix(string $prefix): void
    {
        if (!self::isApcuEnabled() || !function_exists('apcu_delete') || !class_exists('APCUIterator')) {
            return;
        }

        $escaped = preg_quote($prefix, '/');
        $pattern = '/^(?:ammonly(?:_[a-z0-9_]*)?:|__tier_v_' . $escaped . '$|' . $escaped . ')/i';
        try {
            /** @var iterable<string, mixed> $iter */
            $iter = new \APCUIterator($pattern);
            foreach ($iter as $key => $_val) {
                if (is_string($key) && self::matchesTierApcuKey($key, $prefix)) {
                    apcu_delete($key);
                }
            }
        } catch (Exception $e) {
            error_log('[RuntimeCachePurgerService] APCu prefix purge skipped: ' . $e->getMessage());
        }
    }
}
