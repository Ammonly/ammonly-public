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
 * Renders lockout status distribution chart with drill-down into CRUD list (`6x5` ECharts tile).
 */
final readonly class LockoutBreakdownChartWidgetRenderer extends AbstractLockoutMonitoringWidgetRenderer
{
    public const string WIDGET_NAME = 'lockout_status_breakdown_chart';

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
            'label'             => 'Lockout Breakdown by Status',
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
            'description'       => 'Distribution of lockouts by status with interactive drill-down to the CRUD list',
            'default_params'    => [
                'date_range' => '30d',
                'chart_type' => 'doughnut',
            ],
            'default_placement' => [
                'module_name' => 'account_lockouts',
                'width'       => 6,
                'height'      => 5,
                'pos_x'       => 6,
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
        $range = (string) ($queryParams['range'] ?? $relation->widgetParams['date_range'] ?? '30d');
        $chartType = (string) ($queryParams['chart_type'] ?? $relation->widgetParams['chart_type'] ?? 'doughnut');
        $activeTier = $this->resolveActiveTier($request, $context);
        $breakdown = $this->resolveScopedStats($request, $context)
            ->getStatusBreakdown(self::resolveCutoffDate($range));

        $baseListUrl = "/panel/security/lockouts?view_mode=list&tier={$activeTier->value}";
        $labels = ['Locked (Active)', 'Unlocked (Admin)', 'Unlocked (Self-Service)', 'Expired'];
        $chartData = [
            'labels'      => $labels,
            'full_labels' => $labels,
            'label_mode'  => 'full',
            'datasets'    => [
                [
                    'label'           => 'Lockout Status',
                    'data'            => [
                        $breakdown['active'],
                        $breakdown['unlocked_by_admin'],
                        $breakdown['unlocked_by_user'],
                        $breakdown['expired'],
                    ],
                    'backgroundColor' => ['#d63939', '#2fb344', '#17a2b8', '#64748b'],
                    'drilldown'       => [
                        ['url' => $baseListUrl, 'label' => 'Locked (Active)'],
                        ['url' => $baseListUrl, 'label' => 'Unlocked (Admin)'],
                        ['url' => $baseListUrl, 'label' => 'Unlocked (Self-Service)'],
                        ['url' => $baseListUrl, 'label' => 'Expired'],
                    ],
                ],
            ],
        ];

        return $this->twig->render('engine/partials/widget_chart_tile.twig', [
            'relation'           => $relation,
            'chart_data'         => $chartData,
            'chart_type'         => $chartType,
            'icon_class'         => 'bi bi-pie-chart-fill text-primary',
            'active_range'       => $range,
            'active_range_label' => self::resolveRangeLabel($range),
            'active_label_mode'  => 'full',
        ]);
    }
}
