<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use Yiisoft\Cache\CacheInterface;

/**
 * Webmail Mailbox Circuit Breaker and Failure Isolation Service.
 *
 * Prevents UI freezes and network cascading delays by temporarily tripping
 * unreachable or misconfigured mailboxes into offline/cooldown state across workers.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
final class WebmailCircuitBreakerService implements ResettableCacheInterface
{
    public const string STATUS_HEALTHY = 'healthy';
    public const string STATUS_DEGRADED = 'degraded';
    public const string STATUS_OFFLINE = 'offline';

    private const int DEFAULT_FAILURE_THRESHOLD = 2;
    private const int DEFAULT_COOLDOWN_SECONDS = 180;
    private const int MAX_MEMORY_ENTRIES = 256;
    private const string CACHE_PREFIX = 'webmail_breaker_';
    private const string APCU_EPOCH_KEY = 'ammonly_webmail_breaker_epoch';
    private const string APCU_STATE_PREFIX = 'ammonly_webmail_breaker_v1:';

    /** @var array<string, array{failures: int, status: string, error: ?string, tripped_at: int}> */
    private static array $memoryState = [];

    private static int $localEpoch = 1;

    /**
     * Clears in-memory and shared APCu circuit breaker state across all mailboxes.
     */
    public static function clearMemoryState(): void
    {
        self::$memoryState = [];
        self::bumpApcuEpoch();
    }

    /**
     * {@inheritdoc}
     */
    public static function resetMemoryState(): void
    {
        self::clearMemoryState();
    }

    /**
     * Resets all in-memory and shared APCu circuit breaker states.
     */
    public static function resetAll(): void
    {
        self::clearMemoryState();
    }

    /**
     * @param CacheInterface|null $cache            Optional PSR/Yii cache implementation.
     * @param int                 $failureThreshold Number of consecutive failures before tripping.
     * @param int                 $cooldownSeconds  Cooldown duration in seconds.
     * @param string|null         $tierPrefix       Optional explicit tier prefix (t1_/t2_/t3_).
     */
    public function __construct(
        private readonly ?CacheInterface $cache = null,
        private readonly int $failureThreshold = self::DEFAULT_FAILURE_THRESHOLD,
        private readonly int $cooldownSeconds = self::DEFAULT_COOLDOWN_SECONDS,
        private readonly ?string $tierPrefix = null
    ) {
    }

    private function cacheKey(int $mailboxId): string
    {
        return (new TierPrefixResolver())->resolvePrefix($this->tierPrefix) . self::CACHE_PREFIX . $mailboxId;
    }

    /**
     * Checks if the given mailbox is available for network operations.
     */
    public function isAvailable(int $mailboxId): bool
    {
        $state = $this->getState($mailboxId);
        if ($state['status'] !== self::STATUS_OFFLINE) {
            return true;
        }

        return time() - $state['tripped_at'] >= $this->cooldownSeconds;
    }

    /**
     * Records a successful network operation, resetting failure counters.
     */
    public function recordSuccess(int $mailboxId): void
    {
        $this->saveState($mailboxId, self::defaultHealthyState());
    }

    /**
     * Records a failed network operation, incrementing counter and tripping if threshold met.
     */
    public function recordFailure(int $mailboxId, string $errorMessage): void
    {
        $state = $this->getState($mailboxId);
        $state['failures']++;
        $state['error'] = $errorMessage;

        if ($state['failures'] >= $this->failureThreshold) {
            $state['status'] = self::STATUS_OFFLINE;
            $state['tripped_at'] = time();
        } else {
            $state['status'] = self::STATUS_DEGRADED;
        }

        $this->saveState($mailboxId, $state);
    }

    /**
     * Retrieves current circuit status for mailbox ('healthy', 'degraded', 'offline').
     */
    public function getStatus(int $mailboxId): string
    {
        $state = $this->getState($mailboxId);
        if ($state['status'] === self::STATUS_OFFLINE && time() - $state['tripped_at'] >= $this->cooldownSeconds) {
            return self::STATUS_DEGRADED;
        }

        return $state['status'];
    }

    /**
     * Retrieves the last error message recorded for the mailbox.
     */
    public function getLastError(int $mailboxId): ?string
    {
        return $this->getState($mailboxId)['error'];
    }

    /**
     * Explicitly resets circuit breaker state for a mailbox.
     */
    public function reset(int $mailboxId): void
    {
        $this->recordSuccess($mailboxId);
    }

    /**
     * @return array{failures: int, status: string, error: ?string, tripped_at: int}
     */
    private function getState(int $mailboxId): array
    {
        $key = $this->cacheKey($mailboxId);
        $cached = $this->readPsrCacheState($key) ?? BoundedLruMap::get(self::$memoryState, $key);
        if (is_array($cached)) {
            return $cached;
        }

        $apcuState = self::readApcuState($key);
        if ($apcuState !== null) {
            BoundedLruMap::put(self::$memoryState, $key, $apcuState, self::MAX_MEMORY_ENTRIES, self::class);
            return $apcuState;
        }

        return self::defaultHealthyState();
    }

    /**
     * @param array{failures: int, status: string, error: ?string, tripped_at: int} $state
     */
    private function saveState(int $mailboxId, array $state): void
    {
        $key = $this->cacheKey($mailboxId);
        $ttl = max(1, $this->cooldownSeconds * 2);
        BoundedLruMap::put(self::$memoryState, $key, $state, self::MAX_MEMORY_ENTRIES, self::class);
        self::writeApcuState($key, $state, $ttl);

        if ($this->cache !== null) {
            try {
                $this->cache->psr()->set($key, $state, $ttl);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }
    }

    /**
     * @return array{failures: int, status: string, error: ?string, tripped_at: int}|null
     */
    private function readPsrCacheState(string $key): ?array
    {
        if ($this->cache === null) {
            return null;
        }
        try {
            $cached = $this->cache->psr()->get($key);
            if (is_array($cached) && isset($cached['status'], $cached['failures'], $cached['tripped_at'])) {
                /** @var array{failures: int, status: string, error: ?string, tripped_at: int} $cached */
                return $cached;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /**
     * @return array{failures: int, status: string, error: ?string, tripped_at: int}
     */
    private static function defaultHealthyState(): array
    {
        return [
            'failures'   => 0,
            'status'     => self::STATUS_HEALTHY,
            'error'      => null,
            'tripped_at' => 0,
        ];
    }

    private static function isApcuActive(): bool
    {
        return function_exists('apcu_fetch')
            && function_exists('apcu_store')
            && (!function_exists('apcu_enabled') || apcu_enabled());
    }

    private static function resolveApcuEpoch(): int
    {
        if (!self::isApcuActive()) {
            return self::$localEpoch;
        }
        $hit = false;
        $raw = apcu_fetch(self::APCU_EPOCH_KEY, $hit);

        return ($hit && is_numeric($raw) && (int) $raw > 0) ? (int) $raw : self::$localEpoch;
    }

    private static function bumpApcuEpoch(): void
    {
        self::$localEpoch++;
        if (self::isApcuActive()) {
            $next = max(self::$localEpoch, self::resolveApcuEpoch() + 1);
            self::$localEpoch = $next;
            apcu_store(self::APCU_EPOCH_KEY, $next, 86400);
        }
    }

    /**
     * @return array{failures: int, status: string, error: ?string, tripped_at: int}|null
     */
    private static function readApcuState(string $key): ?array
    {
        if (!self::isApcuActive()) {
            return null;
        }
        $hit = false;
        $apcuKey = self::APCU_STATE_PREFIX . self::resolveApcuEpoch() . ':' . $key;
        $raw = apcu_fetch($apcuKey, $hit);
        if (!$hit || !is_array($raw) || !isset($raw['status'], $raw['failures'], $raw['tripped_at'])) {
            return null;
        }

        return [
            'failures'   => (int) $raw['failures'],
            'status'     => (string) $raw['status'],
            'error'      => isset($raw['error']) ? (string) $raw['error'] : null,
            'tripped_at' => (int) $raw['tripped_at'],
        ];
    }

    /**
     * @param array{failures: int, status: string, error: ?string, tripped_at: int} $state
     */
    private static function writeApcuState(string $key, array $state, int $ttl): void
    {
        if (self::isApcuActive()) {
            $apcuKey = self::APCU_STATE_PREFIX . self::resolveApcuEpoch() . ':' . $key;
            apcu_store($apcuKey, $state, $ttl);
        }
    }
}
