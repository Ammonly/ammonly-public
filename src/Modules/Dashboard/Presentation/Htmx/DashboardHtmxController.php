<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Dashboard\Application\DTO\ToggleWidgetRequestDto;
use App\Modules\Dashboard\Application\Service\DashboardCalendarActionServiceInterface;
use App\Modules\Dashboard\Application\Service\DashboardWidgetsServiceInterface;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Dashboard HTMX Controller.
 *
 * Serves dynamic HTML partials for dashboard widgets, widget picker button,
 * and calendar action modals.
 *
 * @package App\Modules\Dashboard\Presentation\Htmx
 */
final readonly class DashboardHtmxController
{
    private RequestValidationService $requestValidator;

    public function __construct(
        private DashboardWidgetsServiceInterface        $widgetsService,
        private DashboardCalendarActionServiceInterface $actionService,
        private TwigEnvironment                         $twig,
        private ResponseFactoryInterface                $responseFactory,
        private ?PermissionGuard                        $permissionGuard = null,
        ?RequestValidationService                       $requestValidator = null,
    ) {
        $this->requestValidator = $requestValidator ?? new RequestValidationService();
    }

    public function widgetCurrentEvents(
        ServerRequestInterface $request,
        PermissionContext      $context
    ): ResponseInterface {
        $denied = $this->assertAuthorized($context, 'calendar');
        if ($denied !== null) {
            return $denied;
        }
        $queryParams = $request->getQueryParams();
        $limit = isset($queryParams['limit']) ? min(100, max(1, (int) $queryParams['limit'])) : 5;
        $events = $this->widgetsService->getCurrentCalendarEvents($context, $limit);
        $totalCount = $this->widgetsService->getCurrentCalendarEventsCount($context);

        $html = $this->twig->render('dashboard/partials/widget_current_events.twig', [
            'events'      => $events,
            'total_count' => $totalCount,
            'limit'       => $limit,
        ]);

        return $this->htmlResponse($html);
    }

    public function widgetOverdueEvents(
        ServerRequestInterface $request,
        PermissionContext      $context
    ): ResponseInterface {
        $denied = $this->assertAuthorized($context, 'calendar');
        if ($denied !== null) {
            return $denied;
        }
        $queryParams = $request->getQueryParams();
        $limit = isset($queryParams['limit']) ? min(100, max(1, (int) $queryParams['limit'])) : 5;
        $events = $this->widgetsService->getOverdueCalendarEvents($context, $limit);
        $totalCount = $this->widgetsService->getOverdueCalendarEventsCount($context);

        $html = $this->twig->render('dashboard/partials/widget_overdue_events.twig', [
            'events'      => $events,
            'total_count' => $totalCount,
            'limit'       => $limit,
        ]);

        return $this->htmlResponse($html);
    }

    public function widgetPickerButton(
        PermissionContext      $context
    ): ResponseInterface {
        $denied = $this->assertAuthorized($context, 'dashboard');
        if ($denied !== null) {
            return $denied;
        }
        $userId = $context->actorUserId;
        $inactive = $this->widgetsService->getInactiveWidgets($userId, $context);
        $html = $this->twig->render('dashboard/partials/widget_picker_button.twig', [
            'inactive_widgets' => $inactive,
        ]);

        return $this->htmlResponse($html);
    }

    public function toggleWidget(
        ServerRequestInterface $request,
        PermissionContext      $context
    ): ResponseInterface {
        $denied = $this->assertAuthorized($context, 'dashboard');
        if ($denied !== null) {
            return $denied;
        }
        $validation = $this->requestValidator->validateRequest($request, ToggleWidgetRequestDto::class);
        if ($validation->isValid && $validation->dto instanceof ToggleWidgetRequestDto) {
            $this->widgetsService->toggleWidget(
                $context->actorUserId,
                $validation->dto->widget,
                $validation->dto->shouldEnable()
            );
        }

        $userId = $context->actorUserId;
        $activeKeys = $this->widgetsService->getActiveWidgetKeys($userId);
        $inactive = $this->widgetsService->getInactiveWidgets($userId, $context);
        $currentEvents = in_array(DashboardWidgetsServiceInterface::WIDGET_CURRENT, $activeKeys, true)
            ? $this->widgetsService->getCurrentCalendarEvents($context, 5)
            : [];
        $currentTotalCount = in_array(DashboardWidgetsServiceInterface::WIDGET_CURRENT, $activeKeys, true)
            ? $this->widgetsService->getCurrentCalendarEventsCount($context)
            : 0;
        $overdueEvents = in_array(DashboardWidgetsServiceInterface::WIDGET_OVERDUE, $activeKeys, true)
            ? $this->widgetsService->getOverdueCalendarEvents($context, 5)
            : [];
        $overdueTotalCount = in_array(DashboardWidgetsServiceInterface::WIDGET_OVERDUE, $activeKeys, true)
            ? $this->widgetsService->getOverdueCalendarEventsCount($context)
            : 0;

        $html = $this->twig->render('dashboard/partials/widgets_container.twig', [
            'active_keys'         => $activeKeys,
            'inactive_widgets'    => $inactive,
            'current_events'      => $currentEvents,
            'current_total_count' => $currentTotalCount,
            'overdue_events'      => $overdueEvents,
            'overdue_total_count' => $overdueTotalCount,
        ]);

        return $this->htmlResponse($html);
    }

    public function eventModal(
        int                    $id,
        PermissionContext      $context
    ): ResponseInterface {
        $denied = $this->assertAuthorized($context, 'calendar');
        if ($denied !== null) {
            return $denied;
        }
        $event = $this->actionService->getEventDetails($id, $context);
        $html = $this->twig->render('dashboard/partials/event_action_modal.twig', [
            'event' => $event,
        ]);

        return $this->htmlResponse($html);
    }

    private function assertAuthorized(PermissionContext $context, string $module): ?ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->responseFactory->createResponse(401);
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($context, $module)) {
            return $this->responseFactory->createResponse(403);
        }

        return null;
    }

    /**
     * Creates HTML PSR-7 response.
     *
     * @param string $html Rendered HTML snippet.
     * @return ResponseInterface PSR-7 response.
     */
    private function htmlResponse(string $html): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
