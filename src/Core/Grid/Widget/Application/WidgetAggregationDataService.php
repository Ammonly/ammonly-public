<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Application\Service\WidgetAggregationQueryBuilder;
use App\Core\Grid\Widget\Application\Service\WidgetChartPayloadFormatter;
use App\Core\Grid\Widget\Application\Service\WidgetChartUserMetadataResolver;
use App\Core\Grid\Widget\Application\Service\WidgetComplexAggregationCalculator;
use App\Core\Grid\Widget\Application\Service\WidgetDimensionResolver;
use App\Core\Grid\Widget\Application\Service\WidgetUserRelationJoinHelper;
use App\Core\Grid\Widget\Domain\Repository\WidgetAggregationQueryRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetAggregationQueryRepository;
use Exception;
use PDO;

/** Executes dynamic GROUP BY and aggregation queries (COUNT, SUM, AVG) for analytical charts. */
final readonly class WidgetAggregationDataService implements WidgetAggregationDataServiceInterface
{
    private const string SQL_WHERE_PREFIX = 'WHERE ';

    private WidgetAggregationQueryRepositoryInterface $aggregationRepository;
    private WidgetDimensionResolver $dimensionResolver;
    private WidgetChartPayloadFormatter $formatter;
    private WidgetAggregationQueryBuilder $queryBuilder;
    private WidgetComplexAggregationCalculator $complexCalculator;
    private WidgetChartUserMetadataResolver $userMetadataResolver;

    public function __construct(
        PDO|WidgetAggregationQueryRepositoryInterface $pdo,
        private MetadataRepositoryInterface $metadataRepository,
        private UniversalFilterClauseBuilder $filterBuilder = new UniversalFilterClauseBuilder(),
        private ?PermissionGuard $guard = null,
        ?WidgetDimensionResolver $dimensionResolver = null,
        ?WidgetChartPayloadFormatter $formatter = null,
        ?WidgetAggregationQueryBuilder $queryBuilder = null,
        ?WidgetComplexAggregationCalculator $complexCalculator = null,
        ?WidgetChartUserMetadataResolver $userMetadataResolver = null
    ) {
        $this->aggregationRepository = $pdo instanceof WidgetAggregationQueryRepositoryInterface
            ? $pdo
            : new SqlWidgetAggregationQueryRepository($pdo);
        $this->dimensionResolver = $dimensionResolver ?? new WidgetDimensionResolver();
        $this->formatter = $formatter ?? new WidgetChartPayloadFormatter($this->dimensionResolver);
        $this->queryBuilder = $queryBuilder ?? new WidgetAggregationQueryBuilder(
            $pdo instanceof PDO ? $pdo : new PDO('sqlite::memory:'),
            $this->filterBuilder, $this->dimensionResolver, $this->guard
        );
        $this->complexCalculator = $complexCalculator ?? new WidgetComplexAggregationCalculator(
            $this->aggregationRepository, $this->metadataRepository,
            $this->dimensionResolver, $this->formatter, $this->queryBuilder
        );
        $this->userMetadataResolver = $userMetadataResolver
            ?? new WidgetChartUserMetadataResolver($this->aggregationRepository);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{labels: list<string>, datasets: list<array<string, mixed>>}
     */
    public function computeChartData(array $params, PermissionContext $context): array
    {
        $empty = ['labels' => [], 'datasets' => []];
        $moduleName = (string) ($params['source_module'] ?? $params['module'] ?? '');
        if ($moduleName === '' || !$context->isAuthenticated() || $this->guard === null) {
            return $empty;
        }

        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $module = $this->metadataRepository->findModule($moduleName);
            $this->guard->assertReadAccess($module, $context);
            if (
                !$this->guard->canView($context, $module->name, $module->name)
                || !$this->areAggregationFieldsPermitted($module->name, $params, $context)
            ) {
                return $empty;
            }

            $rawFields = $this->metadataRepository->findFields($module->id);
            $fields = array_values(array_filter(
                $rawFields,
                fn(FieldMetadata $f): bool => $this->guard->canField($context, $module->name, $f->fieldKey, 'read')
            ));

            $result = $this->dispatchChartComputation($module, $fields, $params, $context, $rawFields);
        } catch (Exception $e) {
            error_log('[WidgetAggregationDataService] Chart computation failed: ' . $e->getMessage());
            $result = $empty;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function areAggregationFieldsPermitted(
        string $moduleName,
        array $params,
        PermissionContext $context
    ): bool {
        if ($this->guard === null || !$context->isAuthenticated()) {
            return false;
        }

        $requestedKeys = [
            (string) ($params['group_by_field'] ?? 'status'),
            (string) ($params['split_by_field'] ?? ''),
        ];
        $metricType = (string) ($params['metric_type'] ?? 'count');
        $metricField = (string) ($params['metric_field'] ?? '');
        if ($metricType !== 'count' && $metricField !== '') {
            $requestedKeys[] = $metricField;
        }

        foreach ($requestedKeys as $key) {
            if ($key === '' || $key === 'id') {
                continue;
            }
            $checkCol = WidgetUserRelationJoinHelper::isUserRelationDimension($key)
                ? WidgetUserRelationJoinHelper::parseDimensionKey($key)[0]
                : $key;
            if (!$this->guard->canField($context, $moduleName, $checkCol, 'read')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @param array<int, FieldMetadata> $allSecurityFields
     * @return array<string, mixed>
     */
    private function dispatchChartComputation(
        ModuleMetadata $module,
        array $fields,
        array $params,
        PermissionContext $context,
        array $allSecurityFields = [],
    ): array {
        $filtersMode = (string) ($params['filters_mode'] ?? 'single');
        $splitByFieldKey = (string) ($params['split_by_field'] ?? '');
        $hasMultiFilters = $filtersMode === 'multi'
            || ($params['comparison_mode'] ?? '') === 'multi_filter'
            || !empty($params['combine_filters'])
            || !empty($params['multi_filter_combine'])
            || !empty($params['filter_ids']);

        if ($hasMultiFilters) {
            return $this->complexCalculator->computeMultiFilterCombinedData(
                $module,
                $fields,
                $params,
                $context,
                $allSecurityFields
            );
        }

        if ($splitByFieldKey !== '') {
            return $this->complexCalculator->computeTwoDimensionalData(
                $module,
                $fields,
                $params,
                $context,
                $allSecurityFields
            );
        }

        return $this->computeSingleFilterData($module, $fields, $params, $context, $allSecurityFields);
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @param array<int, FieldMetadata> $allSecurityFields
     * @return array<string, mixed>
     */
    private function computeSingleFilterData(
        ModuleMetadata $module,
        array $fields,
        array $params,
        PermissionContext $context,
        array $allSecurityFields = [],
    ): array {
        $rawFilterId = $params['filter_id'] ?? $params['source_filter_id'] ?? null;
        $filterId = $rawFilterId !== null ? (int) $rawFilterId : null;
        $filter = $this->metadataRepository->findFilter($module->id, $filterId);
        if (!$this->isFilterAccessibleToActor($filter, $context)) {
            return ['labels' => [], 'datasets' => []];
        }

        [$whereSql, $queryParams] = $this->queryBuilder->buildWhereClause(
            $module,
            $fields,
            $filter,
            $params,
            $context,
            $allSecurityFields !== [] ? $allSecurityFields : null
        );

        $groupByFieldKey = (string) ($params['group_by_field'] ?? 'status');
        [$groupExpr, $groupByField, $relSpec] = $this->resolveGroupDimension(
            $module, $fields, $groupByFieldKey, $params, $context, $queryParams
        );

        $whereParts = $whereSql !== '' ? [$whereSql] : [];
        $this->queryBuilder->appendDimensionFilter(
            'group_by_values', $groupExpr, $params, $whereParts, $queryParams, 'gbv'
        );

        $finalWhere = !empty($whereParts) ? self::SQL_WHERE_PREFIX . implode(' AND ', $whereParts) : '';
        $metricExpr = $this->queryBuilder->buildMetricExpression(
            $module->tableAlias,
            $fields,
            (string) ($params['metric_type'] ?? 'count'),
            (string) ($params['metric_field'] ?? '')
        );

        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safeAlias = SqlIdentifierValidator::quote($module->tableAlias);
        $joinClause = $relSpec !== null ? (' ' . $relSpec['join_sql'] . ' ') : ' ';
        $orderClause = in_array((string) ($params['date_interval'] ?? ''), ['hour', 'day_of_week', 'day'], true)
            ? 'ORDER BY `grp` ASC'
            : 'ORDER BY `val` DESC';
        $sql = "SELECT COALESCE({$groupExpr}, '" . WidgetDimensionResolver::LABEL_EMPTY . "') AS `grp`, "
            . "{$metricExpr} AS `val` "
            . "FROM {$safeTable} AS {$safeAlias}{$joinClause}"
            . "{$finalWhere} GROUP BY `grp` {$orderClause} LIMIT 50";

        $rows = $this->aggregationRepository->executeAggregationQuery($sql, $queryParams);

        $palette = $this->formatter->resolvePalette((string) ($params['palette'] ?? 'default'));
        $chartType = (string) ($params['chart_type'] ?? 'bar');
        $title = (string) ($params['title'] ?? '');

        $result = $this->formatter->formatChartJsPayload($rows, $chartType, $palette, $title, $groupByField);

        return $this->finalizeSingleFilterPayload(
            $module, $groupByField, $filterId, $params, $relSpec, $context, $result
        );
    }

    /**
     * @param array<string, mixed>      $params
     * @param array<string, mixed>|null $relSpec
     * @param array<string, mixed>      $result
     * @return array<string, mixed>
     */
    private function finalizeSingleFilterPayload(
        ModuleMetadata $module,
        ?FieldMetadata $groupByField,
        ?int $filterId,
        array $params,
        ?array $relSpec,
        PermissionContext $context,
        array $result,
    ): array {
        $groupByFieldKey = (string) ($params['group_by_field'] ?? 'status');
        $interval = (string) ($params['date_interval'] ?? '');
        if ($interval === 'day_of_week') {
            $result['labels'] = array_map(
                fn(string $raw): string => $this->dimensionResolver->resolveDateIntervalLabel($interval, $raw),
                $result['raw_labels']
            );
        } elseif ($relSpec !== null) {
            $result['labels'] = WidgetUserRelationJoinHelper::resolveBatchLabels(
                $this->aggregationRepository,
                (string) $relSpec['tier_prefix'],
                (string) $relSpec['target_attr'],
                $result['raw_labels'],
                $context
            );
        }
        $drilldowns = $this->formatter->buildSingleFilterDrilldowns(
            $module->name,
            $filterId,
            $relSpec !== null ? '' : $groupByFieldKey,
            $result['raw_labels'],
            $this->queryBuilder->extractColumnFilters($params),
            $module->routeUrl !== '' ? $module->routeUrl : null
        );
        if (!empty($result['datasets'])) {
            $result['datasets'][0]['drilldown'] = $drilldowns;
        }
        $labelMode = (string) ($params['label_mode'] ?? 'full');
        $result['label_mode'] = $labelMode;
        $result['full_labels'] = $result['labels'];
        if ($this->isUserReferenceField($groupByField)) {
            $userMeta = $this->userMetadataResolver->resolveUserMetadataForLabels($result['raw_labels'], $context);
            $result['avatars'] = $userMeta['avatars'];
            $result['initials'] = $userMeta['initials'];
            if ($labelMode === 'initials') {
                $result['labels'] = $userMeta['initials'];
            }
        }
        $result['drilldown_meta'] = [
            'module' => $module->name, 'base_filter_id' => $filterId,
            'group_by_field' => $groupByFieldKey, 'split_by_field' => null,
        ];

        return $result;
    }

    private function isUserReferenceField(?FieldMetadata $field): bool
    {
        return $field !== null && (
            $field->fieldKey === 'owner'
            || $field->uitypeName === 'user_reference'
            || str_ends_with((string) $field->relationTable, 'mod_users_records')
        );
    }

    private function isFilterAccessibleToActor(FilterMetadata $filter, PermissionContext $context): bool
    {
        if ($filter->scope !== 'private' || $filter->owner === null) {
            return true;
        }

        return $filter->owner === $context->actorUserId
            || in_array($context->actorUserId, $filter->coOwners, true);
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed> $params
     * @param array<string, mixed> &$queryParams
     * @return array{0: string, 1: FieldMetadata|null, 2: array{join_sql: string, expr: string,
     *     join_params: array<string, mixed>, target_attr: string, tier_prefix: string}|null}
     */
    private function resolveGroupDimension(
        ModuleMetadata $module, array $fields, string $groupByFieldKey,
        array $params, PermissionContext $context, array &$queryParams,
    ): array {
        if (WidgetUserRelationJoinHelper::isUserRelationDimension($groupByFieldKey)) {
            $relSpec = WidgetUserRelationJoinHelper::resolveJoinSpec(
                $this->aggregationRepository, $module, $fields, $groupByFieldKey, $context, $this->guard
            );
            $queryParams += $relSpec['join_params'];

            return [$relSpec['expr'], null, $relSpec];
        }

        [$groupExpr, $groupByField] = $this->queryBuilder->resolveDimensionExpression(
            $module, $fields, $groupByFieldKey, $params, 'date_interval', $context
        );

        return [$groupExpr, $groupByField, null];
    }
}
