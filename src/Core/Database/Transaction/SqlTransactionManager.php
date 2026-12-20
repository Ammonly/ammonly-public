<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database\Transaction;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use Closure;
use PDO;
use WeakMap;

/**
 * Central Savepoint-Aware Atomic SQL Transaction Manager.
 *
 * Wraps root operations in `PDO::beginTransaction()` / `commit()` / `rollBack()` and
 * transparently isolates nested transactional units via SQL `SAVEPOINT` boundaries.
 * Coordinates state per `PDO` instance via `WeakMap` so nested `transactional()` calls
 * across separate repositories and services share savepoint numbering and `afterCommit` queues.
 *
 * @package App\Core\Database\Transaction
 */
final class SqlTransactionManager implements ResettableCacheInterface
{
    private const string SAVEPOINT_PREFIX = 'ammonly_sp_';

    /** @var WeakMap<PDO, self>|null */
    private static ?WeakMap $pdoRegistry = null;

    private int $depth = 0;

    private int $savepointDepth = 0;

    /** @var list<array{depth: int, callback: callable}> */
    private array $afterCommitQueue = [];

    public function __construct(private readonly PDO $pdo)
    {
        RuntimeMemoryRegistry::register(self::class);
        $registry = self::registry();
        if (!isset($registry[$pdo])) {
            $registry[$pdo] = $this;
        }
    }

    public static function forPdo(PDO $pdo): self
    {
        $registry = self::registry();

        return $registry[$pdo] ?? new self($pdo);
    }

    /**
     * Schedules `$callback` after the outermost transaction on `$pdo` commits (or runs immediately if none active).
     */
    public static function scheduleAfterCommit(?PDO $pdo, callable $callback): void
    {
        if ($pdo === null) {
            $callback();

            return;
        }
        $manager = self::forPdo($pdo);
        if ($manager->inTransaction()) {
            $manager->afterCommit($callback);

            return;
        }
        $callback();
    }

    public static function resetMemoryState(): void
    {
        self::$pdoRegistry = null;
    }

    /**
     * Discards any pending `afterCommit` callbacks registered for `$pdo` (e.g. after raw PDO rollback or job end).
     */
    public static function clearPendingCallbacks(?PDO $pdo): void
    {
        if ($pdo === null) {
            return;
        }
        $registry = self::registry();
        if (isset($registry[$pdo])) {
            $registry[$pdo]->clearAfterCommitCallbacks();
        }
    }

    public function clearAfterCommitCallbacks(): void
    {
        $canonical = self::forPdo($this->pdo);
        if ($canonical !== $this) {
            $canonical->clearAfterCommitCallbacks();

            return;
        }
        $this->afterCommitQueue = [];
    }

    public function afterCommit(callable $callback): void
    {
        $canonical = self::forPdo($this->pdo);
        if ($canonical !== $this) {
            $canonical->afterCommit($callback);

            return;
        }
        if (!$this->inTransaction()) {
            $callback();

            return;
        }
        $this->afterCommitQueue[] = ['depth' => max(1, $this->depth), 'callback' => $callback];
    }

    /**
     * Executes `$callback` inside an atomic root transaction or nested SQL savepoint.
     *
     * @template T
     * @param Closure(PDO): T $callback
     * @return T
     */
    public function transactional(Closure $callback): mixed
    {
        $canonical = self::forPdo($this->pdo);
        if ($canonical !== $this) {
            return $canonical->transactional($callback);
        }

        $isRoot = $this->depth === 0 && !$this->pdo->inTransaction();
        if ($isRoot && $this->afterCommitQueue !== []) {
            $this->afterCommitQueue = [];
        }
        if (!$isRoot && $this->depth === 0 && $this->afterCommitQueue !== []) {
            error_log('[SqlTransactionManager] Entering external PDO transaction with queued afterCommit callbacks.');
        }
        $savepoint = $this->enterBoundary($isRoot);

        $this->depth++;
        try {
            $result = $callback($this->pdo);
            $this->commitBoundary($isRoot, $savepoint);

            return $result;
        } catch (\Exception|\Error $e) {
            $failedDepth = $this->depth;
            $this->depth = max(0, $this->depth - 1);
            if (!$isRoot && $savepoint !== null) {
                $this->savepointDepth = max(0, $this->savepointDepth - 1);
            }
            $this->discardAfterCommitCallbacks($isRoot ? 0 : $failedDepth);
            $this->rollbackBoundary($isRoot, $savepoint);

            throw $e;
        }
    }

    private function enterBoundary(bool $isRoot): ?string
    {
        if ($isRoot) {
            $this->pdo->beginTransaction();

            return null;
        }
        $nextSavepoint = $this->savepointDepth + 1;
        $savepoint = SqlIdentifierValidator::assertIdentifier(
            self::SAVEPOINT_PREFIX . $nextSavepoint,
            'savepoint'
        );
        $this->pdo->exec('SAVEPOINT ' . $savepoint);
        $this->savepointDepth = $nextSavepoint;

        return $savepoint;
    }

    private function commitBoundary(bool $isRoot, ?string $savepoint): void
    {
        $this->depth = max(0, $this->depth - 1);
        if ($isRoot) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            $this->flushAfterCommitCallbacks();
        } elseif ($savepoint !== null) {
            $this->savepointDepth = max(0, $this->savepointDepth - 1);
            $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            if ($this->depth === 0 && !$this->pdo->inTransaction()) {
                $this->flushAfterCommitCallbacks();
            }
        }
    }

    public function depth(): int
    {
        $canonical = self::forPdo($this->pdo);

        return $canonical !== $this ? $canonical->depth() : $this->depth;
    }

    public function inTransaction(): bool
    {
        $canonical = self::forPdo($this->pdo);
        if ($canonical !== $this) {
            return $canonical->inTransaction();
        }

        return $this->depth > 0 || $this->pdo->inTransaction();
    }

    /** @return WeakMap<PDO, self> */
    private static function registry(): WeakMap
    {
        return self::$pdoRegistry ??= new WeakMap();
    }

    private function rollbackBoundary(bool $isRoot, ?string $savepoint): void
    {
        try {
            if ($isRoot) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } elseif ($savepoint !== null && $this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
        } catch (\Exception|\Error $rollbackErr) {
            error_log('[SqlTransactionManager] Rollback error: ' . $rollbackErr->getMessage());
        }
    }

    private function flushAfterCommitCallbacks(): void
    {
        $callbacks = $this->afterCommitQueue;
        $this->afterCommitQueue = [];
        foreach ($callbacks as $entry) {
            try {
                ($entry['callback'])();
            } catch (\Exception|\Error $callbackErr) {
                error_log('[SqlTransactionManager] afterCommit callback error: ' . $callbackErr->getMessage());
            }
        }
    }

    private function discardAfterCommitCallbacks(int $minDepth): void
    {
        if ($minDepth <= 0) {
            $this->afterCommitQueue = [];

            return;
        }
        $this->afterCommitQueue = array_values(array_filter(
            $this->afterCommitQueue,
            static fn(array $entry): bool => $entry['depth'] < $minDepth
        ));
    }
}
