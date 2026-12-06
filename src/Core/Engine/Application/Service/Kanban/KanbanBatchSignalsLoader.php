<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Infrastructure\Metadata\SqlRelationCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Loads raw record snapshots, parent-relation ID sets, planned calendar follow-ups,
 * and Checklist weighted percentages in constant-count batch queries strictly within the active tier.
 *
 * @package App\Core\Engine\Application\Service\Kanban
 */
final readonly class KanbanBatchSignalsLoader
{
    private const array POLY_REF_COLS = ['process_ref', 'related_party_ref', 'subprocess_ref'];

    private string $defaultPrefix;

    public function __construct(
        private PDO $pdo,
        ?string $defaultPrefix = null,
    ) {
        $this->defaultPrefix = $this->resolvePrefix($defaultPrefix, false);
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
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
            error_log('[KanbanBatchSignalsLoader::fetchRawRowsById] ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rawRowMap
     * @return array<int, true>
     */
    public function resolveParentScopedIds(
        string $table,
        EngineViewScopeDto $scope,
        ?string $prefix = null,
        array $rawRowMap = [],
    ): array {
        $resolvedPrefix = $this->resolvePrefixFromTableOrArg($table, $prefix);
        $parentId = (int) $scope->parentRecordId;
        $parentMod = (string) $scope->parentModule;
        $polyRef = $parentMod . ':' . $parentId;
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);

        if ($scope->relationField !== null && isset($cols[$scope->relationField])) {
            return $this->matchRelationColumnInMemory($rawRowMap, $scope->relationField, $parentId, $polyRef);
        }

        $catalogFk = SqlRelationCatalogReader::resolveRelation1mParentFk(
            $this->pdo,
            $resolvedPrefix,
            $parentMod,
            $scope->targetModule
        );
        $candidateCols = array_values(array_filter([
            $catalogFk,
            rtrim($parentMod, 's') . '_id',
            preg_replace('/ies$/', 'y_id', $parentMod),
            $parentMod . '_id',
        ]));
        $matched = [];
        $hasDirectOrPolyCol = false;
        foreach ($candidateCols as $col) {
            if (is_string($col) && isset($cols[$col])) {
                $hasDirectOrPolyCol = true;
                $matched += $this->matchRelationColumnInMemory($rawRowMap, $col, $parentId, $polyRef);
                break;
            }
        }
        foreach (self::POLY_REF_COLS as $refCol) {
            if (isset($cols[$refCol])) {
                $hasDirectOrPolyCol = true;
                $matched += $this->matchRelationColumnInMemory($rawRowMap, $refCol, $parentId, $polyRef);
            }
        }
        if ($hasDirectOrPolyCol) {
            return $matched;
        }

        return $this->queryMmJunctionMatches($resolvedPrefix, $parentMod, $scope->targetModule, $parentId);
    }

    /**
     * @param array<int, array<string, mixed>> $rawRowMap
     * @return array<int, true>
     */
    private function matchRelationColumnInMemory(
        array $rawRowMap,
        string $col,
        int $parentId,
        string $polyRef,
    ): array {
        $isPoly = str_ends_with($col, '_ref') || in_array($col, self::POLY_REF_COLS, true);
        $matched = [];
        foreach ($rawRowMap as $id => $row) {
            $matches = $isPoly
                ? (trim((string) ($row[$col] ?? '')) === $polyRef)
                : ((int) ($row[$col] ?? 0) === $parentId);
            if ($matches) {
                $matched[$id] = true;
            }
        }

        return $matched;
    }

    /**
     * @param list<int> $ids
     * @return array<int, true>
     */
    public function fetchRecordIdsWithPlannedFollowup(
        string $targetModule,
        array $ids,
        ?string $prefix = null,
    ): array {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $calTable = $resolvedPrefix . 'mod_calendar_records';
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
        $params[] = gmdate('Y-m-d H:i:s');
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
            error_log('[KanbanBatchSignalsLoader::fetchRecordIdsWithPlannedFollowup] ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param list<int> $ids
     * @return array<int, int>
     */
    public function fetchBatchChecklistPercentages(string $targetModule, array $ids, ?string $prefix = null): array
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $itemsTable = $resolvedPrefix . 'mod_checklist_records';
        $relTable = $resolvedPrefix . 'rel_checklist_records';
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
            error_log('[KanbanBatchSignalsLoader::fetchBatchChecklistPercentages] ' . $e->getMessage());
        }

        return $pctMap;
    }

    /**
     * @return array<int, true>
     */
    private function queryMmJunctionMatches(string $prefix, string $parentMod, string $targetMod, int $parentId): array
    {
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
                error_log('[KanbanBatchSignalsLoader::queryMmJunctionMatches] ' . $e->getMessage());
            }
        }

        return [];
    }

    private function resolvePrefixFromTableOrArg(string $table, ?string $prefix): string
    {
        $extracted = TierRegistry::extractTablePrefix($table);
        if ($extracted !== null) {
            return $extracted;
        }

        return $this->resolvePrefix($prefix);
    }

    private function resolvePrefix(?string $prefix, bool $useDefault = true): string
    {
        $candidate = $prefix !== null ? trim($prefix) : '';
        if (TierRegistry::isValidPrefix((string) ($candidate))) {
            return $candidate;
        }
        if ($useDefault && TierRegistry::isValidPrefix((string) ($this->defaultPrefix))) {
            return $this->defaultPrefix;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }
}
