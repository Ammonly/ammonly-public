<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Dashboard\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Application\Service\MenuRouteContextResolver;
use App\Core\Content\Domain\Model\CmsMenuRouteNode;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\Application\Service\GridInitialWidgetsQueryServiceInterface;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryService;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryServiceInterface;
use App\Core\Grid\Widget\Application\Service\WidgetTierContextResolver;
use App\Core\Grid\Widget\Domain\Model\GridTabDto;
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Dashboard\Application\Service\DashboardWidgetsServiceInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Multi-Instance Menu-Aware Dashboard Workspace Web Controller (`#1080 view_type = 'dashboard'`).
 */
final readonly class DashboardWebController
{
    private string $tablePrefix;
    private WidgetTierContextResolver $tierResolver;

    public function __construct(
        private DashboardWidgetsServiceInterface $widgetsService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        private ?GridTabsQueryServiceInterface $gridTabsQueryService = null,
        ?string $tablePrefix = null,
        private ?AdminTierContextServiceInterface $tierContextService = null,
        ?WidgetTierContextResolver $tierResolver = null,
        private ?PermissionGuard $guard = null,
        private ?ViewTemplateResolverService $viewTemplateResolver = null,
        private ?GridInitialWidgetsQueryServiceInterface $initialWidgetsQueryService = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tierResolver = $tierResolver ?? new WidgetTierContextResolver();
    }

    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';

    /** Renders dashboard workspace scoped to the active tier, `#1080` ViewTemplate, and Menu `scope_key`. */
    public function actionIndex(
        ServerRequestInterface $request,
        PermissionContext $context
    ): ResponseInterface {
        $resolved = $this->resolveEffectiveDashboardScope($request, $context);
        if ($resolved === null) {
            return $this->htmlResponse('Forbidden', 403);
        }
        [$scope, $showTierSwitcher] = $resolved;

        $menuAttr = $request->getAttribute(MenuRouteContextResolver::REQUEST_ATTRIBUTE);
        $menuRoute = $menuAttr instanceof CmsMenuRouteNode ? $menuAttr : null;
        $dashboardScope = $this->resolveDashboardScope($menuRoute, $request);
        $resolvedTpl = $this->viewTemplateResolver?->resolveViewTemplate('dashboard', $menuRoute?->templateId());
        $twigPath = is_string($resolvedTpl['twig_template'] ?? null)
            ? $resolvedTpl['twig_template']
            : 'dashboard/index.twig';

        $rawTab = $request->getQueryParams()['tab'] ?? null;
        $requestedTab = (is_string($rawTab) && trim($rawTab) !== '') ? trim($rawTab) : $dashboardScope;
        [$tab, $gridTabs] = $this->resolveScopedGridTabs($requestedTab, $context, $scope);
        $activeTabId = $this->resolveActiveNumericTabId($tab, $gridTabs);
        $initialGridWidgets = $this->initialWidgetsQueryService?->getInitialLazyWidgets(
            'dashboard', $activeTabId, $scope, $request, $context
        );
        $skipLegacyCalendarQueries = $initialGridWidgets !== null && $twigPath === 'dashboard/index.twig';
        $userId = $context->actorUserId;
        $activeKeys = $skipLegacyCalendarQueries ? [] : $this->widgetsService->getActiveWidgetKeys($userId);
        $inactive = $skipLegacyCalendarQueries ? [] : $this->widgetsService->getInactiveWidgets($userId, $context);
        $hasCurrent = in_array(DashboardWidgetsServiceInterface::WIDGET_CURRENT, $activeKeys, true);
        $hasOverdue = in_array(DashboardWidgetsServiceInterface::WIDGET_OVERDUE, $activeKeys, true);
        $isRemote = $this->instanceContextManager !== null && $this->instanceContextManager->isRemote();

        $orchestrator = new \App\Core\Engine\Presentation\Web\Support\EngineWebResponseOrchestrator(
            $this->twig,
            $this->responseFactory,
            $this->viewTemplateResolver
        );

        return $orchestrator->renderSurface($request, $twigPath, [
            ...MenuRouteContextResolver::buildTemplateContext($menuRoute, $context),
            ...(is_array($resolvedTpl) ? [
                'view_template' => $resolvedTpl,
                'layout_mode'   => $resolvedTpl['layout_mode'] ?? 'full_width',
                'style_config'  => $resolvedTpl['style_config'] ?? [],
            ] : []),
            'dashboard_scope'     => $dashboardScope,
            'dashboard_route_url' => $menuRoute?->routeUrl() ?? $request->getUri()->getPath(),
            'grid_tabs'           => $gridTabs,
            'active_tab'          => $tab,
            'initial_grid_widgets' => $initialGridWidgets,
            'initial_grid_device'  => 'desktop',
            'current_module'      => 'dashboard',
            'view_type'           => 'dashboard',
            'active_keys'         => $activeKeys,
            'inactive_widgets'    => $inactive,
            'current_events'      => $hasCurrent ? $this->widgetsService->getCurrentCalendarEvents($context, 5) : [],
            'current_total_count' => $hasCurrent ? $this->widgetsService->getCurrentCalendarEventsCount($context) : 0,
            'overdue_events'      => $hasOverdue ? $this->widgetsService->getOverdueCalendarEvents($context, 5) : [],
            'overdue_total_count' => $hasOverdue ? $this->widgetsService->getOverdueCalendarEventsCount($context) : 0,
            'is_remote'           => $isRemote,
            'active_instance'     => $this->instanceContextManager?->getActiveInstance(),
            'current_level'       => $scope->tier->value,
            'show_tier_switcher'  => $showTierSwitcher,
            'can_add_widget'      => $this->guard !== null
                && $this->guard->canAction($context, 'add_widget', 'dashboard'),
            'request'             => $request,
        ], 'dashboard', $context, 'text/html; charset=utf-8');
    }

    private function canShowMultiTierSwitcher(AppTier $hostTier, PermissionContext $context): bool
    {
        return $hostTier->supportsMultiTierManagement()
            && $context->isAuthenticated()
            && $context->actorTierId === $hostTier->tierId();
    }

    /** @return array{0: WidgetTierScope, 1: bool}|null */
    private function resolveEffectiveDashboardScope(
        ServerRequestInterface $request,
        PermissionContext $context,
    ): ?array {
        if (!$context->isAuthenticated() || ($this->guard !== null && !$this->guard->canView($context, 'dashboard'))) {
            return null;
        }
        try {
            $scope = $this->tierResolver->resolveScope($request, $context, $this->tablePrefix);
        } catch (PermissionDeniedException) {
            return null;
        }
        $hostTier = AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::controlPlane();
        $showTierSwitcher = $this->canShowMultiTierSwitcher($hostTier, $context);
        if ($showTierSwitcher && !$scope->explicitlyRequested && $this->tierContextService !== null) {
            $activeTier = $this->tierContextService->getActiveTier($request);
            $scope = new WidgetTierScope(
                tier: $activeTier,
                tablePrefix: $activeTier->prefix(),
                isCrossTier: $activeTier->prefix() !== $this->tablePrefix,
                explicitlyRequested: false
            );
        }

        return [$scope, $showTierSwitcher];
    }

    private function resolveDashboardScope(?CmsMenuRouteNode $menuRoute, ServerRequestInterface $request): string
    {
        $params = $menuRoute?->routeParams() ?? [];
        $candidate = $request->getQueryParams()['scope']
            ?? ($params['scope_key'] ?? ($params['dashboard_scope'] ?? null));
        if (is_string($candidate) && preg_match('/^[a-z0-9_-]{2,48}$/i', trim($candidate)) === 1) {
            return strtolower(trim($candidate));
        }
        $routeUrl = trim((string) ($menuRoute?->routeUrl() ?? ''), '/');
        if ($menuRoute !== null && $routeUrl !== '' && $routeUrl !== 'dashboard'
            && !str_ends_with($routeUrl, '/dashboard')
        ) {
            $cleanSlug = preg_replace('/[^\w-]+/', '_', $routeUrl) ?? '';

            return $cleanSlug !== '' ? strtolower($cleanSlug) : ('menu_' . $menuRoute->menuItemId());
        }

        return 'dashboard';
    }

    private function htmlResponse(string $body, int $status): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($body);

        return $response->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
    }

    /** @return array{0: string, 1: list<GridTabDto>} */
    private function resolveScopedGridTabs(string $tab, PermissionContext $context, WidgetTierScope $scope): array
    {
        if ($this->gridTabsQueryService === null) {
            return [$tab, []];
        }
        $tabsService = ($this->gridTabsQueryService instanceof GridTabsQueryService
            && ($scope->isCrossTier || $scope->explicitlyRequested))
            ? $this->gridTabsQueryService->forScope($scope)
            : $this->gridTabsQueryService;

        $gridTabs = $tabsService->getGridTabs($tab, $context, 'dashboard');
        if ($tab !== 'dashboard' && $gridTabs !== []) {
            $hasRequestedTab = array_any(
                $gridTabs,
                static fn(GridTabDto $t): bool => $t->moduleName === $tab
            );
            if (!$hasRequestedTab) {
                $tab = 'dashboard';
                $gridTabs = $tabsService->getGridTabs('dashboard', $context, 'dashboard');
            }
        }

        return [$tab, $gridTabs];
    }

    /** @param list<GridTabDto> $gridTabs */
    private function resolveActiveNumericTabId(string $activeTab, array $gridTabs): ?int
    {
        foreach ($gridTabs as $gtab) {
            if ($gtab->isActive && ($gtab->tabId ?? 0) > 0) {
                return $gtab->tabId;
            }
        }
        if (preg_match('/^tab_(\d+)$/', $activeTab, $matches) === 1) {
            $parsed = (int) $matches[1];

            return $parsed > 0 ? $parsed : null;
        }

        return null;
    }
}
