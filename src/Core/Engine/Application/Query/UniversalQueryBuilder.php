<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Query\Clause\UniversalJoinClauseBuilder;
use App\Core\Engine\Application\Query\Clause\UniversalOrderClauseBuilder;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineGridQueryExecutionRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineGridQueryExecutionRepository;
use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;
use PDO;

/**
 * Universal Query Builder.
 *
 * Dynamically constructs and executes SQL SELECT queries for any module
 * based on FieldMetadata definitions and FilterMetadata column visibility.
 * Zero SELECT * - all columns are explicitly listed.
 *
 * @package App\Core\Engine\Application\Query
 */
final readonly class UniversalQueryBuilder
{
    private const string FORMAT_FROM_ALIAS = '`%s` `%s`';
    private const string FORMAT_COL_ALIAS = '`%s`.`%s`';

    private UniversalFilterClauseBuilder $filterBuilder;
    private UniversalJoinClauseBuilder $joinBuilder;
    private UniversalOrderClauseBuilder $orderBuilder;
    private EssentialProjectionResolver $projectionResolver;
    private QueryStatusCountAggregator $countAggregator;
    private NavigationPositionQueryExecutor $navigationExecutor;
    private EngineGridQueryExecutionRepositoryInterface $queryRepo;

    public function __construct(
        private PDO $pdo,
        private RelationResolver $relationResolver,
        ?UniversalFilterClauseBuilder $filterBuilder = null,
        ?UniversalJoinClauseBuilder $joinBuilder = null,
        ?EssentialProjectionResolver $projectionResolver = null,
        ?QueryStatusCountAggregator $countAggregator = null,
        ?UniversalOrderClauseBuilder $orderBuilder = null,
        ?EngineGridQueryExecutionRepositoryInterface $queryRepo = null,
    ) {
        $this->queryRepo = $queryRepo ?? new SqlEngineGridQueryExecutionRepository($this->pdo);
        $this->filterBuilder = $filterBuilder ?? new UniversalFilterClauseBuilder(pdo: $this->pdo);
        $this->joinBuilder = $joinBuilder ?? new UniversalJoinClauseBuilder();
        $this->orderBuilder = $orderBuilder ?? new UniversalOrderClauseBuilder();
        $this->projectionResolver = $projectionResolver ?? new EssentialProjectionResolver($this->pdo);
        $this->countAggregator = $countAggregator ?? new QueryStatusCountAggregator(
            $this->pdo,
            $this->relationResolver,
            $this->filterBuilder,
            $this->projectionResolver,
            $this->queryRepo
        );
        $this->navigationExecutor = new NavigationPositionQueryExecutor(
            $this->pdo,
            $this->relationResolver,
            $this->filterBuilder,
            $this->joinBuilder,
            $this->orderBuilder,
            $this->countAggregator,
            $this->queryRepo
        );
    }

    /**
     * Executes a paginated list query and returns a typed GridResult.
     *
     * @param array<int, FieldMetadata>      $fields         Profile-visible fields for SELECT/filtering/sorting.
     * @param array<int, FieldMetadata>|null $securityFields Optional unfiltered module fields for security predicates.
     */
    public function buildAndExecute(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
        ?array $securityFields = null,
    ): GridResult {
        return $this->executeListQuery(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $context,
            $applyOwner,
            ['security_fields' => $securityFields, 'include_facets' => true]
        );
    }

    /**
     * @param array<int, FieldMetadata>      $fields
     * @param array<int, FieldMetadata>|null $securityFields
     */
    public function buildAndExecuteWithoutFacets(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
        ?array $securityFields = null,
    ): GridResult {
        return $this->executeListQuery(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $context,
            $applyOwner,
            ['security_fields' => $securityFields, 'include_facets' => false]
        );
    }

    /**
     * @param array<int, FieldMetadata>                                                 $fields
     * @param array{security_fields: ?array<int, FieldMetadata>, include_facets: bool} $options
     */
    private function executeListQuery(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
        array $options,
    ): GridResult {
        $securityFields = $options['security_fields'];
        $includeFacets = $options['include_facets'];
        $allSecurityFields = $securityFields ?? $fields;
        $visibleFields = $this->joinBuilder->filterVisible($fields, $filter, $module);
        $selectExprs = $this->joinBuilder->buildSelectExpressions($visibleFields);
        $safeTable = SqlIdentifierValidator::assertIdentifier($module->tableName);
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $fromSql = sprintf(self::FORMAT_FROM_ALIAS, $safeTable, $safeAlias);

        $effectiveFilterBuilder = $securityFields !== null
            ? $this->filterBuilder->withSecurityFields($allSecurityFields)
            : $this->filterBuilder;
        [$whereSql, $params] = $effectiveFilterBuilder->buildWhere(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $context,
            $applyOwner
        );

        $sortColumn = $this->joinBuilder->resolveSortColumn($module, $fields, $filter, $gridRequest);
        $sortOrder = $this->joinBuilder->resolveSortOrder($filter, $gridRequest);

        $neededRelFields = $this->joinBuilder->filterRequiredRelationalFields(
            $fields,
            $visibleFields,
            $whereSql,
            $sortColumn
        );
        $joinClause = $this->relationResolver->buildJoins($neededRelFields, $module->tableAlias);
        $joinSelects = $this->relationResolver->buildSelectExpressions($visibleFields);

        if ($joinSelects !== []) {
            $selectExprs = array_merge($selectExprs, $joinSelects);
        }

        $selectExprs = $this->projectionResolver->ensureEssentialSelects(
            $selectExprs,
            $module,
            $allSecurityFields,
            $visibleFields,
            $context
        );
        $selectSql = implode(', ', $selectExprs);

        $total = 0;
        $statusCounts = ['system' => 0, 'available' => 0, 'archived' => 0, 'deleted' => 0];
        $availableLetters = null;
        $reuseFacets = $includeFacets && $gridRequest->reuseFacets;
        if ($includeFacets && !$reuseFacets) {
            [$total, $statusCounts, $availableLetters] = $this->countAggregator->resolveCounts(
                $module,
                $fields,
                $filter,
                $gridRequest,
                [
                    'context'        => $context,
                    'applyOwner'     => $applyOwner,
                    'relFields'      => $neededRelFields,
                    'securityFields' => $allSecurityFields,
                ],
                [
                    'from'   => $fromSql,
                    'where'  => $whereSql,
                    'params' => $params,
                ]
            );
        }

        [$limit, $offset] = $this->orderBuilder->resolveLimitOffset($gridRequest);
        $pkCol = SqlIdentifierValidator::assertIdentifier($module->primaryKey !== '' ? $module->primaryKey : 'id');
        $pkExpr = sprintf(self::FORMAT_COL_ALIAS, $safeAlias, $pkCol);
        $orderSql = $this->orderBuilder->resolveOrderClause($sortColumn, $sortOrder, $pkExpr);

        $skipDataFetch = $includeFacets && !$reuseFacets && ($total === 0 || $offset >= $total);
        $rows = $skipDataFetch
            ? []
            : $this->fetchDataRows(
                [
                    'select'  => $selectSql,
                    'from'    => $fromSql,
                    'join'    => $joinClause,
                    'where'   => $whereSql,
                    'order'   => $orderSql,
                    'pk_col'  => $pkCol,
                    'pk_expr' => $pkExpr,
                ],
                $limit,
                $offset,
                $params
            );

        if (!$includeFacets) {
            $total = $this->resolveFacetFreeTotal(
                $module,
                $neededRelFields,
                $fromSql,
                $whereSql,
                $params,
                ['rows_count' => count($rows), 'limit' => $limit, 'offset' => $offset]
            );
            $statusCounts = ['system' => 0, 'available' => $total, 'archived' => 0, 'deleted' => 0];
        }

        return new GridResult(
            rows: $rows,
            totalRecords: $total,
            gridRequest: $gridRequest,
            columns: [],
            statusCounts: $statusCounts,
            availableLetters: $availableLetters,
            facetsIncluded: !$reuseFacets,
        );
    }

    /**
     * @param array<int, FieldMetadata>                        $neededRelFields
     * @param array<string, mixed>                             $params
     * @param array{rows_count: int, limit: int, offset: int}  $page
     */
    private function resolveFacetFreeTotal(
        ModuleMetadata $module,
        array $neededRelFields,
        string $fromSql,
        string $whereSql,
        array $params,
        array $page,
    ): int {
        if ($page['offset'] === 0 && $page['rows_count'] < $page['limit']) {
            return $page['rows_count'];
        }
        $countJoinFields = array_filter(
            $neededRelFields,
            static fn(FieldMetadata $f): bool => str_contains($whereSql, 'rel_' . $f->fieldKey)
        );
        $countJoinSql = $this->relationResolver->buildJoins($countJoinFields, $module->tableAlias);

        return $this->countAggregator->executeCountQuery($fromSql, $countJoinSql, $whereSql, $params, 1000);
    }

    /**
     * @param array{
     *     select: string, from: string, join: string, where: string,
     *     order: string, pk_col: string, pk_expr: string
     * } $clauses
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    private function fetchDataRows(array $clauses, int $limit, int $offset, array $params): array
    {
        $isMysql = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql';
        $canDeferJoin = ($clauses['join'] !== '' || ($isMysql && $offset >= 50))
            && !str_contains($clauses['where'], 'rel_')
            && !str_contains($clauses['order'], 'rel_')
            && !str_contains($clauses['order'], 'is_favorite')
            && !str_contains($clauses['order'], ':')
            && preg_match('/:\w+/', $clauses['select']) !== 1;

        if ($canDeferJoin) {
            $quotedPk = SqlIdentifierValidator::quote($clauses['pk_col']);
            $dataSql = sprintf(
                'SELECT %s FROM %s INNER JOIN (SELECT %s AS %s FROM %s %s ORDER BY %s LIMIT %d OFFSET %d) '
                . 'AS `_page` ON `_page`.%s = %s %s ORDER BY %s',
                $clauses['select'],
                $clauses['from'],
                $clauses['pk_expr'],
                $quotedPk,
                $clauses['from'],
                $clauses['where'],
                $clauses['order'],
                $limit,
                $offset,
                $quotedPk,
                $clauses['pk_expr'],
                $clauses['join'],
                $clauses['order'],
            );
        } else {
            $dataSql = sprintf(
                'SELECT %s FROM %s %s %s ORDER BY %s LIMIT %d OFFSET %d',
                $clauses['select'],
                $clauses['from'],
                $clauses['join'],
                $clauses['where'],
                $clauses['order'],
                $limit,
                $offset,
            );
        }

        return $this->queryRepo->fetchAssocRows($dataSql, $params);
    }

    /**
     * @param array<int, FieldMetadata>      $fields
     * @param array<int, FieldMetadata>|null $securityFields
     * @return array{ids: array<int, int>, total: int}
     */
    public function fetchOrderedIds(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
        ?array $securityFields = null,
    ): array {
        return $this->navigationExecutor->fetchOrderedIds(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $context,
            $applyOwner,
            $securityFields
        );
    }

    /** @param array<int, FieldMetadata> $fields */
    public function findRecordPosition(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
        int $recordId,
    ): int {
        return $this->navigationExecutor->findRecordPosition(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $context,
            $applyOwner,
            $recordId
        );
    }

    /** @param array<int, FieldMetadata> $securityFields */
    public function withSecurityFields(array $securityFields): self
    {
        return new self(
            $this->pdo,
            $this->relationResolver,
            $this->filterBuilder->withSecurityFields($securityFields),
            $this->joinBuilder,
            $this->projectionResolver,
            $this->countAggregator,
            $this->orderBuilder,
            $this->queryRepo
        );
    }
}
