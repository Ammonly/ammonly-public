<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use PDO;

/**
 * Two-level (L1 request `BoundedLruMap` + L2 PHP-FPM APCu epoch) cache for declarative `#1061` sync profile readers.
 *
 * @package App\Core\Sync\Infrastructure\Cache
 */
final class SyncProfileApcuEpochCache implements ResettableCacheInterface
{
    public const string APCU_EPOCH_KEY = 'ammonly_sync_prof_epoch';
    private const int MAX_CACHE_ENTRIES = 128;
    private const int APCU_TTL_SECONDS = 300;

    /** @var array<string, mixed> */
    private static array $l1Cache = [];

    public static function resetMemoryState(): void
    {
        self::$l1Cache = [];
    }

    public static function bumpEpoch(): void
    {
        self::$l1Cache = [];
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
            $cur = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
            apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
        }
    }

    /**
     * @template T
     * @param callable(): T $loader
     * @return T
     */
    public static function remember(PDO $pdo, string $scopeKey, callable $loader): mixed
    {
        $l1Key = spl_object_id($pdo) . ':' . $scopeKey;
        if (BoundedLruMap::has(self::$l1Cache, $l1Key)) {
            return BoundedLruMap::get(self::$l1Cache, $l1Key);
        }

        $apcuKey = self::resolveApcuKey($pdo, $scopeKey);
        if ($apcuKey !== null && function_exists('apcu_fetch')) {
            $hit = false;
            $apcuValue = apcu_fetch($apcuKey, $hit);
            if ($hit) {
                RuntimeMemoryRegistry::register(self::class);
                BoundedLruMap::put(self::$l1Cache, $l1Key, $apcuValue, self::MAX_CACHE_ENTRIES, self::class);

                /** @var T $apcuValue */
                return $apcuValue;
            }
        }

        $computed = $loader();
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $computed, self::APCU_TTL_SECONDS);
        }
        RuntimeMemoryRegistry::register(self::class);
        BoundedLruMap::put(self::$l1Cache, $l1Key, $computed, self::MAX_CACHE_ENTRIES, self::class);

        return $computed;
    }

    public static function resolveApcuKey(?PDO $pdo, string $scopeKey): ?string
    {
        if (
            $pdo === null
            || PHP_SAPI === 'cli'
            || !function_exists('apcu_enabled')
            || !apcu_enabled()
            || (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
        ) {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return "ammonly_sync_prof_v1:{$epoch}:{$scopeKey}";
    }
}
