<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database\Transaction;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use Closure;
use Exception;
use PDO;

/**
 * Central Savepoint-Aware Atomic SQL Transaction Manager.
 *
 * Wraps root operations in `PDO::beginTransaction()` / `commit()` / `rollBack()` and
 * transparently isolates nested transactional units via SQL `SAVEPOINT` boundaries.
 *
 * @package App\Core\Database\Transaction
 */
final class SqlTransactionManager
{
    private const string SAVEPOINT_PREFIX = 'ammonly_sp_';

    private int $depth = 0;

    public function __construct(private readonly PDO $pdo)
    {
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
        $isRoot = $this->depth === 0 && !$this->pdo->inTransaction();
        $savepoint = null;

        if ($isRoot) {
            $this->pdo->beginTransaction();
        } else {
            $savepoint = SqlIdentifierValidator::assertIdentifier(
                self::SAVEPOINT_PREFIX . ($this->depth + 1),
                'savepoint'
            );
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }

        $this->depth++;
        try {
            $result = $callback($this->pdo);
            $this->depth--;
            if ($isRoot) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->commit();
                }
            } elseif ($savepoint !== null) {
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }

            return $result;
        } catch (Exception $e) {
            $this->depth = max(0, $this->depth - 1);
            $this->rollbackBoundary($isRoot, $savepoint);

            throw $e;
        }
    }

    public function depth(): int
    {
        return $this->depth;
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0 || $this->pdo->inTransaction();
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
        } catch (Exception $rollbackErr) {
            error_log('[SqlTransactionManager] Rollback error: ' . $rollbackErr->getMessage());
        }
    }
}
