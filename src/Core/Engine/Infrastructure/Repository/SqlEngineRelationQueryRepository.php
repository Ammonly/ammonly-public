<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineRelationQueryRepositoryInterface;
use PDO;

/**
 * PDO-backed implementation of {@see EngineRelationQueryRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineRelationQueryRepository implements EngineRelationQueryRepositoryInterface
{
    private const string MODE_ENTITY_LINK = 'entity_link';
    private const string MODE_POLYMORPHIC = 'polymorphic';
    private const string MODE_MISSING = 'missing';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function findHierarchyRecord(
        string $tableName,
        string $primaryKey,
        string $colList,
        int $recordId,
    ): ?array {
        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s = :id LIMIT 1',
            $colList,
            SqlIdentifierValidator::quote($tableName),
            SqlIdentifierValidator::quote($primaryKey)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function findParentRecordId(string $tableName, int $recordId): ?int
    {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare("SELECT `parent_id` FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $rawParent = $stmt->fetchColumn();
        if ($rawParent === false || $rawParent === null || (int) $rawParent <= 0) {
            return null;
        }

        return (int) $rawParent;
    }

    /** {@inheritdoc} */
    public function fetchHierarchyChildrenRows(
        string $tableName,
        string $colList,
        array $parentIds,
        string $accessFilter,
        bool $ordered,
    ): array {
        if ($parentIds === []) {
            return [];
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $placeholders = implode(', ', array_fill(0, count($parentIds), '?'));
        $orderSql = $ordered ? ' ORDER BY `id` ASC' : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$colList} FROM {$quotedTable} WHERE `parent_id` IN ({$placeholders}){$accessFilter}{$orderSql}"
        );
        $stmt->execute(array_values($parentIds));

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function fetchHierarchyChildrenIds(
        string $tableName,
        array $parentIds,
        string $accessFilter,
    ): array {
        if ($parentIds === []) {
            return [];
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $placeholders = implode(', ', array_fill(0, count($parentIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$quotedTable} WHERE `parent_id` IN ({$placeholders}){$accessFilter}"
        );
        $stmt->execute(array_values($parentIds));

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** {@inheritdoc} */
    public function fetchRelationOptionRows(
        string $tableName,
        string $selectCols,
        string $whereClause,
        array $params,
        int $limit,
    ): array {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $safeLimit = max(1, min(100, $limit));
        $sql = sprintf(
            'SELECT %s FROM %s AS t%s ORDER BY t.`id` DESC LIMIT %d',
            $selectCols,
            $quotedTable,
            $whereClause,
            $safeLimit
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function fetchMmRelatedRecords(
        string $selectCols,
        string $fromAndJoinSql,
        string $whereSql,
        array $params,
        int $limit,
    ): array {
        $sql = sprintf(
            'SELECT %s FROM %s %s ORDER BY t.`id` DESC LIMIT %d',
            $selectCols,
            $fromAndJoinSql,
            $whereSql,
            max(1, $limit)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function countAndFetchMmAvailableRecords(array $querySpec, array $params): array
    {
        $quotedTarget = $querySpec['quoted_target_table'];
        $whereSql = $querySpec['where_sql'];
        $perPage = max(1, $querySpec['per_page']);

        $stmtCount = $this->pdo->prepare(sprintf('SELECT COUNT(*) FROM %s AS t %s', $quotedTarget, $whereSql));
        $stmtCount->execute($params);
        $total = (int) $stmtCount->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, $querySpec['page']);
        if ($page > $totalPages && $total > 0) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;

        $sql = sprintf(
            'SELECT %s FROM %s AS t %s ORDER BY t.%s %s LIMIT %d OFFSET %d',
            $querySpec['select_cols'],
            $quotedTarget,
            $whereSql,
            SqlIdentifierValidator::quote($querySpec['sort_field']),
            $querySpec['sort_order'],
            $perPage,
            $offset
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $records */
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'total'       => $total,
            'page'        => $page,
            'total_pages' => $totalPages,
            'records'     => $records,
        ];
    }

    /** {@inheritdoc} */
    public function executeMmPivotLink(array $info, int $sourceRecordId, int $targetRecordId): bool
    {
        $mode = (string) ($info['mode'] ?? '');
        if ($mode === self::MODE_MISSING || (string) ($info['table'] ?? '') === '') {
            return false;
        }
        $kw = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $tbl = SqlIdentifierValidator::quote((string) $info['table']);
        if ($mode === self::MODE_POLYMORPHIC) {
            return $this->pdo->prepare(
                "{$kw} INTO {$tbl} (`source_module`, `source_id`, `target_module`, `target_id`) "
                . 'VALUES (:smod, :source_id, :tmod, :target_id)'
            )->execute([
                ':smod'      => (string) $info['source_module'],
                ':source_id' => $sourceRecordId,
                ':tmod'      => (string) $info['target_module'],
                ':target_id' => $targetRecordId,
            ]);
        }
        [$modCol, $binds] = $this->buildStandardDmlBindings($info, $mode, $sourceRecordId, $targetRecordId);
        $colsSql = SqlIdentifierValidator::quote((string) $info['source_col']) . ', '
            . SqlIdentifierValidator::quote((string) $info['target_col']) . ($modCol !== '' ? ", {$modCol}" : '');
        $valsSql = $modCol !== '' ? ':source_id, :target_id, :entity_mod' : ':source_id, :target_id';

        return $this->pdo->prepare("{$kw} INTO {$tbl} ({$colsSql}) VALUES ({$valsSql})")->execute($binds);
    }

    /** {@inheritdoc} */
    public function executeMmPivotUnlink(array $info, int $sourceRecordId, int $targetRecordId): bool
    {
        $mode = (string) ($info['mode'] ?? '');
        if ($mode === self::MODE_MISSING || (string) ($info['table'] ?? '') === '') {
            return false;
        }
        $tbl = SqlIdentifierValidator::quote((string) $info['table']);
        if ($mode === self::MODE_POLYMORPHIC) {
            return $this->pdo->prepare(
                "DELETE FROM {$tbl} WHERE (`source_module` = :smod1 AND `source_id` = :sid1 "
                . 'AND `target_module` = :tmod1 AND `target_id` = :tid1) '
                . 'OR (`target_module` = :smod2 AND `target_id` = :sid2 '
                . 'AND `source_module` = :tmod2 AND `source_id` = :tid2)'
            )->execute([
                ':smod1' => (string) $info['source_module'],
                ':sid1'  => $sourceRecordId,
                ':tmod1' => (string) $info['target_module'],
                ':tid1'  => $targetRecordId,
                ':smod2' => (string) $info['source_module'],
                ':sid2'  => $sourceRecordId,
                ':tmod2' => (string) $info['target_module'],
                ':tid2'  => $targetRecordId,
            ]);
        }
        [$modCol, $binds] = $this->buildStandardDmlBindings($info, $mode, $sourceRecordId, $targetRecordId);
        $whereSql = SqlIdentifierValidator::quote((string) $info['source_col']) . ' = :source_id AND '
            . SqlIdentifierValidator::quote((string) $info['target_col']) . ' = :target_id'
            . ($modCol !== '' ? " AND {$modCol} = :entity_mod" : '');

        return $this->pdo->prepare("DELETE FROM {$tbl} WHERE {$whereSql}")->execute($binds);
    }

    /** {@inheritdoc} */
    public function runInTransaction(callable $callback): mixed
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        $committed = false;
        try {
            $result = $callback();
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            $committed = true;

            return $result;
        } finally {
            if ($startedTx && !$committed && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    /**
     * @param array<string, mixed> $info
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function buildStandardDmlBindings(array $info, string $mode, int $srcId, int $tgtId): array
    {
        $binds = [':source_id' => $srcId, ':target_id' => $tgtId];
        if ($mode !== self::MODE_ENTITY_LINK || empty($info['fixed_mod_col'])) {
            return ['', $binds];
        }
        $binds[':entity_mod'] = (string) ($info['fixed_mod_val'] ?? '');

        return [SqlIdentifierValidator::quote((string) $info['fixed_mod_col']), $binds];
    }
}
