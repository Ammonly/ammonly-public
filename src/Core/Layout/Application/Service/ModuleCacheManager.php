<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use BackedEnum;
use Closure;
use DateTimeInterface;
use Exception;
use UnitEnum;
use Yiisoft\Cache\CacheInterface;

/**
 * Service managing caching for layout blocks and modules (Joomla 5+ multi-tier cache architecture).
 *
 * Supports shared, role-isolated, and user-isolated caching with persistent cross-request
 * tag-version invalidation stored inside the PSR-16 cache backend and Closure-safe key hashing.
 *
 * @package App\Core\Layout\Application\Service
 */
final class ModuleCacheManager
{
    private const string ENVELOPE_MARKER = '__ammonly_mc';
    private const string TAG_VERSION_PREFIX = '__mcache_tv_';

    /** @var array<string, string> Internal in-memory fallback store. */
    private array $memoryStore = [];

    /** @var array<string, list<string>> Local tag to cache keys mapping for in-memory and eager cleanup. */
    private array $tagIndex = [];

    public function __construct(
        private readonly ?CacheInterface $cache = null
    ) {
    }

    /**
     * Computes unique cache key depending on cache policy mode and context.
     *
     * @param string                                          $blockClass Fully qualified block class name.
     * @param string                                          $variant    Layout variant identifier.
     * @param array<string, mixed>                            $options    Rendering parameters.
     * @param array{mode: string, ttl: int, tags: list<string>} $policy   Cache policy.
     * @param array<string, mixed>                            $context    Runtime context (user_id, user_role).
     * @return string|null Cache key or null if caching is disabled.
     */
    public function buildKey(
        string $blockClass,
        string $variant,
        array $options,
        array $policy,
        array $context
    ): ?string {
        $mode = $policy['mode'] ?? 'none';
        if ($mode === 'none' || ($policy['ttl'] ?? 0) <= 0) {
            return null;
        }

        $cleanOptions = $options;
        unset($cleanOptions['now']);
        $normalized = $this->sanitizeForHash($cleanOptions);
        $encoded = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $optionsHash = substr(hash('sha256', is_string($encoded) ? $encoded : ''), 0, 10);
        $cleanClass = str_replace('\\', '_', strtolower($blockClass));

        return match ($mode) {
            'user' => sprintf(
                'blk_%s_%s_u%s_%s',
                $cleanClass,
                $variant,
                (string) ($context['user_id'] ?? 'guest'),
                $optionsHash
            ),
            'role' => sprintf(
                'blk_%s_%s_r%s_%s',
                $cleanClass,
                $variant,
                (string) ($context['user_role'] ?? 'guest'),
                $optionsHash
            ),
            default => sprintf('blk_%s_%s_sh_%s', $cleanClass, $variant, $optionsHash),
        };
    }

    /**
     * Fetches cached rendered HTML string for key, verifying persisted tag versions.
     */
    public function get(string $key): ?string
    {
        if ($this->cache === null) {
            return $this->memoryStore[$key] ?? null;
        }

        try {
            /** @var mixed $val */
            $val = $this->cache->psr()->get($key);
        } catch (Exception $e) {
            error_log('Module cache read failed: ' . $e->getMessage());

            return null;
        }

        return is_string($val) ? $val : $this->unwrapTaggedEnvelope($key, $val);
    }

    /**
     * Stores rendered HTML in cache along with persisted tag versions for cross-request invalidation.
     *
     * @param list<string> $tags Cache tags for invalidation.
     */
    public function set(string $key, string $content, int $ttl, array $tags = []): void
    {
        if ($this->cache !== null) {
            $payload = $this->buildStoragePayload($content, $tags);
            try {
                $this->cache->psr()->set($key, $payload, $ttl);
            } catch (Exception $e) {
                error_log('Module cache write failed: ' . $e->getMessage());
            }
        } else {
            $this->memoryStore[$key] = $content;
        }

        foreach ($tags as $tag) {
            $this->tagIndex[$tag][] = $key;
        }
    }

