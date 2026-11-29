<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Grid\Widget\Application\FilterChartDataService;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Filter Chart Dashboard Widget (`FilterChartWidget`).
 *
 * Renders interactive Apache ECharts visualizations (`bar`, `pie`, `funnel`, `line`, `doughnut`, `area`)
 * aggregating (`COUNT`, `SUM`, `AVG`) records from any saved filter (`<prefix>core_filter_records`)
 * grouped by a chosen field (status, owner, month, etc.) with strict `SqlIdentifierValidator` checks.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class FilterChartWidget implements DeclarativeWidgetInterface
{
    public const string WIDGET_NAME = 'filter_chart';
    private const string TEMPLATE_PATH = 'engine/partials/widget_chart_tile.twig';

    private const array ICONS = [
        'bar'            => 'bi bi-bar-chart-line-fill',
        'horizontal_bar' => 'bi bi-bar-chart-steps',
        'stacked_bar'    => 'bi bi-stack',
        'line'           => 'bi bi-graph-up',
        'area'           => 'bi bi-activity',
        'pie'            => 'bi bi-pie-chart-fill',
        'doughnut'       => 'bi bi-circle-square',
        'funnel'         => 'bi bi-funnel-fill',
    ];

    public function __construct(
        private FilterChartDataService $chartDataService,
        private TwigEnvironment $twig,
    ) {
    }

    /** {@inheritdoc} */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'             => self::WIDGET_NAME,
            'label'            => 'Saved Filter Chart',
            'category'         => 'chart',
            'handler_class'    => self::class,
            'default_w'        => 6,
            'default_h'        => 5,
            'min_w'            => 3,
            'max_w'            => 12,
            'min_h'            => 3,
            'max_h'            => 12,
            'is_resizable'     => 1,
            'is_movable'       => 1,
            'is_active'        => 1,
            'is_system'        => 1,
            'description'      => 'Bar, pie, funnel, or line chart aggregating records from any saved filter',
            'target_placement' => 'dashboard',
            'default_params'   => [
                'type'        => 'chart',
                'chart_type'  => 'bar',
                'metric_type' => 'count',
                'date_range'  => 'all',
            ],
        ];
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME
            || $widget->handlerClass === self::class
            || $widget->handlerClass === 'App\\Core\\Grid\\Widget\\FilterChartWidget';
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        if (!$context->isAuthenticated()) {
            throw new PermissionDeniedException('Authentication is required to render saved-filter chart widgets.');
        }

        $params = $relation->widgetParams;
        $queryParams = $request->getQueryParams();
        $range = (string) ($queryParams['range'] ?? $params['date_range'] ?? 'all');
        $rawType = (string) ($queryParams['chart_type'] ?? $params['chart_type'] ?? 'bar');
        $chartType = FilterChartDataService::normalizeChartType($rawType);
        $labelMode = (string) ($queryParams['label_mode'] ?? $params['label_mode'] ?? 'full');

        $activeParams = array_merge($params, [
            'date_range' => $range,
            'chart_type' => $chartType,
            'label_mode' => $labelMode,
        ]);

        $chartData = $this->chartDataService->computeSavedFilterChartData($activeParams, $context);
        $iconClass = self::ICONS[$chartType] ?? 'bi bi-bar-chart-line';
        $rangeLabel = ChartWidgetRenderer::resolveRangeLabel($range);

        if ($this->twig->getLoader()->exists(self::TEMPLATE_PATH)) {
            return $this->twig->render(self::TEMPLATE_PATH, [
                'relation'           => $relation,
                'chart_data'         => $chartData,
                'chart_type'         => $chartType,
                'icon_class'         => $iconClass,
                'active_range'       => $range,
                'active_range_label' => $rangeLabel,
                'active_label_mode'  => $labelMode,
            ]);
        }

        return $this->renderFallbackHtml($relation, $chartData, $chartType, $range);
    }

    /**
     * Renders ECharts container HTML fallback when Twig filesystem templates are not mounted.
     *
     * @param array<string, mixed> $chartData
     */
    private function renderFallbackHtml(
        RelationGridMetadata $relation,
        array $chartData,
        string $chartType,
        string $range,
    ): string {
        $title = htmlspecialchars($relation->label, ENT_QUOTES, 'UTF-8');
        $encoded = htmlspecialchars(
            (string) json_encode($chartData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT),
            ENT_QUOTES,
            'UTF-8',
        );

        return sprintf(
            '<div class="card widget-chart-card" id="widget-tile-%d" data-widget-type="chart">'
            . '<header class="card-header"><h4>%s</h4></header>'
            . '<div class="card-body"><div class="ammonly-chart-container ammonly-chart-canvas" '
            . 'id="chart-container-%d" data-relation-id="%d" data-chart-type="%s" '
            . 'data-chart-range="%s" data-chart-data="%s" role="img" aria-label="%s"></div></div></div>',
            $relation->id,
            $title,
            $relation->id,
            $relation->id,
            htmlspecialchars($chartType, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($range, ENT_QUOTES, 'UTF-8'),
            $encoded,
            $title,
        );
    }
}
