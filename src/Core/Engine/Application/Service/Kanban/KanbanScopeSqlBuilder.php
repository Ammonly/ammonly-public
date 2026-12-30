<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Kanban;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Domain\Policy\SecretUiTypePolicy;
use App\Core\Engine\Domain\Repository\EngineKanbanBoardRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineKanbanBoardRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/** Builds tier-isolated SQL `WHERE` predicates, parent-record BOLA checks, and `group_by` validation for Kanban. */
final readonly class KanbanScopeSqlBuilder
{
    private const array POLY_REF_COLS = ['process_ref', 'related_party_ref', 'subprocess_ref'];
    private const array GROUPABLE_UITYPE_IDS = [
        UiTypeId::SingleSelect->value,
        UiTypeId::SpecialAccess->value,
        UiTypeId::UserReference->value,
        UiTypeId::Relation1mPicklist->value,
        UiTypeId::BadgeStatus->value,
    ];
    private const string DENY_ALL_CLAUSE = '1 = 0';

    private ?PDO $pdo;
    private EngineKanbanBoardRepositoryInterface $repository;
    private SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        PDO|EngineKanbanBoardRepositoryInterface $pdo,
        private string $tablePrefix,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
        ?EngineKanbanBoardRepositoryInterface $repository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $repository
            ?? ($pdo instanceof EngineKanbanBoardRepositoryInterface
                ? $pdo
                : new SqlEngineKanbanBoardRepository($pdo));
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
    }

    /** Verifies parent record existence, Helpdesk company isolation, and `canRecord(..., 'read')`. */
    public function canAccessScopedParent(
        EngineViewScopeDto $scope, ?PermissionContext $context, PermissionGuard $guard, string $prefix,
    ): bool {
        if (!$scope->hasParentScope()) {
            return true;
        }
        if ($context === null || !$context->isAuthenticated()) {
            return false;
        }
        $parentMod = (string) $scope->parentModule;
        $parentId = (int) $scope->parentRecordId;
        $parentTable = $this->repository->resolveModuleTableInTier($prefix, $parentMod);
        $parentRow = ($parentTable !== null && $this->pdo !== null)
            ? (new RecordSecurityRowReader())->fetch($this->pdo, $parentTable, $parentId)
            : null;
        if ($parentTable === null) {
            $canAccess = $guard->canRecord(
                $context, ['id' => $parentId, 'owner' => -1, 'module_name' => $parentMod], 'read'
            );
        } else {
            $canAccess = $parentRow !== null
                && ((int) ($parentRow['special_access'] ?? 1) === 1)
                && $this->isCompanyParentAllowed($parentRow, $parentMod, $context, $guard, $prefix)
                && $guard->canRecord($context, $parentRow + ['module_name' => $parentMod], 'read');
        }

        return $canAccess;
    }

    /** @param array<string, mixed> $parentRow */
    private function isCompanyParentAllowed(
        array $parentRow, string $parentMod, PermissionContext $context, PermissionGuard $guard, string $prefix,
    ): bool {
        $isCompanyScoped = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($prefix !== '' && TierAccessPolicy::hasCompanyIsolationForPrefix($prefix));
        if (
            !$isCompanyScoped
            || $guard->canView($context, 'all_companies', $parentMod)
            || !array_key_exists('company_id', $parentRow)
        ) {
            return true;
        }

        return $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && (int) $parentRow['company_id'] === $context->actorCompanyId;
    }

    /**
     * @param array<string, mixed> $tableCols
     * @param array<string, mixed> $boardScope
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function buildWhereClause(
        string $table, array $tableCols, array $boardScope, ?EngineViewScopeDto $viewScope = null,
    ): array {
        /** @var ?PermissionContext $ctx */
        $ctx = $boardScope['context'] ?? null;
        /** @var ?PermissionGuard $guard */
        $guard = $boardScope['guard'] ?? null;
        if ($ctx === null || !$ctx->isAuthenticated() || $guard === null) {
            return [self::DENY_ALL_CLAUSE, []];
        }

        $whereParts = ($tableCols === [] || isset($tableCols['special_access'])) ? ['`r`.`special_access` = 1'] : [];
        $params = [];
        $modName = (string) $boardScope['modName'];

        $this->appendHelpdeskScope($table, $tableCols, $modName, $ctx, $guard, $whereParts, $params);
        if ($tableCols === [] || isset($tableCols['owner'])) {
            $this->appendOwnerScope($table, $tableCols, $boardScope, $ctx, $guard, $whereParts, $params);
        }
        if ($viewScope !== null && $viewScope->hasParentScope()) {
            $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table))) ?? $this->tablePrefix;
            $this->appendParentRelationScope($prefix, $modName, $tableCols, $viewScope, $whereParts, $params);
        }

        return [implode(' AND ', $whereParts !== [] ? $whereParts : ['1 = 1']), $params];
    }

    /** @param array<string, mixed> $kanbanConfig */
    public function isDeclaredGroupableField(
        string $prefix, int $moduleId, string $fieldKey, array $kanbanConfig = [],
    ): bool {
        if (!SqlIdentifierValidator::isValid($fieldKey)) {
            return false;
        }
        $explicitlyAllowed = $fieldKey === 'owner'
            || (is_array($kanbanConfig['allowed_group_by'] ?? null)
                && in_array($fieldKey, $kanbanConfig['allowed_group_by'], true));
        if ($explicitlyAllowed) {
            return true;
        }

        return $this->queryDeclaredGroupableField($prefix, $moduleId, $fieldKey);
    }

    private function queryDeclaredGroupableField(string $prefix, int $moduleId, string $fieldKey): bool
    {
        $row = $this->repository->findDeclaredFieldGroupingMeta($prefix, $moduleId, $fieldKey);
        $uiId = is_array($row) ? (int) ($row['uitype_id'] ?? 0) : 0;

        return is_array($row)
            && empty($row['is_encrypted'])
            && !SecretUiTypePolicy::isSecretUiTypeId($uiId)
            && ((int) ($row['picklist_id'] ?? 0) > 0 || in_array($uiId, self::GROUPABLE_UITYPE_IDS, true));
    }

    /** Resolves picklist ID for a custom `group_by` column in the active tier. */
    public function resolveFieldPicklistId(string $prefix, int $moduleId, string $fieldKey): int
    {
        return $this->repository->resolveFieldPicklistId($prefix, $moduleId, $fieldKey);
    }

    /** @param array<string, mixed> $tableCols @param list<string> $whereParts @param array<string, mixed> $params */
    private function appendParentRelationScope(
        string $prefix, string $targetMod, array $tableCols,
        EngineViewScopeDto $scope, array &$whereParts, array &$params,
    ): void {
        $parentMod = (string) $scope->parentModule;
        $parentId = (int) $scope->parentRecordId;
        $polyRef = $parentMod . ':' . $parentId;
        if ($scope->relationField !== null && isset($tableCols[$scope->relationField])) {
            $col = SqlIdentifierValidator::quote($scope->relationField);
            $isPoly = str_ends_with($scope->relationField, '_ref')
                || in_array($scope->relationField, self::POLY_REF_COLS, true);
            $whereParts[] = "`r`.{$col} = :kb_parent_rel";
            $params[':kb_parent_rel'] = $isPoly ? $polyRef : $parentId;

            return;
        }
        $orPredicates = $this->collectDirectAndPolymorphicPredicates(
            $tableCols, $parentMod, $parentId, $polyRef, $params
        );
        if ($orPredicates !== []) {
            $whereParts[] = '(' . implode(' OR ', $orPredicates) . ')';

            return;
        }
        $mmClause = $this->buildMmSubqueryClause($prefix, $parentMod, $targetMod, $parentId, $params);
        $whereParts[] = $mmClause ?? self::DENY_ALL_CLAUSE;
    }

    /** @param array<string, mixed> $tableCols @param array<string, mixed> $params @return list<string> */
    private function collectDirectAndPolymorphicPredicates(
        array $tableCols, string $parentMod, int $parentId, string $polyRef, array &$params,
    ): array {
        $orParts = [];
        $fkCandidates = array_values(array_unique([
            str_ends_with($parentMod, 'ies') ? (substr($parentMod, 0, -3) . 'y_id') : (rtrim($parentMod, 's') . '_id'),
            $parentMod . '_id',
        ]));
        foreach ($fkCandidates as $fk) {
            if (isset($tableCols[$fk]) && SqlIdentifierValidator::isValid($fk)) {
                $orParts[] = '`r`.' . SqlIdentifierValidator::quote($fk) . ' = :kb_fk_pid';
                $params[':kb_fk_pid'] = $parentId;
                break;
            }
        }
        $idx = 0;
        foreach (self::POLY_REF_COLS as $refCol) {
            if (isset($tableCols[$refCol])) {
                $key = ':kb_poly_' . $idx++;
                $orParts[] = '`r`.' . SqlIdentifierValidator::quote($refCol) . ' = ' . $key;
                $params[$key] = $polyRef;
            }
        }

        return $orParts;
    }

    /** @param array<string, mixed> $params */
    private function buildMmSubqueryClause(
        string $prefix, string $parentMod, string $targetMod, int $parentId, array &$params,
    ): ?string {
        $pFk = str_ends_with($parentMod, 'ies') ? substr($parentMod, 0, -3) . 'y_id' : rtrim($parentMod, 's') . '_id';
        $tFk = str_ends_with($targetMod, 'ies') ? substr($targetMod, 0, -3) . 'y_id' : rtrim($targetMod, 's') . '_id';
        $candidates = [
            $prefix . "rel_{$parentMod}_{$targetMod}_records",
            $prefix . "rel_{$targetMod}_{$parentMod}_records",
        ];
        foreach ($candidates as $relTable) {
            $cols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable) : [];
            if (isset($cols[$pFk], $cols[$tFk])) {
                $params[':kb_mm_pid'] = $parentId;
                $sa = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';

                return '`r`.`id` IN (SELECT ' . SqlIdentifierValidator::quote($tFk) . ' FROM '
                    . SqlIdentifierValidator::quote($relTable) . ' WHERE ' . SqlIdentifierValidator::quote($pFk)
                    . ' = :kb_mm_pid' . $sa . ')';
            }
        }

        return null;
    }

    /** @param array<string, mixed> $tableCols @param list<string> $whereParts @param array<string, mixed> $params */
    private function appendHelpdeskScope(
        string $table, array $tableCols, string $modName,
        PermissionContext $ctx, PermissionGuard $guard, array &$whereParts, array &$params,
    ): void {
        $tblPrefix = TierRegistry::extractTablePrefix(strtolower($table))
            ?? ($this->tablePrefix !== '' ? $this->tablePrefix : null);
        $isHd = TierAccessPolicy::hasCompanyIsolationForContext($ctx)
            || ($tblPrefix !== null && TierAccessPolicy::hasCompanyIsolationForPrefix($tblPrefix));
        $tCol = $isHd ? CompanyIsolationKeyPolicy::tenantColumn(
            $modName, $tableCols === [] || isset($tableCols['company_id'])
        ) : null;
        if ($tCol === null || $guard->canView($ctx, 'all_companies', $modName)) {
            return;
        }
        if ($ctx->actorCompanyId !== null && $ctx->actorCompanyId > 0) {
            $whereParts[] = '`r`.' . SqlIdentifierValidator::quote($tCol) . ' = :kb_hd_cid';
            $params[':kb_hd_cid'] = $ctx->actorCompanyId;
        } else {
            $whereParts[] = self::DENY_ALL_CLAUSE;
        }
    }

    /**
     * @param array<string, mixed> $tableCols
     * @param array<string, mixed> $boardScope
     * @param list<string>         $whereParts
     * @param array<string, mixed> $params
     */
    private function appendOwnerScope(
        string $table, array $tableCols, array $boardScope,
        PermissionContext $ctx, PermissionGuard $guard, array &$whereParts, array &$params,
    ): void {
        $modName = (string) ($boardScope['modName'] ?? '');
        $moduleId = (int) ($boardScope['moduleId'] ?? 0);
        $modMeta = new ModuleMetadata(
            max(1, $moduleId), 'crud', $modName, $modName, '/' . $modName, '', '', '1.0', true, '', $table, 'r', 'id'
        );
        if (!$guard->shouldApplyOwnerScope($modMeta, $ctx)) {
            return;
        }
        if ($this->canRunSecurityFilterSubqueries($table)) {
            $whereParts[] = $this->securityFilterBuilder->buildOwnerCondition($modMeta, $ctx, $params);

            return;
        }
        $userCond = isset($tableCols['owner_type'])
            ? "(`r`.`owner` = :kb_owner_uid AND (`r`.`owner_type` = 'user'"
                . " OR `r`.`owner_type` IS NULL OR `r`.`owner_type` = ''))"
            : '`r`.`owner` = :kb_owner_uid';
        $ownerParts = [$userCond];
        $params[':kb_owner_uid'] = $ctx->actorUserId;
        if (isset($tableCols['owner_type']) && $ctx->actorStructureIds !== []) {
            $stPh = [];
            foreach (array_values($ctx->actorStructureIds) as $i => $sid) {
                $k = ':kb_st_' . $i;
                $stPh[] = $k;
                $params[$k] = (int) $sid;
            }
            $ownerParts[] = "(`r`.`owner_type` = 'structure' AND `r`.`owner` IN (" . implode(', ', $stPh) . '))';
        }
        $coOwnerPart = $this->pdo !== null
            ? (new CoOwnerClauseBuilder($this->pdo))
                ->buildTablePredicate($modMeta, 'r', 'kb_co', $ctx->actorUserId, $params)
            : null;
        if ($coOwnerPart !== null) {
            $ownerParts[] = $coOwnerPart;
        }
        $whereParts[] = '(' . implode(' OR ', $ownerParts) . ')';
    }

    private function canRunSecurityFilterSubqueries(string $table): bool
    {
        if ($this->pdo === null || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return true;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower($table)) ?? $this->tablePrefix;

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $prefix . 'core_access_user_owners') !== [];
    }
}
