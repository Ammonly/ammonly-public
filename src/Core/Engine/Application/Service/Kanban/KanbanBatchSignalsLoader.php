<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Domain\Repository\EngineKanbanSignalsRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlRelationCatalogReader;
use App\Core\Engine\Infrastructure\Repository\SqlEngineKanbanSignalsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Loads raw record snapshots, parent-relation ID sets, planned calendar follow-ups,
 * and Checklist weighted percentages in constant-count batch queries strictly within the active tier.
 *
 * @package App\Core\Engine\Application\Service\Kanban
 */
final readonly class KanbanBatchSignalsLoader
{
    private const array POLY_REF_COLS = ['process_ref', 'related_party_ref', 'subprocess_ref'];

    private ?PDO $pdo;
    private EngineKanbanSignalsRepositoryInterface $repository;
    private string $defaultPrefix;

    public function __construct(
        PDO|EngineKanbanSignalsRepositoryInterface $pdo,
        ?string $defaultPrefix = null,
        ?EngineKanbanSignalsRepositoryInterface $repository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $repository
            ?? ($pdo instanceof EngineKanbanSignalsRepositoryInterface
                ? $pdo
                : new SqlEngineKanbanSignalsRepository($pdo));
        $this->defaultPrefix = TierPrefixResolver::explicitOrActive($defaultPrefix);
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function fetchRawRowsById(string $table, array $ids): array
    {
        return $this->repository->fetchRawRowsById($table, $ids);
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
        $cols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];

        if ($scope->relationField !== null && isset($cols[$scope->relationField])) {
            return $this->matchRelationColumnInMemory($rawRowMap, $scope->relationField, $parentId, $polyRef);
        }

        $catalogFk = $this->pdo !== null
            ? SqlRelationCatalogReader::resolveRelation1mParentFk(
                $this->pdo,
                $resolvedPrefix,
                $parentMod,
                $scope->targetModule
            )
            : null;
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

        return $this->repository->fetchMmJunctionTargetIds(
            $resolvedPrefix,
            $parentMod,
            $scope->targetModule,
            $parentId
        );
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

        return $this->repository->fetchRecordIdsWithPlannedFollowup(
            $resolvedPrefix . 'mod_calendar_records',
            $targetModule,
            $ids,
            gmdate('Y-m-d H:i:s')
        );
    }

    /**
     * @param list<int> $ids
     * @return array<int, int>
     */
    public function fetchBatchChecklistPercentages(string $targetModule, array $ids, ?string $prefix = null): array
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);

        return $this->repository->fetchBatchChecklistPercentages(
            $resolvedPrefix . 'mod_checklist_records',
            $resolvedPrefix . 'rel_checklist_records',
            $targetModule,
            $ids
        );
    }

    private function resolvePrefixFromTableOrArg(string $table, ?string $prefix): string
    {
        $extracted = TierRegistry::extractTablePrefix($table);
        if ($extracted !== null) {
            return $extracted;
        }

        return $this->resolvePrefix($prefix);
    }

    private function resolvePrefix(?string $prefix): string
    {
        $candidate = $prefix !== null ? trim($prefix) : '';

        return TierRegistry::isValidPrefix($candidate) ? $candidate : $this->defaultPrefix;
    }
}
