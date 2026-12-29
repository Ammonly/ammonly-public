<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Presentation\Widgets;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutStatisticsRepositoryInterface;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Renders daily lockout incident trends grouped by lockout_type (`6x5` ECharts tile).
 */
final readonly class LockoutTimelineChartWidgetRenderer extends AbstractLockoutMonitoringWidgetRenderer
{
    public const string WIDGET_NAME = 'lockout_incidents_timeline_chart';

    public function __construct(
        AccountLockoutStatisticsRepositoryInterface|PDO $repository,
        TwigEnvironment $twig,
        ?SettingsRepositoryInterface $settingsRepository = null,
        ?string $tablePrefix = null,
        ?PermissionGuard $permissionGuard = null
    ) {
        parent::__construct($repository, $twig, $settingsRepository, $tablePrefix, $permissionGuard);
    }

    /** {@inheritdoc} */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'              => self::WIDGET_NAME,
            'label'             => 'Lockout Incidents Timeline',
            'category'          => 'security',
            'target_tier'       => 'all',
            'source_module'     => 'account_lockouts',
            'handler_class'     => self::class,
            'default_w'         => 6,
            'default_h'         => 5,
            'min_w'             => 4,
            'max_w'             => 12,
            'min_h'             => 4,
            'max_h'             => 10,
            'is_resizable'      => 1,
            'is_movable'        => 1,
            'is_active'         => 1,
            'is_system'         => 1,
            'description'       => 'Daily lockout trend grouped by brute force, IP abuse, and manual lockouts',
            'default_params'    => [
                'days'       => 14,
                'date_range' => '14d',
                'chart_type' => 'stacked_bar',
            ],
            'default_placement' => [
                'module_name' => 'account_lockouts',
                'width'       => 6,
                'height'      => 5,
                'pos_x'       => 0,
                'pos_y'       => 3,
            ],
        ];
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME || $widget->handlerClass === self::class;
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context
    ): string {
        if (!$this->canViewLockoutModule($context)) {
            return '';
        }
        $queryParams = $request->getQueryParams();
        $range = (string) ($queryParams['range'] ?? $relation->widgetParams['date_range'] ?? '14d');
        $rawType = (string) ($queryParams['chart_type'] ?? $relation->widgetParams['chart_type'] ?? 'stacked_bar');
        $chartType = $rawType === 'bar' ? 'stacked_bar' : $rawType;
        $activeTier = $this->resolveActiveTier($request, $context);
        $rows = $this->resolveScopedStats($request, $context)
            ->getDailyTimelineByType(self::resolveCutoffDate($range));

        $labels = [];
        $bruteForce = [];
        $ipAbuse = [];
        $manualAdmin = [];
        $drilldowns = [];
        $listUrl = "/panel/security/lockouts?view_mode=list&tier={$activeTier->value}";

        foreach ($rows as $row) {
            $labels[] = $row['day'];
            $bruteForce[] = $row['brute_force'];
            $ipAbuse[] = $row['ip_abuse'];
            $manualAdmin[] = $row['manual_admin'];
            $drilldowns[] = ['url' => $listUrl, 'label' => $row['day']];
        }

        $chartData = [
            'labels'      => $labels,
            'full_labels' => $labels,
            'label_mode'  => 'full',
            'datasets'    => [
                [
                    'label'           => 'Brute Force',
                    'data'            => $bruteForce,
                    'backgroundColor' => '#f59f00',
                    'drilldown'       => $drilldowns,
                ],
                [
                    'label'           => 'IP Abuse',
                    'data'            => $ipAbuse,
                    'backgroundColor' => '#d63939',
                    'drilldown'       => $drilldowns,
                ],
                [
                    'label'           => 'Manual (Admin)',
                    'data'            => $manualAdmin,
                    'backgroundColor' => '#ae3ec9',
                    'drilldown'       => $drilldowns,
                ],
            ],
        ];

        return $this->twig->render('engine/partials/widget_chart_tile.twig', [
            'relation'           => $relation,
            'chart_data'         => $chartData,
            'chart_type'         => $chartType,
            'icon_class'         => 'bi bi-graph-up-arrow text-danger',
            'active_range'       => $range,
            'active_range_label' => self::resolveRangeLabel($range),
            'active_label_mode'  => 'full',
        ]);
    }
}
