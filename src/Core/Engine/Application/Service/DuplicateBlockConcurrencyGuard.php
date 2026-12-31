<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use PDO;
use Yiisoft\Mutex\MutexInterface;

/**
 * Serializes concurrent save operations on fields configured with `duplicate_mode = 'block'`
 * using sorted per-token advisory mutexes and post-lock re-validation (`#697` / `ADR-0045`).
 */
final readonly class DuplicateBlockConcurrencyGuard
{
    private const int LOCK_TIMEOUT_SECONDS = 5;

    public function __construct(
        private ?PDO $pdo,
        private ?DistributedLockService $lockService,
        private LiveDuplicateCheckService $duplicateService,
    ) {
    }

    /**
     * Executes a transactional record creation inside `duplicate_mode = 'block'` token mutexes.
     *
     * @param array<int, FieldMetadata> $preValFields
     * @param array<string, mixed>      $data
     * @param callable(): int           $txCallback
     */
    public static function runTransactionalCreate(
        PDO $pdo,
        array $preValFields,
        array $data,
        string $tableName,
        callable $txCallback,
        ?PermissionContext $context = null,
    ): int {
        $tx = SqlTransactionManager::forPdo($pdo);

        return (new LiveDuplicateCheckService($pdo))->executeWithBlockingDuplicateLocks(
            $preValFields,
            $data,
            $tableName,
            null,
            static fn(): int => $tx->transactional($txCallback),
            $context
        );
    }

    /**
     * Executes `$callback` under sorted per-token mutex locks, re-validating blocking duplicates after acquisition.
     *
     * @template T
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     * @param list<string>              $lockKeys
     * @param callable(): T             $callback
     * @return T
     */
    public function execute(
        array $fields,
        array $data,
        string $table,
        ?int $recordId,
        array $lockKeys,
        callable $callback,
        ?PermissionContext $context = null,
    ): mixed {
        if ($lockKeys === []) {
            return $callback();
        }

        $effectiveLocker = $this->lockService ?? self::resolveDefaultMysqlLocker($this->pdo);
        $acquired = [];
        try {
            if ($effectiveLocker !== null) {
                $sortedKeys = array_values(array_unique($lockKeys));
                sort($sortedKeys);
                foreach ($sortedKeys as $key) {
                    $acquired[] = $effectiveLocker->acquire($key, self::LOCK_TIMEOUT_SECONDS);
                }
            }

            $errors = $this->duplicateService->validateBlockingDuplicates($fields, $data, $table, $recordId, $context);
            if ($errors !== []) {
                throw new ValidationException($errors);
            }

            return $callback();
        } finally {
            for ($i = count($acquired) - 1; $i >= 0; $i--) {
                /** @var MutexInterface $mutex */
                $mutex = $acquired[$i];
                $mutex->release();
            }
        }
    }

    private static function resolveDefaultMysqlLocker(?PDO $pdo): ?DistributedLockService
    {
        if ($pdo === null) {
            return null;
        }
        $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));

        return $driver === 'mysql' ? DistributedLockService::createMysql($pdo) : null;
    }
}
