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

    public function __construct(
        private PDO $pdo,
        private RelationResolver $relationResolver,
        ?UniversalFilterClauseBuilder $filterBuilder = null,
        ?UniversalJoinClauseBuilder $joinBuilder = null,
        ?EssentialProjectionResolver $projectionResolver = null,
        ?QueryStatusCountAggregator $countAggregator = null,
        ?UniversalOrderClauseBuilder $orderBuilder = null,
    ) {
        $this->filterBuilder = $filterBuilder ?? new UniversalFilterClauseBuilder(pdo: $this->pdo);
        $this->joinBuilder = $joinBuilder ?? new UniversalJoinClauseBuilder();
        $this->orderBuilder = $orderBuilder ?? new UniversalOrderClauseBuilder();
        $this->projectionResolver = $projectionResolver ?? new EssentialProjectionResolver($this->pdo);
        $this->countAggregator = $countAggregator ?? new QueryStatusCountAggregator(
            $this->pdo,
            $this->relationResolver,
            $this->filterBuilder,
            $this->projectionResolver
        );
        $this->navigationExecutor = new NavigationPositionQueryExecutor(
            $this->pdo,
            $this->relationResolver,
            $this->filterBuilder,
            $this->joinBuilder,
            $this->orderBuilder,
            $this->countAggregator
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

        [$limit, $offset] = $this->orderBuilder->resolveLimitOffset($gridRequest);
        $pkCol = SqlIdentifierValidator::assertIdentifier($module->primaryKey !== '' ? $module->primaryKey : 'id');
        $pkExpr = sprintf(self::FORMAT_COL_ALIAS, $safeAlias, $pkCol);
        $orderSql = $this->orderBuilder->resolveOrderClause($sortColumn, $sortOrder, $pkExpr);

        $rows = $this->fetchDataRows(
            [
                'select' => $selectSql,
                'from'   => $fromSql,
                'join'   => $joinClause,
                'where'  => $whereSql,
                'order'  => $orderSql,
            ],
            $limit,
            $offset,
            $params
        );

        return new GridResult(
            rows: $rows,
            totalRecords: $total,
            gridRequest: $gridRequest,
            columns: [],
            statusCounts: $statusCounts,
            availableLetters: $availableLetters,
        );
    }

    /**
     * @param array{select: string, from: string, join: string, where: string, order: string} $clauses
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    private function fetchDataRows(array $clauses, int $limit, int $offset, array $params): array
    {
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

        $dataStmt = $this->pdo->prepare($dataSql);
        $dataStmt->execute($params);
        $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);
        $dataStmt->closeCursor();

        return $rows;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return array{ids: array<int, int>, total: int}
     */
    public function fetchOrderedIds(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
    ): array {
        return $this->navigationExecutor->fetchOrderedIds(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $context,
            $applyOwner
        );
    }

    /**
     * @param array<int, FieldMetadata> $fields
     */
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
}