    /**
     * Invalidates all cache entries associated with specified tags across all instances/workers.
     *
     * @param list<string> $tags List of tags to invalidate.
     */
    public function invalidateTags(array $tags): void
    {
        foreach ($tags as $tag) {
            $this->bumpPersistedTagVersion($tag);
            $this->purgeLocalTagKeys($tag);
        }
    }

    /** @param list<string> $tags */
    private function buildStoragePayload(string $content, array $tags): string|array
    {
        if ($tags === []) {
            return $content;
        }

        $tagVersions = [];
        foreach (array_unique($tags) as $tag) {
            $tagVersions[$tag] = $this->readTagVersion($tag);
        }

        return [
            self::ENVELOPE_MARKER => 1,
            'html'                => $content,
            'tag_versions'        => $tagVersions,
        ];
    }

    private function unwrapTaggedEnvelope(string $key, mixed $val): ?string
    {
        if (
            !is_array($val)
            || ($val[self::ENVELOPE_MARKER] ?? null) !== 1
            || !is_string($val['html'] ?? null)
        ) {
            return null;
        }

        $tagVersions = is_array($val['tag_versions'] ?? null) ? $val['tag_versions'] : [];
        foreach ($tagVersions as $tag => $storedVersion) {
            if ($this->readTagVersion((string) $tag) !== (int) $storedVersion) {
                $this->removeQuietly($key);

                return null;
            }
        }

        return $val['html'];
    }

    private function readTagVersion(string $tag): int
    {
        if ($this->cache === null) {
            return 1;
        }

        try {
            /** @var mixed $raw */
            $raw = $this->cache->psr()->get($this->tagVersionKey($tag));

            return (is_numeric($raw) && (int) $raw > 0) ? (int) $raw : 1;
        } catch (Exception $e) {
            error_log('Module cache tag version read failed: ' . $e->getMessage());

            return 1;
        }
    }

    private function bumpPersistedTagVersion(string $tag): void
    {
        if ($this->cache === null) {
            return;
        }

        $current = $this->readTagVersion($tag);
        $next = max($current + 1, (int) round(microtime(true) * 1_000_000));
        try {
            $this->cache->psr()->set($this->tagVersionKey($tag), $next);
        } catch (Exception $e) {
            error_log('Module cache tag version update failed: ' . $e->getMessage());
        }
    }

    private function purgeLocalTagKeys(string $tag): void
    {
        if (!isset($this->tagIndex[$tag])) {
            return;
        }

        foreach ($this->tagIndex[$tag] as $key) {
            unset($this->memoryStore[$key]);
            $this->removeQuietly($key);
        }
        unset($this->tagIndex[$tag]);
    }

    private function removeQuietly(string $key): void
    {
        if ($this->cache === null) {
            return;
        }

        try {
            $this->cache->remove($key);
        } catch (Exception $e) {
            error_log('Module cache removal failed: ' . $e->getMessage());
        }
    }

    private function tagVersionKey(string $tag): string
    {
        return self::TAG_VERSION_PREFIX . substr(hash('sha256', $tag), 0, 16);
    }

    /**
     * Recursively strips Closures, resources, and non-serializable objects for deterministic hashing.
     */
    private function sanitizeForHash(mixed $value): mixed
    {
        if (is_array($value)) {
            return $this->sanitizeArrayForHash($value);
        }

        return match (true) {
            $value === null || is_scalar($value)           => $value,
            $value instanceof Closure, is_resource($value) => null,
            $value instanceof BackedEnum                   => $value->value,
            $value instanceof UnitEnum                     => $value->name,
            $value instanceof DateTimeInterface            => $value->format(DateTimeInterface::ATOM),
            is_object($value)                              => 'obj:' . $value::class,
            default                                        => null,
        };
    }

    /**
     * @param array<int|string, mixed> $items
     * @return array<int|string, mixed>
     */
    private function sanitizeArrayForHash(array $items): array
    {
        $clean = [];
        foreach ($items as $k => $item) {
            if (!$item instanceof Closure && !is_resource($item)) {
                $clean[$k] = $this->sanitizeForHash($item);
            }
        }
        ksort($clean);

        return $clean;
    }
}
