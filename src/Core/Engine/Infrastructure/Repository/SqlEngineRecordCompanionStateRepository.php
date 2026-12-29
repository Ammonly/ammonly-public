<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionStateRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/**
 * PDO-backed implementation of {@see EngineRecordCompanionStateRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineRecordCompanionStateRepository implements EngineRecordCompanionStateRepositoryInterface
{
    private const string LEGACY_FAVORITES_SUFFIX = 'core_record_favorites';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function toggleUserFavorite(
        string $tablePrefix,
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $recordsTable,
    ): bool {
        $target = RecordCompanionTableResolver::resolveFavoritesTarget(
            $this->pdo,
            $tablePrefix,
            $moduleName,
            $recordsTable,
            !$this->pdo->inTransaction()
        );
        $table = $target['table'] ?? ($tablePrefix . self::LEGACY_FAVORITES_SUFFIX);
        $isDedicated = $target['table'] !== null && $target['isDedicated'];
        $quotedTable = SqlIdentifierValidator::quote($table);

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $isNowFavorite = $this->executeAtomicFavoriteToggle(
                $quotedTable,
                $isDedicated,
                $moduleName,
                $recordId,
                $userId
            );
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $isNowFavorite;
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ((string) $e->getCode() === '23000') {
                return true;
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function isUserFavorite(
        string $tablePrefix,
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $recordsTable,
    ): bool {
        $target = RecordCompanionTableResolver::resolveFavoritesTarget(
            $this->pdo,
            $tablePrefix,
            $moduleName,
            $recordsTable,
            false
        );
        $table = $target['table'] ?? ($tablePrefix . self::LEGACY_FAVORITES_SUFFIX);
        $quotedTable = SqlIdentifierValidator::quote($table);
        $isDedicated = $target['table'] !== null && $target['isDedicated'];
        $sql = $isDedicated
            ? "SELECT 1 FROM {$quotedTable} WHERE `record_id` = :record_id AND `user_id` = :user_id LIMIT 1"
            : "SELECT 1 FROM {$quotedTable} WHERE `module_name` = :module "
                . 'AND `record_id` = :record_id AND `user_id` = :user_id LIMIT 1';
        $params = $isDedicated
            ? [':record_id' => $recordId, ':user_id' => $userId]
            : [':module' => $moduleName, ':record_id' => $recordId, ':user_id' => $userId];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    /** {@inheritdoc} */
    public function fetchUserFavoriteRecordIds(
        string $tablePrefix,
        string $moduleName,
        int $userId,
        ?string $recordsTable,
    ): array {
        $target = RecordCompanionTableResolver::resolveFavoritesTarget(
            $this->pdo,
            $tablePrefix,
            $moduleName,
            $recordsTable,
            false
        );
        $table = $target['table'] ?? ($tablePrefix . self::LEGACY_FAVORITES_SUFFIX);
        $quotedTable = SqlIdentifierValidator::quote($table);
        $isDedicated = $target['table'] !== null && $target['isDedicated'];
        $sql = $isDedicated
            ? "SELECT `record_id` FROM {$quotedTable} WHERE `user_id` = :user_id"
            : "SELECT `record_id` FROM {$quotedTable} WHERE `module_name` = :module AND `user_id` = :user_id";
        $params = $isDedicated ? [':user_id' => $userId] : [':module' => $moduleName, ':user_id' => $userId];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(static fn(mixed $id): int => (int) $id, $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** {@inheritdoc} */
    public function toggleRecordPin(
        string $quotedTable,
        int $recordId,
        string $whereSql,
        array $params,
    ): ?bool {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $updateStmt = $this->pdo->prepare(
                "UPDATE {$quotedTable} SET `is_pinned` = 1 - `is_pinned` WHERE {$whereSql}"
            );
            $updateStmt->execute($params);
            if ($updateStmt->rowCount() === 0) {
                if ($ownTx && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }

                return null;
            }

            $selectStmt = $this->pdo->prepare("SELECT `is_pinned` FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
            $selectStmt->execute([':id' => $recordId]);
            $newVal = $selectStmt->fetchColumn();
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $newVal !== false && (int) $newVal === 1;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function acquireRecordLock(
        string $tableName,
        int $recordId,
        int $actorUserId,
        string $lockedAt,
        bool $canForce,
    ): bool {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $sql = $canForce
            ? "UPDATE {$safeTable} SET `is_locked` = 1, `locked_by` = :locked_by, `locked_at` = :locked_at "
                . 'WHERE `id` = :id'
            : "UPDATE {$safeTable} SET `is_locked` = 1, `locked_by` = :locked_by, `locked_at` = :locked_at "
                . 'WHERE `id` = :id AND (`is_locked` = 0 OR `is_locked` IS NULL OR `locked_by` = :holder_uid)';
        $params = [':locked_by' => $actorUserId, ':locked_at' => $lockedAt, ':id' => $recordId];
        if (!$canForce) {
            $params[':holder_uid'] = $actorUserId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $canForce || $stmt->rowCount() > 0;
    }

    /** {@inheritdoc} */
    public function releaseRecordLock(string $tableName, int $recordId): void
    {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare(
            "UPDATE {$safeTable} SET `is_locked` = 0, `locked_by` = NULL, `locked_at` = NULL WHERE `id` = :id"
        );
        $stmt->execute([':id' => $recordId]);
    }

    /** {@inheritdoc} */
    public function fetchMaxGroupOrder(
        string $quotedTable,
        string $quotedCol,
        string $whereSql,
        array $params,
    ): int {
        $whereClause = $whereSql !== '' ? ' WHERE ' . $whereSql : '';
        $stmt = $this->pdo->prepare("SELECT COALESCE(MAX({$quotedCol}), 0) FROM {$quotedTable}{$whereClause}");
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function executeScopedGroupOrderMutation(
        string $quotedTable,
        string $quotedCol,
        string $whereSql,
        array $scopeParams,
        callable $planFinalIds,
    ): array {
        return $this->runInTransaction(
            function () use ($quotedTable, $quotedCol, $whereSql, $scopeParams, $planFinalIds): array {
                $existingIds = $this->fetchLockedScopedIds($quotedTable, $quotedCol, $whereSql, $scopeParams);
                $finalIds = $planFinalIds($existingIds);
                $this->persistSequentialOrderInTx($quotedTable, $finalIds, $quotedCol, $whereSql, $scopeParams);

                return $finalIds;
            }
        );
    }

    /** {@inheritdoc} */
    public function executeUnscopedBatchOrderMutation(
        string $quotedTable,
        string $quotedCol,
        array $finalIds,
    ): array {
        return $this->runInTransaction(function () use ($quotedTable, $quotedCol, $finalIds): array {
            $this->lockExplicitIds($quotedTable, $finalIds);
            $this->persistSequentialOrderInTx($quotedTable, $finalIds, $quotedCol, '', []);

            return $finalIds;
        });
    }

    private function executeAtomicFavoriteToggle(
        string $quotedTable,
        bool $isDedicated,
        string $moduleName,
        int $recordId,
        int $userId,
    ): bool {
        $insertKeyword = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE'
            : 'INSERT IGNORE';
        if ($isDedicated) {
            $params = [':record_id' => $recordId, ':user_id' => $userId];
            $delSql = "DELETE FROM {$quotedTable} WHERE `record_id` = :record_id AND `user_id` = :user_id";
            $insSql = "{$insertKeyword} INTO {$quotedTable} (`record_id`, `user_id`) VALUES (:record_id, :user_id)";
        } else {
            $params = [':module' => $moduleName, ':record_id' => $recordId, ':user_id' => $userId];
            $delSql = "DELETE FROM {$quotedTable} WHERE `module_name` = :module "
                . 'AND `record_id` = :record_id AND `user_id` = :user_id';
            $insSql = "{$insertKeyword} INTO {$quotedTable} (`module_name`, `record_id`, `user_id`) "
                . 'VALUES (:module, :record_id, :user_id)';
        }
        $deleteStmt = $this->pdo->prepare($delSql);
        $deleteStmt->execute($params);
        if ($deleteStmt->rowCount() > 0) {
            return false;
        }
        $this->pdo->prepare($insSql)->execute($params);

        return true;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function runInTransaction(callable $callback): mixed
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $callback();
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $result;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $scopeParams
     * @return list<int>
     */
    private function fetchLockedScopedIds(
        string $quotedTable,
        string $quotedCol,
        string $whereSql,
        array $scopeParams,
    ): array {
        $whereClause = $whereSql !== '' ? ' WHERE ' . $whereSql : '';
        $forUpdate = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $sql = "SELECT `id` FROM {$quotedTable}{$whereClause} ORDER BY {$quotedCol} ASC, `id` ASC{$forUpdate}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($scopeParams);
        /** @var list<int|string> $rawIds */
        $rawIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_map(static fn(int|string $id): int => (int) $id, $rawIds);
    }

    /** @param list<int> $orderedIds */
    private function lockExplicitIds(string $quotedTable, array $orderedIds): void
    {
        if ($orderedIds === [] || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }
        $placeholders = implode(', ', array_fill(0, count($orderedIds), '?'));
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE `id` IN ({$placeholders}) FOR UPDATE");
        $stmt->execute($orderedIds);
        $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * @param list<int>            $orderedIds
     * @param array<string, mixed> $scopeParams
     */
    private function persistSequentialOrderInTx(
        string $quotedTable,
        array $orderedIds,
        string $quotedCol,
        string $whereSql,
        array $scopeParams,
    ): void {
        if ($orderedIds === []) {
            return;
        }
        $scopeSuffix = $whereSql !== '' ? ' AND ' . $whereSql : '';
        $stmt = $this->pdo->prepare("UPDATE {$quotedTable} SET {$quotedCol} = :ord WHERE `id` = :id{$scopeSuffix}");
        foreach ($orderedIds as $idx => $id) {
            $stmt->execute(array_merge($scopeParams, [':ord' => $idx + 1, ':id' => $id]));
        }
    }
}
