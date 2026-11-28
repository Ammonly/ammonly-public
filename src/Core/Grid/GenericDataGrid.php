<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;
use Twig\Environment as TwigEnvironment;

/**
 * Generic Database DataGrid Component Engine.
 *
 * Handles parameterized SQL queries, JOINs, dynamic pagination, multi-column sorting, and filters.
 *
 * @package App\Core\Grid
 */
final readonly class GenericDataGrid
{
    /**
     * GenericDataGrid constructor.
     *
     * @param PDO $pdo Database PDO connection.
     * @param TwigEnvironment $twig Twig template environment.
     * @param string $tableName Database table name to query (including prefix).
     * @param array<int, Column> $columns Array of Column definitions.
     * @param string|null $defaultSort Default column key for sorting.
     * @param string|null $joinSql Optional JOIN SQL string.
     * @param string|null $tableAlias Optional main table alias (e.g. 'l').
     */
    public function __construct(
        private PDO $pdo,
        private TwigEnvironment $twig,
        private string $tableName,
        private array $columns,
        private ?string $defaultSort = 'id',
        private ?string $joinSql = null,
        private ?string $tableAlias = null
    ) {
        SqlIdentifierValidator::assertIdentifier($this->tableName, 'table_name');
        if ($this->tableAlias !== null) {
            SqlIdentifierValidator::assertIdentifier($this->tableAlias, 'table_alias');
        }
    }

    /**
     * Returns array of column definitions.
     *
     * @return array<int, Column> Column list.
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * Renders DataGrid using Twig.
     *
     * @param GridRequest $gridRequest Active request state.
     * @return string Rendered Tabler UI HTML string.
     */
    public function render(GridRequest $gridRequest): string
    {
        $result = $this->fetchData($gridRequest);

        return $this->renderWithResult($result, $gridRequest);
    }

    /**
     * Renders DataGrid with pre-fetched GridResult using Twig.
     *
     * @param GridResult $result Pre-fetched GridResult object.
     * @param GridRequest $gridRequest Active request state.
     * @return string Rendered Tabler UI HTML string.
     */
    public function renderWithResult(GridResult $result, GridRequest $gridRequest): string
    {
        return $this->twig->render('shared/grid.twig', [
            'result' => $result,
            'columns' => $this->columns,
            'request' => $gridRequest,
        ]);
    }

    /**
     * Fetches dataset and total record count using parameterized SQL.
     *
     * @param GridRequest $gridRequest Active grid request.
     * @return GridResult DataGrid query result container.
     */
    public function fetchData(GridRequest $gridRequest): GridResult
    {
        $safeTable = SqlIdentifierValidator::quote($this->tableName);
        $safeAlias = $this->tableAlias !== null ? SqlIdentifierValidator::quote($this->tableAlias) : null;
        $aliasPrefix = $safeAlias !== null ? "{$safeAlias}." : '';
        $fromSql = $safeTable . ($safeAlias !== null ? " {$safeAlias}" : '');
        if ($this->joinSql !== null) {
            $fromSql .= ' ' . $this->joinSql;
        }

        $validColumns = array_values(array_map(fn (Column $c) => $c->key, $this->columns));
        $sortableColumns = array_values(array_map(
            fn (Column $c) => $c->key,
            array_filter($this->columns, fn (Column $c) => $c->isSortable)
        ));
        $filterableColumns = array_values(array_map(
            fn (Column $c) => $c->key,
            array_filter($this->columns, fn (Column $c) => $c->isFilterable)
        ));

        $columnMap = [];
        foreach ($this->columns as $col) {
            $columnMap[$col->key] = $col;
        }

        [$sortColumn, $sortDirection] = $this->resolveSort($gridRequest, $sortableColumns, $validColumns);
        [$whereSql, $bindings] = $this->buildWhereClause($gridRequest, $filterableColumns, $columnMap, $aliasPrefix);

        $totalRecords = $this->fetchTotalCount($fromSql, $whereSql, $bindings);

        $offset = max(0, min(GridRequest::MAX_OFFSET, ($gridRequest->page - 1) * $gridRequest->limit));
        $selectCols = $this->buildSelectColumns($aliasPrefix);

        $sortExpr = isset($columnMap[$sortColumn]) && $columnMap[$sortColumn]->selectExpression !== null
            ? $columnMap[$sortColumn]->selectExpression
            : "{$aliasPrefix}`{$sortColumn}`";

        $dataSql = "SELECT {$selectCols} FROM {$fromSql}{$whereSql} " .
            "ORDER BY {$sortExpr} {$sortDirection} LIMIT :limit OFFSET :offset";

        $dataStmt = $this->pdo->prepare($dataSql);
        foreach ($bindings as $param => $val) {
            $dataStmt->bindValue($param, $val);
        }
        $dataStmt->bindValue(':limit', $gridRequest->limit, PDO::PARAM_INT);
        $dataStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $dataStmt->execute();

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

        return new GridResult($rows, $totalRecords, $gridRequest, $this->columns);
    }

    /**
     * Resolves valid sort column and direction.
     *
     * @param GridRequest $gridRequest Grid request.
     * @param array<int, string> $sortableColumns Sortable column keys.
     * @param array<int, string> $validColumns Valid column keys.
     * @return array{0: string, 1: string} Resolved sort column and direction.
     */
    private function resolveSort(GridRequest $gridRequest, array $sortableColumns, array $validColumns): array
    {
        $sortColumn = $gridRequest->sortColumn;
        if ($sortColumn === null || !in_array($sortColumn, $sortableColumns, true)) {
            $sortColumn = in_array($this->defaultSort, $sortableColumns, true)
                ? (string) $this->defaultSort
                : ($sortableColumns[0] ?? $validColumns[0]);
        }
        $sortDirection = strtoupper($gridRequest->sortDirection) === 'ASC' ? 'ASC' : 'DESC';

        return [$sortColumn, $sortDirection];
    }

    /**
     * Builds SQL WHERE clause and bindings array from grid request filters.
     *
     * @param GridRequest $gridRequest Active grid request.
     * @param array<int, string> $filterableColumns Filterable column keys.
     * @param array<string, Column> $columnMap Map of column key to Column object.
     * @param string $aliasPrefix Table alias prefix SQL string.
     * @return array{0: string, 1: array<string, string>} WHERE SQL snippet and param bindings.
     */
    private function buildWhereClause(
        GridRequest $gridRequest,
        array $filterableColumns,
        array $columnMap,
        string $aliasPrefix
    ): array {
        $whereClauses = [];
        $bindings = [];

        foreach ($gridRequest->filters as $colKey => $filterValue) {
            $filterValueStr = (string)$filterValue;
            if (!in_array($colKey, $filterableColumns, true) || trim($filterValueStr) === '') {
                continue;
            }
            $this->applySingleColumnFilter(
                (string)$colKey,
                $filterValueStr,
                $columnMap,
                $aliasPrefix,
                $whereClauses,
                $bindings
            );
        }

        $whereSql = !empty($whereClauses) ? ' WHERE ' . implode(' AND ', $whereClauses) : '';

        return [$whereSql, $bindings];
    }

    /**
     * Applies filter clause and bindings for a single column.
     *
     * @param string $colKey Column key name.
     * @param string $filterValueStr Filter input value.
     * @param array<string, Column> $columnMap Map of Column definitions.
     * @param string $aliasPrefix Table alias SQL string.
     * @param array<int, string> &$whereClauses Reference to clauses list.
     * @param array<string, string> &$bindings Reference to PDO bindings array.
     * @return void
     */
    private function applySingleColumnFilter(
        string $colKey,
        string $filterValueStr,
        array $columnMap,
        string $aliasPrefix,
        array &$whereClauses,
        array &$bindings
    ): void {
        $paramPlaceholder = ":filter_{$colKey}";
        $colObj = $columnMap[$colKey] ?? null;

        if ($colObj !== null && $colObj->filterExpression !== null) {
            $expr = $colObj->filterExpression;
            $count = 0;
            $newExpr = (string)preg_replace_callback(
                '/' . preg_quote($paramPlaceholder, '/') . '(?!\w)/',
                function () use ($paramPlaceholder, &$count, &$bindings, $filterValueStr, $colObj): string {
                    $count++;
                    $uniqueParam = "{$paramPlaceholder}_{$count}";
                    $isExact = ($colObj->filterType === FilterType::SELECT)
                        || (!str_contains($colObj->filterExpression ?? '', 'LIKE'));
                    $bindings[$uniqueParam] = $isExact ? trim($filterValueStr) : '%' . trim($filterValueStr) . '%';
                    return $uniqueParam;
                },
                $expr
            );
            $whereClauses[] = $newExpr;

            return;
        }

        $paramName = "{$paramPlaceholder}_1";
        $colExpr = $colObj !== null && $colObj->selectExpression !== null
            ? $colObj->selectExpression
            : "{$aliasPrefix}`{$colKey}`";
        $op = ($colObj !== null && $colObj->filterType === FilterType::SELECT) ? '=' : 'LIKE';
        $whereClauses[] = "{$colExpr} {$op} {$paramName}";

        $isExact = ($colObj !== null && $colObj->filterType === FilterType::SELECT);
        $bindings[$paramName] = $isExact ? trim($filterValueStr) : '%' . trim($filterValueStr) . '%';
    }

    /**
     * Executes count query to fetch total records.
     *
     * @param string $fromSql FROM table and JOIN SQL snippet.
     * @param string $whereSql WHERE SQL snippet.
     * @param array<string, string> $bindings Parameter bindings.
     * @return int Total record count.
     */
    private function fetchTotalCount(string $fromSql, string $whereSql, array $bindings): int
    {
        $countSql = "SELECT COUNT(*) FROM {$fromSql}{$whereSql}";
        $countStmt = $this->pdo->prepare($countSql);
        foreach ($bindings as $param => $val) {
            $countStmt->bindValue($param, $val);
        }
        $countStmt->execute();

        return (int)$countStmt->fetchColumn();
    }

    /**
     * Builds SELECT column list SQL snippet.
     *
     * @param string $aliasPrefix Table alias prefix string.
     * @return string Formatted SELECT column list SQL string.
     */
    private function buildSelectColumns(string $aliasPrefix): string
    {
        $selectExprParts = [];
        foreach ($this->columns as $col) {
            if ($col->selectExpression !== null) {
                $selectExprParts[] = "{$col->selectExpression} AS `{$col->key}`";
            } else {
                $selectExprParts[] = "{$aliasPrefix}`{$col->key}` AS `{$col->key}`";
            }
        }

        return implode(', ', $selectExprParts);
    }
}
