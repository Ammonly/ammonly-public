<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Concurrency\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Support\BoundedLruMap;
use InvalidArgumentException;
use PDO;
use Yiisoft\Mutex\Exception\MutexLockedException;
use Yiisoft\Mutex\File\FileMutexFactory;
use Yiisoft\Mutex\MutexFactoryInterface;
use Yiisoft\Mutex\MutexInterface;
use Yiisoft\Mutex\Mysql\MysqlMutexFactory;

/**
 * Distributed and local concurrency lock service powered by Yiisoft Mutex.
 *
 * Prevents race conditions in cron jobs, document sequence generators, webhook handlers,
 * and inventory stock reservations using either MySQL `GET_LOCK` (`MysqlMutexFactory`)
 * or filesystem advisory locks (`FileMutexFactory`).
 *
 * @package App\Core\Concurrency\Application\Service
 */
final class DistributedLockService
{
    private const string DEFAULT_LOCK_PREFIX = 'ammonly:';
    private const int DEFAULT_MAX_POOL_SIZE = 128;

    /**
     * @var array<string, MutexInterface> Bounded LRU pool of mutex instances keyed by normalized lock name.
     */
    private array $mutexPool = [];

    private readonly int $maxPoolSize;

    /**
     * @param MutexFactoryInterface $mutexFactory Underlying Yii3 mutex factory.
     * @param string                $lockPrefix   Namespace prefix applied to all lock keys.
     * @param int                   $maxPoolSize  Maximum pooled mutex entries retained in memory.
     */
    public function __construct(
        private readonly MutexFactoryInterface $mutexFactory,
        private readonly string $lockPrefix = self::DEFAULT_LOCK_PREFIX,
        int $maxPoolSize = self::DEFAULT_MAX_POOL_SIZE,
    ) {
        $this->maxPoolSize = max(1, $maxPoolSize);
    }

    /**
     * Creates a MySQL advisory lock service backed by `GET_LOCK()` / `RELEASE_LOCK()`.
     *
     * @param PDO    $pdo        Active MySQL/MariaDB PDO connection.
     * @param string $lockPrefix Optional namespace prefix.
     * @return self
     */
    public static function createMysql(PDO $pdo, string $lockPrefix = self::DEFAULT_LOCK_PREFIX): self
    {
        return new self(new MysqlMutexFactory($pdo), $lockPrefix);
    }

    /**
     * Creates a filesystem-backed lock service for single-node / CLI concurrency protection.
     *
     * @param string   $mutexPath     Directory path to store lock files.
     * @param string   $lockPrefix    Optional namespace prefix.
     * @param int      $directoryMode Directory creation permissions (default 0775).
     * @param int|null $fileMode      Optional file mode permissions.
     * @return self
     */
    public static function createFile(
        string $mutexPath,
        string $lockPrefix = self::DEFAULT_LOCK_PREFIX,
        int $directoryMode = 0775,
        ?int $fileMode = null
    ): self {
        return new self(new FileMutexFactory($mutexPath, $directoryMode, $fileMode), $lockPrefix);
    }

    /**
     * Executes a callback exclusively under a named mutex lock and releases it automatically.
     *
     * @param string   $lockName Logical lock identifier (e.g. "cron:mail_sync", "prefix:INV:2026").
     * @param callable $callback Critical section callback to execute.
     * @param int      $timeout  Seconds to wait for lock acquisition (0 = fail immediately if locked).
     * @return mixed Result returned by the callback.
     * @throws MutexLockedException If the lock cannot be acquired within the timeout.
     */
    public function executeSynchronized(string $lockName, callable $callback, int $timeout = 0): mixed
    {
        $mutex = $this->acquire($lockName, $timeout);
        try {
            return $callback();
        } finally {
            $mutex->release();
        }
    }

    /**
     * Attempts to execute a callback under a mutex lock, returning `$fallback` if already locked.
     *
     * @param string   $lockName Logical lock identifier.
     * @param callable $callback Critical section callback.
     * @param int      $timeout  Seconds to wait for lock acquisition.
     * @param mixed    $fallback Value returned when lock acquisition times out.
     * @return mixed Callback result or `$fallback` when locked.
     */
    public function tryExecute(
        string $lockName,
        callable $callback,
        int $timeout = 0,
        mixed $fallback = null
    ): mixed {
        try {
            return $this->executeSynchronized($lockName, $callback, $timeout);
        } catch (MutexLockedException) {
            return $fallback;
        }
    }

    /**
     * Acquires a named mutex instance for manual lifecycle control.
     *
     * @param string $lockName Logical lock identifier.
     * @param int    $timeout  Seconds to wait for lock acquisition.
     * @return MutexInterface Acquired mutex instance.
     * @throws MutexLockedException If the lock cannot be acquired within the timeout.
     */
    public function acquire(string $lockName, int $timeout = 0): MutexInterface
    {
        $mutex = $this->createMutex($lockName);
        if (!$mutex->acquire($timeout)) {
            throw new MutexLockedException(sprintf('Unable to acquire the "%s" mutex.', $lockName));
        }

        return $mutex;
    }

    /**
     * Returns or creates a pooled mutex instance for the given lock identifier.
     *
     * Reusing the same `MutexInterface` instance per lock name within the same process prevents
     * `Yiisoft\Mutex\Mutex::__destruct()` from prematurely attempting to release a lock held by
     * another instance in the same process.
     *
     * @param string $lockName Logical lock identifier.
     * @return MutexInterface
     */
    public function createMutex(string $lockName): MutexInterface
    {
        $normalized = $this->normalizeLockName($lockName);
        $existing = BoundedLruMap::get($this->mutexPool, $normalized);
        if ($existing instanceof MutexInterface) {
            return $existing;
        }

        $mutex = $this->mutexFactory->create($normalized);
        BoundedLruMap::put($this->mutexPool, $normalized, $mutex, $this->maxPoolSize);

        return $mutex;
    }

    /**
     * Clears all cached mutex instances held by this service instance.
     */
    public function clearMutexPool(): void
    {
        $this->mutexPool = [];
    }

    /**
     * Returns the current number of cached mutex instances in the bounded pool.
     */
    public function getPoolSize(): int
    {
        return count($this->mutexPool);
    }

    /**
     * Normalizes and validates a logical lock name.
     *
     * @param string $lockName Raw lock name.
     * @return string Prefixed lock name.
     * @throws InvalidArgumentException If the lock name is empty.
     */
    private function normalizeLockName(string $lockName): string
    {
        $trimmed = trim($lockName);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Lock name must not be empty.');
        }

        return $this->lockPrefix . $trimmed;
    }
}
