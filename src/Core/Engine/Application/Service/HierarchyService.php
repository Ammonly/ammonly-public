<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\Relation\HierarchyTreeTraversalHelper;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use PDO;

/**
 * Builds fail-closed hierarchical record trees (up to 5 levels) and calculates
 * related records in self-referencing modules with batched BFS traversal.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class HierarchyService
{
    /** @var list<string> */
    private const array RECORD_NO_KEYS = [
        'ticket_no', 'article_no', 'contract_no', 'digital_no', 'sold_item_no', 'project_no', 'company_no',
    ];

    private RelationOptionsSearchService $searchService;
    private HierarchyTreeTraversalHelper $traversal;

    public function __construct(
        private PDO $pdo,
        ?RelationOptionsSearchService $searchService = null,
        private ?PermissionGuard $guard = null,
    ) {
        $this->searchService = $searchService ?? new RelationOptionsSearchService($this->pdo, $this->guard);
        $this->traversal = new HierarchyTreeTraversalHelper($this->pdo, $this->guard);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /** @return array<string, mixed>|null */
    public function findRecord(string $tableName, string $primaryKey, int $recordId): ?array
    {
        return $this->traversal->findRecord($tableName, $primaryKey, $recordId);
    }

    /**
     * @param array<FieldMetadata> $fields
     * @return array<string, mixed>
     */
    public function getHierarchy(
        string $moduleName,
        int $recordId,
        string $tableName,
        array $fields,
        string $routeUrl = '',
        ?PermissionContext $context = null,
        ?ModuleMetadata $module = null,
    ): array {
        $empty = ['has_hierarchy' => false, 'related_count' => 0, 'tree' => null];
        $effectiveModName = $module !== null ? $module->name : $moduleName;
        $resolvedRoot = $this->resolveAuthorizedRoot(
            $effectiveModName,
            $recordId,
            $tableName,
            $context,
            $module
        );
        if ($resolvedRoot === null || $context === null) {
            return $empty;
        }

        [$rootId, $rootRow] = $resolvedRoot;
        $readableFields = $this->filterReadableFields($fields, $context, $effectiveModName);
        $childrenMap = $this->traversal->preloadPermittedSubtree(
            $tableName,
            $rootId,
            $context,
            $effectiveModName,
            $module
        );
        $treeCtx = [
            'moduleName'  => $effectiveModName,
            'fields'      => $readableFields,
            'routeUrl'    => $routeUrl,
            'context'     => $context,
            'childrenMap' => $childrenMap,
        ];
        $tree = $this->buildNodeTree($treeCtx, $rootId, $recordId, 0, $rootRow);
        $relatedCount = max(0, $this->countTreeNodes($tree) - 1);

        return ['has_hierarchy' => $relatedCount > 0, 'related_count' => $relatedCount, 'tree' => $tree];
    }

    public function countRelated(
        string $tableName,
        int $recordId,
        ?PermissionContext $context = null,
        ?ModuleMetadata $module = null,
    ): int {
        if ($module === null || $context === null) {
            return 0;
        }
        $resolvedRoot = $this->resolveAuthorizedRoot($module->name, $recordId, $tableName, $context, $module);
        if ($resolvedRoot === null) {
            return 0;
        }

        [$rootId] = $resolvedRoot;
        $visitedIds = $this->traversal->collectPermittedNodeIds($tableName, $rootId, $context, $module->name, $module);

        return max(0, count($visitedIds) - 1);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function resolveAuthorizedRoot(
        string $moduleName,
        int $recordId,
        string $tableName,
        ?PermissionContext $context,
        ?ModuleMetadata $module,
    ): ?array {
        if (
            $this->guard === null
            || $context === null
            || !$context->isAuthenticated()
            || !$this->traversal->isSafeIdentifier($tableName)
            || !$this->traversal->hasColumn($tableName, 'parent_id')
            || !$this->passesTierBoundary($moduleName, $context)
        ) {
            return null;
        }

        $targetRow = $this->traversal->findRecord($tableName, 'id', $recordId);
        if (
            $targetRow === null
            || !$this->traversal->isLoadedRowPermitted($targetRow, $context, $moduleName, $module)
        ) {
            return null;
        }

        $rootId = $this->traversal->findRootAncestorId($tableName, $recordId, $context, $moduleName, $module);
        $rootRow = $rootId === $recordId ? $targetRow : $this->traversal->findRecord($tableName, 'id', $rootId);

        return ($rootRow !== null && $this->traversal->isLoadedRowPermitted($rootRow, $context, $moduleName, $module))
            ? [$rootId, $rootRow]
            : null;
    }

    /** @return array<int> */
    public function getExcludedDescendantIds(string $tableName, int $recordId): array
    {
        if (
            !$this->traversal->isSafeIdentifier($tableName)
            || !$this->traversal->hasColumn($tableName, 'parent_id')
        ) {
            return [$recordId];
        }

        return $this->traversal->collectDescendantIds($tableName, $recordId);
    }

    /**
     * @param array<FieldMetadata> $fields
     * @param array<int>           $excludedIds
     * @return array<int, array<string, mixed>>
     */
    public function searchRelationOptions(
        string $tableName,
        array $fields,
        string $query,
        array $excludedIds,
        int $limit = 20,
        ?PermissionContext $context = null,
        ?ModuleMetadata $module = null,
    ): array {
        return $this->searchService->searchRelationOptions(
            $tableName,
            $fields,
            $query,
            $excludedIds,
            $limit,
            $context,
            $module
        );
    }

    private function passesTierBoundary(string $moduleName, PermissionContext $context): bool
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);

            return true;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    /**
     * @param array<string, mixed>      $treeCtx
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>
     */
    private function buildNodeTree(
        array $treeCtx,
        int $nodeId,
        int $currentRecordId,
        int $level,
        ?array $row = null,
    ): array {
        /** @var array<FieldMetadata> $fields */
        $fields = $treeCtx['fields'];
        /** @var PermissionContext $ctx */
        $ctx = $treeCtx['context'];
        $modName = (string) $treeCtx['moduleName'];
        $maskedRow = $row !== null ? $this->traversal->maskRowForRead($row, $ctx, $modName) : null;
        $title = $maskedRow !== null
            ? $this->searchService->resolveTitle($fields, $maskedRow, $nodeId)
            : ('#' . $nodeId);
        $baseRoute = $this->resolveBaseRoute((string) $treeCtx['routeUrl'], $modName);

        return [
            'id'         => $nodeId,
            'title'      => $title,
            'record_no'  => $maskedRow !== null ? $this->resolveRecordNo($maskedRow) : null,
            'status'     => $this->resolveMaskedString($maskedRow, ['ticket_status', 'status']),
            'priority'   => $this->resolveMaskedString($maskedRow, ['priority']),
            'is_locked'  => $maskedRow !== null && (int) ($maskedRow['is_locked'] ?? 0) === 1,
            'job_title'  => $this->resolveMaskedString($maskedRow, ['job_title']),
            'parent_id'  => $this->resolveParentId($maskedRow),
            'is_current' => $nodeId === $currentRecordId,
            'level'      => $level,
            'url'        => "{$baseRoute}/{$nodeId}",
            'children'   => $this->buildChildNodes($treeCtx, $nodeId, $currentRecordId, $level),
        ];
    }

    /**
     * @param array<string, mixed> $treeCtx
     * @return list<array<string, mixed>>
     */
    private function buildChildNodes(array $treeCtx, int $nodeId, int $currentRecordId, int $level): array
    {
        if ($level >= HierarchyTreeTraversalHelper::MAX_TREE_DEPTH) {
            return [];
        }

        $children = [];
        foreach ($treeCtx['childrenMap'][$nodeId] ?? [] as $childRow) {
            $cid = (int) ($childRow['id'] ?? 0);
            if ($cid > 0 && $cid !== $nodeId) {
                $children[] = $this->buildNodeTree($treeCtx, $cid, $currentRecordId, $level + 1, $childRow);
            }
        }

        return $children;
    }

    private function resolveBaseRoute(string $routeUrl, string $modName): string
    {
        return ($routeUrl !== '' && $routeUrl !== '0') ? '/' . trim($routeUrl, '/') : '/' . $modName;
    }

    /** @param array<string, mixed>|null $maskedRow */
    private function resolveParentId(?array $maskedRow): ?int
    {
        return ($maskedRow !== null && isset($maskedRow['parent_id'])) ? (int) $maskedRow['parent_id'] : null;
    }

    /**
     * @param array<FieldMetadata> $fields
     * @return array<FieldMetadata>
     */
    private function filterReadableFields(array $fields, PermissionContext $ctx, string $modName): array
    {
        if ($this->guard === null) {
            return [];
        }

        return array_values(array_filter(
            $fields,
            fn(FieldMetadata $f): bool => $this->guard->canField($ctx, $modName, $f->fieldKey, 'read')
        ));
    }

    /**
     * @param array<string, mixed>|null $maskedRow
     * @param list<string>              $keys
     */
    private function resolveMaskedString(?array $maskedRow, array $keys): ?string
    {
        if ($maskedRow === null) {
            return null;
        }
        foreach ($keys as $key) {
            if (isset($maskedRow[$key]) && is_scalar($maskedRow[$key])) {
                return (string) $maskedRow[$key];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $maskedRow */
    private function resolveRecordNo(array $maskedRow): ?string
    {
        foreach (self::RECORD_NO_KEYS as $key) {
            if (!empty($maskedRow[$key]) && is_string($maskedRow[$key])) {
                return $maskedRow[$key];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $node */
    private function countTreeNodes(array $node): int
    {
        $count = 1;
        if (!empty($node['children']) && is_array($node['children'])) {
            foreach ($node['children'] as $child) {
                $count += $this->countTreeNodes($child);
            }
        }

        return $count;
    }
}
