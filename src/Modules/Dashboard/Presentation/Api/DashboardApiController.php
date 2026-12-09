<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Dashboard\Application\DTO\CalendarEventActionRequestDto;
use App\Modules\Dashboard\Application\DTO\ToggleWidgetRequestDto;
use App\Modules\Dashboard\Application\Service\DashboardCalendarActionService;
use App\Modules\Dashboard\Application\Service\DashboardCalendarActionServiceInterface;
use App\Modules\Dashboard\Application\Service\DashboardWidgetsServiceInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use DateTimeImmutable;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dashboard REST API Controller.
 *
 * @package App\Modules\Dashboard\Presentation\Api
 */
final readonly class DashboardApiController implements DashboardApiControllerInterface
{
    use ApiResponseTrait;

    private const string MSG_INTERNAL_ERROR = 'An internal error occurred while processing the dashboard request.';
    private const string ISO_DT_REGEX = '/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/';

    private RequestValidationService $requestValidator;

    public function __construct(
        private DashboardWidgetsServiceInterface $widgetsService,
        private DashboardCalendarActionServiceInterface $actionService,
        private ResponseFactoryInterface $responseFactory,
        private ?PermissionGuard $permissionGuard = null,
        ?RequestValidationService $requestValidator = null,
    ) {
        $this->requestValidator = $requestValidator ?? new RequestValidationService();
    }

    /** {@inheritdoc} */
    public function actionWidgets(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $denied = $this->assertAuthorized($context, 'dashboard');
        if ($denied !== null) {
            return $denied;
        }
        try {
            $userId = $context->actorUserId;
            $widgets = $this->widgetsService->getAvailableWidgets($userId, $context);
            $inactive = $this->widgetsService->getInactiveWidgets($userId, $context);

            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'message' => 'Dashboard widgets retrieved successfully.',
                'data'    => [
                    'widgets'          => array_values($widgets),
                    'inactive_widgets' => $inactive,
                    'has_inactive'     => count($inactive) > 0,
                ],
            ]);
        } catch (Exception $e) {
            return $this->internalErrorResponse('actionWidgets', $e);
        }
    }

    /** {@inheritdoc} */
    public function actionToggle(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $denied = $this->assertAuthorized($context, 'dashboard');
        if ($denied !== null) {
            return $denied;
        }
        try {
            $validation = $this->requestValidator->validateRequest($request, ToggleWidgetRequestDto::class);
            if (!$validation->isValid || !$validation->dto instanceof ToggleWidgetRequestDto) {
                return $this->buildJsonResponse($this->responseFactory, [
                    'status'  => false,
                    'message' => 'Missing widget identifier.',
                    'errors'  => $validation->errors,
                ], 422);
            }
            $widgetKey = $validation->dto->widget;
            $enable = $validation->dto->shouldEnable();
            $userId = $context->actorUserId;
            $updatedKeys = $this->widgetsService->toggleWidget($userId, $widgetKey, $enable);
            $inactive = $this->widgetsService->getInactiveWidgets($userId, $context);
            $response = $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'message' => $enable ? 'Widget has been enabled.' : 'Widget has been hidden.',
                'data'    => [
                    'active_keys'      => $updatedKeys,
                    'inactive_widgets' => $inactive,
                    'has_inactive'     => count($inactive) > 0,
                ],
            ]);
        } catch (Exception $e) {
            $response = $this->internalErrorResponse('actionToggle', $e);
        }

        return $response;
    }

    /** {@inheritdoc} */
    public function actionCurrentEvents(
        ServerRequestInterface $request,
        PermissionContext $context
    ): ResponseInterface {
        $denied = $this->assertAuthorized($context, 'calendar');
        if ($denied !== null) {
            return $denied;
        }
        try {
            $params = $request->getQueryParams();
            $limit = min(100, max(1, (int) ($params['limit'] ?? 5)));
            $events = $this->widgetsService->getCurrentCalendarEvents($context, $limit);
            $total = $this->widgetsService->getCurrentCalendarEventsCount($context);

            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'message' => 'Current events retrieved successfully.',
                'data'    => [
                    'events' => $events,
                    'total'  => $total,
                ],
            ]);
        } catch (Exception $e) {
            return $this->internalErrorResponse('actionCurrentEvents', $e);
        }
    }

    /** {@inheritdoc} */
    public function actionOverdueEvents(
        ServerRequestInterface $request,
        PermissionContext $context
    ): ResponseInterface {
        $denied = $this->assertAuthorized($context, 'calendar');
        if ($denied !== null) {
            return $denied;
        }
        try {
            $params = $request->getQueryParams();
            $limit = min(100, max(1, (int) ($params['limit'] ?? 5)));
            $events = $this->widgetsService->getOverdueCalendarEvents($context, $limit);
            $total = $this->widgetsService->getOverdueCalendarEventsCount($context);

            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'message' => 'Overdue events retrieved successfully.',
                'data'    => [
                    'events' => $events,
                    'total'  => $total,
                ],
            ]);
        } catch (Exception $e) {
            return $this->internalErrorResponse('actionOverdueEvents', $e);
        }
    }

    /** {@inheritdoc} */
    public function actionEventDetails(
        ServerRequestInterface $request,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        $denied = $this->assertAuthorized($context, 'calendar');
        if ($denied !== null) {
            return $denied;
        }
        try {
            $event = $this->actionService->getEventDetails($id, $context);
            $response = $event === null
                ? $this->buildJsonResponse($this->responseFactory, [
                    'status' => false, 'message' => 'Calendar event not found.',
                ], 404)
                : $this->buildJsonResponse($this->responseFactory, [
                    'status' => true, 'message' => 'Event details retrieved successfully.', 'data' => $event,
                ]);
        } catch (Exception $e) {
            $response = $this->internalErrorResponse('actionEventDetails', $e);
        }

        return $response;
    }

    /** {@inheritdoc} */
    public function actionEventAction(
        ServerRequestInterface $request,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        $denied = $this->assertAuthorized($context, 'calendar');
        if ($denied !== null) {
            return $denied;
        }
        try {
            $validation = $this->requestValidator->validateRequest($request, CalendarEventActionRequestDto::class);
            if (!$validation->isValid || !$validation->dto instanceof CalendarEventActionRequestDto) {
                $response = $this->buildJsonResponse($this->responseFactory, [
                    'status' => false, 'message' => 'Invalid calendar event action payload.',
                    'errors' => $validation->errors,
                ], 422);
            } else {
                $dto = $validation->dto;
                $response = match ($dto->action) {
                    'complete' => $this->handleComplete($id, $context),
                    'cancel'   => $this->handleCancel($id, $context),
                    'postpone' => $this->handlePostpone($id, $dto, $context),
                    default    => $this->buildJsonResponse($this->responseFactory, [
                        'status' => false, 'message' => 'Unsupported calendar action.',
                    ], 422),
                };
            }
        } catch (Exception $e) {
            $response = $this->internalErrorResponse('actionEventAction', $e);
        }

        return $response;
    }

    private function assertAuthorized(PermissionContext $context, string $module): ?ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => false,
                'message' => 'Authentication required.',
            ], 401);
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($context, $module)) {
            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => false,
                'message' => 'Permission denied.',
            ], 403);
        }

        return null;
    }

    private function handleComplete(int $id, PermissionContext $context): ResponseInterface
    {
        $success = $this->actionService->completeEvent($id, $context);

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => $success,
            'message' => $success ? 'Event has been marked as completed.' : 'Status update error.',
            'data'    => ['id' => $id, 'status' => 'completed'],
        ], $success ? 200 : 400);
    }

    private function handleCancel(int $id, PermissionContext $context): ResponseInterface
    {
        $success = $this->actionService->cancelEvent($id, $context);

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => $success,
            'message' => $success ? 'Event has been cancelled.' : 'Error cancelling event.',
            'data'    => ['id' => $id, 'status' => 'cancelled'],
        ], $success ? 200 : 400);
    }

    private function handlePostpone(
        int $id,
        CalendarEventActionRequestDto $dto,
        PermissionContext $context
    ): ResponseInterface {
        $schedule = $this->resolvePostponeSchedule($dto);
        if ($schedule['error'] !== null) {
            return $this->buildJsonResponse($this->responseFactory, [
                'status'  => false,
                'message' => $schedule['error'],
            ], 422);
        }

        $newStart = $schedule['start'];
        $newEnd = $schedule['end'];
        $success = $this->actionService->postponeEvent($id, $newStart, $newEnd, $context);

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => $success,
            'message' => $success ? 'Event schedule has been updated successfully.' : 'Error updating event schedule.',
            'data'    => [
                'id'         => $id,
                'start_date' => $newStart,
                'end_date'   => $newEnd,
            ],
        ], $success ? 200 : 400);
    }

    /**
     * @return array{error: ?string, start: string, end: ?string}
     */
    private function resolvePostponeSchedule(CalendarEventActionRequestDto $dto): array
    {
        $newStart = trim((string) ($dto->startDate ?? $dto->newStartDate ?? ''));
        $rawEnd = $dto->endDate ?? $dto->newEndDate;
        $newEnd = $rawEnd !== null && trim($rawEnd) !== '' ? trim($rawEnd) : null;
        $error = null;

        if ($newStart !== '' && preg_match(self::ISO_DT_REGEX, $newStart) !== 1) {
            $error = 'Invalid start_date format.';
        } elseif ($newEnd !== null && preg_match(self::ISO_DT_REGEX, $newEnd) !== 1) {
            $error = 'Invalid end_date format.';
        } elseif ($newStart === '') {
            $offsetMinutes = $this->resolvePostponeOffsetMinutes($dto);
            if ($offsetMinutes !== null) {
                $target = (new DateTimeImmutable())->modify(sprintf('+%d minutes', $offsetMinutes));
                $newStart = $target->format('Y-m-d H:i:s');
                $newEnd = $target->modify('+1 hour')->format('Y-m-d H:i:s');
            } else {
                $error = 'New start date or offset in minutes is required.';
            }
        }

        return ['error' => $error, 'start' => $newStart, 'end' => $newEnd];
    }

    private function resolvePostponeOffsetMinutes(CalendarEventActionRequestDto $dto): ?int
    {
        $offsetMinutes = $dto->offsetMinutes;
        if ($dto->preset !== null && $dto->preset !== '') {
            $presetMap = $this->actionService instanceof DashboardCalendarActionService
                ? $this->actionService->resolvePostponePresets()
                : DashboardCalendarActionService::loadDefaultPostponePresets();
            if (isset($presetMap[$dto->preset])) {
                $offsetMinutes = (int) $presetMap[$dto->preset];
            }
        }

        return $offsetMinutes !== null ? max(1, min(525600, $offsetMinutes)) : null;
    }

    private function internalErrorResponse(string $operation, Exception $e): ResponseInterface
    {
        error_log(sprintf('[DashboardApiController::%s] %s', $operation, $e->getMessage()));

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => false,
            'message' => self::MSG_INTERNAL_ERROR,
        ], 500);
    }
}
