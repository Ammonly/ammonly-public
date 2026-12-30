<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Database\Security\{SqlIdentifierValidator, SqlParameterSanitizer};
use App\Core\Engine\Application\Query\Clause\Filter\{
    GridConditionClauseBuilder, LetterFilterClauseBuilder, RelationalFilterClauseBuilder,
    SecurityFilterClauseBuilder
};
use App\Core\Engine\Application\Security\Support\{
    CompanyIsolationKeyPolicy, KnowledgeBaseVisibilityPolicy, TierVisibilityAndLeaseFilterPolicy
};
use App\Core\Engine\Domain\Model\{FieldMetadata, FilterMetadata, ModuleMetadata, PermissionContext, SpecialAccess};
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Grid\GridRequest;
use App\Core\Tier\Application\Policy\TierAccessPolicy;

/**
 * Constructs SQL WHERE clauses, advanced filter rules, cross-column search, and security predicates for DataGrid.
 */
final readonly class UniversalFilterClauseBuilder implements UniversalFilterClauseBuilderInterface
{
    private const array SEARCHABLE_UITYPES = [
        'string_input', 'text', 'text_area', 'email_input', 'email',
        'phone_input', 'phone', 'url', 'url_input', 'autonumber', '1001', '1002', '1005',
    ];
    private const array SEARCHABLE_KEYS = [
        'name', 'title', 'label', 'subject', 'first_name', 'last_name',
        'company_name', 'username', 'email', 'phone', 'code', 'sku', 'identifier', 'tax_identifier',
    ];

    private SecurityFilterClauseBuilder $securityBuilder;
    private GridConditionClauseBuilder $conditionBuilder;
    private LetterFilterClauseBuilder $letterFilterBuilder;
    private ?PermissionGuard $guard;
    private ?PDO $pdo;

    /** @param array<int, FieldMetadata>|null $securityFieldsOverride */
    public function __construct(
        ?RelationalFilterClauseBuilder $relationalBuilder = null,
        ?SecurityFilterClauseBuilder $securityBuilder = null,
        ?GridConditionClauseBuilder $conditionBuilder = null,
        ?PDO $pdo = null,
        ?PermissionGuard $guard = null,
        ?LetterFilterClauseBuilder $letterFilterBuilder = null,
        private ?array $securityFieldsOverride = null,
    ) {
        $relBuilder = $relationalBuilder ?? new RelationalFilterClauseBuilder();
        $this->pdo = $pdo;
        $this->securityBuilder = $securityBuilder ?? new SecurityFilterClauseBuilder(null, null, $pdo);
        $this->conditionBuilder = $conditionBuilder ?? new GridConditionClauseBuilder($relBuilder, pdo: $pdo);
        $this->guard = $guard;
        $this->letterFilterBuilder = $letterFilterBuilder ?? new LetterFilterClauseBuilder(pdo: $pdo);
    }

    /** @param array<int, FieldMetadata> $securityFields */
    public function withSecurityFields(array $securityFields): self
    {
        return new self(
            securityBuilder: $this->securityBuilder,
            conditionBuilder: $this->conditionBuilder,
            pdo: $this->pdo,
            guard: $this->guard,
            letterFilterBuilder: $this->letterFilterBuilder,
            securityFieldsOverride: $securityFields,
        );
    }

    public function getLetterFilterBuilder(): LetterFilterClauseBuilder { return $this->letterFilterBuilder; }

    /** @param array<int, FieldMetadata> $fields @return array{string, array<string, mixed>} */
    public function buildWhere(
        ModuleMetadata $module, array $fields, FilterMetadata $filter, GridRequest $gridRequest,
        PermissionContext $context, bool $applyOwner, bool $includeLetterFilter = true,
    ): array {
        $conditions = [];
        $params = [];
        $securityFields = $this->securityFieldsOverride ?? $fields;
        $accessCol = $this->resolveSpecialAccessColumn($securityFields);
        $this->applySecurityConditions(
            $applyOwner, $module, $context, $accessCol, $securityFields, $conditions, $params
        );
        $this->applyFilterAndGridConditions($filter, $gridRequest, $fields, $conditions, $params, $module, $context);
        if ($includeLetterFilter) {
            $this->letterFilterBuilder->applyLetterFilter(
                $gridRequest->filters, $filter, $fields, $conditions, $params
            );
        }
        if ($accessCol !== null) {
            $this->applySpecialAccessConditions(
                $accessCol, $gridRequest, $context, $module, $securityFields, $conditions, $params
            );
        }

        return [$conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '', $params];
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string> $conditions
     * @param array<string, mixed> $params
     */
    private function applyFilterAndGridConditions(
        FilterMetadata $filter, GridRequest $gridRequest, array $fields,
        array &$conditions, array &$params, ModuleMetadata $module, PermissionContext $context,
    ): void {
        foreach ($filter->conditions as $idx => $condRule) {
            if (is_array($condRule) && isset($condRule['field'])) {
                $this->conditionBuilder->applyAdvancedCondition(
                    $condRule, $idx, $fields, $conditions, $params, $context, $module
                );
            }
        }
        $this->applyGridFilters($gridRequest->filters, $fields, $conditions, $params, $module, $context);
        $this->applyGlobalSearch($gridRequest, $fields, $conditions, $params, $module);
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string> $conditions
     * @param array<string, mixed> $params
     */
    private function applyGridFilters(
        array $filters, array $fields, array &$conditions, array &$params,
        ModuleMetadata $module, PermissionContext $context
    ): void {
        foreach ($filters as $columnKey => $searchValue) {
            if ($columnKey === '_search') {
                continue;
            }
            if ($columnKey === '_after_id') {
                $afterId = (int) $searchValue;
                if ($afterId > 0) {
                    $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
                    $safePk = SqlIdentifierValidator::assertIdentifier($module->primaryKey ?: 'id');
                    $conditions[] = sprintf('`%s`.`%s` > :_cursor_after_id', $safeAlias, $safePk);
                    $params['_cursor_after_id'] = $afterId;
                }
                continue;
            }
            $this->conditionBuilder->applyColumnFilter(
                (string) $columnKey, (string) $searchValue, $fields, $conditions, $params, $module, $context
            );
        }
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string> $conditions
     * @param array<string, mixed> $p
     */
    private function applyGlobalSearch(
        GridRequest $gridRequest, array $fields, array &$conditions, array &$p, ModuleMetadata $module
    ): void {
        $rawSearch = trim((string) ($gridRequest->search ?? ($gridRequest->filters['_search'] ?? '')));
        if ($rawSearch === '') {
            return;
        }
        $searchCols = $this->collectSearchableColumns($fields);
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safePk = SqlIdentifierValidator::assertIdentifier($module->primaryKey ?: 'id');
        $pkExpr = sprintf('`%s`.`%s`', $safeAlias, $safePk);
        $tokens = array_slice(preg_split('/\s+/u', $rawSearch, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6);

        foreach ($tokens as $tIdx => $token) {
            $ors = [];
            if (ctype_digit($token)) {
                $idParam = ":_gsearch_id_{$tIdx}";
                $ors[] = "{$pkExpr} = {$idParam}";
                $p[$idParam] = (int) $token;
            }
            $escaped = '%' . SqlParameterSanitizer::escapeLikeWildcards($token) . '%';
            foreach ($searchCols as $cIdx => $colExpr) {
                $pKey = ":_gsearch_{$tIdx}_{$cIdx}";
                $ors[] = "{$colExpr} LIKE {$pKey}";
                $p[$pKey] = $escaped;
            }
            if ($ors !== []) {
                $conditions[] = '(' . implode(' OR ', $ors) . ')';
            }
        }
    }

    /** @param array<int, FieldMetadata> $fields @return list<string> */
    private function collectSearchableColumns(array $fields): array
    {
        $cols = [];
        foreach ($fields as $f) {
            if ($f->isEncrypted()
                || $f->fieldKey === 'is_favorite'
                || $f->fieldKey === CoOwnerSnapshotColumn::COLUMN
                || $f->uitypeName === 'favorite'
                || str_contains($f->columnExpression, 'rel_')
                || ($f->isVirtual() && !str_contains($f->columnExpression, 'CONCAT'))
            ) {
                continue;
            }
            $searchable = $f->isTitleField()
                || $f->isGlobalSearch
                || $f->isSearchableType
                || in_array($f->uitypeName, self::SEARCHABLE_UITYPES, true)
                || in_array($f->fieldKey, self::SEARCHABLE_KEYS, true);
            if ($searchable) {
                $cols[] = SqlIdentifierValidator::assertValidColumnExpression($f->columnExpression);
            }
        }

        return array_values(array_unique($cols));
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string> $conditions
     * @param array<string, mixed> $p
     */
    private function applySecurityConditions(
        bool $applyOwner, ModuleMetadata $module, PermissionContext $context,
        ?string $accessCol, array $fields, array &$conditions, array &$p
    ): void {
        $canViewHidden = $this->canViewHidden($context, $module->name);
        $this->appendHelpdeskCompanyCondition($module, $context, $fields, $conditions, $p, ':_hd_company_id');
        (new KnowledgeBaseVisibilityPolicy($this->guard, $this->securityBuilder))
            ->appendSqlConditions($module, $fields, $context, $conditions, $p, '_kb');
        (new TierVisibilityAndLeaseFilterPolicy($this->pdo, $this->guard))
            ->appendSqlConditions($module, $fields, $context, $conditions, $p, '_tvl');
        if ($applyOwner) {
            $conditions[] = $this->securityBuilder->buildOwnerCondition(
                $module, $context, $p, $accessCol ?? 'special_access'
            );
        } elseif (!$canViewHidden && $this->hasRecordStatusField($fields)) {
            $conditions[] = $this->securityBuilder->buildPublicModuleHiddenProtectionCondition(
                $module, $context, $p, $accessCol ?? 'special_access', $this->hasOwnerField($fields)
            );
        }
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string> $conditions
     * @param array<string, mixed> $p
     */
    private function appendHelpdeskCompanyCondition(
        ModuleMetadata $module, PermissionContext $context, array $fields,
        array &$conditions, array &$p, string $paramName
    ): void {
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $this->canViewAllCompanies($context, $module->name)
        ) {
            return;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            $conditions[] = '1 = 0';
            return;
        }
        $tenantColumn = CompanyIsolationKeyPolicy::tenantColumn($module->name, $this->hasCompanyIdField($fields));
        if ($tenantColumn !== null) {
            $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
            $conditions[] = sprintf('`%s`.`%s` = %s', $safeAlias, $tenantColumn, $paramName);
            $p[$paramName] = $context->actorCompanyId;
        }
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string> $conditions
     * @param array<string, mixed> $p
     */
    private function applySpecialAccessConditions(
        string $accessCol, GridRequest $gridRequest, PermissionContext $context,
        ModuleMetadata $module, array $fields, array &$conditions, array &$p
    ): void {
        $canViewHidden = $this->canViewHidden($context, $module->name);
        $canViewArchived = $this->canViewArchived($context, $module->name);
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safeAccessCol = SqlIdentifierValidator::assertIdentifier($accessCol);
        $reqAccess = $gridRequest->specialAccess ?? $gridRequest->recordStatus;
        if ($reqAccess !== null) {
            $pName = ($safeAccessCol === 'record_status') ? ':_grid_record_status' : ':_grid_special_access';
            $conditions[] = sprintf('`%s`.`%s` = %s', $safeAlias, $safeAccessCol, $pName);
            $p[$pName] = $reqAccess;
            $isArchivedOrDeleted = $reqAccess === SpecialAccess::ARCHIVED || $reqAccess === SpecialAccess::DELETED;
            if (!$canViewArchived && $isArchivedOrDeleted) {
                $conditions[] = $this->hasOwnerField($fields)
                    ? $this->securityBuilder->buildDirectOwnerOnlyCondition($module, $context, $p) : '1 = 0';
            }
        } elseif ($canViewHidden && !$canViewArchived) {
            $conditions[] = sprintf(
                '(`%s`.`%s` IN (%d, %d) OR `%s`.`%s` IS NULL)',
                $safeAlias, $safeAccessCol, SpecialAccess::HIDDEN, SpecialAccess::AVAILABLE, $safeAlias, $safeAccessCol
            );
        }
        if (!$canViewHidden) {
            $conditions[] = sprintf('`%s`.`%s` != %d', $safeAlias, $safeAccessCol, SpecialAccess::HIDDEN);
        }
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return array{string, array<string, mixed>}
     */
    public function buildStatusCountsWhere(
        ModuleMetadata $module, array $fields, FilterMetadata $filter, GridRequest $gridRequest,
        PermissionContext $context, bool $applyOwner, bool $includeLetterFilter = true,
    ): array {
        $conditions = [];
        $params = [];
        $securityFields = $this->securityFieldsOverride ?? $fields;
        $accessCol = $this->resolveSpecialAccessColumn($securityFields);
        $canViewHidden = $this->canViewHidden($context, $module->name);
        $this->appendHelpdeskCompanyCondition(
            $module, $context, $securityFields, $conditions, $params, ':_hd_cnt_company_id'
        );
        (new KnowledgeBaseVisibilityPolicy($this->guard, $this->securityBuilder))
            ->appendSqlConditions($module, $securityFields, $context, $conditions, $params, '_kb_cnt');
        (new TierVisibilityAndLeaseFilterPolicy($this->pdo, $this->guard))
            ->appendSqlConditions($module, $securityFields, $context, $conditions, $params, '_tvl_cnt');
        if ($applyOwner) {
            $conditions[] = $this->securityBuilder->buildStatusCountsOwnerCondition(
                $module, $context, $params, $accessCol ?? 'special_access'
            );
        } elseif (!$canViewHidden && $this->hasRecordStatusField($securityFields)) {
            $conditions[] = $this->securityBuilder->buildStatusCountsHiddenCondition(
                $module, $context, $params, $accessCol ?? 'special_access', $this->hasOwnerField($securityFields)
            );
        }
        $this->applyFilterAndGridConditions($filter, $gridRequest, $fields, $conditions, $params, $module, $context);
        if ($includeLetterFilter) {
            $this->letterFilterBuilder->applyLetterFilter(
                $gridRequest->filters, $filter, $fields, $conditions, $params
            );
        }

        return [$conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '', $params];
    }

    private function canViewHidden(PermissionContext $context, string $moduleName): bool
    {
        return $this->guard !== null && $this->guard->canView($context, 'hidden_record', $moduleName);
    }

    private function canViewAllCompanies(PermissionContext $context, string $moduleName): bool
    {
        return $this->guard !== null && $this->guard->canView($context, 'all_companies', $moduleName);
    }

    private function canViewArchived(PermissionContext $context, string $moduleName): bool
    {
        return $this->guard !== null && $this->guard->canAction($context, 'view_archived', $moduleName);
    }

    /** @param array<int, FieldMetadata> $fields */
    private function hasOwnerField(array $fields): bool
    {
        return array_any($fields, static fn(FieldMetadata $field): bool => $field->fieldKey === 'owner');
    }

    /** @param array<int, FieldMetadata> $fields */
    private function resolveSpecialAccessColumn(array $fields): ?string
    {
        $hasRecordStatus = false;
        foreach ($fields as $field) {
            if ($field->fieldKey === 'special_access' || $field->uitypeName === 'special_access') {
                return 'special_access';
            }
            if ($field->fieldKey === 'record_status') {
                $hasRecordStatus = true;
            }
        }

        return $hasRecordStatus ? 'record_status' : null;
    }

    /** @param array<int, FieldMetadata> $fields */
    private function hasRecordStatusField(array $fields): bool
    {
        return $this->resolveSpecialAccessColumn($fields) !== null;
    }

    /** @param array<int, FieldMetadata> $fields */
    private function hasCompanyIdField(array $fields): bool
    {
        return array_any($fields, static fn(FieldMetadata $field): bool => $field->fieldKey === 'company_id');
    }
}
