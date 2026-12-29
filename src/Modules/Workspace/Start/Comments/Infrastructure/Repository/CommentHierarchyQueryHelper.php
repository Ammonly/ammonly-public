<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentFilterScope;
use PDO;

/**
 * SQL clause and fail-closed child-rollup authorization helper for comment hierarchy rollups and filter scopes.
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Repository
 */
final readonly class CommentHierarchyQueryHelper
{
    public const string PARAM_REC_ID = ':record_id';
    public const string PARAM_ROLLUP_REC_ID = ':rollup_record_id';

    /**
     * Builds WHERE clause for direct comment match or hierarchical rollup.
     */
    public function buildHierarchyWhereClause(string $module): string
    {
        $directMatch = '(c.target_module = :mod AND c.target_record_id = ' . self::PARAM_REC_ID . ')';

        $rollupCol = match ($module) {
            'companies'      => 'c.company_id',
            'partners'       => 'c.partner_id',
            'contacts'       => 'c.contact_id',
            'projects'       => 'c.project_id',
            'contracts'      => 'c.contract_id',
            'tickets'        => 'c.ticket_id',
            'project_tasks'  => 'c.task_id',
            'project_stages' => 'c.stage_id',
            default          => null,
        };

        return $rollupCol !== null
            ? "{$directMatch} OR {$rollupCol} = " . self::PARAM_ROLLUP_REC_ID
            : $directMatch;
    }

    /**
     * Checks if given module supports hierarchical comment rollup.
     */
    public function hasHierarchyRollup(string $module): bool
    {
        return in_array($module, [
            'companies', 'partners', 'contacts', 'projects',
            'contracts', 'tickets', 'project_tasks', 'project_stages',
        ], true);
    }

    /**
     * Builds SQL filter condition for given CommentFilterScope.
     */
    public function buildScopeCondition(CommentFilterScope $scope): string
    {
        return match ($scope) {
            CommentFilterScope::MINE     => 'AND c.owner = :user_id',
            CommentFilterScope::PINNED   => 'AND c.is_pinned = 1',
            CommentFilterScope::VERIFIED => 'AND c.is_verified = 1',
            CommentFilterScope::ALL      => '',
        };
    }

    /**
     * Enforces target child record existence (`special_access = 1`) and fail-closed CBAC on rollup comments.
     *
     * Never falls back to synthetic records when PDO is null or target table lacks `id`.
     *
     * @param array<string, mixed> $row
     */
    public function isRollupChildAuthorized(
        ?PDO $pdo,
        string $tablePrefix,
        array $row,
        string $rootModule,
        int $rootRecordId,
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): bool {
        $childModule = (string) ($row['target_module'] ?? '');
        $childId = (int) ($row['target_record_id'] ?? 0);
        if ($childModule === $rootModule && $childId === $rootRecordId) {
            return true;
        }
        if (
            $pdo === null
            || $childId <= 0
            || preg_match('/^[a-z0-9_]+$/', $childModule) !== 1
            || !$this->canViewChildModule($childModule, $context, $permissionGuard)
        ) {
            return false;
        }

        $metaRepo = new SqlCommentTargetMetadataRepository($pdo, $tablePrefix);
        $childRow = $metaRepo->findActiveRecordMetadata(
            $childModule,
            $childId,
            $tablePrefix,
            $context?->actorTierId
        );

        return $childRow !== null && $this->isRecordPermitted($childModule, $childRow, $context, $permissionGuard);
    }

    /**
     * Batch-filters rollup comment rows using one `IN (...)` metadata query per child module (zero N+1).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public function filterAuthorizedRollupRows(
        ?PDO $pdo,
        string $tablePrefix,
        array $rows,
        string $rootModule,
        int $rootRecordId,
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): array {
        if ($rows === []) {
            return [];
        }

        $groupedIds = $this->collectChildRecordIds($rows, $rootModule, $rootRecordId, $context, $permissionGuard);
        $loadedByModule = $this->loadChildMetadataBatches($pdo, $tablePrefix, $groupedIds, $context);
        $decisionCache = [];
        $authorized = [];

        foreach ($rows as $row) {
            $childModule = (string) ($row['target_module'] ?? '');
            $childId = (int) ($row['target_record_id'] ?? 0);
            if ($childModule === $rootModule && $childId === $rootRecordId) {
                $authorized[] = $row;
                continue;
            }
            $cacheKey = $childModule . ':' . $childId;
            if (!array_key_exists($cacheKey, $decisionCache)) {
                $childRow = $loadedByModule[$childModule][$childId] ?? null;
                $decisionCache[$cacheKey] = $childRow !== null
                    && $this->isRecordPermitted($childModule, $childRow, $context, $permissionGuard);
            }
            if ($decisionCache[$cacheKey]) {
                $authorized[] = $row;
            }
        }

        return $authorized;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, list<int>>
     */
    private function collectChildRecordIds(
        array $rows,
        string $rootModule,
        int $rootRecordId,
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard
    ): array {
        $grouped = [];
        $moduleAllowed = [];
        foreach ($rows as $row) {
            $childModule = (string) ($row['target_module'] ?? '');
            $childId = (int) ($row['target_record_id'] ?? 0);
            if (
                ($childModule === $rootModule && $childId === $rootRecordId)
                || $childId <= 0
                || preg_match('/^[a-z0-9_]+$/', $childModule) !== 1
            ) {
                continue;
            }
            if (!array_key_exists($childModule, $moduleAllowed)) {
                $moduleAllowed[$childModule] = $this->canViewChildModule($childModule, $context, $permissionGuard);
            }
            if ($moduleAllowed[$childModule]) {
                $grouped[$childModule][] = $childId;
            }
        }

        return $grouped;
    }

    /**
     * @param array<string, list<int>> $groupedIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function loadChildMetadataBatches(
        ?PDO $pdo,
        string $tablePrefix,
        array $groupedIds,
        ?PermissionContext $context
    ): array {
        if ($pdo === null || $groupedIds === []) {
            return [];
        }
        $metaRepo = new SqlCommentTargetMetadataRepository($pdo, $tablePrefix);
        $loaded = [];
        foreach ($groupedIds as $childModule => $ids) {
            $loaded[$childModule] = $metaRepo->findActiveRecordsMetadataBatch(
                $childModule,
                $ids,
                $tablePrefix,
                null,
                $context?->actorTierId
            );
        }

        return $loaded;
    }

    private function canViewChildModule(
        string $childModule,
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard
    ): bool {
        if ($context === null && $permissionGuard === null) {
            return true;
        }
        if ($context === null || $permissionGuard === null || !$context->isAuthenticated()) {
            return false;
        }

        return $permissionGuard->canView($context, 'detail', $childModule);
    }

    /** @param array<string, mixed> $childRow */
    private function isRecordPermitted(
        string $childModule,
        array $childRow,
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard
    ): bool {
        if ($permissionGuard === null && $context === null) {
            return true;
        }
        if ($permissionGuard === null || $context === null || !$context->isAuthenticated()) {
            return false;
        }

        return $permissionGuard->canRecord($context, $childRow + ['module_name' => $childModule], 'read');
    }
}
