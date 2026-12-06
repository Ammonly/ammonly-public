<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Infrastructure\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportException;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportColumnDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportParameterDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportParameterType;
use App\Core\AnalyticalReports\Infrastructure\Security\ReadOnlySqlSelectGuard;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;

/**
 * Compiles declarative `AnalyticalReportDefinition` specifications and user filter parameters
 * into parameterized read-only SQL queries with strict `SqlIdentifierValidator` whitelisting.
 *
 * @package App\Core\AnalyticalReports\Infrastructure\Query
 */
final readonly class SqlAnalyticalReportQueryCompiler
{
    private const string PLACEHOLDER_PREFIX = '{prefix}';
    private const string SQL_AND = ' AND ';
    private const string SQL_LIMIT = ' LIMIT ';

    /** @var list<string> */
    private const array ALLOWED_AGGREGATE_FUNCS = ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'COALESCE', 'ROUND'];

    private ReportParameterValueNormalizer $normalizer;

    public function __construct(?ReportParameterValueNormalizer $normalizer = null)
    {
        $this->normalizer = $normalizer ?? new ReportParameterValueNormalizer();
    }

    /**
     * Compiles SQL, PDO parameter bindings, and normalized applied parameter values.
     *
     * @param array<string, mixed> $rawParams
     * @return array{0: string, 1: array<string, int|float|string>, 2: array<string, mixed>}
     */
    public function compile(
        AnalyticalReportDefinition $report,
        array $rawParams,
        string $tablePrefix,
        ?int $ownerUserId = null,
    ): array {
        $safePrefix = $tablePrefix !== ''
            ? SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix')
            : '';

        $whereParts = [];
        foreach ($report->baseConditions as $cond) {
            $resolvedCond = str_replace(self::PLACEHOLDER_PREFIX, $safePrefix, $cond);
            $safeCond = ReadOnlySqlSelectGuard::assertSafePredicateFragment($resolvedCond, 'base_condition');
            $whereParts[] = '(' . $safeCond . ')';
        }

        $bindings = [];
        $appliedParams = [];
        $paramSeq = 0;

        foreach ($report->parameters as $paramDef) {
            $this->compileSingleParameter($paramDef, $rawParams, $whereParts, $bindings, $appliedParams, $paramSeq);
        }

        if ($ownerUserId !== null && $ownerUserId > 0 && $report->ownerColumn !== null && $report->ownerColumn !== '') {
            $safeOwnerCol = SqlIdentifierValidator::quoteColumn($report->ownerColumn);
            $whereParts[] = "{$safeOwnerCol} = :rp_actor_owner";
            $bindings[':rp_actor_owner'] = $ownerUserId;
        }

        $sql = $report->sqlTemplate !== null
            ? $this->compileTemplateQuery($report, $safePrefix, $whereParts, $bindings)
            : $this->compileStructuredQuery($report, $safePrefix, $whereParts);

        return [$sql, $bindings, $appliedParams];
    }

    /**
     * @param array<string, mixed>            $rawParams
     * @param list<string>                    &$whereParts
     * @param array<string, int|float|string> &$bindings
     * @param array<string, mixed>            &$appliedParams
     */
    private function compileSingleParameter(
        ReportParameterDefinition $paramDef,
        array $rawParams,
        array &$whereParts,
        array &$bindings,
        array &$appliedParams,
        int &$paramSeq,
    ): void {
        if ($paramDef->type === ReportParameterType::DateRange) {
            $this->compileDateRangeParameter($paramDef, $rawParams, $whereParts, $bindings, $appliedParams, $paramSeq);
            return;
        }

        $rawVal = $rawParams[$paramDef->name] ?? $paramDef->defaultValue;
        if ($this->isEmptyValue($rawVal)) {
            if ($paramDef->required) {
                throw new AnalyticalReportException(
                    sprintf('Required report parameter "%s" is missing.', $paramDef->name)
                );
            }
            return;
        }

        $normalized = $this->normalizer->normalizeScalarOrList($paramDef, $rawVal);
        $appliedParams[$paramDef->name] = $normalized;
        if ($paramDef->filterColumn !== null) {
            $this->appendParameterWhereClause($paramDef, $normalized, $whereParts, $bindings, $paramSeq);
        }
    }

    /**
     * @param int|float|string|list<int|string> $normalized
     * @param list<string>                      &$whereParts
     * @param array<string, int|float|string>   &$bindings
     */
    private function appendParameterWhereClause(
        ReportParameterDefinition $paramDef,
        int|float|string|array $normalized,
        array &$whereParts,
        array &$bindings,
        int &$paramSeq,
    ): void {
        $quotedCol = SqlIdentifierValidator::quoteColumn((string) $paramDef->filterColumn);
        if (is_array($normalized)) {
            $placeholders = [];
            foreach ($normalized as $item) {
                $ph = ':rp_' . $paramSeq++;
                $placeholders[] = $ph;
                $bindings[$ph] = $item;
            }
            $whereParts[] = $quotedCol . ' IN (' . implode(', ', $placeholders) . ')';
            return;
        }

        $ph = ':rp_' . $paramSeq++;
        if ($paramDef->operator === 'like') {
            $whereParts[] = "{$quotedCol} LIKE {$ph}";
            $bindings[$ph] = SqlParameterSanitizer::likeContains((string) $normalized);
            return;
        }

        $sqlOp = match ($paramDef->operator) {
            'gte' => '>=',
            'lte' => '<=',
            default => '=',
        };
        $whereParts[] = "{$quotedCol} {$sqlOp} {$ph}";
        $bindings[$ph] = $normalized;
    }

    /**
     * @param array<string, mixed>            $rawParams
     * @param list<string>                    &$whereParts
     * @param array<string, int|float|string> &$bindings
     * @param array<string, mixed>            &$appliedParams
     */
    private function compileDateRangeParameter(
        ReportParameterDefinition $paramDef,
        array $rawParams,
        array &$whereParts,
        array &$bindings,
        array &$appliedParams,
        int &$paramSeq,
    ): void {
        [$fromDate, $toDate] = $this->normalizer->extractDateRangeBounds($paramDef, $rawParams);
        if ($fromDate === null && $toDate === null) {
            if ($paramDef->required) {
                throw new AnalyticalReportException(sprintf('Required date range "%s" is missing.', $paramDef->name));
            }
            return;
        }

        $appliedParams[$paramDef->name] = ['from' => $fromDate, 'to' => $toDate];
        if ($paramDef->filterColumn === null) {
            return;
        }

        $quotedCol = SqlIdentifierValidator::quoteColumn($paramDef->filterColumn);
        if ($fromDate !== null) {
            $phFrom = ':rp_' . $paramSeq++;
            $whereParts[] = "{$quotedCol} >= {$phFrom}";
            $bindings[$phFrom] = $fromDate;
        }
        if ($toDate !== null) {
            $phTo = ':rp_' . $paramSeq++;
            $boundTo = strlen($toDate) === 10 ? $toDate . ' 23:59:59' : $toDate;
            $whereParts[] = "{$quotedCol} <= {$phTo}";
            $bindings[$phTo] = $boundTo;
        }
    }

    /**
     * @param list<string> $whereParts
     */
    private function compileStructuredQuery(
        AnalyticalReportDefinition $report,
        string $safePrefix,
        array $whereParts,
    ): string {
        $sourceTable = (string) $report->sourceTable;
        $rawTable = str_replace(self::PLACEHOLDER_PREFIX, $safePrefix, $sourceTable);
        $needsPrefix = !str_contains($sourceTable, self::PLACEHOLDER_PREFIX)
            && $safePrefix !== ''
            && !str_starts_with($rawTable, $safePrefix);
        if ($needsPrefix) {
            $rawTable = $safePrefix . $rawTable;
        }
        $safeTable = SqlIdentifierValidator::quote($rawTable);
        $safeAlias = SqlIdentifierValidator::quote($report->tableAlias);

        $selectCols = [];
        foreach ($report->columns as $col) {
            $expr = $this->compileColumnSelectExpression($col->expression ?? ($report->tableAlias . '.' . $col->key));
            $selectCols[] = $expr . ' AS ' . SqlIdentifierValidator::quote($col->key);
        }

        $joinSql = $this->compileJoins($report->joins, $safePrefix);
        $whereSql = $whereParts !== [] ? ' WHERE ' . implode(self::SQL_AND, $whereParts) : '';
        $groupSql = $report->groupBy !== []
            ? ' GROUP BY ' . implode(', ', array_map([SqlIdentifierValidator::class, 'quoteColumn'], $report->groupBy))
            : '';
        $orderSql = $report->defaultSort !== null
            ? ' ORDER BY ' . SqlIdentifierValidator::quoteColumn($report->defaultSort) . ' ' . $report->defaultOrder
            : '';

        return 'SELECT ' . implode(', ', $selectCols)
            . " FROM {$safeTable} AS {$safeAlias}{$joinSql}{$whereSql}{$groupSql}{$orderSql}"
            . self::SQL_LIMIT . $report->maxRows;
    }

    private function compileColumnSelectExpression(string $rawExpression): string
    {
        $trimmed = trim($rawExpression);
        if (SqlIdentifierValidator::isValidColumnExpression($trimmed)) {
            return str_contains($trimmed, '(') ? $trimmed : SqlIdentifierValidator::quoteColumn($trimmed);
        }
        if (preg_match('/^([a-z]+)\(\s*(\*|(?:\w+\.)?\w+)\s*\)$/i', $trimmed, $m) === 1) {
            $fn = strtoupper($m[1]);
            if (in_array($fn, self::ALLOWED_AGGREGATE_FUNCS, true)) {
                $arg = $m[2] === '*' ? '*' : SqlIdentifierValidator::quoteColumn($m[2]);
                return "{$fn}({$arg})";
            }
        }

        throw new AnalyticalReportException(sprintf('Unsafe or unsupported column expression "%s".', $rawExpression));
    }

    /**
     * @param list<array<string, string>> $joins
     */
    private function compileJoins(array $joins, string $safePrefix): string
    {
        $clauses = [];
        foreach ($joins as $join) {
            $type = strtoupper(trim($join['type'] ?? 'LEFT'));
            if (!in_array($type, ['INNER', 'LEFT', 'RIGHT'], true)) {
                throw new AnalyticalReportException(sprintf('Unsupported JOIN type "%s".', $type));
            }
            $rawTable = str_replace(self::PLACEHOLDER_PREFIX, $safePrefix, trim($join['table'] ?? ''));
            $safeJoinTable = SqlIdentifierValidator::quote($rawTable);
            $safeJoinAlias = SqlIdentifierValidator::quote(trim($join['alias'] ?? ''));
            $on = ReadOnlySqlSelectGuard::assertSafePredicateFragment(
                str_replace(self::PLACEHOLDER_PREFIX, $safePrefix, trim($join['on'] ?? '')),
                'join_on',
            );
            $clauses[] = " {$type} JOIN {$safeJoinTable} AS {$safeJoinAlias} ON {$on}";
        }

        return implode('', $clauses);
    }

    /**
     * @param list<string>                    $whereParts
     * @param array<string, int|float|string> &$bindings
     */
    private function compileTemplateQuery(
        AnalyticalReportDefinition $report,
        string $safePrefix,
        array $whereParts,
        array &$bindings,
    ): string {
        $resolved = str_replace(self::PLACEHOLDER_PREFIX, $safePrefix, (string) $report->sqlTemplate);
        if (str_contains($resolved, '{where}')) {
            $clause = $whereParts !== [] ? 'WHERE ' . implode(self::SQL_AND, $whereParts) : '';
            $resolved = $this->replaceRepeatedWhereToken($resolved, '{where}', $clause, $bindings);
        } elseif (str_contains($resolved, '{and_where}')) {
            $clause = $whereParts !== [] ? 'AND ' . implode(self::SQL_AND, $whereParts) : '';
            $resolved = $this->replaceRepeatedWhereToken($resolved, '{and_where}', $clause, $bindings);
        } elseif ($whereParts !== []) {
            $validatedInner = ReadOnlySqlSelectGuard::assertReadOnlySelect($resolved);
            $outerSelect = implode(
                ', ',
                array_map(
                    static fn(ReportColumnDefinition $c): string => '`_rpt`.' . SqlIdentifierValidator::quote($c->key),
                    $report->columns,
                ),
            );
            $outerWhere = array_map(
                static fn(string $part): string => (string) preg_replace(
                    '/`\w+`\.(`[^`]+`)/',
                    '`_rpt`.$1',
                    $part,
                ),
                $whereParts,
            );

            return "SELECT {$outerSelect} FROM ({$validatedInner}) AS `_rpt` WHERE "
                . implode(self::SQL_AND, $outerWhere) . self::SQL_LIMIT . $report->maxRows;
        }

        $safeSql = ReadOnlySqlSelectGuard::assertReadOnlySelect($resolved);
        if (preg_match('/\bLIMIT\s+\d+/i', $safeSql) !== 1) {
            $safeSql .= self::SQL_LIMIT . $report->maxRows;
        }

        return $safeSql;
    }

    /**
     * Clones named PDO placeholders when `{where}` or `{and_where}` appears in multiple UNION branches.
     *
     * @param array<string, int|float|string> &$bindings
     */
    private function replaceRepeatedWhereToken(
        string $sql,
        string $token,
        string $clause,
        array &$bindings,
    ): string {
        $occ = 0;
        $pattern = '/' . preg_quote($token, '/') . '/';

        return (string) preg_replace_callback(
            $pattern,
            static function () use ($clause, &$occ, &$bindings): string {
                $occ++;
                if ($occ === 1 || $clause === '') {
                    return $clause;
                }

                return (string) preg_replace_callback(
                    '/:rp_(\w+)/',
                    static function (array $m) use ($occ, &$bindings): string {
                        $orig = ':rp_' . $m[1];
                        $clone = $orig . '_u' . $occ;
                        if (array_key_exists($orig, $bindings)) {
                            $bindings[$clone] = $bindings[$orig];
                        }

                        return $clone;
                    },
                    $clause,
                );
            },
            $sql,
        );
    }

    private function isEmptyValue(mixed $val): bool
    {
        return $val === null || $val === '' || $val === [];
    }
}
