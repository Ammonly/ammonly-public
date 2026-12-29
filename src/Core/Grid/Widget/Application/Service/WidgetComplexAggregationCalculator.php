<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Domain\Repository\WidgetAggregationQueryRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetAggregationQueryRepository;
use PDO;

/**
 * Calculator handling complex widget aggregations: 2D split dimensions and multi-filter combinations.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetComplexAggregationCalculator
{
    private const string SQL_WHERE_PREFIX = 'WHERE ';
    public const int MAX_FILTER_SERIES_CEILING = 50;

    private WidgetAggregationQueryRepositoryInterface $repository;

    public function __construct(
        PDO|WidgetAggregationQueryRepositoryInterface $pdo,
        private MetadataRepositoryInterface $metadataRepository,
        private WidgetDimensionResolver $dimensionResolver,
        private WidgetChartPayloadFormatter $formatter,
        private WidgetAggregationQueryBuilder $queryBuilder
    ) {
        $this->repository = $pdo instanceof WidgetAggregationQueryRepositoryInterface
            ? $pdo
            : new SqlWidgetAggregationQueryRepository($pdo);
    }

    /**
     * Computes 2D chart data (single filter + GROUP BY primary + SPLIT BY secondary).
     *
     * @param ModuleMetadata            $module
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @param PermissionContext         $context
     * @return array<string, mixed>
     */
    public function computeTwoDimensionalData(
        ModuleMetadata $module,
        array $fields,
        array $params,
        PermissionContext $context,
        array $allSecurityFields = [],
    ): array {
        $filterId = isset($params['filter_id']) ? (int) $params['filter_id'] : null;
        try {
            $filter = $this->metadataRepository->findFilter($module->id, $filterId);
        } catch (\Exception) {
            return ['labels' => [], 'datasets' => []];
        }
        if (!$this->isFilterAccessibleToActor($filter, $context)) {
            return ['labels' => [], 'datasets' => []];
        }

        $secFields = $allSecurityFields !== [] ? $allSecurityFields : $fields;
        [$whereSql, $queryParams] = $this->queryBuilder->buildWhereClause(
            $module,
            $fields,
            $filter,
            $params,
            $context,
            $secFields
        );

        $groupByFieldKey = (string) ($params['group_by_field'] ?? 'status');
        $splitByFieldKey = (string) ($params['split_by_field'] ?? '');

        [$groupExpr, $groupByField] = $this->queryBuilder->resolveDimensionExpression(
            $module,
            $fields,
            $groupByFieldKey,
            $params,
            'date_interval',
            $context
        );
        [$splitExpr, $splitByField] = $this->queryBuilder->resolveDimensionExpression(
            $module,
            $fields,
            $splitByFieldKey,
            $params,
            'split_date_interval',
            $context
        );

        $whereParts = $whereSql !== '' ? [$whereSql] : [];
        $this->queryBuilder->appendDimensionFilter(
            'group_by_values',
            $groupExpr,
            $params,
            $whereParts,
            $queryParams,
            'gbv'
        );
        $this->queryBuilder->appendDimensionFilter(
            'split_by_values',
            $splitExpr,
            $params,
            $whereParts,
            $queryParams,
            'sbv'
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
        $sql = "SELECT COALESCE({$groupExpr}, '" . WidgetDimensionResolver::LABEL_EMPTY . "') AS `grp`, "
            . "COALESCE({$splitExpr}, '" . WidgetDimensionResolver::LABEL_EMPTY . "') AS `split`, "
            . "{$metricExpr} AS `val` "
            . "FROM {$safeTable} AS {$safeAlias} "
            . "{$finalWhere} GROUP BY `grp`, `split` ORDER BY `grp` ASC LIMIT 500";

        $rows = $this->repository->executeAggregationQuery($sql, $queryParams);

        [$distinctPrimary, $distinctSecondary, $matrix] = $this->formatter->buildTwoDimensionalMatrix($rows);
        $palette = $this->formatter->resolvePalette((string) ($params['palette'] ?? 'default'));
        $chartType = (string) ($params['chart_type'] ?? 'bar');

        $displayLabels = [];
        foreach ($distinctPrimary as $raw) {
            $displayLabels[] = $this->dimensionResolver->resolveDisplayLabel($groupByField, $raw);
        }

        $datasets = $this->formatter->buildTwoDimensionalDatasets(
            $distinctPrimary,
            $distinctSecondary,
            $matrix,
            $palette,
            $chartType,
            $splitByField,
            [
                'moduleName' => $module->name,
                'filterId'   => $filterId,
                'groupCol'   => $groupByFieldKey,
                'splitCol'   => $splitByFieldKey,
            ]
        );

        return [
            'labels'         => $displayLabels,
            'raw_labels'     => $distinctPrimary,
            'datasets'       => $datasets,
            'split_layout'   => str_starts_with($chartType, 'stacked') ? 'stacked' : 'grouped',
            'drilldown_meta' => [
                'module'         => $module->name,
                'base_filter_id' => $filterId,
                'group_by_field' => $groupByFieldKey,
                'split_by_field' => $splitByFieldKey,
            ],
        ];
    }

    /**
     * Computes multi-filter combined comparison dataset.
     *
     * @param ModuleMetadata            $module
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @param PermissionContext         $context
     * @return array<string, mixed>
     */
    public function computeMultiFilterCombinedData(
        ModuleMetadata $module,
        array $fields,
        array $params,
        PermissionContext $context,
        array $allSecurityFields = [],
    ): array {
        $rawFilterIds = (array) (
            $params['filter_ids'] ?? $params['combine_filters'] ?? $params['multi_filter_combine'] ?? []
        );
        $maxSeries = $this->repository->resolveMaxFilterSeries(
            $module->tableName,
            self::MAX_FILTER_SERIES_CEILING
        );
        $filterIds = array_slice(
            array_values(array_unique(array_filter(
                array_map(static fn(mixed $v): int => is_numeric($v) ? (int) $v : 0, $rawFilterIds),
                static fn(int $id): bool => $id > 0
            ))),
            0,
            $maxSeries
        );
        if ($filterIds === []) {
            return ['labels' => [], 'datasets' => []];
        }

        $groupByFieldKey = (string) ($params['group_by_field'] ?? 'status');
        [$groupExpr, $groupByField] = $this->queryBuilder->resolveDimensionExpression(
            $module,
            $fields,
            $groupByFieldKey,
            $params,
            'date_interval',
            $context
        );
        $metricExpr = $this->queryBuilder->buildMetricExpression(
            $module->tableAlias,
            $fields,
            (string) ($params['metric_type'] ?? 'count'),
            (string) ($params['metric_field'] ?? '')
        );

        $palette = $this->formatter->resolvePalette((string) ($params['palette'] ?? 'default'));
        $rawDatasets = [];
        $allLabels = [];
        $colorIdx = 0;

        $secParams = $params + ['_security_fields' => $allSecurityFields !== [] ? $allSecurityFields : $fields];
        foreach ($filterIds as $fId) {
            $res = $this->fetchFilterAggregatedRows(
                $module,
                $fields,
                (int) $fId,
                $secParams,
                $context,
                $groupExpr,
                $metricExpr
            );
            if ($res === null) {
                continue;
            }

            [$filter, $dataMap] = $res;
            foreach (array_keys($dataMap) as $grp) {
                if (!in_array($grp, $allLabels, true)) {
                    $allLabels[] = $grp;
                }
            }

            $color = $palette[$colorIdx % count($palette)];
            $rawDatasets[] = [
                'label'           => $filter->label !== '' ? $filter->label : $filter->name,
                'filter_id'       => (int) $fId,
                'dataMap'         => $dataMap,
                'backgroundColor' => $color,
                'borderColor'     => $color,
            ];
            $colorIdx++;
        }

        $allDisplayLabels = [];
        foreach ($allLabels as $lbl) {
            $allDisplayLabels[] = $this->dimensionResolver->resolveDisplayLabel($groupByField, $lbl);
        }

        return $this->formatter->alignMultiFilterDatasets(
            $allLabels,
            $allDisplayLabels,
            $rawDatasets,
            $module->name,
            $groupByFieldKey
        );
    }

    /**
     * Executes single filter aggregation query.
     *
     * @param ModuleMetadata $module
     * @param array<int, FieldMetadata> $fields
     * @param int $filterId
     * @param array<string, mixed> $params
     * @param PermissionContext $context
     * @param string $groupExpr
     * @param string $metricExpr
     * @return array{0: FilterMetadata, 1: array<string, float>}|null
     */
    private function fetchFilterAggregatedRows(
        ModuleMetadata $module,
        array $fields,
        int $filterId,
        array $params,
        PermissionContext $context,
        string $groupExpr,
        string $metricExpr
    ): ?array {
        try {
            $filter = $this->metadataRepository->findFilter($module->id, $filterId);
        } catch (\Exception $e) {
            error_log('[WidgetComplexAggregationCalculator] findFilter failed: ' . $e->getMessage());
            return null;
        }
        if (!$this->isFilterAccessibleToActor($filter, $context)) {
            return null;
        }

        $secFields = is_array($params['_security_fields'] ?? null) && $params['_security_fields'] !== []
            ? $params['_security_fields']
            : $fields;
        [$whereSql, $queryParams] = $this->queryBuilder->buildWhereClause(
            $module,
            $fields,
            $filter,
            $params,
            $context,
            $secFields
        );

        $whereParts = $whereSql !== '' ? [$whereSql] : [];
        $this->queryBuilder->appendDimensionFilter(
            'group_by_values',
            $groupExpr,
            $params,
            $whereParts,
            $queryParams,
            'gbv_' . $filterId
        );

        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safeAlias = SqlIdentifierValidator::quote($module->tableAlias);
        $finalWhere = !empty($whereParts) ? self::SQL_WHERE_PREFIX . implode(' AND ', $whereParts) : '';
        $sql = "SELECT COALESCE({$groupExpr}, '" . WidgetDimensionResolver::LABEL_EMPTY . "') AS `grp`, "
            . "{$metricExpr} AS `val` "
            . "FROM {$safeTable} AS {$safeAlias} "
            . "{$finalWhere} GROUP BY `grp` ORDER BY `val` DESC LIMIT 50";

        $rows = $this->repository->executeAggregationQuery($sql, $queryParams);

        $dataMap = [];
        foreach ($rows as $r) {
            $dataMap[(string) $r['grp']] = (float) $r['val'];
        }

        return [$filter, $dataMap];
    }

    private function isFilterAccessibleToActor(FilterMetadata $filter, PermissionContext $context): bool
    {
        if ($filter->scope !== 'private' || $filter->owner === null) {
            return true;
        }

        return $filter->owner === $context->actorUserId
            || in_array($context->actorUserId, $filter->coOwners, true);
    }
}
