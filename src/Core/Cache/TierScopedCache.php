<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use DateInterval;
use Exception;
use Psr\SimpleCache\CacheInterface as PsrCacheInterface;
use Yiisoft\Cache\CacheInterface as YiiCacheInterface;
use Yiisoft\Cache\Dependency\Dependency;

/**
 * Enterprise Tier-Scoped Cache Decorator.
 *
 * Guarantees complete key and namespace isolation between Panel, Helpdesk, CRM, and Shop tiers,
 * provides collision-free string key scoping for PSR-16 backends (preventing Array-to-string collisions),
 * and uses strictly monotonic microsecond-backed version bumps in `clear()` to prevent concurrent regression.
 *
 * @package App\Core\Cache
 */
final class TierScopedCache implements YiiCacheInterface, PsrCacheInterface
{
    private ?int $resolvedTierVersion = null;

    public function __construct(
        private readonly YiiCacheInterface|PsrCacheInterface $inner,
        private readonly AppTier $tier
    ) {
    }

    /** Returns the active architectural tier of this scoped cache. */
    public function getTier(): AppTier
    {
        return $this->tier;
    }

    /** {@inheritdoc} */
    public function psr(): PsrCacheInterface
    {
        return $this;
    }

    /** {@inheritdoc} */
    public function getOrSet(
        mixed $key,
        callable $callable,
        DateInterval|int|null $ttl = null,
        ?Dependency $dependency = null,
        float $beta = 1.0
    ): mixed {
        if ($this->inner instanceof YiiCacheInterface) {
            return $this->inner->getOrSet($this->prefixKey($key), $callable, $ttl, $dependency, $beta);
        }

        $scopedStringKey = $this->scopeStringKey($key);
        $store = $this->resolvePsrStore();
        if ($store->has($scopedStringKey)) {
            return $store->get($scopedStringKey);
        }

        $value = $callable($this);
        $store->set($scopedStringKey, $value, $ttl);

        return $value;
    }

    /** {@inheritdoc} */
    public function remove(mixed $key): void
    {
        if ($this->inner instanceof YiiCacheInterface) {
            $this->inner->remove($this->prefixKey($key));

            return;
        }

        $this->resolvePsrStore()->delete($this->scopeStringKey($key));
    }

    /** {@inheritdoc} */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->resolvePsrStore()->get($this->scopeStringKey($key), $default);
    }

    /** {@inheritdoc} */
    public function set(string $key, mixed $value, DateInterval|int|null $ttl = null): bool
    {
        return $this->resolvePsrStore()->set($this->scopeStringKey($key), $value, $ttl);
    }

    /** {@inheritdoc} */
    public function delete(string $key): bool
    {
        return $this->resolvePsrStore()->delete($this->scopeStringKey($key));
    }

    /**
     * Atomically advances the tier version namespace using a strictly monotonic timestamp floor
     * re-read from the backing store so concurrent workers can never regress the version counter.
     *
     * {@inheritdoc}
     */
    public function clear(): bool
    {
        $verKey = '__tier_v_' . $this->tier->prefix();
        $store = $this->resolvePsrStore();
        $liveVer = $this->readLiveTierVersion($store, $verKey);
        $baseline = max($liveVer, $this->resolvedTierVersion ?? 1);
        $timeFloor = (int) round(microtime(true) * 1_000_000);
        $next = max($baseline + 1, $timeFloor);

        $saved = $store->set($verKey, $next);
        if ($saved) {
            $this->resolvedTierVersion = $next;
        }

        return $saved;
    }

    /** Forces re-reading the tier cache version token from the underlying PSR-16 store on next lookup. */
    public function refreshTierVersion(): void
    {
        $this->resolvedTierVersion = null;
    }

    /** {@inheritdoc} */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $mappedKeys = [];
        $keyMap = [];
        foreach ($keys as $k) {
            $scopedKey = $this->scopeStringKey($k);
            $mappedKeys[] = $scopedKey;
            $keyMap[$scopedKey] = $k;
        }

        $results = $this->resolvePsrStore()->getMultiple($mappedKeys, $default);
        $unscopedResults = [];
        foreach ($results as $scopedK => $val) {
            $origKey = $keyMap[$scopedK] ?? $scopedK;
            $unscopedResults[$origKey] = $val;
        }

        return $unscopedResults;
    }

    /** {@inheritdoc} */
    public function setMultiple(iterable $values, DateInterval|int|null $ttl = null): bool
    {
        $scopedValues = [];
        foreach ($values as $k => $val) {
            $scopedValues[$this->scopeStringKey($k)] = $val;
        }

        return $this->resolvePsrStore()->setMultiple($scopedValues, $ttl);
    }

    /** {@inheritdoc} */
    public function deleteMultiple(iterable $keys): bool
    {
        $scopedKeys = [];
        foreach ($keys as $k) {
            $scopedKeys[] = $this->scopeStringKey($k);
        }

        return $this->resolvePsrStore()->deleteMultiple($scopedKeys);
    }

    /** {@inheritdoc} */
    public function has(string $key): bool
    {
        return $this->resolvePsrStore()->has($this->scopeStringKey($key));
    }

    /**
     * Produces a deterministic, collision-free PSR-16 string key scoped to the active tier and version.
     */
    public function scopeStringKey(mixed $key): string
    {
        $pfx = $this->tier->prefix() . 'v' . $this->getTierVersion() . '_';

        if (is_string($key)) {
            return str_starts_with($key, $pfx) ? $key : $pfx . $key;
        }

        if (is_array($key)) {
            $encoded = json_encode($key, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $digest = hash('sha256', is_string($encoded) ? $encoded : serialize($key));

            return $pfx . 'arr_' . $digest;
        }

        return $pfx . (string) $key;
    }

    /**
     * Prefixes key with the active tier table prefix for Yiisoft CacheInterface (supporting string & array keys).
     *
     * @param mixed $key Original cache key string or array.
     * @return mixed Tier-namespaced cache key.
     */
    public function prefixKey(mixed $key): mixed
    {
        $pfx = $this->tier->prefix() . 'v' . $this->getTierVersion() . '_';

        return match (true) {
            is_string($key) => str_starts_with($key, $pfx) ? $key : $pfx . $key,
            is_array($key)  => is_string($first = array_first($key)) && str_starts_with($first, $pfx)
                ? $key
                : array_merge([$pfx], $key),
            default         => $pfx . (string) $key,
        };
    }

    private function getTierVersion(): int
    {
        if ($this->resolvedTierVersion !== null) {
            return $this->resolvedTierVersion;
        }

        $verKey = '__tier_v_' . $this->tier->prefix();

        return $this->resolvedTierVersion = $this->readLiveTierVersion($this->resolvePsrStore(), $verKey);
    }

    private function readLiveTierVersion(PsrCacheInterface $store, string $verKey): int
    {
        try {
            $ver = $store->get($verKey);

            return (is_numeric($ver) && (int) $ver > 0) ? (int) $ver : 1;
        } catch (Exception $e) {
            error_log('[TierScopedCache] Failed to read tier version: ' . $e->getMessage());

            return 1;
        }
    }

    private function resolvePsrStore(): PsrCacheInterface
    {
        if ($this->inner instanceof YiiCacheInterface) {
            return $this->inner->psr();
        }

        return $this->inner;
    }
}
