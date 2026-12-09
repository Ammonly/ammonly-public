<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilderInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Builds analytical SQL aggregation queries, WHERE filter clauses, metrics, and permission scopes.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final class WidgetAggregationQueryBuilder
{
    private const string SQL_COUNT = 'COUNT(*)';
    private const string SQL_COUNT_DISTINCT = 'COUNT(DISTINCT %s)';
    private const string SQL_SUM = 'COALESCE(SUM(%s), 0)';
    private const string SQL_AVG = 'COALESCE(ROUND(AVG(%s), 2), 0)';
    private const string SQL_MIN = 'COALESCE(MIN(%s), 0)';
    private const string SQL_MAX = 'COALESCE(MAX(%s), 0)';
    private const string SQL_QUALIFIED_COLUMN = '`%s`.`%s`';
    private const string DATE_FORMAT_YMD_HIS = 'Y-m-d H:i:s';
    /** @var list<string> */
    private const array ALLOWED_SYSTEM_DIMENSION_COLUMNS = [
        'id', 'created_at', 'updated_at', 'created_by', 'updated_by',
        'owner', 'special_access', 'status', 'status_code',
    ];

    private readonly WidgetCoOwnerClauseBuilder $coOwnerBuilder;

    public function __construct(
        private readonly PDO $pdo,
        private readonly UniversalFilterClauseBuilderInterface $filterBuilder,
        private readonly WidgetDimensionResolver $dimensionResolver,
        private readonly ?PermissionGuard $guard = null,
        ?string $tablePrefix = null,
        ?WidgetCoOwnerClauseBuilder $coOwnerBuilder = null
    ) {
        $validatedPrefix = $tablePrefix !== null
            ? SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix')
            : null;
        $this->coOwnerBuilder = $coOwnerBuilder ?? new WidgetCoOwnerClauseBuilder($this->pdo, $validatedPrefix);
    }

    /** Clears table existence cache (useful for testing). */
    public static function clearTableCache(): void
    {
        WidgetCoOwnerClauseBuilder::clearTableCache();
    }

    /**
     * Resolves expression and metadata for grouping dimension.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @return array{0: string, 1: FieldMetadata|null}
     */
    public function resolveDimensionExpression(
        ModuleMetadata $module,
        array $fields,
        string $fieldKey,
        array $params,
        string $intervalParam = 'date_interval',
        ?PermissionContext $context = null,
    ): array {
        $alias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $field = $this->dimensionResolver->findFieldByKey($fields, $fieldKey);
        $isAllowedSystem = in_array($fieldKey, self::ALLOWED_SYSTEM_DIMENSION_COLUMNS, true);
        $isDeniedByGuard = $context !== null
            && $this->guard !== null
            && $fieldKey !== 'id'
            && !$this->guard->canField($context, $module->name, $fieldKey, 'read');
        if (
            $isDeniedByGuard
            || ($field === null && !$isAllowedSystem)
            || ($field !== null && \App\Core\Engine\Domain\Policy\SecretUiTypePolicy::isSecretField($field))
        ) {
            throw new InvalidArgumentException(
                sprintf('Unknown or unauthorized widget dimension field "%s".', $fieldKey)
            );
        }

        $rawCol = $field !== null
            ? ($this->dimensionResolver->resolveColumnName($fields, $fieldKey) ?? $field->fieldKey)
            : $fieldKey;
        $strippedCol = str_starts_with($rawCol, $alias . '.')
            ? substr($rawCol, strlen($alias) + 1)
            : $rawCol;

        if ($strippedCol === CoOwnerSnapshotColumn::COLUMN) {
            $aliased = (new CoOwnerSnapshotColumn())->expression($this->pdo, $module, "`{$alias}`");
            $expr = $aliased !== null
                ? (string) preg_replace('/\s+AS\s+`co_owners`$/i', '', $aliased)
                : 'NULL';

            return [$expr, $field];
        }

        if ($field !== null && $this->dimensionResolver->isDateField($field)) {
            $safeCol = SqlIdentifierValidator::assertIdentifier($strippedCol);
            $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            $interval = (string) ($params[$intervalParam] ?? 'month');
            $expr = $this->dimensionResolver->buildDateGroupExpression($driver, $alias, $safeCol, $interval);
        } elseif (SqlIdentifierValidator::isValid($strippedCol)) {
            $expr = sprintf(self::SQL_QUALIFIED_COLUMN, $alias, $strippedCol);
        } else {
            $expr = SqlIdentifierValidator::assertValidColumnExpression($rawCol);
        }

        return [$expr, $field];
    }

    /**
     * Builds IN (...) clause for selected dimension values.
     *
     * @param array<int, mixed>     $values
     * @param array<string, string> $queryParams
     */
    public function buildDimensionInClause(
        string $expr,
        array $values,
        array &$queryParams,
        string $prefix
    ): ?string {
        if (empty($values)) {
            return null;
        }

        $phList = [];
        foreach ($values as $idx => $val) {
            $p = ':' . $prefix . '_' . $idx;
            $phList[] = $p;
            $queryParams[$p] = (string) $val;
        }

        return "{$expr} IN (" . implode(', ', $phList) . ')';
    }

    /**
     * Appends dimension filter to WHERE conditions.
     *
     * @param array<string, mixed>  $params
     * @param list<string>          &$whereParts
     * @param array<string, string> &$queryParams
     */
    public function appendDimensionFilter(
        string $paramKey,
        string $expr,
        array $params,
        array &$whereParts,
        array &$queryParams,
        string $prefix
    ): void {
        $values = $params[$paramKey]
            ?? ($paramKey === 'group_by_values' ? ($params['selected_picklist_values'] ?? []) : []);
        if (is_array($values) && !empty($values)) {
            $clause = $this->buildDimensionInClause($expr, $values, $queryParams, $prefix);
            if ($clause !== null) {
                $whereParts[] = $clause;
            }
        }
    }

    /**
     * Builds WHERE clause combining filter rules, user scopes, and time ranges.
     *
     * @param array<int, FieldMetadata>      $fields
     * @param array<string, mixed>           $params
     * @param array<int, FieldMetadata>|null $securityFields
     * @return array{0: string, 1: array<string, mixed>}
     * @throws PermissionDeniedException
     */
    public function buildWhereClause(
        ModuleMetadata $module,
        array $fields,
        FilterMetadata $filter,
        array $params,
        PermissionContext $context,
        ?array $securityFields = null,
    ): array {
        if (!$context->isAuthenticated() || $this->guard === null) {
            throw new PermissionDeniedException(
                'Authentication and permission guard are required for aggregation queries.'
            );
        }

        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $columnFilters = $this->extractColumnFilters($params);
        $gridRequest = new GridRequest(1, 100, filters: $columnFilters);
        $applyOwner = $this->guard->shouldApplyOwnerScope($module, $context);
        $effectiveBuilder = ($securityFields !== null && $this->filterBuilder instanceof UniversalFilterClauseBuilder)
            ? $this->filterBuilder->withSecurityFields($securityFields)
            : $this->filterBuilder;

        [$whereSql, $queryParams] = $effectiveBuilder->buildWhere(
            $module,
            $fields,
            $filter,
            $gridRequest,
            $context,
            $applyOwner
        );

        $whereSql = (string) preg_replace('/^WHERE\s+/i', '', trim($whereSql));

        $extraWhere = [];
        $userScope = (string) ($params['user_scope'] ?? 'all');
        if ($userScope === 'owner_only') {
            $extraWhere[] = sprintf('`%s`.`owner` = :curr_actor_user', $safeAlias);
            $queryParams[':curr_actor_user'] = $context->actorUserId;
        } elseif ($userScope === 'owner_and_co_owners' || $userScope === 'current_user') {
            $this->appendCoOwnerCondition($module, $context, $extraWhere, $queryParams);
        }

        if (!isset($columnFilters['created_at'])) {
            $timeRange = (string) ($params['time_range'] ?? $params['date_range'] ?? 'all');
            $this->appendTimeRangeCondition($timeRange, $extraWhere, $queryParams, $safeAlias);
        }

        if (!empty($extraWhere)) {
            $extraSql = implode(' AND ', $extraWhere);
            $whereSql = $whereSql !== '' ? "({$whereSql}) AND {$extraSql}" : $extraSql;
        }

        return [$whereSql, $queryParams];
    }

    /**
     * Normalizes `column_filters` from widget parameters (`array<string, scalar>` or JSON string).
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    public function extractColumnFilters(array $params): array
    {
        $raw = $params['column_filters'] ?? [];
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $filters = [];
        foreach ($raw as $key => $val) {
            if (!is_string($key) || (!is_string($val) && !is_numeric($val))) {
                continue;
            }
            $cleanKey = trim($key);
            $cleanVal = trim((string) $val);
            if ($cleanKey !== '' && $cleanVal !== '' && preg_match('/^\w+$/', $cleanKey) === 1) {
                $filters[$cleanKey] = $cleanVal;
            }
        }

        return $filters;
    }

    /**
     * Appends SQL condition matching primary owner or assigned co-owners and structure.
     *
     * @param list<string>         &$extraWhere
     * @param array<string, mixed> &$queryParams
     */
    public function appendCoOwnerCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$extraWhere,
        array &$queryParams
    ): void {
        $this->coOwnerBuilder->appendCoOwnerCondition($module, $context, $extraWhere, $queryParams);
    }

    /**
     * Appends SQL time range condition using parameter bindings.
     *
     * @param list<string>         &$extraWhere
     * @param array<string, mixed> &$queryParams
     */
    public function appendTimeRangeCondition(
        string $timeRange,
        array &$extraWhere,
        array &$queryParams,
        string $tableAlias = 't'
    ): void {
        $safeAlias = SqlIdentifierValidator::assertIdentifier($tableAlias);
        $now = new DateTimeImmutable();
        $quarterMonth = (int) (floor(((int) $now->format('n') - 1) / 3) * 3) + 1;

        $startDate = match ($timeRange) {
            'today'                 => $now->setTime(0, 0, 0),
            'this_week'             => $now->modify('monday this week')->setTime(0, 0, 0),
            'this_month'            => $now->modify('first day of this month')->setTime(0, 0, 0),
            'this_quarter'          => $now->setDate((int) $now->format('Y'), $quarterMonth, 1)->setTime(0, 0, 0),
            'this_year', '365d'     => $now->modify('-365 days')->setTime(0, 0, 0),
            '7d', 'last_7_days'     => $now->modify('-7 days')->setTime(0, 0, 0),
            '14d'                   => $now->modify('-14 days')->setTime(0, 0, 0),
            '30d', 'last_30_days'   => $now->modify('-30 days')->setTime(0, 0, 0),
            '60d'                   => $now->modify('-60 days')->setTime(0, 0, 0),
            '90d', 'last_90_days'   => $now->modify('-90 days')->setTime(0, 0, 0),
            '180d'                  => $now->modify('-180 days')->setTime(0, 0, 0),
            default                 => null,
        };
        if ($timeRange === 'this_year') {
            $startDate = $now->setDate((int) $now->format('Y'), 1, 1)->setTime(0, 0, 0);
        }

        if ($startDate !== null) {
            $extraWhere[] = "`{$safeAlias}`.`created_at` >= :tr_start";
            $queryParams[':tr_start'] = $startDate->format(self::DATE_FORMAT_YMD_HIS);
        }
    }

    /**
     * Builds metric SQL aggregation expression (COUNT, SUM, AVG, MIN, MAX).
     *
     * @param string                    $tableAlias
     * @param array<int, FieldMetadata> $fields
     * @param string                    $metricType
     * @param string                    $metricFieldKey
     * @return string
     */
    public function buildMetricExpression(
        string $tableAlias,
        array $fields,
        string $metricType,
        string $metricFieldKey
    ): string {
        $col = $this->dimensionResolver->resolveColumnName($fields, $metricFieldKey);
        if ($col === null && $metricFieldKey === 'id') {
            $col = 'id';
        }
        if ($col === null || $metricType === 'count') {
            return self::SQL_COUNT;
        }

        $safeAlias = SqlIdentifierValidator::assertIdentifier($tableAlias);
        $strippedCol = str_starts_with($col, $safeAlias . '.') ? substr($col, strlen($safeAlias) + 1) : $col;
        if ($strippedCol === CoOwnerSnapshotColumn::COLUMN) {
            return self::SQL_COUNT;
        }
        $safeCol = SqlIdentifierValidator::assertIdentifier($strippedCol);
        $qualifiedCol = "`{$safeAlias}`.`{$safeCol}`";

        return match ($metricType) {
            'count_distinct' => sprintf(self::SQL_COUNT_DISTINCT, $qualifiedCol),
            'sum'            => sprintf(self::SQL_SUM, $qualifiedCol),
            'avg'            => sprintf(self::SQL_AVG, $qualifiedCol),
            'min'            => sprintf(self::SQL_MIN, $qualifiedCol),
            'max'            => sprintf(self::SQL_MAX, $qualifiedCol),
            default          => self::SQL_COUNT,
        };
    }
}
