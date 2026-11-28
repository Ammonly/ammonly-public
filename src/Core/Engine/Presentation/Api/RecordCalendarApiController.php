<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Core\Engine\Application\Dto\CalendarEventsFilterDto;
use App\Core\Engine\Application\Dto\CalendarUsersQueryDto;
use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles calendar-related API actions: events, users, related calendar events, and work time.
 */
final readonly class RecordCalendarApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validationService;

    public function __construct(
        private UniversalCrudService $crudService,
        private Psr17Factory $psr17,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Handles GET /api/v1/engine/{module}/calendar-events for calendar view rendering.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @param string                 $module  Module machine name.
     * @param PermissionContext      $context Security context.
     * @return ResponseInterface JSON response with calendar events array.
     */
    public function actionCalendarEvents(
        ServerRequestInterface $request,
        string $module,
        PermissionContext $context
    ): ResponseInterface {
        try {
            $validation = $this->validationService->validateRequest($request, CalendarEventsFilterDto::class);
            if (!$validation->isValid() || !$validation->dto instanceof CalendarEventsFilterDto) {
                return $this->jsonValidation($this->psr17, $validation->errors);
            }
            $dto = $validation->dto;
            $start = $dto->resolvedStart();
            $end = $dto->resolvedEnd();
            $normMod = strtolower(str_replace('-', '_', $module));
            $isNativeCalendar = in_array($normMod, ['calendar', 'work_time'], true)
                || $this->hasNativeCalendarMetadata($module);
            $useScopedProjection = !$isNativeCalendar || $dto->hasScopedProjectionHints();
            $events = $useScopedProjection
                ? EnginePresentationWiringFactory::createScopedCalendarQueryService($this->crudService)
                    ->fetchScopedEvents(
                        EngineViewScopeDto::fromQueryParams($normMod, $request->getQueryParams()),
                        $start,
                        $end,
                        $context
                    )
                : $this->crudService->listCalendarEvents(
                    $module,
                    $start,
                    $end,
                    $context,
                    $dto->resolvedFilterId(),
                    $dto->rawUserIdsString(),
                    $dto
                );

            return $this->jsonSuccess($this->psr17, $events);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Handles GET /api/v1/engine/{module}/calendar-users for calendar user filter panel.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @param string                 $module  Module machine name.
     * @param PermissionContext      $context Security context.
     * @return ResponseInterface JSON response with paginated users list and facets.
     */
    public function actionCalendarUsers(
        ServerRequestInterface $request,
        string $module,
        PermissionContext $context
    ): ResponseInterface {
        try {
            $validation = $this->validationService->validateRequest($request, CalendarUsersQueryDto::class);
            if (!$validation->isValid() || !$validation->dto instanceof CalendarUsersQueryDto) {
                return $this->jsonValidation($this->psr17, $validation->errors);
            }
            $query = $validation->dto;
            $data = $this->crudService->listCalendarUsers($module, $context, $query->resolvedFilterId(), $query);

            return $this->jsonSuccess($this->psr17, $data);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Handles GET /api/v1/engine/{module}/{id}/calendar-events for related calendar tab.
     *
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @param string                 $module  Parent module name.
     * @param int                    $id      Parent record primary key.
     * @param PermissionContext      $context User permission context.
     * @return ResponseInterface JSON response with related events list.
     */
    public function actionRelatedCalendarEvents(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        try {
            $this->assertPermissionContext($context, $request);
            $this->crudService->read($module, $id, $context);
            $events = $this->crudService->listRelatedCalendarEvents($module, $id, $context);

            return $this->jsonSuccess($this->psr17, $events);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Handles GET /api/v1/engine/{module}/{id}/work-time-records for related work time tab.
     *
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @param string                 $module  Parent module name.
     * @param int                    $id      Parent record primary key.
     * @param PermissionContext      $context User permission context.
     * @return ResponseInterface JSON response with related work time records.
     */
    public function actionRelatedWorkTime(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        try {
            $this->assertPermissionContext($context, $request);
            $this->crudService->read($module, $id, $context);
            $result = $this->crudService->listRelatedWorkTimeRecords($module, $id, $context);

            return $this->jsonSuccess($this->psr17, $result);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Validates permission context and request preconditions.
     */
    private function assertPermissionContext(PermissionContext $context, ServerRequestInterface $request): void
    {
        if ($context->actorUserId < 0) {
            throw new \InvalidArgumentException('Invalid actor context');
        }
        $request->getMethod();
    }

    private function hasNativeCalendarMetadata(string $module): bool
    {
        try {
            return $this->crudService->getMetadataRepository()->findModule($module)->hasCalendar;
        } catch (ModuleNotFoundException | \UnexpectedValueException $e) {
            error_log('[RecordCalendarApiController::hasNativeCalendarMetadata] ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Maps thrown domain exceptions to PSR-7 JSON responses.
     */
    private function handleException(\Throwable $e): ResponseInterface
    {
        return $this->handleApiException($this->psr17, $e);
    }
}
