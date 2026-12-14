<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cache\Adapter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use APCUIterator;
use Closure;
use DateInterval;
use DateTimeImmutable;
use Exception;
use Psr\SimpleCache\CacheException as PsrCacheException;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException as PsrInvalidArgumentException;
use RuntimeException;

/**
 * Two-Level PSR-16 Cache Adapter (L1 Shared-Memory APCu + L2 Persistent Fallback Store).
 *
 * Preserves actual remaining entry TTL when promoting L2 entries into APCu (preventing short-TTL
 * security entries from being extended) and scopes `clear()` strictly to this adapter's namespace
 * prefix via `APCUIterator` instead of clearing APCu globally.
 *
 * @package App\Core\Cache\Adapter
 */
final readonly class ApcuWithFileFallbackCache implements CacheInterface
{
    private const string MISS_SENTINEL = '__ammonly_apcu_miss__';
    private const string ENVELOPE_MARKER = '__ammonly_l2_env';
    private const int LEGACY_PROMOTION_TTL = 60;

    /**
     * @param (Closure(string): void)|null $apcuPrefixDeleter Optional prefix deleter override for CLI tests.
     */
    public function __construct(
        private CacheInterface $fallback,
        private string $namespace = 'ammonly:',
        private bool $allowCliApcu = false,
        private ?Closure $apcuPrefixDeleter = null,
    ) {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if ($this->isApcuActive()) {
            $success = false;
            $val = apcu_fetch($this->apcuKey($key), $success);
            if ($success) {
                return $val;
            }
        }

        $rawFallback = $this->runFallbackCall(
            fn(): mixed => $this->fallback->get($key, self::MISS_SENTINEL),
            self::MISS_SENTINEL
        );
        if ($rawFallback === self::MISS_SENTINEL) {
            return $default;
        }

        return $this->unwrapAndPromoteFallback($key, $rawFallback, $default);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $ttlSeconds = $this->normalizeTtl($ttl);
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            return $this->delete($key);
        }

        if ($this->isApcuActive()) {
            apcu_store($this->apcuKey($key), $value, $ttlSeconds ?? 0);
        }

        $expiresAt = $ttlSeconds !== null ? (time() + $ttlSeconds) : null;
        $envelope = [
            self::ENVELOPE_MARKER => 1,
            'v'                   => $value,
            'exp'                 => $expiresAt,
        ];

        return (bool) $this->runFallbackCall(
            fn(): bool => $this->fallback->set($key, $envelope, $ttl),
            $this->isApcuActive()
        );
    }

    public function delete(string $key): bool
    {
        if ($this->isApcuActive()) {
            apcu_delete($this->apcuKey($key));
        }

        return (bool) $this->runFallbackCall(fn(): bool => $this->fallback->delete($key), true);
    }

    public function clear(): bool
    {
        if ($this->isApcuActive()) {
            $this->purgeNamespaceApcuKeys();
        }

        return $this->fallback->clear();
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $results = [];
        foreach ($keys as $key) {
            $strKey = (string) $key;
            $results[$strKey] = $this->get($strKey, $default);
        }

        return $results;
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $allOk = true;
        foreach ($values as $key => $value) {
            if (!$this->set((string) $key, $value, $ttl)) {
                $allOk = false;
            }
        }

        return $allOk;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        $allOk = true;
        foreach ($keys as $key) {
            if (!$this->delete((string) $key)) {
                $allOk = false;
            }
        }

        return $allOk;
    }

    public function has(string $key): bool
    {
        if ($this->isApcuActive() && apcu_exists($this->apcuKey($key))) {
            return true;
        }

        $rawFallback = $this->runFallbackCall(
            fn(): mixed => $this->fallback->get($key, self::MISS_SENTINEL),
            self::MISS_SENTINEL
        );
        $expired = $rawFallback !== self::MISS_SENTINEL
            && $this->isEnvelope($rawFallback)
            && is_int($rawFallback['exp'])
            && $rawFallback['exp'] <= time();
        if ($expired) {
            $this->delete($key);

            return false;
        }

        return $rawFallback !== self::MISS_SENTINEL;
    }

    /**
     * @param Closure(): mixed $operation
     */
    private function runFallbackCall(Closure $operation, mixed $onFailure): mixed
    {
        try {
            return $this->invokeGuardedFallback($operation);
        } catch (PsrInvalidArgumentException $e) {
            throw $e;
        } catch (PsrCacheException) {
            return $onFailure;
        }
    }

    /**
     * @param Closure(): mixed $operation
     * @throws PsrCacheException
     */
    private function invokeGuardedFallback(Closure $operation): mixed
    {
        set_error_handler(static function (int $severity, string $message): bool {
            throw new class ($message, $severity) extends RuntimeException implements PsrCacheException {
            };
        });
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    public function isApcuActive(): bool
    {
        if (!$this->allowCliApcu && PHP_SAPI === 'cli') {
            return false;
        }

        return function_exists('apcu_enabled')
            && function_exists('apcu_fetch')
            && apcu_enabled();
    }

    private function unwrapAndPromoteFallback(string $key, mixed $rawFallback, mixed $default): mixed
    {
        if (!$this->isEnvelope($rawFallback)) {
            $this->storeInApcuIfActive($key, $rawFallback, self::LEGACY_PROMOTION_TTL);

            return $rawFallback;
        }

        $exp = $rawFallback['exp'];
        if (is_int($exp)) {
            $remainingTtl = $exp - time();
            if ($remainingTtl <= 0) {
                $this->delete($key);

                return $default;
            }
            $this->storeInApcuIfActive($key, $rawFallback['v'], $remainingTtl);
        } else {
            $this->storeInApcuIfActive($key, $rawFallback['v'], 0);
        }

        return $rawFallback['v'];
    }

    private function storeInApcuIfActive(string $key, mixed $value, int $ttl): void
    {
        if ($this->isApcuActive()) {
            apcu_store($this->apcuKey($key), $value, $ttl);
        }
    }

    /**
     * @phpstan-assert-if-true array{__ammonly_l2_env: int, v: mixed, exp: int|null} $raw
     */
    private function isEnvelope(mixed $raw): bool
    {
        return is_array($raw)
            && ($raw[self::ENVELOPE_MARKER] ?? null) === 1
            && array_key_exists('v', $raw)
            && array_key_exists('exp', $raw)
            && ($raw['exp'] === null || is_int($raw['exp']));
    }

    private function purgeNamespaceApcuKeys(): void
    {
        if ($this->apcuPrefixDeleter !== null) {
            ($this->apcuPrefixDeleter)($this->namespace);

            return;
        }
        if (!function_exists('apcu_delete') || !class_exists(APCUIterator::class)) {
            return;
        }

        $pattern = '/^' . preg_quote($this->namespace, '/') . '/';
        try {
            /** @var iterable<string, mixed> $iterator */
            $iterator = new APCUIterator($pattern);
            foreach ($iterator as $entryKey => $_val) {
                if (is_string($entryKey) && str_starts_with($entryKey, $this->namespace)) {
                    apcu_delete($entryKey);
                }
            }
        } catch (Exception $e) {
            error_log('[ApcuWithFileFallbackCache] Scoped APCu clear skipped: ' . $e->getMessage());
        }
    }

    private function apcuKey(string $key): string
    {
        return $this->namespace . $key;
    }

    private function normalizeTtl(null|int|DateInterval $ttl): ?int
    {
        if ($ttl === null || is_int($ttl)) {
            return $ttl;
        }

        $now = new DateTimeImmutable();

        return $now->add($ttl)->getTimestamp() - $now->getTimestamp();
    }
}
