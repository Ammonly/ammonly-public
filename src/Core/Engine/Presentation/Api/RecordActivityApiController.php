<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\CompleteCalendarFollowupRequestDto;
use App\Core\Engine\Application\Dto\PostQuickNoteRequestDto;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordWidget\Application\Service\GtdFollowupCadenceService;
use App\Core\RecordWidget\Application\Service\RecordHealthScoreCalculator;
use App\Core\RecordWidget\Application\Service\RecordMentionNoteService;
use App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller for unified 360-degree Record Activity Stream, `@mention` quick notes,
 * Record Health Score evaluation, and GTD Task Cadence follow-up scheduling.
 *
 * Strictly adheres to Presentation Layer DI purity (zero PDO / raw SQL imports).
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class RecordActivityApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTH = 'Authentication required.';
    private const string ERR_FORBIDDEN = 'Forbidden.';
    private const string ERR_NOT_FOUND = 'Record not found.';

    private ResponseFactoryInterface $factory;
    private RequestValidationService $validationService;

    public function __construct(
        private RecordTimelineAggregatorService $timelineService,
        private RecordMentionNoteService $noteService,
        private RecordHealthScoreCalculator $healthCalculator,
        private GtdFollowupCadenceService $cadenceService,
        ?ResponseFactoryInterface $factory = null,
        private ?PermissionGuard $guard = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * `GET /api/v1/engine/{module}/{id}/activity-stream`
     */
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
        $health = $tablePrefix !== null
            ? $this->healthCalculator->calculate($module, $record, $tablePrefix)
            : $this->healthCalculator->calculate($module, $record);

        return $this->jsonSuccess($this->factory, [
            'module' => $module, 'record_id' => $id, 'entries' => $entries, 'health' => $health,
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

    /**
     * `POST /api/v1/engine/{module}/{id}/quick-note`
     */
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

    /**
     * `POST /api/v1/engine/calendar/{id}/complete-and-followup`
     */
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

        $response = null;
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
                ? $this->jsonError($this->factory, 'Calendar event not found.', 404)
                : $this->jsonSuccess($this->factory, $result);
        } catch (PermissionDeniedException $e) {
            error_log('[RecordActivityApiController] Follow-up denied: ' . $e->getMessage());
            $response = $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        } catch (InvalidArgumentException $e) {
            error_log('[RecordActivityApiController] Invalid follow-up payload: ' . $e->getMessage());
            $response = $this->jsonValidation($this->factory, [
                'followup_start_date' => ['Invalid follow-up schedule date.'],
            ]);
        }

        return $response;
    }

    private function prepareFollowupExecution(
        ServerRequestInterface $request,
        int $eventId,
        PermissionContext $context,
        ?string $tablePrefix,
    ): CompleteCalendarFollowupRequestDto|ResponseInterface {
        $authError = $this->guardFollowupAuth($context);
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

    private function guardFollowupAuth(PermissionContext $context): ?ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->factory, self::ERR_UNAUTH, 401);
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary('calendar', $context);
        } catch (PermissionDeniedException $e) {
            error_log('[RecordActivityApiController] Calendar tier boundary denied: ' . $e->getMessage());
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
            return $this->jsonError($this->factory, 'Calendar event not found.', 404);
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
        if ($dto->outcomeNote === '') {
            return true;
        }
        $linked = $this->cadenceService->extractLinkedTarget($event);

        return $linked === null || $this->canReadLinkedTarget($linked['module'], $linked['id'], $context, $tablePrefix);
    }

    private function canReadLinkedTarget(
        string $mod,
        int $id,
        PermissionContext $context,
        ?string $tablePrefix,
    ): bool {
        if ($this->guard === null) {
            return false;
        }
        $row = $this->timelineService->findModuleRecord($mod, $id, $tablePrefix);
        if ($row === null || (int) ($row['special_access'] ?? 0) !== 1) {
            return false;
        }

        return $this->guard->canRecord($context, $row + ['module_name' => $mod], 'read');
    }

    /**
     * @return array<string, mixed>|ResponseInterface
     */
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
