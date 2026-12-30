<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\CompleteCalendarFollowupRequestDto;
use App\Core\Engine\Application\Dto\RescheduleCalendarEventRequestDto;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Application\Service\CalendarQuickRescheduleService;
use App\Core\RecordWidget\Application\Service\GtdFollowupCadenceService;
use App\Core\RecordWidget\Application\Service\RecordMentionNoteService;
use App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/**
 * Dedicated REST API sub-controller for 360° Timeline Calendar GTD completion/follow-up
 * (`POST /api/v1/engine/calendar/{id}/complete-and-followup`) and quick rescheduling
 * (`POST /api/v1/engine/calendar/{id}/reschedule`) with zero direct DB/SQL imports.
 */
final readonly class RecordCalendarCadenceApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTH = 'Authentication required.';
    private const string ERR_FORBIDDEN = 'Forbidden.';
    private const string ERR_CAL_NOT_FOUND = 'Calendar event not found.';

    private ResponseFactoryInterface $factory;
    private RequestValidationService $validationService;
    private CalendarQuickRescheduleService $rescheduleService;

    public function __construct(
        private RecordTimelineAggregatorService $timelineService,
        private GtdFollowupCadenceService $cadenceService,
        RecordMentionNoteService $noteService,
        ?ResponseFactoryInterface $factory = null,
        private ?PermissionGuard $guard = null,
        ?RequestValidationService $validationService = null,
        ?CalendarQuickRescheduleService $rescheduleService = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->rescheduleService = $rescheduleService ?? new CalendarQuickRescheduleService(
            $this->timelineService->getPdo(),
            null,
            $this->guard,
            $this->cadenceService,
            $noteService
        );
    }

    public function actionCompleteAndFollowup(
        ServerRequestInterface $request,
        int $eventId,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        $dtoOrError = $this->prepareFollowupExecution($request, $eventId, $context, $tablePrefix);
        if ($dtoOrError instanceof ResponseInterface) {
            return $dtoOrError;
        }
        try {
            $result = $this->cadenceService->completeAndScheduleNext(
                $eventId,
                $dtoOrError->toPayload(),
                $context->getAuditActorUserId(),
                $tablePrefix,
                $context,
                $this->guard
            );
            $response = $result === null
                ? $this->jsonError($this->factory, self::ERR_CAL_NOT_FOUND, 404)
                : $this->jsonSuccess($this->factory, $result);
        } catch (PermissionDeniedException $e) {
            error_log('[RecordCalendarCadenceApiController] Follow-up denied: ' . $e->getMessage());
            $response = $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        } catch (InvalidArgumentException $e) {
            error_log('[RecordCalendarCadenceApiController] Invalid follow-up payload: ' . $e->getMessage());
            $response = $this->jsonValidation($this->factory, [
                'followup_start_date' => ['Invalid follow-up schedule date.'],
            ]);
        }

        return $response;
    }

    public function actionRescheduleCalendar(
        ServerRequestInterface $request,
        int $eventId,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        $dtoOrError = $this->prepareRescheduleExecution($request, $context);
        if ($dtoOrError instanceof ResponseInterface) {
            return $dtoOrError;
        }

        try {
            $result = $this->rescheduleService->rescheduleEvent(
                $eventId,
                $dtoOrError->startDate,
                $dtoOrError->endDate !== '' ? $dtoOrError->endDate : null,
                $dtoOrError->reasonNote,
                $context,
                $tablePrefix,
                $this->guard
            );
            $response = $result === null
                ? $this->jsonError($this->factory, self::ERR_CAL_NOT_FOUND, 404)
                : $this->jsonSuccess($this->factory, $result);
        } catch (PermissionDeniedException $e) {
            error_log('[RecordCalendarCadenceApiController] Reschedule denied: ' . $e->getMessage());
            $response = $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        } catch (InvalidArgumentException $e) {
            error_log('[RecordCalendarCadenceApiController] Invalid reschedule payload: ' . $e->getMessage());
            $response = $this->jsonValidation($this->factory, ['start_date' => ['Invalid reschedule date bounds.']]);
        }

        return $response;
    }

    private function prepareRescheduleExecution(
        ServerRequestInterface $request,
        PermissionContext $context,
    ): RescheduleCalendarEventRequestDto|ResponseInterface {
        $authError = $this->guardCalendarEditAuth($context);
        if ($authError !== null) {
            return $authError;
        }
        $validation = $this->validationService->validateRequest($request, RescheduleCalendarEventRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid()
            || !$dto instanceof RescheduleCalendarEventRequestDto
            || !$dto->hasValidDateBounds()) {
            $errors = $validation->getErrors() ?: ['start_date' => ['Invalid calendar reschedule date range.']];

            return $this->jsonValidation($this->factory, $errors);
        }

        return $dto;
    }

    private function prepareFollowupExecution(
        ServerRequestInterface $request,
        int $eventId,
        PermissionContext $context,
        ?string $tablePrefix,
    ): CompleteCalendarFollowupRequestDto|ResponseInterface {
        $authError = $this->guardCalendarEditAuth($context);
        if ($authError !== null) {
            return $authError;
        }
        $validation = $this->validationService->validateRequest($request, CompleteCalendarFollowupRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || $dto === null || !$dto->hasValidFollowupDate()) {
            $errors = $validation->getErrors() ?: ['followup_start_date' => ['Invalid followup_start_date format.']];

            return $this->jsonValidation($this->factory, $errors);
        }

        return $this->guardCalendarFollowupTarget($eventId, $dto, $context, $tablePrefix) ?? $dto;
    }

    private function guardCalendarEditAuth(PermissionContext $context): ?ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->factory, self::ERR_UNAUTH, 401);
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary('calendar', $context);
        } catch (PermissionDeniedException $e) {
            error_log('[RecordCalendarCadenceApiController] Calendar tier boundary denied: ' . $e->getMessage());

            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        return ($this->guard !== null && $this->guard->canAction($context, 'edit', 'calendar'))
            ? null
            : $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
    }

    private function guardCalendarFollowupTarget(
        int $eventId,
        CompleteCalendarFollowupRequestDto $dto,
        PermissionContext $context,
        ?string $tablePrefix,
    ): ?ResponseInterface {
        if ($this->guard === null) {
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }
        $event = $this->cadenceService->findCalendarEvent($eventId, $tablePrefix);
        if ($event === null || (int) ($event['special_access'] ?? 0) !== 1) {
            return $this->jsonError($this->factory, self::ERR_CAL_NOT_FOUND, 404);
        }
        $canMutate = (int) ($event['is_locked'] ?? 0) !== 1
            && $this->guard->canRecord($context, $event + ['module_name' => 'calendar'], 'edit')
            && (!$dto->requestsFollowup() || $this->guard->canAction($context, 'create', 'calendar'));

        return ($canMutate && $this->canPostOutcomeToLinkedTarget($event, $dto, $context, $tablePrefix))
            ? null
            : $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
    }

    /** @param array<string, mixed> $event */
    private function canPostOutcomeToLinkedTarget(
        array $event,
        CompleteCalendarFollowupRequestDto $dto,
        PermissionContext $context,
        ?string $tablePrefix,
    ): bool {
        $linked = $dto->outcomeNote !== '' ? $this->cadenceService->extractLinkedTarget($event) : null;
        if ($linked === null) {
            return true;
        }
        if ($this->guard === null) {
            return false;
        }
        $row = $this->timelineService->findModuleRecord($linked['module'], $linked['id'], $tablePrefix);

        return $row !== null && (int) ($row['special_access'] ?? 0) === 1
            && $this->guard->canRecord($context, $row + ['module_name' => $linked['module']], 'read');
    }
}
