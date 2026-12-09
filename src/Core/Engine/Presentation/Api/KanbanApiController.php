<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\Kanban\KanbanProcessBoardEnricher;
use App\Core\Engine\Application\Service\Kanban\KanbanProcessMoveService;
use App\Core\Engine\Application\Service\KanbanBoardQueryService;
use App\Core\Engine\Application\Service\KanbanStatusTransitionService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Engine\Presentation\Api\Dto\KanbanStatusUpdateRequestDto;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Universal Kanban Board REST API Controller.
 *
 * Enforces fail-closed CBAC (`canView`, `canAction`, `canField`, `canRecord`) and lock invariants.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class KanbanApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_MODULE_NOT_SUPPORTED = 'Module does not support Kanban view.';
    private const string ERR_RECORD_NOT_FOUND = 'Record not found.';
    private const string ERR_STATUS_REQUIRED = 'Target status key is required.';

    private Psr17Factory $psr17;
    private KanbanBoardQueryService $queryService;
    private KanbanStatusTransitionService $transitionService;
    private KanbanProcessBoardEnricher $boardEnricher;
    private KanbanProcessMoveService $processMoveService;
    private RequestValidationService $validationService;

    public function __construct(
        object $pdo,
        ?object $calculatorOrRollup = null,
        ?Psr17Factory $psr17 = null,
        ?KanbanBoardQueryService $queryService = null,
        ?KanbanStatusTransitionService $transitionService = null,
        private ?PermissionGuard $guard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->psr17 = $psr17 ?? new Psr17Factory();
        $this->queryService = $queryService
            ?? EnginePresentationWiringFactory::createKanbanBoardQueryService($pdo, $this->guard);
        $this->transitionService = $transitionService
            ?? EnginePresentationWiringFactory::createKanbanStatusTransitionService(
                $pdo,
                $calculatorOrRollup,
                $this->guard
            );
        $this->boardEnricher = EnginePresentationWiringFactory::createKanbanProcessBoardEnricher($pdo);
        $this->processMoveService = EnginePresentationWiringFactory::createKanbanProcessMoveService($pdo);
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    public function actionKanbanData(
        string $module,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $normMod = strtolower(str_replace('-', '_', $module));
        $ctxOrErr = $this->authorizeKanbanView($request, $context, $normMod);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $scope = EngineViewScopeDto::fromQueryParams($normMod, $request?->getQueryParams() ?? []);
        $data = $this->queryService->fetchBoardData($normMod, $ctxOrErr, $this->guard, $scope);
        if ($data === null) {
            return $this->jsonError($this->psr17, self::ERR_MODULE_NOT_SUPPORTED, 400);
        }

        $modConfig = $this->queryService->resolveModuleConfig($normMod);

        return $this->jsonSuccess($this->psr17, $this->boardEnricher->enrichBoardPayload($data, $modConfig, $scope));
    }

    private function authorizeKanbanView(
        ?ServerRequestInterface $request,
        ?PermissionContext $context,
        string $normMod
    ): PermissionContext|ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_UNAUTHENTICATED, 401);
        }

        return ($this->guard !== null && $this->guard->canView($ctx, $normMod, $normMod))
            ? $ctx
            : $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
    }

    public function actionUpdateStatus(
        ServerRequestInterface $request,
        string $module,
        int $id,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $normMod = strtolower(str_replace('-', '_', $module));
        $ctx = $this->resolveContext($request, $context);
        $config = $this->queryService->resolveModuleConfig($normMod);
        $preErr = ($ctx === null || !$ctx->isAuthenticated())
            ? $this->jsonError($this->psr17, self::ERR_UNAUTHENTICATED, 401)
            : $this->guardStatusUpdatePreconditions($normMod, $ctx, $config);
        if ($preErr !== null) {
            return $preErr;
        }
        assert($ctx instanceof PermissionContext);
        $valResult = $this->validationService->validateRequest($request, KanbanStatusUpdateRequestDto::class);
        $dto = $valResult->getDto();
        if (!$valResult->isValid() || !($dto instanceof KanbanStatusUpdateRequestDto) || $dto->status === '') {
            return $this->jsonError($this->psr17, self::ERR_STATUS_REQUIRED, 422);
        }
        /** @var array<string, mixed> $config */
        $record = $this->fetchRecord($config, $id, $ctx);
        $recErr = $this->guardTargetRecordEditable($record, $normMod, $ctx);

        try {
            $response = $recErr ?? $this->executeValidatedMove($config, $normMod, $id, $dto, $record ?? [], $ctx);
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->psr17, $e, $request);
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $record
     */
    private function executeValidatedMove(
        array $config,
        string $normMod,
        int $id,
        KanbanStatusUpdateRequestDto $dto,
        array $record,
        PermissionContext $ctx,
    ): ResponseInterface {
        $newStatus = $dto->status;
        $reason = $dto->transitionReason !== null && $dto->transitionReason !== '' ? $dto->transitionReason : null;
        $gatePayload = $this->processMoveService->evaluateMoveGates(
            $config, $normMod, $id, $newStatus, $reason, $record
        );
        if ($gatePayload !== null) {
            return $this->buildJsonResponse($this->psr17, [
                'success' => false,
                'error'   => (string) ($gatePayload['message'] ?? 'Transition blocked.'),
                'data'    => $gatePayload,
            ], 422);
        }

        $result = $this->transitionService->updateStatus($config, $normMod, $id, $newStatus, $ctx, $this->guard);
        if (!$result['success']) {
            return $this->jsonError($this->psr17, self::ERR_RECORD_NOT_FOUND, 404);
        }

        $processState = $this->processMoveService->persistEnrichedStageState(
            $config,
            $normMod,
            $id,
            $newStatus,
            $reason,
            $record
        );

        return $this->jsonSuccess($this->psr17, array_merge([
            'module'     => $normMod,
            'record_id'  => $id,
            'new_status' => $newStatus,
            'rollup'     => $result['rollup'],
        ], $processState));
    }

    /** @param array<string, mixed>|null $config */
    private function guardStatusUpdatePreconditions(
        string $module,
        PermissionContext $ctx,
        ?array $config
    ): ?ResponseInterface {
        $statusCol = (string) ($config['status_col'] ?? '');

        return match (true) {
            $this->guard === null
                || !$this->guard->canView($ctx, $module, $module)
                || !$this->guard->canAction($ctx, 'edit', $module)
                => $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403),
            $config === null => $this->jsonError($this->psr17, self::ERR_MODULE_NOT_SUPPORTED, 400),
            $statusCol === '' || !$this->guard->canField($ctx, $module, $statusCol, 'write')
                => $this->jsonError($this->psr17, 'Access denied: write permission denied for status field.', 403),
            default => null,
        };
    }

    /** @param array<string, mixed>|null $record */
    private function guardTargetRecordEditable(
        ?array $record,
        string $module,
        PermissionContext $ctx
    ): ?ResponseInterface {
        return match (true) {
            $record === null => $this->jsonError($this->psr17, self::ERR_RECORD_NOT_FOUND, 404),
            (int) ($record['is_locked'] ?? 0) === 1
                => $this->jsonError($this->psr17, 'Access denied: record is locked and cannot be modified.', 403),
            $this->guard === null || !$this->guard->canRecord($ctx, $record + ['module_name' => $module], 'edit')
                => $this->jsonError($this->psr17, 'Access denied to update record.', 403),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>|null
     */
    private function fetchRecord(array $config, int $id, PermissionContext $ctx): ?array
    {
        return $this->queryService->findRecord((string) ($config['table'] ?? ''), $id, $ctx);
    }

    private function resolveContext(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        if ($request === null) {
            return null;
        }
        $attr = $request->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : $this->contextFactory?->createFromRequest($request);
    }
}
