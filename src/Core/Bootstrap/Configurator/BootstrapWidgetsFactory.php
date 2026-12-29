<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\RelationResolver;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\ImageUploadService;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Api\GridWidgetApiController;
use App\Core\Engine\Presentation\Api\GridWidgetManagementApiController;
use App\Core\Engine\Presentation\Api\MediaUploadApiController;
use App\Core\Engine\Presentation\Web\CentralEngineWebController;
use App\Core\Grid\Widget\Application\FilterChartDataService;
use App\Core\Grid\Widget\Application\FilterMiniListQueryService;
use App\Core\Grid\Widget\Application\Service\WidgetTierContextResolver;
use App\Core\Grid\Widget\Application\WidgetAggregationDataService;
use App\Core\Grid\Widget\Application\WidgetListQueryService;
use App\Core\Grid\Widget\Application\WidgetMapDataService;
use App\Core\Grid\Widget\ChartWidgetRenderer;
use App\Core\Grid\Widget\FilterChartWidget;
use App\Core\Grid\Widget\FilterMiniListWidget;
use App\Core\Grid\Widget\KpiSummaryWidgetRenderer;
use App\Core\Grid\Widget\ListWidgetRenderer;
use App\Core\Grid\Widget\MapWidgetRenderer;
use App\Core\Grid\Widget\ProcessAnalyticsWidgetRenderer;
use App\Core\Grid\Widget\ProcessRhythmWidgetRenderer;
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Preference\Infrastructure\Repository\SqlUserPreferenceRepository;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Modules\Panel\Server\About\Application\Service\SystemDiagnosticsService;
use App\Modules\Panel\Server\About\Infrastructure\Remote\RemoteTierDiagnosticsClient;
use App\Modules\Panel\Server\About\Infrastructure\Repository\SqlSystemRequirementsRepository;
use App\Modules\Panel\Server\About\Presentation\Web\AboutRequirementsWebController;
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

