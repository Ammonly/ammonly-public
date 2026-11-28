<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\GridConditionClauseBuilder;
use App\Core\Engine\Application\Query\Clause\Filter\LetterFilterClauseBuilder;
use App\Core\Engine\Application\Query\Clause\Filter\RelationalFilterClauseBuilder;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Grid\GridRequest;
use PDO;

/**
 * UniversalFilterClauseBuilder.
 *
 * Constructs SQL WHERE clauses, advanced filter rules, and parameter bindings for DataGrid queries.
 * Evaluates security predicates (Helpdesk company_id, owner scope, special_access) strictly on
 * unfiltered module metadata even when those columns are hidden by the actor's profile.
 *
 * @package App\Core\Engine\Application\Query\Clause
 */
final readonly class UniversalFilterClauseBuilder implements UniversalFilterClauseBuilderInterface
{
    private SecurityFilterClauseBuilder $securityBuilder;
    private GridConditionClauseBuilder $conditionBuilder;
    private LetterFilterClauseBuilder $letterFilterBuilder;
    private ?PermissionGuard $guard;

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
        $this->securityBuilder = $securityBuilder ?? new SecurityFilterClauseBuilder(null, null, $pdo);
        $this->conditionBuilder = $conditionBuilder ?? new GridConditionClauseBuilder($relBuilder);
        $this->guard = $guard;
        $this->letterFilterBuilder = $letterFilterBuilder ?? new LetterFilterClauseBuilder();
    }

    /**
     * Returns an immutable builder clone that evaluates security predicates against `$securityFields`.
     *
     * @param array<int, FieldMetadata> $securityFields Unfiltered module field metadata.
     */
    public function withSecurityFields(array $securityFields): self
    {
        return new self(
            securityBuilder: $this->securityBuilder,
            conditionBuilder: $this->conditionBuilder,
            guard: $this->guard,
            letterFilterBuilder: $this->letterFilterBuilder,
            securityFieldsOverride: $securityFields,
        );
    }

    public function getLetterFilterBuilder(): LetterFilterClauseBuilder
    {
        return $this->letterFilterBuilder;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return array{string, array<string, mixed>}
     */
    public function buildWhere(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
        bool $includeLetterFilter = true,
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
     * @param array<int, string>        $conditions
     * @param array<string, mixed>      $params
     */
    private function applyFilterAndGridConditions(
        FilterMetadata $filter,
        GridRequest $gridRequest,
        array $fields,
        array &$conditions,
        array &$params,
        ModuleMetadata $module,
        PermissionContext $context,
    ): void {
        foreach ($filter->conditions as $idx => $condRule) {
            if (is_array($condRule) && isset($condRule['field'])) {
                $this->conditionBuilder->applyAdvancedCondition(
                    $condRule, $idx, $fields, $conditions, $params, $context, $module
                );
            }
        }
        $this->applyGridFilters($gridRequest->filters, $fields, $conditions, $params, $module, $context);
    }

    /**
     * @param array<string, mixed>      $filters
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $conditions
     * @param array<string, mixed>      $params
     */
    private function applyGridFilters(
        array $filters,
        array $fields,
        array &$conditions,
        array &$params,
        ModuleMetadata $module,
        PermissionContext $context
    ): void {
        foreach ($filters as $columnKey => $searchValue) {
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
                (string) $columnKey,
                (string) $searchValue,
                $fields,
                $conditions,
                $params,
                $module,
                $context
            );
        }
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $conditions
     * @param array<string, mixed>      $params
     */
    private function applySecurityConditions(
        bool $applyOwner,
        ModuleMetadata $module,
        PermissionContext $context,
        ?string $accessCol,
        array $fields,
        array &$conditions,
        array &$params
    ): void {
        $canViewHidden = $this->canViewHidden($context, $module->name);
        $this->appendHelpdeskCompanyCondition($module, $context, $fields, $conditions, $params, ':_hd_company_id');

        if ($applyOwner) {
            $conditions[] = $this->securityBuilder->buildOwnerCondition(
                $module,
                $context,
                $params,
                $accessCol ?? 'special_access'
            );
        } elseif (!$canViewHidden && $this->hasRecordStatusField($fields)) {
            $conditions[] = $this->securityBuilder->buildPublicModuleHiddenProtectionCondition(
                $module,
                $context,
                $params,
                $accessCol ?? 'special_access',
                $this->hasOwnerField($fields)
            );
        }
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $conditions
     * @param array<string, mixed>      $params
     */
    private function appendHelpdeskCompanyCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array $fields,
        array &$conditions,
        array &$params,
        string $paramName
    ): void {
        if ($context->actorTierId !== 2 || $this->canViewAllCompanies($context, $module->name)) {
            return;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            $conditions[] = '1 = 0';

            return;
        }
        if ($this->hasCompanyIdField($fields)) {
            $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
            $conditions[] = sprintf('`%s`.`company_id` = %s', $safeAlias, $paramName);
            $params[$paramName] = $context->actorCompanyId;
        }
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $conditions
     * @param array<string, mixed>      $params
     */
    private function applySpecialAccessConditions(
        string $accessCol,
        GridRequest $gridRequest,
        PermissionContext $context,
        ModuleMetadata $module,
        array $fields,
        array &$conditions,
        array &$params
    ): void {
        $canViewHidden = $this->canViewHidden($context, $module->name);
        $canViewArchived = $this->canViewArchived($context, $module->name);

        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safeAccessCol = SqlIdentifierValidator::assertIdentifier($accessCol);
        $reqAccess = $gridRequest->specialAccess ?? $gridRequest->recordStatus;
        if ($reqAccess !== null) {
            $pName = ($safeAccessCol === 'record_status') ? ':_grid_record_status' : ':_grid_special_access';
            $conditions[] = sprintf('`%s`.`%s` = %s', $safeAlias, $safeAccessCol, $pName);
            $params[$pName] = $reqAccess;

            if (
                !$canViewArchived
                && ($reqAccess === SpecialAccess::ARCHIVED || $reqAccess === SpecialAccess::DELETED)
            ) {
                $conditions[] = $this->hasOwnerField($fields)
                    ? $this->securityBuilder->buildDirectOwnerOnlyCondition($module, $context, $params)
                    : '1 = 0';
            }
        } elseif ($canViewHidden && !$canViewArchived) {
            $conditions[] = sprintf(
                '(`%s`.`%s` IN (%d, %d) OR `%s`.`%s` IS NULL)',
                $safeAlias,
                $safeAccessCol,
                SpecialAccess::HIDDEN,
                SpecialAccess::AVAILABLE,
                $safeAlias,
                $safeAccessCol
            );
        }

        if (!$canViewHidden) {
            $conditions[] = sprintf('`%s`.`%s` != %d', $safeAlias, $safeAccessCol, SpecialAccess::HIDDEN);
        }
    }

    /**
     * Builds WHERE clause and parameter bindings for status count aggregation (excluding record_status filter).
     *
     * @param array<int, FieldMetadata> $fields
     * @return array{string, array<string, mixed>}
     */
    public function buildStatusCountsWhere(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
        bool $includeLetterFilter = true,
    ): array {
        $conditions = [];
        $params = [];
        $securityFields = $this->securityFieldsOverride ?? $fields;
        $accessCol = $this->resolveSpecialAccessColumn($securityFields);
        $canViewHidden = $this->canViewHidden($context, $module->name);
        $this->appendHelpdeskCompanyCondition(
            $module, $context, $securityFields, $conditions, $params, ':_hd_cnt_company_id'
        );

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
