<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationMmMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Relation M:M Query Resolver.
 *
 * Constructs fail-closed SQL WHERE clauses and query payloads for M:M relation searches
 * and linkable record queries.
 *
 * @package App\Core\Engine\Application\Service\Relation
 */
final readonly class RelationMmQueryResolver
{
    private const string SQL_AND = ' AND ';
    private const string SQL_DENY_ALL = '1 = 0';

    private SecurityFilterClauseBuilder $securityBuilder;

    public function __construct(
        private ?PermissionGuard $guard = null,
        ?SecurityFilterClauseBuilder $securityBuilder = null,
        private ?PDO $pdo = null,
    ) {
        $this->securityBuilder = $securityBuilder ?? new SecurityFilterClauseBuilder(null, null, $pdo);
    }

    public function getGuard(): ?PermissionGuard
    {
        return $this->guard;
    }

    /**
     * Checks if current permission context allows reading a specific target field.
     */
    public function canReadField(ModuleMetadata $targetModule, string $fieldKey, ?PermissionContext $context): bool
    {
        if ($this->guard === null || $context === null || !$context->isAuthenticated()) {
            return false;
        }

        return $this->guard->canField($context, $targetModule->name, $fieldKey, 'read');
    }

    /**
     * Checks if current permission context allows reading target module records.
     */
    public function canReadModule(ModuleMetadata $targetModule, ?PermissionContext $context): bool
    {
        if ($this->guard === null || $context === null || !$context->isAuthenticated()) {
            return false;
        }

        return $this->guard->canReadModule($targetModule, $context);
    }

    /**
     * Builds SQL security condition for target module records with table alias 't'.
     *
     * @param ModuleMetadata            $targetModule Target module metadata.
     * @param array<int, FieldMetadata> $fields       Target module field definitions.
     * @param PermissionContext|null    $context      Active security context.
     * @param array<string, mixed>      $params       Accumulated bound parameters.
     * @return string Condition expression (fails closed to `1 = 0` when unauthenticated or missing guard).
     */
    public function resolveSecurityCondition(
        ModuleMetadata $targetModule,
        array $fields,
        ?PermissionContext $context,
        array &$params,
    ): string {
        if ($this->guard === null || $context === null || !$context->isAuthenticated()) {
            return self::SQL_DENY_ALL;
        }

        $targetWithAlias = $targetModule->withTableAlias('t');
        [$hasOwner, $hasCompanyId, $accessCol] = $this->inspectTargetFields($targetModule, $fields);
        $clauses = [];

        if ($accessCol !== null) {
            $clauses[] = 't.' . SqlIdentifierValidator::quote($accessCol) . ' = 1';
        }

        $companyClause = $this->resolveHelpdeskCompanyClause($targetModule, $context, $hasCompanyId, $params);
        if ($companyClause === self::SQL_DENY_ALL) {
            return self::SQL_DENY_ALL;
        }
        if ($companyClause !== null) {
            $clauses[] = $companyClause;
        }

        $ownerClause = $this->resolveOwnerOrPublicClause(
            $targetModule,
            $targetWithAlias,
            $context,
            $params,
            $accessCol ?? 'special_access',
            $hasOwner
        );
        if ($ownerClause !== null) {
            $clauses[] = $ownerClause;
        }

        return $clauses !== [] ? '(' . implode(self::SQL_AND, $clauses) . ')' : '1 = 1';
    }

    /** @param array<string, mixed> $params */
    private function resolveOwnerOrPublicClause(
        ModuleMetadata $targetModule,
        ModuleMetadata $targetWithAlias,
        PermissionContext $context,
        array &$params,
        string $accessCol,
        bool $hasOwner,
    ): ?string {
        if ($this->guard === null) {
            return self::SQL_DENY_ALL;
        }

        $clause = null;
        if ($this->guard->shouldApplyOwnerScope($targetModule, $context)) {
            $clause = $this->securityBuilder->buildOwnerCondition($targetWithAlias, $context, $params, $accessCol);
        } elseif (!$this->guard->canView($context, 'hidden_record', $targetModule->name)) {
            $clause = $this->securityBuilder->buildPublicModuleHiddenProtectionCondition(
                $targetWithAlias,
                $context,
                $params,
                $accessCol,
                $hasOwner
            );
        }

        return $clause;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return array{0: bool, 1: bool, 2: ?string}
     */
    private function inspectTargetFields(ModuleMetadata $targetModule, array $fields): array
    {
        $hasOwner = false;
        $hasCompanyId = false;
        $hasSpecialAccess = false;
        $hasRecordStatus = false;

        foreach ($fields as $field) {
            $hasOwner = $hasOwner || $field->fieldKey === 'owner';
            $hasCompanyId = $hasCompanyId || $field->fieldKey === 'company_id';
            $hasSpecialAccess = $hasSpecialAccess || $field->fieldKey === 'special_access';
            $hasRecordStatus = $hasRecordStatus || $field->fieldKey === 'record_status';
        }

        if ($this->pdo !== null && $targetModule->tableName !== '') {
            $hasOwner = $hasOwner || SqlTableSchemaHelper::hasColumn($this->pdo, $targetModule->tableName, 'owner');
            $hasCompanyId = $hasCompanyId
                || SqlTableSchemaHelper::hasColumn($this->pdo, $targetModule->tableName, 'company_id');
            $hasSpecialAccess = $hasSpecialAccess
                || SqlTableSchemaHelper::hasColumn($this->pdo, $targetModule->tableName, 'special_access');
            $hasRecordStatus = $hasRecordStatus
                || SqlTableSchemaHelper::hasColumn($this->pdo, $targetModule->tableName, 'record_status');
        }

        return [$hasOwner, $hasCompanyId, $this->resolveAccessColumn($hasSpecialAccess, $hasRecordStatus)];
    }

    private function resolveAccessColumn(bool $hasSpecialAccess, bool $hasRecordStatus): ?string
    {
        if ($hasSpecialAccess) {
            return 'special_access';
        }
        if ($hasRecordStatus) {
            return 'record_status';
        }

        return $this->pdo === null ? 'special_access' : null;
    }

    /** @param array<string, mixed> $params */
    private function resolveHelpdeskCompanyClause(
        ModuleMetadata $targetModule,
        PermissionContext $context,
        bool $hasCompanyId,
        array &$params,
    ): ?string {
        if (
            $this->guard === null
            || !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $this->guard->canView($context, 'all_companies', $targetModule->name)
        ) {
            return null;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return self::SQL_DENY_ALL;
        }

        $tenantCol = CompanyIsolationKeyPolicy::tenantColumn(
            $targetModule->name,
            $hasCompanyId
        );
        $clause = null;
        if ($tenantCol !== null) {
            $params[':_mm_hd_company_id'] = $context->actorCompanyId;
            $clause = 't.' . SqlIdentifierValidator::quote($tenantCol) . ' = :_mm_hd_company_id';
        }

        return $clause;
    }

    /**
     * Builds WHERE clause and bound parameters for related records query.
     *
     * @param string                    $sourceCol      Foreign key column for source module.
     * @param int                       $sourceRecordId Source record primary key.
     * @param ModuleMetadata            $targetModule   Target module metadata.
     * @param array<int, FieldMetadata> $fields         Target module field definitions.
     * @param PermissionContext|null    $context        Active security context.
     * @param array<string, mixed>      $relationInfo   Optional resolved pivot metadata.
     * @return array{0: string, 1: array<string, mixed>} WHERE SQL and parameters.
     */
    public function buildRelatedRecordsWhere(
        string $sourceCol,
        int $sourceRecordId,
        ModuleMetadata $targetModule,
        array $fields,
        ?PermissionContext $context,
        array $relationInfo = [],
    ): array {
        $params = [':source_id' => $sourceRecordId];
        $conditions = RelationMmPivotSchemaResolver::buildRelatedPivotConditions(
            $sourceCol,
            $sourceRecordId,
            $targetModule->name,
            $relationInfo,
            $params,
        );
        $conditions[] = $this->resolveSecurityCondition($targetModule, $fields, $context, $params);

        return ['WHERE ' . implode(self::SQL_AND, $conditions), $params];
    }

    /**
     * Builds WHERE clause and bound parameters for available records query.
     *
     * @param array<string, mixed> $relationInfo
     * @param array{
     *     column_filters?: array<string, mixed>,
     *     valid_keys?: array<string, bool>,
     *     searchable_cols?: array<string>,
     *     general_query?: string
     * } $searchSpec
     * @param ModuleMetadata            $targetModule Target module metadata.
     * @param array<int, FieldMetadata> $fields       Target module field definitions.
     * @param PermissionContext|null    $context      Active security context.
     * @return array{0: string, 1: array<string, mixed>} WHERE SQL and parameters.
     */
    public function buildAvailableRecordsWhere(
        array $relationInfo,
        array $searchSpec,
        ModuleMetadata $targetModule,
        array $fields,
        ?PermissionContext $context,
    ): array {
        $sourceId = (int) ($relationInfo['source_id'] ?? 0);
        $params = [':source_id' => $sourceId];
        $notInSql = RelationMmPivotSchemaResolver::buildAvailableNotInSubquery(
            $relationInfo,
            $sourceId,
            $targetModule->name,
            $params,
        );

        $conditions = [
            $notInSql,
            $this->resolveSecurityCondition($targetModule, $fields, $context, $params),
        ];

        $this->appendColumnFilterConditions($searchSpec, $conditions, $params);
        $this->appendGeneralSearchConditions($searchSpec, $conditions, $params);

        return ['WHERE ' . implode(self::SQL_AND, $conditions), $params];
    }

    /**
     * @param array<string, mixed> $searchSpec
     * @param list<string>         $conditions
     * @param array<string, mixed> $params
     */
    private function appendColumnFilterConditions(array $searchSpec, array &$conditions, array &$params): void
    {
        $columnFilters = is_array($searchSpec['column_filters'] ?? null) ? $searchSpec['column_filters'] : [];
        $validKeys = is_array($searchSpec['valid_keys'] ?? null) ? $searchSpec['valid_keys'] : [];
        $escapeSuffix = $this->resolveLikeEscapeSuffix();
        $colIdx = 0;

        foreach ($columnFilters as $colKey => $colVal) {
            $trimmedVal = trim((string) $colVal);
            if ($trimmedVal !== '' && isset($validKeys[$colKey])) {
                $pName = ':cf_' . $colIdx++;
                $conditions[] = sprintf(
                    't.%s LIKE %s%s',
                    SqlIdentifierValidator::quote((string) $colKey),
                    $pName,
                    $escapeSuffix
                );
                $params[$pName] = '%' . SqlParameterSanitizer::escapeLikeWildcards($trimmedVal) . '%';
            }
        }
    }

    /**
     * @param array<string, mixed> $searchSpec
     * @param list<string>         $conditions
     * @param array<string, mixed> $params
     */
    private function appendGeneralSearchConditions(array $searchSpec, array &$conditions, array &$params): void
    {
        $generalQuery = trim((string) ($searchSpec['general_query'] ?? ''));
        $searchableCols = is_array($searchSpec['searchable_cols'] ?? null) ? $searchSpec['searchable_cols'] : [];
        if ($generalQuery === '' || $searchableCols === []) {
            return;
        }

        $escapeSuffix = $this->resolveLikeEscapeSuffix();
        $searchOrs = [];
        foreach ($searchableCols as $idx => $col) {
            $safeCol = SqlIdentifierValidator::assertValidColumnExpression((string) $col);
            $pName = ':gq_' . $idx;
            $searchOrs[] = sprintf('%s LIKE %s%s', $safeCol, $pName, $escapeSuffix);
            $params[$pName] = '%' . SqlParameterSanitizer::escapeLikeWildcards($generalQuery) . '%';
        }
        $conditions[] = '(' . implode(' OR ', $searchOrs) . ')';
    }

    private function resolveLikeEscapeSuffix(): string
    {
        return $this->pdo !== null ? SqlParameterSanitizer::likeEscapeClause($this->pdo) : '';
    }

    /**
     * Returns empty available payload when relation definition is missing or access is denied.
     *
     * @return array<string, mixed> Empty results payload.
     */
    public function buildEmptyAvailablePayload(
        ?RelationMmMetadata $relation,
        ModuleMetadata $targetModule,
        int $perPage,
    ): array {
        return [
            'relation'       => $relation,
            'target_module'  => $targetModule,
            'fields'         => [],
            'records'        => [],
            'total'          => 0,
            'page'           => 1,
            'per_page'       => $perPage,
            'total_pages'    => 1,
            'sort_field'     => 'id',
            'sort_order'     => 'DESC',
            'column_filters' => [],
            'query'          => '',
        ];
    }
}
