<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryService;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryServiceInterface;
use App\Core\Grid\Widget\Application\Service\WidgetTierContextResolver;
use App\Core\Grid\Widget\Domain\Model\GridTabDto;
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Dashboard\Application\Service\DashboardWidgetsServiceInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Dashboard Web Controller.
 *
 * Serves main dashboard overview page with 4-tier context switching (Panel control plane),
 * independent per-tier Gridstack widgets, and quick event modal support.
 *
 * @package App\Modules\Dashboard\Presentation\Web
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
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tierResolver = $tierResolver ?? new WidgetTierContextResolver();
    }

    /** Renders main dashboard page scoped to the validated active tier. */
    public function actionIndex(
        ServerRequestInterface $request,
        PermissionContext $context
    ): ResponseInterface {
        try {
            $scope = $this->tierResolver->resolveScope($request, $context, $this->tablePrefix);
        } catch (PermissionDeniedException) {
            $denied = $this->responseFactory->createResponse(403);
            $denied->getBody()->write('Forbidden');

            return $denied->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $hostTier = AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::panel();
        $showTierSwitcher = $hostTier->isPanel()
            && $context->isAuthenticated()
            && $context->actorTierId === AppTier::panel()->tierId();
        if ($showTierSwitcher && $scope->explicitlyRequested) {
            $this->tierContextService?->setActiveTier($scope->tier);
        }

        $userId = $context->actorUserId;
        $activeKeys = $this->widgetsService->getActiveWidgetKeys($userId);
        $inactive = $this->widgetsService->getInactiveWidgets($userId, $context);
        $hasCurrent = in_array(DashboardWidgetsServiceInterface::WIDGET_CURRENT, $activeKeys, true);
        $hasOverdue = in_array(DashboardWidgetsServiceInterface::WIDGET_OVERDUE, $activeKeys, true);
        $isRemote = $this->instanceContextManager !== null && $this->instanceContextManager->isRemote();

        $queryParams = $request->getQueryParams();
        $tab = isset($queryParams['tab']) && is_string($queryParams['tab']) && $queryParams['tab'] !== ''
            ? trim($queryParams['tab'])
            : 'dashboard';
        [$tab, $gridTabs] = $this->resolveScopedGridTabs($tab, $context, $scope);

        $html = $this->twig->render('dashboard/index.twig', [
            'grid_tabs'           => $gridTabs,
            'active_tab'          => $tab,
            'current_module'      => 'dashboard',
            'view_type'           => 'grid',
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
                ? $this->guard->canAction($context, 'add_widget', 'dashboard')
                : $context->isAuthenticated(),
            'request'             => $request,
        ]);

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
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
}
