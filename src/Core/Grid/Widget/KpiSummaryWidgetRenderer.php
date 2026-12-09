<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilderInterface;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Application\Service\WidgetAggregationQueryBuilder;
use App\Core\Grid\Widget\Application\Service\WidgetDimensionResolver;
use DateTimeImmutable;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * KPI Summary Widget Renderer (`KpiSummaryWidgetRenderer`).
 *
 * Renders high-signal tabular KPI metric cards (`COUNT`, `COUNT DISTINCT`, `SUM`, `AVG`)
 * with period-over-period delta badges, live column-filter parity, and 1:1 DataGrid drill-downs.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class KpiSummaryWidgetRenderer implements WidgetRendererInterface
{
    private WidgetDimensionResolver $dimensionResolver;
    private WidgetAggregationQueryBuilder $queryBuilder;

    public function __construct(
        private PDO $pdo,
        private MetadataRepositoryInterface $metadataRepository,
        private TwigEnvironment $twig,
        private ?PermissionGuard $guard = null,
        ?UniversalFilterClauseBuilderInterface $filterBuilder = null,
        ?string $tablePrefix = null,
    ) {
        $this->dimensionResolver = new WidgetDimensionResolver();
        $effectiveFilterBuilder = $filterBuilder ?? new UniversalFilterClauseBuilder(
            pdo: $this->pdo,
            guard: $this->guard
        );
        $this->queryBuilder = new WidgetAggregationQueryBuilder(
            $this->pdo,
            $effectiveFilterBuilder,
            $this->dimensionResolver,
            $this->guard,
            $tablePrefix
        );
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === 'custom_kpi'
            || str_starts_with($widget->name, 'stats_') && $widget->category === 'kpi'
            || $widget->handlerClass === self::class
            || $widget->handlerClass === 'App\\Core\\Grid\\Widget\\KpiSummaryWidgetRenderer';
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $queryParams = $request->getQueryParams();
        $params = $relation->widgetParams;
        if (isset($queryParams['range']) && is_string($queryParams['range']) && $queryParams['range'] !== '') {
            $params['date_range'] = $queryParams['range'];
        }

        $kpiData = $this->computeKpiData($params, $context);
        $iconClass = (string) ($params['icon'] ?? 'bi bi-speedometer2');

        return $this->twig->render('engine/partials/widget_kpi_tile.twig', [
            'relation'   => $relation,
            'kpi'        => $kpiData,
            'icon_class' => $iconClass,
        ]);
    }

    /**
     * Computes KPI scalar value, formatted text, period-over-period delta, and drill-down URL.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function computeKpiData(array $params, PermissionContext $context): array
    {
        if (!$context->isAuthenticated() || $this->guard === null) {
            throw new PermissionDeniedException('Authentication and permission guard are required for KPI widgets.');
        }

        $moduleName = trim((string) ($params['source_module'] ?? $params['module'] ?? ''));
        if ($moduleName === '') {
            return $this->emptyKpiPayload();
        }

        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $module = $this->metadataRepository->findModule($moduleName);
        $this->guard->assertReadAccess($module, $context);
        if (!$this->guard->canView($context, $module->name, $module->name)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $module->name));
        }

        $rawFields = $this->metadataRepository->findFields($module->id);
        $fields = array_values(array_filter(
            $rawFields,
            fn(FieldMetadata $f): bool => $this->guard->canField($context, $module->name, $f->fieldKey, 'read')
        ));
        $metricType = (string) ($params['metric_type'] ?? 'count');
        $metricField = (string) ($params['metric_field'] ?? '');
        if (
            $metricType !== 'count'
            && $metricField !== ''
            && $metricField !== 'id'
            && !$this->guard->canField($context, $module->name, $metricField, 'read')
        ) {
            return $this->emptyKpiPayload($module->name);
        }

        $filterId = isset($params['filter_id']) ? (int) $params['filter_id'] : null;
        $filter = $this->metadataRepository->findFilter($module->id, $filterId);
        $currentValue = $this->executeScalarMetric($module, $fields, $filter, $params, $context, null, $rawFields);
        $deltaInfo = $this->computePreviousWindowDelta(
            $module, $fields, $filter, $params, $context, $currentValue, $rawFields
        );

        $colFilters = $this->queryBuilder->extractColumnFilters($params);
        $baseRoute = $module->routeUrl !== '' ? $module->routeUrl : ('/' . str_replace('_', '-', $module->name));
        $drilldownUrl = $this->dimensionResolver->buildDrilldownUrl($module->name, $filterId, $colFilters, $baseRoute);

        return [
            'value'           => $currentValue,
            'formatted_value' => $this->formatMetricNumber(
                $currentValue, $metricType, (string) ($params['unit'] ?? '')
            ),
            'delta_pct'       => $deltaInfo['delta_pct'],
            'delta_direction' => $deltaInfo['direction'],
            'delta_tone'      => $deltaInfo['tone'],
            'range_label'     => ChartWidgetRenderer::resolveRangeLabel((string) ($params['date_range'] ?? 'all')),
            'drilldown_url'   => $drilldownUrl,
            'source_module'   => $module->name,
        ];
    }

    /**
     * @param array<int, FieldMetadata>                              $fields
     * @param array<string, mixed>                                   $params
     * @param array{clause: string, bindings: array<string, mixed>}|null $timeOverride
     * @param array<int, FieldMetadata>                              $securityFields
     */
    private function executeScalarMetric(
        ModuleMetadata $module,
        array $fields,
        \App\Core\Engine\Domain\Model\FilterMetadata $filter,
        array $params,
        PermissionContext $context,
        ?array $timeOverride = null,
        array $securityFields = [],
    ): float {
        $baseParams = $params;
        if ($timeOverride !== null) {
            $baseParams['time_range'] = 'all';
            $baseParams['date_range'] = 'all';
        }

        [$whereSql, $queryParams] = $this->queryBuilder->buildWhereClause(
            $module, $fields, $filter, $baseParams, $context, $securityFields !== [] ? $securityFields : null
        );
        if ($timeOverride !== null) {
            $whereSql = $whereSql !== '' ? "({$whereSql}) AND {$timeOverride['clause']}" : $timeOverride['clause'];
            $queryParams += $timeOverride['bindings'];
        }

        $metricExpr = $this->queryBuilder->buildMetricExpression(
            $module->tableAlias,
            $fields,
            (string) ($params['metric_type'] ?? 'count'),
            (string) ($params['metric_field'] ?? '')
        );
        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safeAlias = SqlIdentifierValidator::quote($module->tableAlias);
        $finalWhere = $whereSql !== '' ? "WHERE {$whereSql}" : '';
        $stmt = $this->pdo->prepare("SELECT {$metricExpr} FROM {$safeTable} AS {$safeAlias} {$finalWhere}");
        $stmt->execute($queryParams);

        return (float) $stmt->fetchColumn();
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @param array<int, FieldMetadata> $securityFields
     * @return array{delta_pct: float|null, direction: string, tone: string}
     */
    private function computePreviousWindowDelta(
        ModuleMetadata $module,
        array $fields,
        \App\Core\Engine\Domain\Model\FilterMetadata $filter,
        array $params,
        PermissionContext $context,
        float $currentValue,
        array $securityFields = [],
    ): array {
        $range = (string) ($params['date_range'] ?? $params['time_range'] ?? 'all');
        $days = match ($range) {
            '7d', 'last_7_days'   => 7,
            '14d'                 => 14,
            '30d', 'last_30_days' => 30,
            '90d', 'last_90_days' => 90,
            default               => 0,
        };
        $colFilters = $this->queryBuilder->extractColumnFilters($params);
        if ($days <= 0 || isset($colFilters['created_at']) || ($params['compare_previous'] ?? true) === false) {
            return ['delta_pct' => null, 'direction' => 'flat', 'tone' => 'secondary'];
        }

        $now = new DateTimeImmutable();
        $currStart = $now->modify("-{$days} days")->setTime(0, 0, 0);
        $prevStart = $currStart->modify("-{$days} days");
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $prevClause = "`{$safeAlias}`.`created_at` >= :kpi_prev_start AND `{$safeAlias}`.`created_at` < :kpi_prev_end";
        $prevVal = $this->executeScalarMetric($module, $fields, $filter, $params, $context, [
            'clause'   => $prevClause,
            'bindings' => [
                ':kpi_prev_start' => $prevStart->format('Y-m-d H:i:s'),
                ':kpi_prev_end'   => $currStart->format('Y-m-d H:i:s'),
            ],
        ], $securityFields);

        if ($prevVal <= 0.0) {
            $pct = $currentValue > 0.0 ? 100.0 : 0.0;
        } else {
            $pct = round((($currentValue - $prevVal) / $prevVal) * 100.0, 1);
        }

        return $this->formatDeltaTuple($pct, !empty($params['invert_delta']));
    }

    /** @return array{delta_pct: float, direction: string, tone: string} */
    private function formatDeltaTuple(float $pct, bool $invert): array
    {
        $direction = match (true) {
            $pct > 0.0 => 'up',
            $pct < 0.0 => 'down',
            default    => 'flat',
        };
        $tone = match ($direction) {
            'up'    => $invert ? 'danger' : 'success',
            'down'  => $invert ? 'success' : 'danger',
            default => 'secondary',
        };

        return ['delta_pct' => $pct, 'direction' => $direction, 'tone' => $tone];
    }

    private function formatMetricNumber(float $value, string $metricType, string $unit): string
    {
        $isFractional = $metricType === 'avg' || floor($value) !== $value;
        $formatted = $isFractional
            ? number_format($value, 1, '.', ' ')
            : number_format((int) round($value), 0, '.', ' ');

        return $unit !== '' ? ($formatted . ' ' . $unit) : $formatted;
    }

    /** @return array<string, mixed> */
    private function emptyKpiPayload(string $moduleName = ''): array
    {
        return [
            'value'           => 0.0,
            'formatted_value' => '0',
            'delta_pct'       => null,
            'delta_direction' => 'flat',
            'delta_tone'      => 'secondary',
            'range_label'     => 'All',
            'drilldown_url'   => '',
            'source_module'   => $moduleName,
        ];
    }
}
