<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use PDO;

/**
 * SqlRecordCoOwnerRepository.
 *
 * Implements relational co-owner synchronization and queries, dynamically targeting dedicated per-module
 * co-owner tables (e.g. {table}_co_owners) with graceful fallback to p_core_record_co_owners.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final class SqlRecordCoOwnerRepository implements RecordCoOwnerRepositoryInterface
{
    private const string SQL_WHERE_MODULE_AND_RECORD = 'WHERE `module_name` = :module_name '
        . 'AND `record_id` = :record_id ';
    private const string SQL_WHERE_USER_OWNER = "AND (`owner_type` = 'user' OR `owner_type` IS NULL) ";

    private readonly CoOwnerTableResolver $resolver;

    /**
     * SqlRecordCoOwnerRepository constructor.
     *
     * @param PDO                        $pdo      Database connection.
     * @param CoOwnerTableResolver|null  $resolver Optional table target resolver.
     */
    public function __construct(
        private readonly PDO $pdo,
        ?CoOwnerTableResolver $resolver = null,
    ) {
        $this->resolver = $resolver ?? new CoOwnerTableResolver($this->pdo);
    }

    /**
     * Clears table existence cache (useful for testing).
     */
    public static function clearTableCache(): void
    {
        CoOwnerTableResolver::clearTableCache();
    }

    /**
     * Retrieves list of co-owner user IDs for a given module record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record ID.
     * @return array<int> List of user IDs.
     */
    public function findCoOwnerIds(string $moduleName, int $recordId): array
    {
        $target = $this->resolver->resolveTarget($moduleName);
        if ($target['table'] === null || !$this->resolver->hasColumn($target['table'], 'user_id')) {
            return [];
        }

        $ownerTypeClause = $this->resolver->hasColumn($target['table'], 'owner_type')
            ? self::SQL_WHERE_USER_OWNER
            : '';
        if ($target['isDedicated']) {
            $sql = sprintf(
                'SELECT `user_id` FROM `%s` WHERE `record_id` = :record_id '
                . $ownerTypeClause
                . 'ORDER BY `user_id` ASC',
                $target['table']
            );
            $params = [':record_id' => $recordId];
        } else {
            $sql = sprintf(
                'SELECT `user_id` FROM `%s` '
                . self::SQL_WHERE_MODULE_AND_RECORD
                . $ownerTypeClause
                . 'ORDER BY `user_id` ASC',
                $target['table']
            );
            $params = [':module_name' => $moduleName, ':record_id' => $recordId];
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $ids = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $ids[] = (int) $row['user_id'];
        }

        return $ids;
    }

    /**
     * Retrieves list of co-owner structure IDs for a given module record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record ID.
     * @return array<int> List of structure IDs.
     */
    public function findCoOwnerStructureIds(string $moduleName, int $recordId): array
    {
        $target = $this->resolver->resolveTarget($moduleName);
        if (
            $target['table'] === null
            || !$this->resolver->hasColumn($target['table'], 'owner_type')
            || !$this->resolver->hasColumn($target['table'], 'structure_id')
        ) {
            return [];
        }

        if ($target['isDedicated']) {
            $sql = sprintf(
                'SELECT `structure_id` FROM `%s` WHERE `record_id` = :record_id '
                . "AND `owner_type` = 'structure' AND `structure_id` IS NOT NULL "
                . 'ORDER BY `structure_id` ASC',
                $target['table']
            );
            $params = [':record_id' => $recordId];
        } else {
            $sql = sprintf(
                'SELECT `structure_id` FROM `%s` '
                . self::SQL_WHERE_MODULE_AND_RECORD
                . "AND `owner_type` = 'structure' AND `structure_id` IS NOT NULL "
                . 'ORDER BY `structure_id` ASC',
                $target['table']
            );
            $params = [':module_name' => $moduleName, ':record_id' => $recordId];
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $ids = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $ids[] = (int) $row['structure_id'];
        }

        return $ids;
    }

    /**
     * Synchronizes co-owner structure IDs for a module record.
     *
     * @param string     $moduleName   Module machine name.
     * @param int        $recordId     Target record ID.
     * @param array<int> $structureIds Desired list of structure IDs.
     * @return void
     */
    public function syncStructureCoOwners(string $moduleName, int $recordId, array $structureIds): void
    {
        $target = $this->resolver->resolveTarget($moduleName);
        if (
            $target['table'] === null
            || !$this->resolver->hasColumn($target['table'], 'owner_type')
            || !$this->resolver->hasColumn($target['table'], 'structure_id')
        ) {
            return;
        }

        $currentIds = $this->findCoOwnerStructureIds($moduleName, $recordId);
        $targetIds  = array_values(array_unique(array_filter(
            array_map(static fn(mixed $id): int => (int) $id, $structureIds),
            static fn(int $id): bool => $id > 0
        )));

        $tbl = $target['table'];
        $ded = $target['isDedicated'];
        $this->deleteRemovedStructureCoOwners($tbl, $ded, $moduleName, $recordId, array_diff($currentIds, $targetIds));
        $this->insertAddedStructureCoOwners($tbl, $ded, $moduleName, $recordId, array_diff($targetIds, $currentIds));
    }

    /** @param array<int> $toRemove */
    private function deleteRemovedStructureCoOwners(
        string $table,
        bool $isDedicated,
        string $moduleName,
        int $recordId,
        array $toRemove,
    ): void {
        if ($toRemove === []) {
            return;
        }
        $where = $isDedicated ? 'WHERE `record_id` = :record_id ' : (self::SQL_WHERE_MODULE_AND_RECORD);
        $delSql = sprintf(
            "DELETE FROM `%s` %sAND `owner_type` = 'structure' AND `structure_id` = :structure_id",
            $table,
            $where
        );
        $delStmt = $this->pdo->prepare($delSql);
        foreach ($toRemove as $delId) {
            $params = [':record_id' => $recordId, ':structure_id' => $delId];
            if (!$isDedicated) {
                $params[':module_name'] = $moduleName;
            }
            $delStmt->execute($params);
        }
    }

    /** @param array<int> $toAdd */
    private function insertAddedStructureCoOwners(
        string $table,
        bool $isDedicated,
        string $moduleName,
        int $recordId,
        array $toAdd,
    ): void {
        if ($toAdd === []) {
            return;
        }
        $insStmt = $this->pdo->prepare($this->resolver->buildInsertSql($table, $isDedicated, true));
        foreach ($toAdd as $addId) {
            $params = [':record_id' => $recordId, ':structure_id' => $addId];
            if (!$isDedicated) {
                $params[':module_name'] = $moduleName;
            }
            $insStmt->execute($params);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function syncCoOwners(string $moduleName, int $recordId, array $userIds): void
    {
        $target = $this->resolver->resolveTarget($moduleName);
        if ($target['table'] === null) {
            return;
        }

        $currentIds = $this->findCoOwnerIds($moduleName, $recordId);
        $targetIds  = array_values(array_unique(array_filter(
            array_map(static fn(mixed $id): int => (int) $id, $userIds),
            static fn(int $id): bool => $id > 0
        )));

        $toAdd    = array_diff($targetIds, $currentIds);
        $toRemove = array_diff($currentIds, $targetIds);

        if ($toRemove !== []) {
            $delSql = $target['isDedicated']
                ? sprintf(
                    'DELETE FROM `%s` WHERE `record_id` = :record_id AND `user_id` = :user_id',
                    $target['table']
                )
                : sprintf(
                    'DELETE FROM `%s` WHERE `module_name` = :module_name '
                    . 'AND `record_id` = :record_id AND `user_id` = :user_id',
                    $target['table']
                );

            $delStmt = $this->pdo->prepare($delSql);
            foreach ($toRemove as $delId) {
                $params = [':record_id' => $recordId, ':user_id' => $delId];
                if (!$target['isDedicated']) {
                    $params[':module_name'] = $moduleName;
                }
                $delStmt->execute($params);
            }
        }

        if ($toAdd !== []) {
            $insSql = $this->resolver->buildInsertSql($target['table'], $target['isDedicated'], false);
            $insStmt = $this->pdo->prepare($insSql);
            foreach ($toAdd as $addId) {
                $params = [':record_id' => $recordId, ':user_id' => $addId];
                if (!$target['isDedicated']) {
                    $params[':module_name'] = $moduleName;
                }
                $insStmt->execute($params);
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function addCoOwner(string $moduleName, int $recordId, int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        $target = $this->resolver->resolveTarget($moduleName);
        if ($target['table'] === null) {
            return;
        }

        $sql = $this->resolver->buildInsertSql($target['table'], $target['isDedicated'], false);
        $params = [':record_id' => $recordId, ':user_id' => $userId];
        if (!$target['isDedicated']) {
            $params[':module_name'] = $moduleName;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /**
     * {@inheritdoc}
     */
    public function removeCoOwner(string $moduleName, int $recordId, int $userId): void
    {
        $target = $this->resolver->resolveTarget($moduleName);
        if ($target['table'] === null) {
            return;
        }

        if ($target['isDedicated']) {
            $sql = sprintf(
                'DELETE FROM `%s` WHERE `record_id` = :record_id AND `user_id` = :user_id',
                $target['table']
            );
            $params = [':record_id' => $recordId, ':user_id' => $userId];
        } else {
            $sql = sprintf(
                'DELETE FROM `%s` WHERE `module_name` = :module_name '
                . 'AND `record_id` = :record_id AND `user_id` = :user_id',
                $target['table']
            );
            $params = [':module_name' => $moduleName, ':record_id' => $recordId, ':user_id' => $userId];
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /**
     * {@inheritdoc}
     */
    public function isCoOwner(string $moduleName, int $recordId, int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $target = $this->resolver->resolveTarget($moduleName);
        if ($target['table'] === null) {
            return false;
        }

        $ownerTypeClause = $this->resolver->hasColumn($target['table'], 'owner_type')
            ? self::SQL_WHERE_USER_OWNER
            : '';
        if ($target['isDedicated']) {
            $sql = sprintf(
                'SELECT 1 FROM `%s` WHERE `record_id` = :record_id '
                . $ownerTypeClause
                . 'AND `user_id` = :user_id LIMIT 1',
                $target['table']
            );
            $params = [':record_id' => $recordId, ':user_id' => $userId];
        } else {
            $sql = sprintf(
                'SELECT 1 FROM `%s` '
                . self::SQL_WHERE_MODULE_AND_RECORD
                . $ownerTypeClause
                . 'AND `user_id` = :user_id LIMIT 1',
                $target['table']
            );
            $params = [':module_name' => $moduleName, ':record_id' => $recordId, ':user_id' => $userId];
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * {@inheritdoc}
     */
    public function deleteForRecord(string $moduleName, int $recordId): void
    {
        $target = $this->resolver->resolveTarget($moduleName);
        if ($target['table'] === null) {
            return;
        }

        if ($target['isDedicated']) {
            $sql = sprintf('DELETE FROM `%s` WHERE `record_id` = :record_id', $target['table']);
            $params = [':record_id' => $recordId];
        } else {
            $sql = sprintf(
                'DELETE FROM `%s` WHERE `module_name` = :module_name AND `record_id` = :record_id',
                $target['table']
            );
            $params = [':module_name' => $moduleName, ':record_id' => $recordId];
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }
}
