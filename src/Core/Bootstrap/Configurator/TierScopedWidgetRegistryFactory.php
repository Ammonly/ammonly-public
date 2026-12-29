<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Grid\Widget\Application\FilterChartDataService;
use App\Core\Grid\Widget\Application\FilterMiniListQueryService;
use App\Core\Grid\Widget\Application\Service\TierScopedWidgetRegistryFactoryInterface;
use App\Core\Grid\Widget\Application\WidgetAggregationDataServiceInterface;
use App\Core\Grid\Widget\Application\WidgetListQueryServiceInterface;
use App\Core\Grid\Widget\Application\WidgetMapDataServiceInterface;
use App\Core\Grid\Widget\CalendarMiniWidgetRenderer;
use App\Core\Grid\Widget\ChartWidgetRenderer;
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use App\Core\Grid\Widget\FilterChartWidget;
use App\Core\Grid\Widget\FilterMiniListWidget;
use App\Core\Grid\Widget\KpiSummaryWidgetRenderer;
use App\Core\Grid\Widget\ListWidgetRenderer;
use App\Core\Grid\Widget\MapWidgetRenderer;
use App\Core\Grid\Widget\NotebookWidgetRenderer;
use App\Core\Grid\Widget\ProcessAnalyticsWidgetRenderer;
use App\Core\Grid\Widget\ProcessRhythmWidgetRenderer;
use App\Core\Grid\Widget\RecordHistoryWidgetRenderer;
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Preference\Infrastructure\Repository\SqlUserPreferenceRepository;
use App\Modules\Panel\Identity\Administrator\Infrastructure\Repository\SqlAdminAuthStatisticsRepository;
use App\Modules\Panel\Identity\Administrator\Presentation\Widgets\FailedLoginsWidgetRenderer;
use App\Modules\Panel\Identity\Administrator\Presentation\Widgets\PasswordResetsWidgetRenderer;
use App\Modules\Workspace\Desk\Calendar\Infrastructure\Widget\CurrentEventsWidgetRenderer;
use App\Modules\Workspace\Desk\Calendar\Infrastructure\Widget\OverdueEventsWidgetRenderer;
use App\Core\Dashboard\Application\Service\DashboardWidgetsService;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Widgets\LockoutActiveThreatsWidgetRenderer;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Widgets\LockoutBreakdownChartWidgetRenderer;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Widgets\LockoutSecurityKpiWidgetRenderer;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Widgets\LockoutTimelineChartWidgetRenderer;
use App\Modules\Cms\Start\Settings\Application\Service\CmsDashboardAnalyticsService;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsDashboardAnalyticsRepository;
use App\Modules\Cms\Start\Settings\Presentation\Widgets\CmsConversionFunnelWidgetRenderer;
use App\Modules\Cms\Start\Settings\Presentation\Widgets\CmsZeroResultSearchWidgetRenderer;
use PDO;
use Twig\Environment as TwigEnvironment;

/**
 * Composition-root factory assembling all domain & presentation widget renderers
 * bound strictly to a validated WidgetTierScope (`t1_`, `t2_`, `t3_`).
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class TierScopedWidgetRegistryFactory implements TierScopedWidgetRegistryFactoryInterface
{
    /** {@inheritdoc} */
    public function createForScope(
        PDO $pdo,
        WidgetTierScope $scope,
        array $queryServices,
        TwigEnvironment $twig,
        ?PermissionGuard $guard = null,
        ?UserPreferenceRepositoryInterface $userPreferencesRepo = null
    ): WidgetRegistry {
        $prefix = $scope->tablePrefix;
        $effectivePrefRepo = $userPreferencesRepo ?? new SqlUserPreferenceRepository($pdo, $prefix);
        $dashWidgetsService = new DashboardWidgetsService(
            $pdo,
            $effectivePrefRepo,
            null,
            null,
            $prefix,
            $scope->tier->value
        );
        $authStatsRepo = new SqlAdminAuthStatisticsRepository($pdo, $prefix);
        $cmsAnalytics = new CmsDashboardAnalyticsService(
            new SqlCmsDashboardAnalyticsRepository($pdo)
        );
        $activeGuard = $guard ?? new PermissionGuard(
            new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository($pdo, tablePrefix: $prefix),
            new \App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository(
                $pdo,
                tablePrefix: $prefix
            )
        );
        $scopedMeta = new SqlMetadataRepository($pdo, null, null, null, $prefix);
        $filterMiniListService = new FilterMiniListQueryService($pdo, $scopedMeta, $activeGuard, null, $prefix);
        $filterChartService = new FilterChartDataService($pdo, $scopedMeta, $activeGuard, $prefix);

        return new WidgetRegistry([
            ...\App\Core\Installer\Service\WorkspaceExtensionBridge::getWidgetRenderers($pdo, $prefix),
            new CurrentEventsWidgetRenderer($dashWidgetsService, $twig),
            new OverdueEventsWidgetRenderer($dashWidgetsService, $twig),
            new FailedLoginsWidgetRenderer($authStatsRepo, $twig, $activeGuard),
            new PasswordResetsWidgetRenderer($authStatsRepo, $twig, $activeGuard),
            new LockoutSecurityKpiWidgetRenderer($pdo, $twig, null, $prefix, $activeGuard),
            new LockoutTimelineChartWidgetRenderer($pdo, $twig, null, $prefix, $activeGuard),
            new LockoutBreakdownChartWidgetRenderer($pdo, $twig, null, $prefix, $activeGuard),
            new LockoutActiveThreatsWidgetRenderer($pdo, $twig, null, $prefix, $activeGuard),
            new FilterMiniListWidget($filterMiniListService, $twig),
            new FilterChartWidget($filterChartService, $twig),
            new NotebookWidgetRenderer($effectivePrefRepo),
            new RecordHistoryWidgetRenderer($pdo, $prefix, $activeGuard),
            new CalendarMiniWidgetRenderer($pdo, $prefix, $activeGuard),
            new ChartWidgetRenderer($queryServices['aggregation'], $twig, $activeGuard),
            new KpiSummaryWidgetRenderer($pdo, $scopedMeta, $twig, $activeGuard, null, $prefix),
            new ListWidgetRenderer($queryServices['list'], $twig),
            new MapWidgetRenderer($queryServices['map'], $twig),
            new CmsConversionFunnelWidgetRenderer($cmsAnalytics, $activeGuard),
            new CmsZeroResultSearchWidgetRenderer($cmsAnalytics, $activeGuard),
            new ProcessRhythmWidgetRenderer($pdo, $activeGuard, $prefix),
            new ProcessAnalyticsWidgetRenderer($pdo, $activeGuard, $prefix),
        ]);
    }
}
