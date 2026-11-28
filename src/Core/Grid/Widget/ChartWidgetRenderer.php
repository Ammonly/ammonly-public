<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Grid\Widget\Application\WidgetAggregationDataServiceInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Chart Widget Renderer.
 *
 * Renders interactive Chart.js analytical charts inside Gridstack tiles.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class ChartWidgetRenderer implements WidgetRendererInterface
{
    private const array ICONS = [
        'bar'            => 'bi bi-bar-chart-line-fill',
        'horizontal_bar' => 'bi bi-bar-chart-steps',
        'line'           => 'bi bi-graph-up',
        'area'           => 'bi bi-activity',
        'pie'            => 'bi bi-pie-chart-fill',
        'doughnut'       => 'bi bi-circle-square',
        'polar_area'     => 'bi bi-radar',
    ];

    public function __construct(
        private WidgetAggregationDataServiceInterface $aggregationService,
        private TwigEnvironment                       $twig,
        private ?PermissionGuard                      $guard = null,
    ) {
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === 'custom_chart'
            || $widget->category === 'chart'
            || $widget->handlerClass === self::class
            || $widget->handlerClass === 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer';
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata   $relation,
        ServerRequestInterface $request,
        PermissionContext      $context
    ): string {
        if (!$context->isAuthenticated() || $this->guard === null) {
            throw new PermissionDeniedException(
                'Authentication and permission guard are required to render chart widgets.'
            );
        }

        $wName = $relation->widget !== null ? $relation->widget->name : '';
        $hClass = $relation->widget !== null ? ($relation->widget->handlerClass ?? '') : '';
        $params = $relation->widgetParams;
        $srcMod = trim((string) ($params['source_module'] ?? $params['module'] ?? ''));

        if ($this->isAuthTelemetryChart($wName, $hClass, $srcMod)) {
            if (!$this->guard->canView($context, 'logs_auth', 'logs_auth')) {
                throw new PermissionDeniedException('Access denied to module "logs_auth".');
            }
        } elseif ($srcMod !== '') {
            CrossTierBoundaryGuard::assertModuleTierBoundary($srcMod, $context);
            if (!$this->guard->canView($context, $srcMod, $srcMod)) {
                throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $srcMod));
            }
        }

        $queryParams = $request->getQueryParams();
        $range = (string) ($queryParams['range'] ?? $params['date_range'] ?? '30d');
        $chartType = (string) ($queryParams['chart_type'] ?? $params['chart_type'] ?? 'bar');
        $labelMode = (string) ($queryParams['label_mode'] ?? $params['label_mode'] ?? 'full');

        $activeParams = array_merge($params, [
            'date_range' => $range,
            'chart_type' => $chartType,
            'label_mode' => $labelMode,
        ]);
        $chartData = $this->aggregationService->computeChartData($activeParams, $context);
        $iconClass = self::ICONS[$chartType] ?? 'bi bi-bar-chart-line';

        return $this->twig->render('engine/partials/widget_chart_tile.twig', [
            'relation'           => $relation,
            'chart_data'         => $chartData,
            'chart_type'         => $chartType,
            'icon_class'         => $iconClass,
            'active_range'       => $range,
            'active_range_label' => self::resolveRangeLabel($range),
            'active_label_mode'  => $labelMode,
        ]);
    }

    /**
     * Resolves human-readable label for a date range token.
     */
    public static function resolveRangeLabel(string $range): string
    {
        return match ($range) {
            '7d'    => '7 days',
            '14d'   => '14 days',
            '60d'   => '60 days',
            '90d'   => '90 days',
            '180d'  => '180 days',
            '365d'  => '1 year',
            'all'   => 'All',
            default => '30 days',
        };
    }

    private function isAuthTelemetryChart(string $wName, string $hClass, string $srcMod): bool
    {
        return in_array($wName, ['admin_failed_logins_chart', 'admin_password_resets_chart'], true)
            || str_contains($hClass, 'FailedLoginsWidgetRenderer')
            || str_contains($hClass, 'PasswordResetsWidgetRenderer')
            || $srcMod === 'logs_auth';
    }
}
