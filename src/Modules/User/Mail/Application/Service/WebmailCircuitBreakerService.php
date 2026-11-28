<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use Yiisoft\Cache\CacheInterface;

/**
 * Webmail Mailbox Circuit Breaker and Failure Isolation Service.
 *
 * Prevents UI freezes and network cascading delays by temporarily tripping
 * unreachable or misconfigured mailboxes into offline/cooldown state.
 *
 * @package App\Modules\Mail\Application\Service
 */
final class WebmailCircuitBreakerService
{
    public const string STATUS_HEALTHY = 'healthy';
    public const string STATUS_DEGRADED = 'degraded';
    public const string STATUS_OFFLINE = 'offline';

    private const int DEFAULT_FAILURE_THRESHOLD = 2;
    private const int DEFAULT_COOLDOWN_SECONDS = 180; // 3 minutes
    private const string CACHE_PREFIX = 'webmail_breaker_';

    /** @var array<string, array{failures: int, status: string, error: ?string, tripped_at: int}> In-memory state */
    private static array $memoryState = [];

    /**
     * Clears in-memory circuit breaker state across all mailboxes.
     */
    public static function clearMemoryState(): void
    {
        self::$memoryState = [];
    }

    /**
     * WebmailCircuitBreakerService constructor.
     *
     * @param CacheInterface|null $cache            Optional cache implementation.
     * @param int                 $failureThreshold Number of consecutive failures before tripping.
     * @param int                 $cooldownSeconds  Cooldown duration in seconds.
     * @param string|null         $tierPrefix       Optional explicit tier prefix (p_/h_/c_/s_).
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
     *
     * @param int $mailboxId Mailbox primary key.
     * @return bool True if mailbox can be queried, false if tripped into cooldown.
     */
    public function isAvailable(int $mailboxId): bool
    {
        $state = $this->getState($mailboxId);

        if ($state['status'] !== self::STATUS_OFFLINE) {
            return true;
        }

        // Check if cooldown period has elapsed
        if (time() - $state['tripped_at'] >= $this->cooldownSeconds) {
            // Half-open: allow one retry attempt
            return true;
        }

        return false;
    }

    /**
     * Records a successful network operation, resetting failure counters.
     *
     * @param int $mailboxId Mailbox primary key.
     */
    public function recordSuccess(int $mailboxId): void
    {
        $state = [
            'failures'   => 0,
            'status'     => self::STATUS_HEALTHY,
            'error'      => null,
            'tripped_at' => 0,
        ];

        $this->saveState($mailboxId, $state);
    }

    /**
     * Records a failed network operation, incrementing counter and tripping if threshold met.
     *
     * @param int    $mailboxId     Mailbox primary key.
     * @param string $errorMessage  Diagnostic error message.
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
     *
     * @param int $mailboxId Mailbox primary key.
     * @return string Status identifier.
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
     *
     * @param int $mailboxId Mailbox primary key.
     * @return string|null Last error message or null if healthy.
     */
    public function getLastError(int $mailboxId): ?string
    {
        $state = $this->getState($mailboxId);
        return $state['error'];
    }

    /**
     * Explicitly resets circuit breaker state for a mailbox.
     *
     * @param int $mailboxId Mailbox primary key.
     */
    public function reset(int $mailboxId): void
    {
        $this->recordSuccess($mailboxId);
    }

    /**
     * Resets all in-memory circuit breaker states (useful for testing and flush).
     */
    public static function resetAll(): void
    {
        self::$memoryState = [];
    }

    /**
     * Resolves mailbox circuit state from cache or local memory.
     *
     * @param int $mailboxId Mailbox ID.
     * @return array{failures: int, status: string, error: ?string, tripped_at: int} Circuit state.
     */
    private function getState(int $mailboxId): array
    {
        $key = $this->cacheKey($mailboxId);
        if ($this->cache !== null) {
            try {
                $cached = $this->cache->psr()->get($key);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return self::$memoryState[$key] ?? [
            'failures'   => 0,
            'status'     => self::STATUS_HEALTHY,
            'error'      => null,
            'tripped_at' => 0,
        ];
    }

    /**
     * Persists circuit state into cache and memory.
     *
     * @param int $mailboxId Mailbox ID.
     * @param array{failures: int, status: string, error: ?string, tripped_at: int} $state
     */
    private function saveState(int $mailboxId, array $state): void
    {
        $key = $this->cacheKey($mailboxId);
        self::$memoryState[$key] = $state;

        if ($this->cache !== null) {
            try {
                $this->cache->psr()->set(
                    $key,
                    $state,
                    $this->cooldownSeconds * 2
                );
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }
    }
}
