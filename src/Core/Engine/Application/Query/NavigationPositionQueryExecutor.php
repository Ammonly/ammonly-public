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
use PDO;

/**
 * Executes lightweight ordered-ID window and 1-based position queries for record navigation.
 */
final readonly class NavigationPositionQueryExecutor
{
    private const string FORMAT_FROM_ALIAS = '`%s` `%s`';
    private const string FORMAT_COL_ALIAS = '`%s`.`%s`';

    private EngineGridQueryExecutionRepositoryInterface $queryRepo;

    public function __construct(
        private PDO $pdo,
        private RelationResolver $relationResolver,
        private UniversalFilterClauseBuilder $filterBuilder,
        private UniversalJoinClauseBuilder $joinBuilder,
        private UniversalOrderClauseBuilder $orderBuilder,
        private QueryStatusCountAggregator $countAggregator,
        ?EngineGridQueryExecutionRepositoryInterface $queryRepo = null,
    ) {
        $this->queryRepo = $queryRepo ?? new SqlEngineGridQueryExecutionRepository($this->pdo);
    }

    /**
     * Executes a lightweight query returning only record IDs and total count for navigation windows.
     *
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
        $ctx = $this->resolveQueryContext(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $context,
            $applyOwner,
            $securityFields
        );
        $countJoinFields = array_filter(
            $ctx['relFields'],
            static fn(FieldMetadata $f): bool => str_contains($ctx['where'], 'rel_' . $f->fieldKey)
        );
        $countJoinSql = $this->relationResolver->buildJoins($countJoinFields, $module->tableAlias);
        $total = $this->countAggregator->executeCountQuery($ctx['from'], $countJoinSql, $ctx['where'], $ctx['params']);
        [$limit, $offset] = $this->orderBuilder->resolveLimitOffset($gridRequest);

        $idSql = sprintf(
            'SELECT %s AS `id` FROM %s %s %s ORDER BY %s LIMIT %d OFFSET %d',
            $ctx['pkExpr'],
            $ctx['from'],
            $ctx['join'],
            $ctx['where'],
            $ctx['order'],
            $limit,
            $offset,
        );

        return [
            'ids'   => $this->queryRepo->fetchIntColumnList($idSql, $ctx['params']),
            'total' => $total,
        ];
    }

    /**
     * @param array<int, FieldMetadata> $securityFields
     */
    public function withSecurityFields(array $securityFields): self
    {
        return new self(
            $this->pdo,
            $this->relationResolver,
            $this->filterBuilder->withSecurityFields($securityFields),
            $this->joinBuilder,
            $this->orderBuilder,
            $this->countAggregator,
            $this->queryRepo,
        );
    }

    /**
     * Resolves the 1-based sequential position of a record in the current filtered/sorted query.
     *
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
        $ctx = $this->resolveQueryContext($module, $fields, $filter, $gridRequest, $context, $applyOwner);
        $orderSql = str_contains($ctx['order'], 'is_favorite')
            ? $ctx['pkExpr'] . ' ' . $ctx['sortOrder']
            : $ctx['order'];
        $trimmedOrder = trim($orderSql);
        $isPkAsc = strcasecmp($trimmedOrder, $ctx['pkExpr'] . ' ASC') === 0;
        $isPkDesc = strcasecmp($trimmedOrder, $ctx['pkExpr'] . ' DESC') === 0;
        $params = $ctx['params'];

        if ($isPkAsc || $isPkDesc) {
            $cmpOp = $isPkAsc ? '<=' : '>=';
            $sql = sprintf(
                'SELECT CASE WHEN SUM(CASE WHEN %s = :target_record_id THEN 1 ELSE 0 END) > 0 '
                . 'THEN SUM(CASE WHEN %s %s :target_record_id_cmp THEN 1 ELSE 0 END) ELSE 0 END '
                . 'FROM %s %s %s',
                $ctx['pkExpr'],
                $ctx['pkExpr'],
                $cmpOp,
                $ctx['from'],
                $ctx['join'],
                $ctx['where'],
            );
            $params['target_record_id'] = $recordId;
            $params['target_record_id_cmp'] = $recordId;
        } else {
            $sql = sprintf(
                'SELECT `row_num` FROM ('
                . 'SELECT %s AS `id`, ROW_NUMBER() OVER (ORDER BY %s) AS `row_num` '
                . 'FROM %s %s %s'
                . ') AS `ranked` WHERE `id` = :target_record_id LIMIT 1',
                $ctx['pkExpr'],
                $orderSql,
                $ctx['from'],
                $ctx['join'],
                $ctx['where'],
            );
            $params['target_record_id'] = $recordId;
        }

        return $this->queryRepo->fetchIntScalar($sql, $params);
    }

    /**
     * @param array<int, FieldMetadata>      $fields
     * @param array<int, FieldMetadata>|null $securityFields
     * @return array{
     *     from: string,
     *     where: string,
     *     params: array<string, mixed>,
     *     pkExpr: string,
     *     order: string,
     *     sortOrder: string,
     *     join: string,
     *     relFields: array<int, FieldMetadata>
     * }
     */
    private function resolveQueryContext(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        GridRequest $gridRequest,
        PermissionContext $context,
        bool $applyOwner,
        ?array $securityFields = null,
    ): array {
        $safeTable = SqlIdentifierValidator::assertIdentifier($module->tableName);
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $fromSql = sprintf(self::FORMAT_FROM_ALIAS, $safeTable, $safeAlias);
        $effectiveFilterBuilder = $securityFields !== null
            ? $this->filterBuilder->withSecurityFields($securityFields)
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
        $pkCol = SqlIdentifierValidator::assertIdentifier($module->primaryKey !== '' ? $module->primaryKey : 'id');
        $pkExpr = sprintf(self::FORMAT_COL_ALIAS, $safeAlias, $pkCol);
        $orderSql = $this->orderBuilder->resolveOrderClause($sortColumn, $sortOrder, $pkExpr);

        $neededRelFields = array_values(array_filter(
            $fields,
            static function (FieldMetadata $f) use ($whereSql, $sortColumn): bool {
                if (!$f->hasRelation()) {
                    return false;
                }
                $joinAlias = 'rel_' . $f->fieldKey;

                return str_contains($whereSql, $joinAlias) || str_contains($sortColumn, $joinAlias);
            }
        ));
        $joinClause = $this->relationResolver->buildJoins($neededRelFields, $module->tableAlias);

        return [
            'from'      => $fromSql,
            'where'     => $whereSql,
            'params'    => $params,
            'pkExpr'    => $pkExpr,
            'order'     => $orderSql,
            'sortOrder' => $sortOrder,
            'join'      => $joinClause,
            'relFields' => $neededRelFields,
        ];
    }
}
