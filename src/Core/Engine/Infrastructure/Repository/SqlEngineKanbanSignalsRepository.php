<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineKanbanSignalsRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlRelationCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * PDO-backed implementation of {@see EngineKanbanSignalsRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineKanbanSignalsRepository implements EngineKanbanSignalsRepositoryInterface
{
    private const array POLY_REF_COLS = ['process_ref', 'related_party_ref', 'subprocess_ref'];

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function fetchRawRowsById(string $table, array $ids): array
    {
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
        if ($cols === [] || $ids === [] || !SqlIdentifierValidator::isValid($table)) {
            return [];
        }
        $ph = implode(', ', array_fill(0, count($ids), '?'));
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
        $sql = 'SELECT ' . $colSql . ' FROM '
            . SqlIdentifierValidator::quote($table) . " WHERE `id` IN ({$ph})";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_values($ids));
            $map = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $map[(int) $row['id']] = $row;
            }

            return $map;
        } catch (PDOException $e) {
            error_log('[SqlEngineKanbanSignalsRepository::fetchRawRowsById] ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function fetchMmJunctionTargetIds(
        string $prefix,
        string $parentMod,
        string $targetMod,
        int $parentId,
    ): array {
        $pFk = str_ends_with($parentMod, 'ies')
            ? substr($parentMod, 0, -3) . 'y_id'
            : rtrim($parentMod, 's') . '_id';
        $tFk = str_ends_with($targetMod, 'ies')
            ? substr($targetMod, 0, -3) . 'y_id'
            : rtrim($targetMod, 's') . '_id';
        $candidates = [
            [$prefix . "rel_{$parentMod}_{$targetMod}_records", $pFk, $tFk],
            [$prefix . "rel_{$targetMod}_{$parentMod}_records", $pFk, $tFk],
        ];
        $catalogJunction = SqlRelationCatalogReader::resolveRelationMmJunctionTable(
            $this->pdo,
            $prefix,
            $parentMod,
            $targetMod
        );
        if ($catalogJunction !== null) {
            array_unshift($candidates, [$catalogJunction, $pFk, $tFk]);
        }
        foreach ($candidates as [$relTable, $pCol, $tCol]) {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable);
            if (!isset($cols[$pCol], $cols[$tCol])) {
                continue;
            }
            $sql = 'SELECT ' . SqlIdentifierValidator::quote($tCol)
                . ' FROM ' . SqlIdentifierValidator::quote($relTable)
                . ' WHERE ' . SqlIdentifierValidator::quote($pCol) . ' = :pid';
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':pid' => $parentId]);
                $matched = [];
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $tid) {
                    $matched[(int) $tid] = true;
                }

                return $matched;
            } catch (PDOException $e) {
                error_log('[SqlEngineKanbanSignalsRepository::fetchMmJunctionTargetIds] ' . $e->getMessage());
            }
        }

        return [];
    }

    /** {@inheritdoc} */
    public function fetchRecordIdsWithPlannedFollowup(
        string $calTable,
        string $targetModule,
        array $ids,
        string $nowUtc,
    ): array {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $calTable);
        $refCols = array_values(array_intersect(self::POLY_REF_COLS, array_keys($cols)));
        if ($ids === [] || $refCols === []) {
            return [];
        }

        $refs = array_map(static fn(int $id): string => $targetModule . ':' . $id, $ids);
        $ph = implode(', ', array_fill(0, count($refs), '?'));
        $orParts = array_map(
            static fn(string $c): string => SqlIdentifierValidator::quote($c) . " IN ({$ph})",
            $refCols
        );
        $params = [];
        for ($colIdx = 0, $colTotal = count($refCols); $colIdx < $colTotal; $colIdx++) {
            array_push($params, ...$refs);
        }
        $params[] = $nowUtc;
        $selCols = implode(
            ', ',
            array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $refCols)
        );
        $sql = "SELECT {$selCols} FROM " . SqlIdentifierValidator::quote($calTable)
            . ' WHERE (' . implode(' OR ', $orParts) . ') AND `special_access` = 1 '
            . "AND COALESCE(`status`, 'planned') NOT IN ('completed', 'cancelled', 'canceled') "
            . 'AND COALESCE(`end_date`, `start_date`) >= ?';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $matched = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                foreach ($refCols as $rc) {
                    $val = (string) ($row[$rc] ?? '');
                    if (str_starts_with($val, $targetModule . ':')) {
                        $matched[(int) substr($val, strlen($targetModule) + 1)] = true;
                    }
                }
            }

            return $matched;
        } catch (PDOException $e) {
            error_log('[SqlEngineKanbanSignalsRepository::fetchRecordIdsWithPlannedFollowup] ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function fetchBatchChecklistPercentages(
        string $itemsTable,
        string $relTable,
        string $targetModule,
        array $ids,
    ): array {
        if ($ids === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $itemsTable) === []) {
            return [];
        }
        $pctMap = [];
        try {
            $stmtTotal = $this->pdo->prepare(
                'SELECT SUM(CASE WHEN `weight` > 1 THEN `weight` ELSE 1 END) FROM '
                . SqlIdentifierValidator::quote($itemsTable)
                . ' WHERE `target_module` = :mod AND `special_access` = 1 AND `is_active` = 1'
            );
            $stmtTotal->execute([':mod' => $targetModule]);
            $totalWeight = (int) $stmtTotal->fetchColumn();
            if ($totalWeight > 0) {
                $ph = implode(', ', array_fill(0, count($ids), '?'));
                $stmtDone = $this->pdo->prepare(
                    'SELECT r.`target_record_id`, SUM(CASE WHEN i.`weight` > 1 THEN i.`weight` ELSE 1 END) AS `dw` '
                    . 'FROM ' . SqlIdentifierValidator::quote($relTable) . ' r '
                    . 'INNER JOIN ' . SqlIdentifierValidator::quote($itemsTable) . ' i ON i.`id` = r.`checklist_id` '
                    . "WHERE r.`target_module` = ? AND r.`is_completed` = 1 AND r.`target_record_id` IN ({$ph}) "
                    . 'GROUP BY r.`target_record_id`'
                );
                $stmtDone->execute(array_merge([$targetModule], array_values($ids)));
                $pctMap = array_fill_keys($ids, 0);
                foreach ($stmtDone->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $rid = (int) $row['target_record_id'];
                    $pctMap[$rid] = min(100, (int) round(((int) $row['dw'] / $totalWeight) * 100));
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlEngineKanbanSignalsRepository::fetchBatchChecklistPercentages] ' . $e->getMessage());
        }

        return $pctMap;
    }

    /** {@inheritdoc} */
    public function updateEnrichedStageColumns(string $table, int $recordId, array $data): void
    {
        if ($data === [] || !SqlIdentifierValidator::isValid($table)) {
            return;
        }
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $setClauses = [];
        $params = [':id' => $recordId];
        foreach ($data as $col => $val) {
            if (!isset($tableCols[$col]) || !SqlIdentifierValidator::isValid($col)) {
                continue;
            }
            $pKey = ':p_' . $col;
            $setClauses[] = SqlIdentifierValidator::quote($col) . ' = ' . $pKey;
            $params[$pKey] = $val;
        }
        if ($setClauses === []) {
            return;
        }
        $sql = 'UPDATE ' . SqlIdentifierValidator::quote($table)
            . ' SET ' . implode(', ', $setClauses) . ' WHERE `id` = :id';
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        } catch (PDOException $e) {
            error_log('[SqlEngineKanbanSignalsRepository::updateEnrichedStageColumns] ' . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function executeStatusTransitionUpdate(
        string $table,
        string $statusCol,
        int $id,
        string $trimmedStatus,
        array $stageMutation,
    ): bool {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $safeTable = SqlIdentifierValidator::quote($table);
        $safeCol = SqlIdentifierValidator::quote($statusCol);
        $where = ['`id` = :id'];
        if (isset($cols['special_access'])) {
            $where[] = '`special_access` = 1';
        }
        if (isset($cols['is_locked'])) {
            $where[] = '(`is_locked` = 0 OR `is_locked` IS NULL)';
        }
        $whereSql = implode(' AND ', $where);
        $baseParams = [':status' => $trimmedStatus, ':id' => $id];
        $sql = "UPDATE {$safeTable} SET {$safeCol} = :status" . $stageMutation['extra_sql'] . " WHERE {$whereSql}";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge($baseParams, $stageMutation['extra_params']));

            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            error_log('[SqlEngineKanbanSignalsRepository::executeStatusTransitionUpdate] ' . $e->getMessage());
            $stmtFallback = $this->pdo->prepare("UPDATE {$safeTable} SET {$safeCol} = :status WHERE {$whereSql}");
            $stmtFallback->execute($baseParams);

            return $stmtFallback->rowCount() > 0;
        }
    }
}
