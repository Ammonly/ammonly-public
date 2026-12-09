<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Application\Service\SavedFilterWidgetResolver;
use App\Core\Grid\Widget\Application\Service\WidgetAggregationQueryBuilder;
use App\Core\Grid\Widget\Application\Service\WidgetChartPayloadFormatter;
use App\Core\Grid\Widget\Application\Service\WidgetDimensionResolver;
use App\Core\Grid\Widget\Domain\Model\ResolvedSavedFilterTarget;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlSavedFilterWidgetRepository;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Computes aggregated chart datasets (`COUNT`, `SUM`, `AVG`) from saved filters in `<prefix>core_filter_records`
 * for `FilterChartWidget`, enforcing strict `SqlIdentifierValidator` whitelisting and ACL rules.
 *
 * @package App\Core\Grid\Widget\Application
 */
final readonly class FilterChartDataService
{
    /** @var list<string> */
    public const array ALLOWED_CHART_TYPES = [
        'bar', 'horizontal_bar', 'stacked_bar', 'pie', 'doughnut', 'funnel', 'line', 'area',
    ];

    /** @var list<string> */
    private const array ALLOWED_METRICS = ['count', 'count_distinct', 'sum', 'avg', 'min', 'max'];

    /** @var list<string> */
    private const array ALLOWED_INTERVALS = ['hour', 'day_of_week', 'day', 'week', 'month', 'quarter', 'year'];

    private SavedFilterWidgetResolver $filterResolver;
    private WidgetDimensionResolver $dimensionResolver;
    private WidgetChartPayloadFormatter $formatter;
    private WidgetAggregationQueryBuilder $queryBuilder;
    private SqlSavedFilterWidgetRepository $widgetRepository;

    public function __construct(
        PDO $pdo,
        private MetadataRepositoryInterface $metadataRepository,
        private ?PermissionGuard $guard = null,
        ?string $tablePrefix = null,
        ?SavedFilterWidgetResolver $filterResolver = null,
        ?WidgetDimensionResolver $dimensionResolver = null,
        ?WidgetChartPayloadFormatter $formatter = null,
        ?WidgetAggregationQueryBuilder $queryBuilder = null,
        ?SqlSavedFilterWidgetRepository $widgetRepository = null,
    ) {
        $this->widgetRepository = $widgetRepository ?? new SqlSavedFilterWidgetRepository($pdo);
        $this->filterResolver = $filterResolver ?? new SavedFilterWidgetResolver(
            $pdo,
            $this->metadataRepository,
            $this->guard,
            $tablePrefix,
            null,
            $this->widgetRepository,
        );
        $this->dimensionResolver = $dimensionResolver ?? new WidgetDimensionResolver();
        $this->formatter = $formatter ?? new WidgetChartPayloadFormatter($this->dimensionResolver);
        $this->queryBuilder = $queryBuilder ?? new WidgetAggregationQueryBuilder(
            $pdo,
            new UniversalFilterClauseBuilder(pdo: $pdo, guard: $this->guard),
            $this->dimensionResolver,
            $this->guard,
            $tablePrefix,
        );
    }

    public static function normalizeChartType(string $rawType): string
    {
        $clean = strtolower(trim($rawType));

        return in_array($clean, self::ALLOWED_CHART_TYPES, true) ? $clean : 'bar';
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function computeSavedFilterChartData(array $params, PermissionContext $context): array
    {
        [$groupFieldKey, $explicitInterval, $metricType, $metricFieldKey] = $this->validateChartParameters($params);

        try {
            $target = $this->filterResolver->resolve($params, $context);
            if ($target === null || $this->guard === null) {
                return $this->emptyPayload();
            }

            return $this->executeAggregation(
                $target,
                $groupFieldKey,
                $explicitInterval,
                $metricType,
                $metricFieldKey,
                $params,
                $context,
            );
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Exception $e) {
            error_log('[FilterChartDataService] Chart aggregation failed: ' . $e->getMessage());
            return $this->emptyPayload();
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: string, 1: string|null, 2: string, 3: string}
     */
    private function validateChartParameters(array $params): array
    {
        if (isset($params['table_prefix']) && is_string($params['table_prefix']) && $params['table_prefix'] !== '') {
            SqlIdentifierValidator::assertIdentifier($params['table_prefix'], 'table_prefix');
        }

        $rawGroup = trim((string) ($params['group_by_field'] ?? $params['group_by'] ?? 'status'));
        $explicitInterval = isset($params['date_interval']) && is_string($params['date_interval'])
            ? trim($params['date_interval'])
            : null;
        if (str_contains($rawGroup, ':')) {
            [$rawGroup, $suffixInterval] = explode(':', $rawGroup, 2);
            $explicitInterval = $explicitInterval ?? trim($suffixInterval);
        }

        $groupFieldKey = SqlIdentifierValidator::assertIdentifier($rawGroup, 'group_by_field');
        $validatedInterval = ($explicitInterval !== null && $explicitInterval !== '')
            ? SqlIdentifierValidator::assertWhitelisted(strtolower($explicitInterval), self::ALLOWED_INTERVALS)
            : null;

        $metricType = strtolower(trim((string) ($params['metric_type'] ?? $params['aggregation'] ?? 'count')));
        if (!in_array($metricType, self::ALLOWED_METRICS, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported chart aggregation metric "%s".', $metricType));
        }

        $metricFieldKey = trim((string) ($params['metric_field'] ?? $params['value_field'] ?? ''));
        if ($metricType !== 'count' && $metricFieldKey === '') {
            throw new InvalidArgumentException(
                sprintf('Metric field is required for "%s" chart aggregation.', strtoupper($metricType))
            );
        }
        if ($metricFieldKey !== '') {
            SqlIdentifierValidator::assertIdentifier($metricFieldKey, 'metric_field');
        }

        return [$groupFieldKey, $validatedInterval, $metricType, $metricFieldKey];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function executeAggregation(
        ResolvedSavedFilterTarget $target,
        string $groupFieldKey,
        ?string $explicitInterval,
        string $metricType,
        string $metricFieldKey,
        array $params,
        PermissionContext $context,
    ): array {
        $module = $target->module;
        $fields = $target->readableFields;
        if (
            $this->guard !== null
            && $groupFieldKey !== 'id'
            && !$this->guard->canField($context, $module->name, $groupFieldKey, 'read')
        ) {
            return $this->emptyPayload();
        }
        $this->assertReadableMetricField($module, $fields, $metricType, $metricFieldKey, $context);

        $effectiveParams = $explicitInterval !== null ? [...$params, 'date_interval' => $explicitInterval] : $params;
        [$groupExpr, $groupField] = $this->resolveGroupExpression(
            $module,
            $fields,
            $groupFieldKey,
            $effectiveParams,
            $context
        );
        $securityFields = $target->allFields !== []
            ? $target->allFields
            : $this->metadataRepository->findFields($module->id);

        [$whereSql, $queryParams] = $this->queryBuilder->buildWhereClause(
            $module,
            $fields,
            $target->filter,
            $effectiveParams,
            $context,
            $securityFields,
        );

        $metricExpr = $metricType === 'count'
            ? 'COUNT(*)'
            : $this->queryBuilder->buildMetricExpression($module->tableAlias, $fields, $metricType, $metricFieldKey);
        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safeAlias = SqlIdentifierValidator::quote($module->tableAlias);
        $finalWhere = $whereSql !== '' ? 'WHERE ' . $whereSql . ' ' : '';

        $isDateInterval = ($groupField !== null && $this->dimensionResolver->isDateField($groupField))
            || $explicitInterval !== null;
        $activeInterval = (string) ($effectiveParams['date_interval'] ?? ($isDateInterval ? 'month' : ''));
        $orderSql = ($isDateInterval && in_array($activeInterval, self::ALLOWED_INTERVALS, true))
            ? 'ORDER BY `grp` ASC'
            : 'ORDER BY `val` DESC, `grp` ASC';

        $limit = max(1, min(100, (int) ($params['limit'] ?? 50)));
        $castType = $this->widgetRepository->getDriverName() === 'sqlite' ? 'TEXT' : 'CHAR';
        $sql = "SELECT COALESCE(CAST({$groupExpr} AS {$castType}), '" . WidgetDimensionResolver::LABEL_EMPTY
            . "') AS `grp`, {$metricExpr} AS `val` FROM {$safeTable} AS {$safeAlias} {$finalWhere}"
            . "GROUP BY `grp` {$orderSql} LIMIT {$limit}";

        $rows = $this->widgetRepository->fetchAggregationRows($sql, $queryParams);

        return $this->formatPayload($target, $rows, $groupField, $groupFieldKey, $activeInterval, $params);
    }

    /**
     * @param list<FieldMetadata>  $fields
     * @param array<string, mixed> $params
     * @return array{0: string, 1: FieldMetadata|null}
     */
    private function resolveGroupExpression(
        ModuleMetadata $module,
        array $fields,
        string $groupFieldKey,
        array $params,
        ?PermissionContext $context = null,
    ): array {
        [$expr, $field] = $this->queryBuilder->resolveDimensionExpression(
            $module,
            $fields,
            $groupFieldKey,
            $params,
            'date_interval',
            $context
        );
        $explicitInterval = (string) ($params['date_interval'] ?? '');
        if ($explicitInterval !== '' && ($field === null || !$this->dimensionResolver->isDateField($field))) {
            $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
            $colName = $field !== null
                ? ($this->dimensionResolver->resolveColumnName($fields, $groupFieldKey) ?? $field->fieldKey)
                : $groupFieldKey;
            $stripped = str_starts_with($colName, $safeAlias . '.')
                ? substr($colName, strlen($safeAlias) + 1)
                : $colName;
            $safeCol = SqlIdentifierValidator::assertIdentifier($stripped, 'group_by_column');
            $expr = $this->dimensionResolver->buildDateGroupExpression(
                $this->widgetRepository->getDriverName(),
                $safeAlias,
                $safeCol,
                $explicitInterval,
            );
        }

        return [$expr, $field];
    }

    /**
     * @param list<FieldMetadata> $fields
     */
    private function assertReadableMetricField(
        ModuleMetadata $module,
        array $fields,
        string $metricType,
        string $metricFieldKey,
        PermissionContext $context,
    ): void {
        if ($metricType === 'count' || $metricFieldKey === 'id') {
            return;
        }
        $field = $this->dimensionResolver->findFieldByKey($fields, $metricFieldKey);
        if (
            $field === null
            || ($this->guard !== null && !$this->guard->canField($context, $module->name, $field->fieldKey, 'read'))
        ) {
            throw new InvalidArgumentException(
                sprintf('Unknown or unauthorized metric field "%s" for module "%s".', $metricFieldKey, $module->name)
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>       $params
     * @return array<string, mixed>
     */
    private function formatPayload(
        ResolvedSavedFilterTarget $target,
        array $rows,
        ?FieldMetadata $groupField,
        string $groupFieldKey,
        string $activeInterval,
        array $params,
    ): array {
        $chartType = self::normalizeChartType((string) ($params['chart_type'] ?? 'bar'));
        $palette = $this->formatter->resolvePalette((string) ($params['palette'] ?? 'default'));
        $title = (string) ($params['title'] ?? $target->filter->label);
        $payload = $this->formatter->formatChartJsPayload($rows, $chartType, $palette, $title, $groupField);

        if ($activeInterval === 'day_of_week') {
            $payload['labels'] = array_map(
                fn(string $raw): string => $this->dimensionResolver->resolveDateIntervalLabel($activeInterval, $raw),
                $payload['raw_labels'],
            );
        } elseif ($this->isOwnerOrUserField($groupField, $groupFieldKey)) {
            $payload['labels'] = $this->widgetRepository->resolveUserDisplayLabels(
                $target->tablePrefix,
                $payload['raw_labels'],
            );
        }

        $filterId = $target->filter->id > 0 ? $target->filter->id : null;
        $routeUrl = $target->module->routeUrl !== '' ? $target->module->routeUrl : null;
        $drilldowns = $this->formatter->buildSingleFilterDrilldowns(
            $target->module->name,
            $filterId,
            $activeInterval !== '' ? '' : $groupFieldKey,
            $payload['raw_labels'],
            $this->queryBuilder->extractColumnFilters($params),
            $routeUrl,
        );
        if ($payload['datasets'] !== []) {
            $payload['datasets'][0]['drilldown'] = $drilldowns;
        }

        $payload['chart_type'] = $chartType;
        $payload['full_labels'] = $payload['labels'];
        $payload['drilldown_meta'] = [
            'module'         => $target->module->name,
            'base_filter_id' => $filterId,
            'group_by_field' => $groupFieldKey,
            'split_by_field' => null,
        ];

        return $payload;
    }

    private function isOwnerOrUserField(?FieldMetadata $field, string $fieldKey): bool
    {
        return in_array($fieldKey, ['owner', 'created_by', 'updated_by'], true)
            || ($field !== null && (
                $field->uitypeName === 'user_reference'
                || str_ends_with((string) $field->relationTable, 'mod_users_records')
            ));
    }

    /**
     * @return array{labels: list<string>, raw_labels: list<string>, datasets: list<array<string, mixed>>}
     */
    private function emptyPayload(): array
    {
        return ['labels' => [], 'raw_labels' => [], 'datasets' => []];
    }
}
