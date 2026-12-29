<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use Closure;
use App\Modules\Panel\Automation\Checklist\Application\DTO\ChangeChecklistStageRequestDto;
use App\Modules\Panel\Automation\Checklist\Application\DTO\QuickCreateChecklistItemRequestDto;
use App\Modules\Panel\Automation\Checklist\Application\DTO\ReorderChecklistItemsRequestDto;
use App\Modules\Panel\Automation\Checklist\Application\DTO\ToggleChecklistItemRequestDto;
use App\Modules\Panel\Automation\Checklist\Application\DTO\UpdateChecklistNoteRequestDto;
use App\Modules\Panel\Automation\Checklist\Application\Service\ChecklistDesignerService;
use App\Modules\Panel\Automation\Checklist\Application\Service\ChecklistToggleService;
use App\Modules\Panel\Automation\Checklist\Presentation\Factory\ChecklistApiControllerFactory;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for Checklist Designer (`/api/v1/engine/checklist/*`)
 * and runtime record Checklist actions (`/api/v1/engine/{module}/{id}/checklist*`).
 *
 * @package App\Modules\Panel\Automation\Checklist\Presentation\Api
 */
final readonly class ChecklistApiController
{
    use ApiResponseTrait;

    private RequestValidationService $requestValidator;
    private ChecklistCrossTierProxy $remoteProxy;

    public function __construct(
        private ChecklistToggleService $toggleService,
        private ChecklistDesignerService $designerService,
        private Psr17Factory $psr17,
        ?RequestValidationService $requestValidator = null,
        ?ChecklistCrossTierProxy $remoteProxy = null
    ) {
        $this->requestValidator = $requestValidator ?? new RequestValidationService();
        $this->remoteProxy = $remoteProxy
            ?? new ChecklistCrossTierProxy(guard: $this->toggleService->getPermissionGuard());
    }

    public static function fromEngineApi(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory
    ): ?self {
        return ChecklistApiControllerFactory::fromEngineApi($engineApi, $factory);
    }

    /**
     * Dispatches any `/api/v1/engine/...checklist...` route, returning null when path does not match.
     */
    public function tryDispatch(
        string $path,
        ServerRequestInterface $request,
        PermissionContext $context
    ): ?ResponseInterface {
        $method = $request->getMethod();

        if (str_starts_with($path, '/api/v1/engine/checklist/')) {
            return match ([$path, $method]) {
                ['/api/v1/engine/checklist/designer', 'GET']      => $this->actionDesigner($request, $context),
                ['/api/v1/engine/checklist/quick-create', 'POST'] => $this->actionQuickCreate($request, $context),
                ['/api/v1/engine/checklist/reorder', 'POST']      => $this->actionReorder($request, $context),
                default                                           => null,
            };
        }

        if (preg_match('#^/api/v1/engine/([a-z0-9_]+)/(\d+)/checklist(?:/(.*))?$#', $path, $m) === 1) {
            return $this->dispatchRecordChecklistRoute($request, $m[1], (int) $m[2], $m[3] ?? '', $context);
        }

        return null;
    }

    public function actionDesigner(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        return $this->guardAndDispatch(function () use ($request, $context): ResponseInterface {
            $query = $request->getQueryParams();
            $targetModule = isset($query['target_module']) ? (string) $query['target_module'] : null;
            $stageField = isset($query['stage_field']) ? (string) $query['stage_field'] : null;
            $recordId = isset($query['record_id']) && is_numeric($query['record_id'])
                ? (int) $query['record_id']
                : null;
            $data = $this->remoteProxy->designerGetOrLocal(
                $request,
                $context,
                '/engine/checklist/designer',
                ['target_module' => $targetModule, 'stage_field' => $stageField, 'record_id' => $recordId],
                fn(?string $tier): array => $this->designerService->getDesignerPayload(
                    $targetModule,
                    $stageField,
                    $recordId,
                    $context,
                    $tier
                )
            );

            return $this->jsonSuccess($this->psr17, $data);
        });
    }

    public function actionQuickCreate(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        return $this->dispatchWithDto(
            $request,
            QuickCreateChecklistItemRequestDto::class,
            function (QuickCreateChecklistItemRequestDto $dto) use ($request, $context): ResponseInterface {
                $payload = $this->buildQuickCreatePayload($dto);
                $data = $this->remoteProxy->designerPostOrLocal(
                    $request,
                    $context,
                    'create',
                    '/engine/checklist/quick-create',
                    $payload,
                    fn(?string $tier): array => $this->designerService->quickCreateItem($payload, $context, $tier),
                    $dto->tier
                );

                return $this->jsonSuccess($this->psr17, $data, 201);
            }
        );
    }

    public function actionReorder(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        return $this->dispatchWithDto(
            $request,
            ReorderChecklistItemsRequestDto::class,
            function (ReorderChecklistItemsRequestDto $dto) use ($request, $context): ResponseInterface {
                $data = $this->remoteProxy->designerPostOrLocal(
                    $request,
                    $context,
                    'update',
                    '/engine/checklist/reorder',
                    ['target_module' => $dto->targetModule, 'items' => $dto->items],
                    fn(?string $tier): array => $this->designerService->reorderItems(
                        $dto->targetModule,
                        $dto->items,
                        $context,
                        $tier
                    )
                );

                return $this->jsonSuccess($this->psr17, $data);
            }
        );
    }

    public function actionGetRecordChecklist(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        PermissionContext $context
    ): ResponseInterface {
        return $this->guardAndDispatch(function () use ($request, $moduleName, $recordId, $context): ResponseInterface {
            $state = $this->remoteProxy->recordGetOrLocal(
                $request,
                $context,
                $moduleName,
                sprintf('/engine/%s/%d/checklist', $moduleName, $recordId),
                fn(?string $tier): array => $this->toggleService->getRecordState(
                    $moduleName,
                    $recordId,
                    $context,
                    $tier
                )
            );

            return $this->jsonSuccess($this->psr17, $state);
        });
    }

    public function actionToggleItem(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        int $checklistId,
        PermissionContext $context
    ): ResponseInterface {
        return $this->dispatchWithDto(
            $request,
            ToggleChecklistItemRequestDto::class,
            fn(ToggleChecklistItemRequestDto $dto): ResponseInterface => $this->jsonSuccess(
                $this->psr17,
                $this->remoteProxy->recordPostOrLocal(
                    $request,
                    $context,
                    $moduleName,
                    sprintf('/engine/%s/%d/checklist/%d/toggle', $moduleName, $recordId, $checklistId),
                    ['completed' => $dto->completed, 'note' => $dto->note],
                    fn(?string $tier): array => $this->toggleService->toggleItem(
                        $moduleName, $recordId, $checklistId, $dto->completed, $dto->note, $context, $tier
                    )
                )
            )
        );
    }

    public function actionUpdateNote(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        int $checklistId,
        PermissionContext $context
    ): ResponseInterface {
        return $this->dispatchWithDto(
            $request,
            UpdateChecklistNoteRequestDto::class,
            fn(UpdateChecklistNoteRequestDto $dto): ResponseInterface => $this->jsonSuccess(
                $this->psr17,
                $this->remoteProxy->recordPostOrLocal(
                    $request,
                    $context,
                    $moduleName,
                    sprintf('/engine/%s/%d/checklist/%d/note', $moduleName, $recordId, $checklistId),
                    ['note' => $dto->note],
                    fn(?string $tier): array => $this->toggleService->saveNote(
                        $moduleName, $recordId, $checklistId, $dto->note, $context, $tier
                    )
                )
            )
        );
    }

    public function actionChangeStage(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        PermissionContext $context
    ): ResponseInterface {
        return $this->dispatchWithDto(
            $request,
            ChangeChecklistStageRequestDto::class,
            fn(ChangeChecklistStageRequestDto $dto): ResponseInterface => $this->jsonSuccess(
                $this->psr17,
                $this->remoteProxy->recordPostOrLocal(
                    $request,
                    $context,
                    $moduleName,
                    sprintf('/engine/%s/%d/checklist/stage', $moduleName, $recordId),
                    [
                        'stage_field'      => $dto->stageField,
                        'stage_value'      => $dto->stageValue,
                        'confirm_warnings' => $dto->confirmWarnings,
                    ],
                    fn(?string $tier): array => $this->toggleService->changeStage(
                        $moduleName,
                        $recordId,
                        $dto->stageField,
                        $dto->stageValue,
                        $dto->confirmWarnings,
                        $context,
                        $tier
                    )
                )
            )
        );
    }

    /** @return array<string, mixed> */
    private function buildQuickCreatePayload(QuickCreateChecklistItemRequestDto $dto): array
    {
        return [
            'target_module'         => $dto->targetModule,
            'stage_field'           => $dto->stageField,
            'stage_value'           => $dto->stageValue,
            'name'                  => $dto->name,
            'enforcement_mode'      => $dto->enforcementMode,
            'weight'                => $dto->weight,
            'parent_id'             => $dto->parentId,
            'depends_on_id'         => $dto->dependsOnId,
            'hint_text'             => $dto->hintText,
            'stage_hint_text'       => $dto->stageHintText,
            'visibility_conditions' => $dto->visibilityConditions,
            'completion_conditions' => $dto->completionConditions,
        ];
    }

    private function dispatchRecordChecklistRoute(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        string $subPath,
        PermissionContext $context
    ): ResponseInterface {
        $method = $request->getMethod();
        if ($subPath === '' && $method === 'GET') {
            return $this->actionGetRecordChecklist($request, $moduleName, $recordId, $context);
        }
        if ($subPath === 'stage' && in_array($method, ['PATCH', 'POST'], true)) {
            return $this->actionChangeStage($request, $moduleName, $recordId, $context);
        }

        $chkId = preg_match('#^(\d+)/(toggle|note)$#', $subPath, $sub) === 1 ? (int) $sub[1] : 0;
        $action = $sub[2] ?? '';

        return match (true) {
            $chkId > 0 && $action === 'toggle' && $method === 'POST'
                => $this->actionToggleItem($request, $moduleName, $recordId, $chkId, $context),
            $chkId > 0 && $action === 'note' && in_array($method, ['PATCH', 'POST'], true)
                => $this->actionUpdateNote($request, $moduleName, $recordId, $chkId, $context),
            default => $this->psr17->createResponse(405),
        };
    }

    /**
     * @template TDto of object
     * @param class-string<TDto> $dtoClass
     * @param Closure(TDto): ResponseInterface $callback
     */
    private function dispatchWithDto(
        ServerRequestInterface $request,
        string $dtoClass,
        Closure $callback
    ): ResponseInterface {
        $validation = $this->requestValidator->validateRequest($request, $dtoClass);
        if (!$validation->isValid || $validation->dto === null) {
            return $this->jsonValidation($this->psr17, $validation->errors);
        }

        $dto = $validation->dto;

        return $this->guardAndDispatch(static fn(): ResponseInterface => $callback($dto));
    }

    /** @param Closure(): ResponseInterface $callback */
    private function guardAndDispatch(Closure $callback): ResponseInterface
    {
        try {
            return $callback();
        } catch (
            ModuleNotFoundException | RecordNotFoundException | PermissionDeniedException
            | ValidationException | InvalidArgumentException | RemoteInstanceApiException $e
        ) {
            return $this->mapDomainException($e);
        }
    }

    private function mapDomainException(
        ModuleNotFoundException|RecordNotFoundException|PermissionDeniedException
        |ValidationException|InvalidArgumentException|RemoteInstanceApiException $e
    ): ResponseInterface {
        if ($e instanceof InvalidArgumentException) {
            error_log('[ChecklistApiController] Invalid argument: ' . $e->getMessage());

            return $this->jsonValidation($this->psr17, ['general' => ['Invalid checklist request parameters.']]);
        }

        if ($e instanceof RemoteInstanceApiException) {
            error_log('[ChecklistApiController] Remote tier error: ' . $e->getMessage());
            $code = $e->getCode();
            $status = ($code >= 400 && $code < 500) ? $code : 502;

            return $this->jsonError($this->psr17, 'Cross-tier checklist request failed.', $status);
        }

        return $this->handleApiException($this->psr17, $e);
    }
}