/**
 * Factory for configuring and instantiating Widgets, Media, and Requirements controllers.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class BootstrapWidgetsFactory
{
    /**
     * @return array{
     *     0: GridWidgetApiController,
     *     1: CentralEngineWebController,
     *     2: MediaUploadApiController,
     *     3: GridWidgetManagementApiController,
     *     4: AboutRequirementsWebController
     * }
     */
    public function createWidgetsAndMedia(
        BootstrapEngineContext $context,
        PermissionGuard $permissionGuard,
        CentralEngineApiController $centralEngineApiController
    ): array {
        $diagService = $context->diagnosticsService ?? new SystemDiagnosticsService(
            new SqlSystemRequirementsRepository($context->pdo, $context->prefix),
            $context->pdo,
            dirname(__DIR__, 4)
        );

        $userPreferenceRepo = new SqlUserPreferenceRepository($context->pdo, $context->prefix);

        $dashWidgetsService = new DashboardWidgetsService(
            $context->pdo,
            $userPreferenceRepo,
            $context->instanceContextManager,
            null,
            $context->prefix,
            $context->appProfile
        );

        $filterBuilder = new \App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder(
            pdo: $context->pdo,
            guard: $permissionGuard
        );
        $queryBuilder = new UniversalQueryBuilder(
            $context->pdo,
            new RelationResolver($context->pdo),
            $filterBuilder
        );
        $aggregationService = new WidgetAggregationDataService(
            pdo: $context->pdo,
            metadataRepository: $context->metadataRepo,
            filterBuilder: $filterBuilder,
            guard: $permissionGuard
        );
        $listQueryService = new WidgetListQueryService(
            $context->metadataRepo,
            $queryBuilder,
            $permissionGuard
        );
        $mapDataService = new WidgetMapDataService(
            pdo: $context->pdo,
            metadataRepository: $context->metadataRepo,
            filterBuilder: $filterBuilder,
            guard: $permissionGuard
        );

        $widgetRegistry = $this->buildWidgetRegistry(
            $context,
            $permissionGuard,
            $dashWidgetsService,
            $aggregationService,
            $listQueryService,
            $mapDataService
        );

        $remoteDiagnostics = new RemoteTierDiagnosticsClient(
            $diagService,
            new TierTopologyService($context->pdo),
            dirname(__DIR__, 4)
        );
        $aboutRequirementsWebController = new AboutRequirementsWebController(
            $diagService,
            $context->twig,
            $context->psr17Factory,
            $remoteDiagnostics,
            $permissionGuard
        );

        $tierResolver = new WidgetTierContextResolver(new TierScopedWidgetRegistryFactory());
        $gridWidgetApiController = new GridWidgetApiController(
            metadataRepository: $context->metadataRepo,
            widgetRegistry: $widgetRegistry,
            responseFactory: $context->psr17Factory,
            pdo: $context->pdo,
            userPreferencesRepo: $userPreferenceRepo,
            guard: $permissionGuard,
            tablePrefix: $context->prefix,
            twig: $context->twig,
            translator: $context->translator,
            tierResolver: $tierResolver
        );

        $gridWidgetManagementApiController = new GridWidgetManagementApiController(
            $context->metadataRepo,
            $aggregationService,
            $listQueryService,
            $widgetRegistry,
            $context->psr17Factory,
            $context->pdo,
            $context->appProfile,
            $context->instanceContextManager,
            $context->translator,
            $mapDataService,
            $permissionGuard,
            tablePrefix: $context->prefix,
            twig: $context->twig,
            userPreferencesRepo: $userPreferenceRepo,
            tierResolver: $tierResolver
        );

        $centralEngineWebController = new CentralEngineWebController(
            $context->twig,
            $context->psr17Factory,
            $centralEngineApiController,
            $context->session,
            new \App\Core\RecordWidget\Application\Service\RecordWidgetModuleConfigService(
                $context->pdo,
                $context->prefix
            )
        );

        $uploadService = new ImageUploadService(dirname(__DIR__, 4) . '/public');
        $mediaUploadApiController = new MediaUploadApiController(
            $uploadService,
            $context->psr17Factory,
            $permissionGuard,
            $context->contextFactory
        );

        return [
            $gridWidgetApiController,
            $centralEngineWebController,
            $mediaUploadApiController,
            $gridWidgetManagementApiController,
            $aboutRequirementsWebController,
        ];
    }

    private function buildWidgetRegistry(
        BootstrapEngineContext $context,
        PermissionGuard $permissionGuard,
        DashboardWidgetsService $dashWidgetsService,
        WidgetAggregationDataService $aggregationService,
        WidgetListQueryService $listQueryService,
        WidgetMapDataService $mapDataService
    ): WidgetRegistry {
        $cmsAnalytics = new CmsDashboardAnalyticsService(
            new SqlCmsDashboardAnalyticsRepository($context->pdo)
        );

        $authStatsRepo = new SqlAdminAuthStatisticsRepository($context->pdo, $context->prefix);
        $filterMiniListService = new FilterMiniListQueryService(
            pdo: $context->pdo,
            metadataRepository: $context->metadataRepo,
            guard: $permissionGuard,
            tablePrefix: $context->prefix,
        );
        $filterChartService = new FilterChartDataService(
            pdo: $context->pdo,
            metadataRepository: $context->metadataRepo,
            guard: $permissionGuard,
            tablePrefix: $context->prefix,
        );

        return new WidgetRegistry([
            ...\App\Core\Installer\Service\WorkspaceExtensionBridge::getWidgetRenderers(
                $context->pdo,
                $context->prefix
            ),
            new CurrentEventsWidgetRenderer($dashWidgetsService, $context->twig),
            new OverdueEventsWidgetRenderer($dashWidgetsService, $context->twig),
            new FailedLoginsWidgetRenderer($authStatsRepo, $context->twig, $permissionGuard),
            new PasswordResetsWidgetRenderer($authStatsRepo, $context->twig, $permissionGuard),
            new LockoutSecurityKpiWidgetRenderer(
                $context->pdo, $context->twig, null, $context->prefix, $permissionGuard
            ),
            new LockoutTimelineChartWidgetRenderer(
                $context->pdo, $context->twig, null, $context->prefix, $permissionGuard
            ),
            new LockoutBreakdownChartWidgetRenderer(
                $context->pdo, $context->twig, null, $context->prefix, $permissionGuard
            ),
            new LockoutActiveThreatsWidgetRenderer(
                $context->pdo, $context->twig, null, $context->prefix, $permissionGuard
            ),
            new FilterMiniListWidget($filterMiniListService, $context->twig),
            new FilterChartWidget($filterChartService, $context->twig),
            new ChartWidgetRenderer($aggregationService, $context->twig),
            new KpiSummaryWidgetRenderer(
                $context->pdo, $context->metadataRepo, $context->twig, $permissionGuard, null, $context->prefix
            ),
            new ListWidgetRenderer($listQueryService, $context->twig),
            new MapWidgetRenderer($mapDataService, $context->twig),
            new CmsConversionFunnelWidgetRenderer($cmsAnalytics, $permissionGuard),
            new CmsZeroResultSearchWidgetRenderer($cmsAnalytics, $permissionGuard),
            new ProcessRhythmWidgetRenderer($context->pdo, $permissionGuard, $context->prefix),
            new ProcessAnalyticsWidgetRenderer($context->pdo, $permissionGuard, $context->prefix),
        ]);
    }
}
