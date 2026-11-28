<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Memory\Domain\Support;

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Zero-allocation O(1) Least-Recently-Used (LRU) operations over native PHP associative arrays.
 *
 * Prevents unbounded static/instance cache growth in high-concurrency (>1,000 users) workers,
 * exports, imports, cron daemons, and multi-tier installers without per-entry wrapper objects.
 */
final class BoundedLruMap
{
    public const int DEFAULT_MAX_ENTRIES = 256;

    /**
     * Inserts or promotes an entry in an associative array while enforcing a strict size ceiling.
     *
     * @template TValue
     * @param array<int|string, TValue>                       $map        Target cache array by reference.
     * @param int|string                                      $key        Lookup key.
     * @param TValue                                          $value      Cached value.
     * @param int                                             $maxEntries Maximum entries retained (>= 1).
     * @param class-string<ResettableCacheInterface>|null     $ownerClass Optional owner registered for reset.
     */
    public static function put(
        array &$map,
        int|string $key,
        mixed $value,
        int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        ?string $ownerClass = null
    ): void {
        $limit = $maxEntries > 0 ? $maxEntries : 1;

        if (array_key_exists($key, $map)) {
            unset($map[$key]);
        } else {
            while (count($map) >= $limit) {
                $oldestKey = array_key_first($map);
                unset($map[$oldestKey]);
            }
        }

        $map[$key] = $value;

        if ($ownerClass !== null) {
            RuntimeMemoryRegistry::register($ownerClass);
        }
    }

    /**
     * Retrieves an entry and promotes it to most-recently-used position in O(1) time.
     *
     * @template TValue
     * @template TDefault
     * @param array<int|string, TValue> $map     Target cache array by reference.
     * @param int|string                $key     Lookup key.
     * @param TDefault                  $default Fallback value when key is absent.
     * @return TValue|TDefault
     */
    public static function get(array &$map, int|string $key, mixed $default = null): mixed
    {
        if (!array_key_exists($key, $map)) {
            return $default;
        }

        $value = $map[$key];
        unset($map[$key]);
        $map[$key] = $value;

        return $value;
    }

    /**
     * Checks whether a key exists in the bounded map and promotes it on hit.
     *
     * @param array<int|string, mixed> $map Target cache array by reference.
     * @param int|string               $key Lookup key.
     */
    public static function has(array &$map, int|string $key): bool
    {
        if (!array_key_exists($key, $map)) {
            return false;
        }

        $value = $map[$key];
        unset($map[$key]);
        $map[$key] = $value;

        return true;
    }
}
