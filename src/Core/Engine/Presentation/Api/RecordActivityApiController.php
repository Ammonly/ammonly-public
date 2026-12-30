<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\MarkTimelineReadRequestDto;
use App\Core\Engine\Application\Dto\PostQuickNoteRequestDto;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Application\Service\CalendarQuickRescheduleService;
use App\Core\RecordWidget\Application\Service\GtdFollowupCadenceService;
use App\Core\RecordWidget\Application\Service\RecordHealthScoreCalculator;
use App\Core\RecordWidget\Application\Service\RecordMentionNoteService;
use App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService;
use App\Core\RecordWidget\Application\Service\RecordTimelineReadStateService;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/**
 * REST API controller for unified 360-degree Record Activity Stream, `@mention` quick notes,
 * per-record timeline read watermarks, Record Health Score evaluation, and Calendar GTD/reschedule
 * delegation. Strictly adheres to Presentation Layer DI purity (zero PDO / raw SQL imports).
 */
final readonly class RecordActivityApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTH = 'Authentication required.';
    private const string ERR_FORBIDDEN = 'Forbidden.';
    private const string ERR_NOT_FOUND = 'Record not found.';

    private ResponseFactoryInterface $factory;
    private RequestValidationService $validationService;
    private RecordTimelineReadStateService $readStateService;
    private RecordCalendarCadenceApiController $calendarCadenceApi;

    public function __construct(
        private RecordTimelineAggregatorService $timelineService,
        private RecordMentionNoteService $noteService,
        private RecordHealthScoreCalculator $healthCalculator,
        GtdFollowupCadenceService $cadenceService,
        ?ResponseFactoryInterface $factory = null,
        private ?PermissionGuard $guard = null,
        ?RequestValidationService $validationService = null,
        ?RecordTimelineReadStateService $readStateService = null,
        ?CalendarQuickRescheduleService $rescheduleService = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->readStateService = $readStateService
            ?? new RecordTimelineReadStateService($this->timelineService->getPdo());
        $this->calendarCadenceApi = new RecordCalendarCadenceApiController(
            $this->timelineService,
            $cadenceService,
            $this->noteService,
            $this->factory,
            $this->guard,
            $this->validationService,
            $rescheduleService
        );
    }

    /** `GET /api/v1/engine/{module}/{id}/activity-stream` */
    public function actionActivityStream(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        $recordOrError = $this->guardModuleView($context, $module)
            ?? $this->requireAuthorizedParentRecord($module, $id, $context, $tablePrefix);
        if ($recordOrError instanceof ResponseInterface) {
            return $recordOrError;
        }

        $q = $request->getQueryParams();
        if (isset($q['autocomplete_mention']) && is_string($q['autocomplete_mention'])) {
            return $this->handleMentionAutocomplete($q['autocomplete_mention'], $context, $tablePrefix);
        }

        return $this->buildActivityStreamResponse($q, $module, $id, $recordOrError, $context, $tablePrefix);
    }

    /** `POST /api/v1/engine/{module}/{id}/mark-timeline-read` */
    public function actionMarkTimelineRead(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        $recordOrError = $this->guardModuleView($context, $module)
            ?? $this->requireAuthorizedParentRecord($module, $id, $context, $tablePrefix);
        if ($recordOrError instanceof ResponseInterface) {
            return $recordOrError;
        }

        $validation = $this->validationService->validateRequest($request, MarkTimelineReadRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof MarkTimelineReadRequestDto) {
            return $this->jsonValidation($this->factory, $validation->getErrors());
        }

        $actorId = $context->getAuditActorUserId() > 0 ? $context->getAuditActorUserId() : $context->actorUserId;
        $stamp = $this->readStateService->markRead($module, $id, $actorId, $tablePrefix, $dto->upToTimestamp);

        return $this->jsonSuccess($this->factory, [
            'module'       => $module,
            'record_id'    => $id,
            'last_read_at' => $stamp,
            'unread_count' => 0,
        ]);
    }

    /** `POST /api/v1/engine/calendar/{id}/complete-and-followup` */
    public function actionCompleteAndFollowup(
        ServerRequestInterface $request,
        int $eventId,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        return $this->calendarCadenceApi->actionCompleteAndFollowup($request, $eventId, $context, $tablePrefix);
    }

    /** `POST /api/v1/engine/calendar/{id}/reschedule` */
    public function actionRescheduleCalendar(
        ServerRequestInterface $request,
        int $eventId,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        return $this->calendarCadenceApi->actionRescheduleCalendar($request, $eventId, $context, $tablePrefix);
    }

    /**
     * @param array<string, mixed> $q
     * @param array<string, mixed> $record
     */
    private function buildActivityStreamResponse(
        array $q,
        string $module,
        int $id,
        array $record,
        PermissionContext $context,
        ?string $tablePrefix,
    ): ResponseInterface {
        $typeFilter = isset($q['type']) && is_string($q['type']) ? trim($q['type']) : null;
        $limit = min(100, max(1, (int) ($q['limit'] ?? 30)));
        $sources = isset($q['sources']) && is_string($q['sources']) && $q['sources'] !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $q['sources']))))
            : null;
        try {
            $entries = $this->timelineService->aggregateStream(
                $module, $id, $sources, $typeFilter, $limit, $tablePrefix, $context
            );
        } catch (PermissionDeniedException $e) {
            error_log('[RecordActivityApiController] Activity stream denied: ' . $e->getMessage());
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        $actorId = $context->getAuditActorUserId() > 0 ? $context->getAuditActorUserId() : $context->actorUserId;
        $lastReadAt = $this->readStateService->getLastReadAt($module, $id, $actorId, $tablePrefix);
        $annotated = $this->readStateService->annotateEntries($entries, $lastReadAt, $actorId);
        $health = $tablePrefix !== null
            ? $this->healthCalculator->calculate($module, $record, $tablePrefix)
            : $this->healthCalculator->calculate($module, $record);

        return $this->jsonSuccess($this->factory, [
            'module'       => $module,
            'record_id'    => $id,
            'entries'      => $annotated['entries'],
            'unread_count' => $annotated['unread_count'],
            'last_read_at' => $annotated['last_read_at'],
            'health'       => $health,
        ]);
    }

    private function handleMentionAutocomplete(
        string $query,
        PermissionContext $context,
        ?string $tablePrefix
    ): ResponseInterface {
        $canReadUsers = $this->guard !== null
            && ($this->guard->canView($context, 'module', 'users')
                || $this->guard->canView($context, 'module', 'system_users'));
        if (!$canReadUsers) {
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        return $this->jsonSuccess($this->factory, [
            'users' => $this->noteService->autocompleteUsers($query, 8, $tablePrefix, $context, $this->guard),
        ]);
    }

    /** `POST /api/v1/engine/{module}/{id}/quick-note` */
    public function actionPostQuickNote(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        $dtoOrError = $this->guardQuickNotePermissions($context, $module)
            ?? $this->validateQuickNoteDto($request, $module, $id, $context, $tablePrefix);
        if ($dtoOrError instanceof ResponseInterface) {
            return $dtoOrError;
        }
        $safeTargetUrl = $this->sanitizeRedirectTargetUrl($dtoOrError->targetUrl, "/{$module}/{$id}");
        try {
            $result = $this->noteService->postNoteWithMentions(
                $module, $id, $dtoOrError->content, $context, $safeTargetUrl, $dtoOrError->isPinned, $tablePrefix
            );

            return $this->jsonSuccess($this->factory, $result, 201);
        } catch (PermissionDeniedException $e) {
            error_log('[RecordActivityApiController] Quick note denied: ' . $e->getMessage());

            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }
    }

    private function validateQuickNoteDto(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $context,
        ?string $tablePrefix,
    ): PostQuickNoteRequestDto|ResponseInterface {
        $validation = $this->validationService->validateRequest($request, PostQuickNoteRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || $dto === null) {
            return $this->jsonValidation($this->factory, $validation->getErrors());
        }
        if ($dto->isPinned && ($this->guard === null || !$this->guard->canAction($context, 'edit', 'comments'))) {
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }
        $parentOrError = $this->requireAuthorizedParentRecord($module, $id, $context, $tablePrefix);

        return $parentOrError instanceof ResponseInterface ? $parentOrError : $dto;
    }

    /** @return array<string, mixed>|ResponseInterface */
    private function requireAuthorizedParentRecord(
        string $module,
        int $id,
        PermissionContext $context,
        ?string $tablePrefix,
    ): array|ResponseInterface {
        if ($this->guard === null) {
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }
        $record = $this->timelineService->findModuleRecord($module, $id, $tablePrefix);
        if ($record === null || (int) ($record['special_access'] ?? 0) !== 1) {
            return $this->jsonError($this->factory, self::ERR_NOT_FOUND, 404);
        }

        return $this->guard->canRecord($context, $record + ['module_name' => $module], 'read')
            ? $record
            : $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
    }

    private function sanitizeRedirectTargetUrl(?string $candidate, string $fallback): string
    {
        if ($candidate === null || trim($candidate) === '') {
            return $fallback;
        }
        $normalized = SafeRedirectPathNormalizer::normalize($candidate, $fallback);

        return preg_match('#^/(?![/\\\\])#', $normalized) === 1 ? $normalized : $fallback;
    }

    private function guardQuickNotePermissions(PermissionContext $context, string $module): ?ResponseInterface
    {
        $viewDenied = $this->guardModuleView($context, $module);
        if ($viewDenied !== null) {
            return $viewDenied;
        }

        return ($this->guard !== null && $this->guard->canAction($context, 'create', 'comments'))
            ? null
            : $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
    }

    private function guardModuleView(PermissionContext $context, string $module): ?ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->factory, self::ERR_UNAUTH, 401);
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($module, $context);
        } catch (PermissionDeniedException $e) {
            error_log('[RecordActivityApiController] Tier boundary denied: ' . $e->getMessage());
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        return ($this->guard !== null && $this->guard->canView($context, 'module', $module))
            ? null
            : $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
    }
}
