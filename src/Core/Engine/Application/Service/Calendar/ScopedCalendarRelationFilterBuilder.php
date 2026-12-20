<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Calendar;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlRelationCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Builds parent-relation and record-visibility SQL filter clauses for scoped calendar projections.
 */
final readonly class ScopedCalendarRelationFilterBuilder
{
    private const array POLY_REF_COLS = ['process_ref', 'related_party_ref', 'subprocess_ref'];

    public function __construct(
        private PDO $pdo,
        private string $prefix,
        private PermissionGuard $guard,
        private SecurityFilterClauseBuilder $securityFilterBuilder,
    ) {
    }

    /**
     * @param array{id: int, table: string, route: string} $modMeta
     * @param array<string, mixed>                         $cols
     * @param list<string>                                 $where
     * @param array<string, mixed>                         $params
     */
    public function appendParentScopeFilter(
        array $modMeta,
        array $cols,
        EngineViewScopeDto $scope,
        array &$where,
        array &$params,
    ): void {
        $parent = (string) $scope->parentModule;
        $parentId = (int) $scope->parentRecordId;
        $polyRef = $parent . ':' . $parentId;
        $polyCols = $this->resolvePolymorphicRefColumns($modMeta['id'], $cols);

        if ($scope->relationField !== null && isset($cols[$scope->relationField])) {
            $isPoly = str_ends_with($scope->relationField, '_ref') || in_array($scope->relationField, $polyCols, true);
            $where[] = '`r`.' . SqlIdentifierValidator::quote($scope->relationField) . ' = :cal_prel';
            $params[':cal_prel'] = $isPoly ? $polyRef : $parentId;

            return;
        }

        $catalogFk = SqlRelationCatalogReader::resolveRelation1mParentFk(
            $this->pdo,
            $this->prefix,
            $parent,
            $scope->targetModule
        );
        $orParts = [];
        $fkCol = $this->firstExistingColumn($cols, [
            $catalogFk,
            rtrim($parent, 's') . '_id',
            preg_replace('/ies$/', 'y_id', $parent),
            $parent . '_id',
        ]);
        if ($fkCol !== null) {
            $orParts[] = '`r`.' . SqlIdentifierValidator::quote($fkCol) . ' = :cal_pid';
            $params[':cal_pid'] = $parentId;
        }

        $idx = 0;
        foreach ($polyCols as $refCol) {
            if (isset($cols[$refCol])) {
                $key = ':cal_poly_' . $idx++;
                $orParts[] = '`r`.' . SqlIdentifierValidator::quote($refCol) . ' = ' . $key;
                $params[$key] = $polyRef;
            }
        }
        if ($orParts !== []) {
            $where[] = '(' . implode(' OR ', $orParts) . ')';

            return;
        }

        $where[] = $this->buildMmJunctionClause($parent, $scope->targetModule, $parentId, $params) ?? '1 = 0';
    }

    /**
     * @param array{id: int, table: string, route: string} $modMeta
     * @param array<string, mixed>                         $cols
     * @param list<string>                                 $where
     * @param array<string, mixed>                         $params
     */
    public function appendVisibilityScopeFilter(
        array $modMeta,
        array $cols,
        string $targetMod,
        PermissionContext $ctx,
        array &$where,
        array &$params,
    ): void {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $table = $modMeta['table'];
        $isIsolated = str_starts_with($table, $helpdeskPrefix)
            || TierAccessPolicy::hasCompanyIsolationForContext($ctx);
        if ($isIsolated && isset($cols['company_id'])) {
            if ($ctx->actorCompanyId !== null && $ctx->actorCompanyId > 0) {
                $where[] = '`r`.`company_id` = :cal_hd_cid';
                $params[':cal_hd_cid'] = $ctx->actorCompanyId;
            } elseif (!$this->guard->canView($ctx, 'all_companies', $targetMod)) {
                $where[] = '1 = 0';

                return;
            }
        }

        if (!isset($cols['owner'])) {
            return;
        }
        $metaObj = new ModuleMetadata(
            max(1, $modMeta['id']),
            'crud',
            $targetMod,
            $targetMod,
            $modMeta['route'],
            '',
            '',
            '1.0',
            true,
            '',
            $table,
            'r',
            'id'
        );
        if (!$this->guard->shouldApplyOwnerScope($metaObj, $ctx)) {
            return;
        }
        if ($this->canRunSecurityFilterSubqueries()) {
            $where[] = $this->securityFilterBuilder->buildOwnerCondition($metaObj, $ctx, $params);
        } else {
            $this->appendSqliteSafeOwnerCondition($metaObj, $cols, $ctx, $where, $params);
        }
    }

    /**
     * Builds the owner + co-owner table condition used when the access tables are not available.
     *
     * @param array<string, mixed> $cols
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private function appendSqliteSafeOwnerCondition(
        ModuleMetadata $module,
        array $cols,
        PermissionContext $ctx,
        array &$where,
        array &$params,
    ): void {
        $ownerParts = [];
        $userCond = '`r`.`owner` = :cal_uid';
        if (isset($cols['owner_type'])) {
            $userCond = "(`r`.`owner` = :cal_uid AND (`r`.`owner_type` = 'user'"
                . " OR `r`.`owner_type` IS NULL OR `r`.`owner_type` = ''))";
        }
        $ownerParts[] = $userCond;
        $params[':cal_uid'] = $ctx->actorUserId;

        if (isset($cols['owner_type']) && $ctx->actorStructureIds !== []) {
            $stPh = [];
            foreach (array_values($ctx->actorStructureIds) as $i => $sid) {
                $k = ':cal_st_' . $i;
                $stPh[] = $k;
                $params[$k] = (int) $sid;
            }
            $ownerParts[] = "(`r`.`owner_type` = 'structure' AND `r`.`owner` IN (" . implode(', ', $stPh) . '))';
        }

        $coOwnerPart = (new CoOwnerClauseBuilder($this->pdo))
            ->buildTablePredicate($module, 'r', 'cal_co', $ctx->actorUserId, $params);
        if ($coOwnerPart !== null) {
            $ownerParts[] = $coOwnerPart;
        }

        $where[] = '(' . implode(' OR ', $ownerParts) . ')';
    }

    private function canRunSecurityFilterSubqueries(): bool
    {
        $ownersTbl = $this->prefix . 'core_access_user_owners';

        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $ownersTbl) !== [];
    }

    /** @param array<string, mixed> $cols @return list<string> */
    private function resolvePolymorphicRefColumns(int $moduleId, array $cols): array
    {
        $keys = SqlRelationCatalogReader::resolvePolymorphicFieldKeys($this->pdo, $this->prefix, $moduleId);
        $valid = array_values(array_filter($keys, static fn(string $k): bool => isset($cols[$k])));

        return $valid !== [] ? $valid : self::POLY_REF_COLS;
    }

    /** @param array<string, mixed> $params */
    private function buildMmJunctionClause(string $parentMod, string $targetMod, int $parentId, array &$params): ?string
    {
        $pFk = str_ends_with($parentMod, 'ies') ? substr($parentMod, 0, -3) . 'y_id' : rtrim($parentMod, 's') . '_id';
        $tFk = str_ends_with($targetMod, 'ies') ? substr($targetMod, 0, -3) . 'y_id' : rtrim($targetMod, 's') . '_id';
        $cat = SqlRelationCatalogReader::resolveRelationMmJunctionTable(
            $this->pdo,
            $this->prefix,
            $parentMod,
            $targetMod
        );
        $tables = array_values(array_unique(array_filter([
            $cat,
            $this->prefix . "rel_{$parentMod}_{$targetMod}_records",
            $this->prefix . "rel_{$targetMod}_{$parentMod}_records",
        ])));
        foreach ($tables as $relTable) {
            if (!str_starts_with($relTable, $this->prefix)) {
                continue;
            }
            $rCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable);
            if (isset($rCols[$pFk], $rCols[$tFk])) {
                $params[':cal_mm_pid'] = $parentId;

                return '`r`.`id` IN (SELECT ' . SqlIdentifierValidator::quote($tFk)
                    . ' FROM ' . SqlIdentifierValidator::quote($relTable)
                    . ' WHERE ' . SqlIdentifierValidator::quote($pFk) . ' = :cal_mm_pid)';
            }
        }

        return null;
    }

    /** @param array<string, mixed> $cols @param list<string|null> $candidates */
    private function firstExistingColumn(array $cols, array $candidates): ?string
    {
        foreach ($candidates as $cand) {
            if (is_string($cand) && $cand !== '' && isset($cols[$cand])) {
                return $cand;
            }
        }

        return null;
    }
}
