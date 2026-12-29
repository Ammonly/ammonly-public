<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineRelationQueryRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRelationQueryRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Batched BFS tree traversal and fail-closed node authorization helper for HierarchyService.
 *
 * Eliminates N+1 child lookups via level-by-level `IN (...)` queries and enforces
 * `canRecord`, Helpdesk `company_id`, active lifecycle (`special_access = 1`),
 * and `canField('read')` masking on every traversed node.
 *
 * @package App\Core\Engine\Application\Service\Relation
 */
final readonly class HierarchyTreeTraversalHelper
{
    public const int MAX_TREE_DEPTH = 5;

    private ?PDO $pdo;
    private EngineRelationQueryRepositoryInterface $repository;

    public function __construct(
        PDO|EngineRelationQueryRepositoryInterface $pdo,
        private ?PermissionGuard $guard = null,
        ?EngineRelationQueryRepositoryInterface $repository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $repository
            ?? ($pdo instanceof EngineRelationQueryRepositoryInterface
                ? $pdo
                : new SqlEngineRelationQueryRepository($pdo));
    }

    public function isSafeIdentifier(string $identifier): bool
    {
        return preg_match('/[\r\n]/', $identifier) !== 1 && SqlIdentifierValidator::isValid($identifier);
    }

    public function hasColumn(string $tableName, string $column): bool
    {
        return $this->pdo !== null && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $column);
    }

    /** @return array<string, mixed>|null */
    public function findRecord(string $tableName, string $primaryKey, int $recordId): ?array
    {
        if (!$this->isSafeIdentifier($tableName) || !$this->isSafeIdentifier($primaryKey) || $recordId <= 0) {
            return null;
        }
        $colList = $this->buildTableColumnList($tableName, $primaryKey);

        return $this->repository->findHierarchyRecord($tableName, $primaryKey, $colList, $recordId);
    }

    public function buildTableColumnList(string $tableName, string $fallbackKey = 'id'): string
    {
        $cols = $this->pdo !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName)) : [];
        $validCols = array_values(array_filter(
            $cols,
            fn(string $col): bool => $this->isSafeIdentifier($col)
        ));

        if ($validCols === [] || $this->pdo === null) {
            return SqlIdentifierValidator::quote($fallbackKey);
        }

        $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable(
            $this->pdo,
            $tableName,
            SqlIdentifierValidator::quote($tableName),
            $fallbackKey
        );
        $parts = [];
        foreach ($validCols as $col) {
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coExpr !== null) {
                continue;
            }
            $parts[] = SqlIdentifierValidator::quote($col);
        }
        if ($coExpr !== null) {
            $parts[] = $coExpr;
        }

        return implode(', ', $parts);
    }

    /** @param array<string, mixed> $row */
    public function isLoadedRowPermitted(
        array $row,
        ?PermissionContext $ctx,
        string $modName,
        ?ModuleMetadata $mod,
    ): bool {
        if ($this->guard === null || $ctx === null || !$ctx->isAuthenticated()) {
            return false;
        }

        $canReadModule = $mod !== null
            ? $this->guard->canReadModule($mod, $ctx)
            : $this->guard->canView($ctx, $modName);
        if (
            !$canReadModule
            || !$this->isActiveLifecycleRow($row)
            || !$this->matchesHelpdeskCompanyScope($row, $ctx, $modName)
        ) {
            return false;
        }

        return $this->guard->canRecord($ctx, $row + ['module_name' => $modName], 'read');
    }

    /**
     * Strips unreadable columns from a node row according to `canField(..., 'read')`.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function maskRowForRead(array $row, PermissionContext $ctx, string $modName): array
    {
        if ($this->guard === null) {
            return ['id' => $row['id'] ?? 0];
        }

        $masked = [];
        foreach ($row as $key => $value) {
            $colName = (string) $key;
            if (
                $colName === 'id'
                || $colName === 'parent_id'
                || $this->guard->canField($ctx, $modName, $colName, 'read')
            ) {
                $masked[$colName] = $value;
            }
        }

        return $masked;
    }

    public function findRootAncestorId(
        string $tableName,
        int $recordId,
        PermissionContext $ctx,
        string $modName,
        ?ModuleMetadata $mod,
    ): int {
        $currentId = $recordId;
        $visited = [$recordId => true];

        for ($depth = 0; $depth < self::MAX_TREE_DEPTH; $depth++) {
            $parentId = $this->repository->findParentRecordId($tableName, $currentId);
            if ($parentId === null || isset($visited[$parentId])) {
                break;
            }
            $parentRow = $this->findRecord($tableName, 'id', $parentId);
            if ($parentRow === null || !$this->isLoadedRowPermitted($parentRow, $ctx, $modName, $mod)) {
                break;
            }
            $visited[$parentId] = true;
            $currentId = $parentId;
        }

        return $currentId;
    }

    /** @return array<int, list<array<string, mixed>>> */
    public function preloadPermittedSubtree(
        string $tableName,
        int $rootId,
        PermissionContext $ctx,
        string $modName,
        ?ModuleMetadata $mod,
    ): array {
        $colList = $this->buildTableColumnList($tableName);
        $accessFilter = $this->resolveActiveAccessSqlFilter($tableName);
        $childrenMap = [];
        $visited = [$rootId => true];
        $frontier = [$rootId];

        for ($depth = 0; $depth < self::MAX_TREE_DEPTH && $frontier !== []; $depth++) {
            $rows = $this->repository->fetchHierarchyChildrenRows($tableName, $colList, $frontier, $accessFilter, true);
            $nextFrontier = [];
            foreach ($rows as $row) {
                $cid = (int) ($row['id'] ?? 0);
                $pid = (int) ($row['parent_id'] ?? 0);
                if ($cid <= 0 || isset($visited[$cid]) || !$this->isLoadedRowPermitted($row, $ctx, $modName, $mod)) {
                    continue;
                }
                $visited[$cid] = true;
                $childrenMap[$pid][] = $row;
                $nextFrontier[] = $cid;
            }
            $frontier = $nextFrontier;
        }

        return $childrenMap;
    }

    /**
     * Collects all permitted node IDs in the subtree rooted at `$rootId` using batched BFS (`IN (...)`).
     *
     * @return list<int>
     */
    public function collectPermittedNodeIds(
        string $tableName,
        int $recordId,
        PermissionContext $ctx,
        string $modName,
        ?ModuleMetadata $mod,
    ): array {
        $colList = $this->buildTableColumnList($tableName);
        $accessFilter = $this->resolveActiveAccessSqlFilter($tableName);
        $visited = [$recordId => true];
        $frontier = [$recordId];

        for ($depth = 0; $depth < self::MAX_TREE_DEPTH && $frontier !== []; $depth++) {
            $rows = $this->repository->fetchHierarchyChildrenRows(
                $tableName,
                $colList,
                $frontier,
                $accessFilter,
                false
            );
            $nextFrontier = [];
            foreach ($rows as $row) {
                $cid = (int) ($row['id'] ?? 0);
                if ($cid <= 0 || isset($visited[$cid]) || !$this->isLoadedRowPermitted($row, $ctx, $modName, $mod)) {
                    continue;
                }
                $visited[$cid] = true;
                $nextFrontier[] = $cid;
            }
            $frontier = $nextFrontier;
        }

        return array_map('intval', array_keys($visited));
    }

    /**
     * Collects descendant IDs (plus root ID) for cycle prevention using batched BFS (`IN (...)`).
     *
     * @return list<int>
     */
    public function collectDescendantIds(string $tableName, int $recordId): array
    {
        $accessFilter = $this->resolveActiveAccessSqlFilter($tableName);
        $visited = [$recordId => true];
        $frontier = [$recordId];

        for ($depth = 0; $depth < self::MAX_TREE_DEPTH && $frontier !== []; $depth++) {
            $childIds = $this->repository->fetchHierarchyChildrenIds($tableName, $frontier, $accessFilter);
            $nextFrontier = [];
            foreach ($childIds as $cid) {
                if ($cid > 0 && !isset($visited[$cid])) {
                    $visited[$cid] = true;
                    $nextFrontier[] = $cid;
                }
            }
            $frontier = $nextFrontier;
        }

        return array_map('intval', array_keys($visited));
    }

    private function resolveActiveAccessSqlFilter(string $tableName): string
    {
        if ($this->hasColumn($tableName, 'special_access')) {
            return ' AND `special_access` = 1';
        }
        if ($this->hasColumn($tableName, 'record_status')) {
            return ' AND `record_status` = 1';
        }

        return '';
    }

    /** @param array<string, mixed> $row */
    private function isActiveLifecycleRow(array $row): bool
    {
        if (array_key_exists('special_access', $row)) {
            return (int) $row['special_access'] === 1;
        }
        if (array_key_exists('record_status', $row)) {
            return (int) $row['record_status'] === 1;
        }

        return true;
    }

    /** @param array<string, mixed> $row */
    private function matchesHelpdeskCompanyScope(array $row, PermissionContext $ctx, string $modName): bool
    {
        if (
            $this->guard === null
            || !TierAccessPolicy::hasCompanyIsolationForContext($ctx)
            || $this->guard->canView($ctx, 'all_companies', $modName)
        ) {
            return true;
        }
        if ($ctx->actorCompanyId === null || $ctx->actorCompanyId <= 0) {
            return false;
        }

        return !array_key_exists('company_id', $row) || (int) $row['company_id'] === $ctx->actorCompanyId;
    }
}
