<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Cache\CacheInterface;

/**
 * Trait providing safe cache get-or-set operations with graceful exception fallback.
 *
 * @package App\Core\Engine\Infrastructure\Cache
 */
trait PersistentCacheHelperTrait
{
    /**
     * Safely retrieves or sets cached metadata item with graceful fallback on cache failure.
     *
     * @template T
     * @param CacheInterface $cache    Cache backend implementation.
     * @param string         $key      Cache key.
     * @param callable(): T  $callback Fallback generator.
     * @param int            $ttl      Cache TTL in seconds.
     *
     * @return T Cached or newly generated metadata value.
     */
    private function safeGetOrSet(CacheInterface $cache, string $key, callable $callback, int $ttl): mixed
    {
        try {
            return $cache->getOrSet($key, $callback, $ttl);
        } catch (\Exception) {
            return $callback();
        }
    }
}
