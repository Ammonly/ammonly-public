<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Repository\SqlNestedSetTreeRepository;
use InvalidArgumentException;
use PDO;

/** Hybrid Adjacency List + Nested Set + Materialized Path Tree Service. */
final readonly class NestedSetTreeService
{
    private SqlNestedSetTreeRepository $repository;

    public function __construct(PDO|SqlNestedSetTreeRepository $repository)
    {
        $this->repository = $repository instanceof SqlNestedSetTreeRepository
            ? $repository
            : new SqlNestedSetTreeRepository($repository);
    }

    /** Rebuilds menu tree coordinates safely per target_tier_id using valid menu columns. */
    public function rebuildMenuTree(string $tableName, ?int $targetTierId = null): int
    {
        $safeTable = $this->repository->sanitizeIdentifier($tableName);
        if ($targetTierId !== null && $targetTierId > 0) {
            return $this->rebuildTree($safeTable, ['target_tier_id' => $targetTierId], 'route_url');
        }
        $total = 0;
        foreach ($this->repository->fetchDistinctTierIds($safeTable) as $tierId) {
            $total += $this->rebuildTree($safeTable, ['target_tier_id' => $tierId], 'route_url');
        }
        return $total;
    }

    /** @param array<string, mixed> $scope */
    public function rebuildTree(
        string $tableName,
        array $scope = [],
        string $slugColumn = 'slug',
        bool $preserveSortOrder = false,
    ): int {
        $safeTable = $this->repository->sanitizeIdentifier($tableName);
        $isMenuTable = str_ends_with($safeTable, '_core_menu_records');
        $preferredSlug = ($isMenuTable && in_array($slugColumn, ['slug', 'path'], true)) ? 'route_url' : $slugColumn;

        if (NestedSetBatchDeferralContext::isDeferred()) {
            NestedSetBatchDeferralContext::defer($this->repository, $safeTable, $scope, $preferredSlug);
            return 0;
        }

        if ($isMenuTable && !array_key_exists('target_tier_id', $scope)) {
            $total = 0;
            foreach ($this->repository->fetchDistinctTierIds($safeTable) as $tierId) {
                $total += $this->rebuildSingleScope(
                    $safeTable,
                    array_merge($scope, ['target_tier_id' => $tierId]),
                    $preferredSlug,
                    $preserveSortOrder
                );
            }
            return $total;
        }

        return $this->rebuildSingleScope($safeTable, $scope, $preferredSlug, $preserveSortOrder);
    }

    /** @param array<string, mixed> $scope */
    public function moveNode(
        string $tableName, int $nodeId, ?int $newParentId,
        string $position = 'last-child', ?int $referenceNodeId = null, array $scope = [], string $slugColumn = 'slug'
    ): bool {
        $safeTable = $this->repository->sanitizeIdentifier($tableName);
        $effectiveSlug = $this->repository->resolveAvailableSlugColumn($safeTable, $slugColumn);
        $effectiveScope = $this->resolveEffectiveScopeForNode($safeTable, $nodeId, $scope);
        $rows = $this->repository->fetchScopedRows($safeTable, $effectiveScope, $effectiveSlug);
        $rowsById = $this->indexById($rows);
        if (!isset($rowsById[$nodeId])) {
            return false;
        }
        $effectiveParentId = $this->resolveTargetParent($newParentId, $position, $referenceNodeId, $rowsById);
        if ($effectiveParentId !== null && $this->isDescendantOrSelf($nodeId, $effectiveParentId, $rowsById)) {
            throw new InvalidArgumentException('Cannot move a tree node into itself or its own descendant.');
        }
        $ordered = $this->buildReorderedSiblings($nodeId, $effectiveParentId, $position, $referenceNodeId, $rows);
        $this->repository->updateSiblingOrder($safeTable, $effectiveParentId, $ordered);
        $this->rebuildTree($safeTable, $effectiveScope, $effectiveSlug);
        return true;
    }

    /** @param array<string, mixed> $scope @return list<int> */
    public function getSubtreeIds(string $tableName, int $rootNodeId, array $scope = []): array
    {
        $safeTable = $this->repository->sanitizeIdentifier($tableName);
        $node = $this->fetchNodeBounds($safeTable, $rootNodeId);
        if ($node === null) {
            return [];
        }
        $effectiveScope = $this->mergeNodeTierScope($scope, $node['target_tier_id']);
        return $this->repository->fetchSubtreeIds($safeTable, $node['lft'], $node['rgt'], $effectiveScope);
    }

    /**
     * @param array<string, mixed> $scope
     * @param list<string>         $columns
     * @return list<array<string, mixed>>
     */
    public function getBreadcrumbs(
        string $tableName, int $nodeId, array $scope = [],
        array $columns = ['id', 'parent_id', 'level', 'lft', 'rgt', 'sort_order', 'path', 'slug']
    ): array {
        $safeTable = $this->repository->sanitizeIdentifier($tableName);
        $node = $this->fetchNodeBounds($safeTable, $nodeId);
        if ($node === null) {
            return [];
        }
        $effectiveScope = $this->mergeNodeTierScope($scope, $node['target_tier_id']);
        return $this->repository->fetchBreadcrumbRows(
            $safeTable, $node['lft'], $node['rgt'], $effectiveScope, $columns
        );
    }

    /** @param array<string, mixed> $nodeRow */
    public function hasChildren(array $nodeRow): bool
    {
        return $this->countDescendants($nodeRow) > 0;
    }

    /** @param array<string, mixed> $nodeRow */
    public function countDescendants(array $nodeRow): int
    {
        $lft = (int) ($nodeRow['lft'] ?? 0);
        $rgt = (int) ($nodeRow['rgt'] ?? 0);
        return $rgt > $lft ? intdiv($rgt - $lft - 1, 2) : 0;
    }

    /** @param array<string, mixed> $scope */
    private function rebuildSingleScope(
        string $safeTable,
        array $scope,
        string $preferredSlug,
        bool $preserveSortOrder = false,
    ): int {
        $effectiveSlugCol = $this->repository->resolveAvailableSlugColumn($safeTable, $preferredSlug);
        $rows = $this->repository->fetchScopedRows($safeTable, $scope, $effectiveSlugCol);
        if ($rows === []) {
            return 0;
        }
        $computed = $this->computeNestedSetCoordinates($rows, $effectiveSlugCol);
        unset($rows);
        $this->repository->persistCoordinates($safeTable, $computed, $preserveSortOrder);
        $count = count($computed);
        unset($computed);

        return $count;
    }

    /** @return array{lft: int, rgt: int, target_tier_id: int|null}|null */
    private function fetchNodeBounds(string $safeTable, int $nodeId): ?array
    {
        $row = $this->repository->fetchNodeRow($safeTable, $nodeId);
        if ($row === null) {
            return null;
        }
        $tierId = isset($row['target_tier_id']) && (int) $row['target_tier_id'] > 0
            ? (int) $row['target_tier_id']
            : null;
        if ((int) ($row['lft'] ?? 0) <= 0 || (int) ($row['rgt'] ?? 0) <= (int) ($row['lft'] ?? 0)) {
            $autoScope = $tierId !== null ? ['target_tier_id' => $tierId] : [];
            $preferredSlug = str_contains($safeTable, 'menu') ? 'route_url' : 'slug';
            $this->rebuildTree($safeTable, $autoScope, $preferredSlug);
            $row = $this->repository->fetchNodeRow($safeTable, $nodeId);
            if ($row === null) {
                return null;
            }
        }
        return [
            'lft' => (int) ($row['lft'] ?? 1),
            'rgt' => (int) ($row['rgt'] ?? 2),
            'target_tier_id' => $tierId,
        ];
    }

    /** @param array<string, mixed> $scope @return array<string, mixed> */
    private function resolveEffectiveScopeForNode(string $safeTable, int $nodeId, array $scope): array
    {
        if (!str_ends_with($safeTable, '_core_menu_records') || array_key_exists('target_tier_id', $scope)) {
            return $scope;
        }
        $nodeRow = $this->repository->fetchNodeRow($safeTable, $nodeId);
        $tierId = isset($nodeRow['target_tier_id']) ? (int) $nodeRow['target_tier_id'] : 0;
        return $tierId > 0 ? array_merge($scope, ['target_tier_id' => $tierId]) : $scope;
    }

    /** @param array<string, mixed> $scope @return array<string, mixed> */
    private function mergeNodeTierScope(array $scope, ?int $nodeTierId): array
    {
        if ($nodeTierId !== null && $nodeTierId > 0 && !array_key_exists('target_tier_id', $scope)) {
            return array_merge($scope, ['target_tier_id' => $nodeTierId]);
        }
        return $scope;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{id: int, parent_id: int|null, level: int, lft: int, rgt: int, sort_order: int, path: string}>
     */
    private function computeNestedSetCoordinates(array $rows, string $slugColumn): array
    {
        $rowsById = $this->indexById($rows);
        $childrenMap = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $pid = isset($row['parent_id']) && (int) $row['parent_id'] > 0 ? (int) $row['parent_id'] : null;
            if ($pid !== null && (!isset($rowsById[$pid]) || $this->isDescendantOrSelf($id, $pid, $rowsById))) {
                $pid = null;
            }
            $childrenMap[$pid ?? 0][] = $row;
        }
        $counter = 0;
        $result = [];
        $this->traverseBranch(0, 1, '', $childrenMap, $slugColumn, $counter, $result);
        return $result;
    }

    /** @param array<int, list<array<string, mixed>>> $childrenMap @param list<array<string, mixed>> $result */
    private function traverseBranch(
        int $parentKey, int $level, string $parentPath, array $childrenMap,
        string $slugColumn, int &$counter, array &$result
    ): void {
        foreach ($childrenMap[$parentKey] ?? [] as $idx => $row) {
            $id = (int) $row['id'];
            $lft = ++$counter;
            $segment = $this->extractSlugSegment($row, $slugColumn, $id);
            $currentPath = $parentPath !== '' ? $parentPath . '/' . $segment : $segment;
            $currentIndex = count($result);
            $result[] = [
                'id' => $id,
                'parent_id' => $parentKey > 0 ? $parentKey : null,
                'level' => $level,
                'lft' => $lft,
                'rgt' => 0,
                'sort_order' => $idx + 1,
                'path' => $currentPath,
            ];
            $this->traverseBranch($id, $level + 1, $currentPath, $childrenMap, $slugColumn, $counter, $result);
            $result[$currentIndex]['rgt'] = ++$counter;
        }
    }

    /** @param array<string, mixed> $row */
    private function extractSlugSegment(array $row, string $slugColumn, int $fallbackId): string
    {
        $raw = trim((string) ($row[$slugColumn] ?? $row['slug'] ?? $row['route_url'] ?? ''));
        if ($raw === '') {
            $labelFallback = trim((string) ($row['label'] ?? $row['title'] ?? ''));
            $slugified = trim((string) preg_replace('/[^a-z0-9]+/i', '-', strtolower($labelFallback)), '-');
            if ($slugified !== '') {
                return $slugified;
            }
        }
        $cleaned = trim($raw, '/');
        if (str_starts_with($cleaned, 'cms/')) {
            $cleaned = substr($cleaned, 4);
        } elseif (str_starts_with($cleaned, 'shop/')) {
            $cleaned = substr($cleaned, 5);
        }
        $lastSlash = strrpos($cleaned, '/');
        if ($lastSlash !== false) {
            $cleaned = substr($cleaned, $lastSlash + 1);
        }
        return $cleaned !== '' ? $cleaned : 'item-' . $fallbackId;
    }

    /** @param array<int, array<string, mixed>> $rowsById */
    private function resolveTargetParent(?int $newParentId, string $position, ?int $refId, array $rowsById): ?int
    {
        if (in_array($position, ['before', 'after'], true) && $refId !== null && isset($rowsById[$refId])) {
            $pid = $rowsById[$refId]['parent_id'] ?? null;
            return $pid !== null && (int) $pid > 0 ? (int) $pid : null;
        }
        return ($newParentId !== null && $newParentId > 0) ? $newParentId : null;
    }

    /** @param list<array<string, mixed>> $rows @return list<int> */
    private function buildReorderedSiblings(
        int $nodeId, ?int $parentId, string $position, ?int $refId, array $rows
    ): array {
        $siblingIds = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $pid = isset($r['parent_id']) && (int) $r['parent_id'] > 0 ? (int) $r['parent_id'] : null;
            if ($id !== $nodeId && $pid === $parentId) {
                $siblingIds[] = $id;
            }
        }
        if ($position === 'first-child') {
            return [$nodeId, ...$siblingIds];
        }
        $refIndex = $refId !== null ? array_search($refId, $siblingIds, true) : false;
        if ($refIndex !== false && in_array($position, ['before', 'after'], true)) {
            array_splice($siblingIds, $position === 'after' ? $refIndex + 1 : $refIndex, 0, [$nodeId]);
            return $siblingIds;
        }
        $siblingIds[] = $nodeId;
        return $siblingIds;
    }

    /** @param array<int, array<string, mixed>> $rowsById */
    private function isDescendantOrSelf(int $nodeId, int $candidateParentId, array $rowsById): bool
    {
        $cursor = $candidateParentId;
        $visited = [];
        while ($cursor > 0 && isset($rowsById[$cursor])) {
            if ($cursor === $nodeId || isset($visited[$cursor])) {
                return true;
            }
            $visited[$cursor] = true;
            $parent = $rowsById[$cursor]['parent_id'] ?? null;
            $cursor = $parent !== null ? (int) $parent : 0;
        }
        return false;
    }

    /** @param list<array<string, mixed>> $rows @return array<int, array<string, mixed>> */
    private function indexById(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(int) $row['id']] = $row;
        }
        return $indexed;
    }
}
