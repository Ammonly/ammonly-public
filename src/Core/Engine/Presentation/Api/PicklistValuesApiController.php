<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\CreatePicklistValueDto;
use App\Core\Engine\Application\Dto\UpdatePicklistValueDto;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PicklistValuePersistenceHelper;
use App\Core\Engine\Application\Service\PicklistValuesApplicationService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\Dto\DeletePicklistValueRequestDto;
use App\Core\Engine\Presentation\Api\Dto\ReorderPicklistValuesRequestDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Picklist Values Management REST and HTMX API Controller.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class PicklistValuesApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_SYSTEM_PICKLIST = 'System picklist values cannot be modified.';
    private const string MOD_PICKLISTS = 'system_picklists';

    private PicklistValuesApplicationService $picklistService;
    private RequestValidationService $validationService;

    public function __construct(
        object $repoOrPdo,
        private Psr17Factory $psr17,
        ?PicklistValuePersistenceHelper $helper = null,
        ?string $tablePrefix = null,
        ?object $queueRepo = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?object $auditRepo = null,
    ) {
        $this->picklistService = PicklistValuesApplicationService::fromWiring(
            $repoOrPdo,
            $helper,
            $tablePrefix,
            $queueRepo,
            $auditRepo
        );
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Lists all values for a specific picklist. */
    public function list(
        int|string $id = 0,
        int|string|null $picklistId = null,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($ctx, self::MOD_PICKLISTS)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }
        $targetId = (int) ($picklistId ?? $id);

        return $this->jsonResponse([
            'success' => true,
            'data'    => $this->picklistService->listByPicklistId($targetId),
        ]);
    }

    /** Creates a new picklist value. */
    public function create(
        ServerRequestInterface $request,
        int|string $id = 0,
        ?PermissionContext $context = null,
        int|string|null $picklistId = null,
    ): ResponseInterface {
        $targetId = (int) ($picklistId ?? $id);
        $ctxOrErr = $this->guardPicklistMutation($request, $context, 'create', $targetId);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $valResult = $this->validationService->validateRequest($request, CreatePicklistValueDto::class);
        if (!$valResult->isValid() || !($valResult->dto instanceof CreatePicklistValueDto)) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => $valResult->getFirstError() ?? 'Invalid picklist value payload.',
            ], 422);
        }
        $outcome = $this->picklistService->createValue($targetId, $valResult->dto, $ctxOrErr);

        return $outcome['error'] !== null
            ? $this->jsonResponse(['success' => false, 'error' => $outcome['error']], 422)
            : $this->jsonResponse(['success' => true, 'data' => $outcome['data'] ?? []], 201);
    }

    /** Updates an existing picklist value. */
    public function update(
        ServerRequestInterface $request,
        int|string $id = 0,
        int|string $valId = 0,
        int|string|null $picklistId = null,
        int|string|null $valueId = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $actualPicklistId = (int) ($picklistId ?? $id);
        $actualValueId = (int) ($valueId ?? $valId);
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canAction($ctx, 'edit', self::MOD_PICKLISTS)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }

        return $this->executeValidatedUpdate($request, $actualPicklistId, $actualValueId, $ctx);
    }

    private function executeValidatedUpdate(
        ServerRequestInterface $request,
        int $picklistId,
        int $valueId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, UpdatePicklistValueDto::class);
        $dto = $valResult->dto instanceof UpdatePicklistValueDto ? $valResult->dto : null;
        if ($this->picklistService->isSystemPicklist($picklistId)) {
            $outcome = $this->picklistService->updateSystemPicklistStageMetadata($picklistId, $valueId, $dto, $ctx);
        } elseif (!$valResult->isValid() || $dto === null) {
            $outcome = [
                'status' => 422,
                'error'  => $valResult->getFirstError() ?? 'Invalid picklist value payload.',
            ];
        } else {
            $outcome = $this->picklistService->updateCustomPicklistValue($picklistId, $valueId, $dto, $ctx);
        }

        return $outcome['error'] !== null
            ? $this->jsonResponse(['success' => false, 'error' => $outcome['error']], $outcome['status'])
            : $this->jsonResponse(['success' => true]);
    }

    /** Deletes a picklist value with optional record value reassignment. */
    public function delete(
        ServerRequestInterface $request,
        int|string $id = 0,
        int|string $valId = 0,
        int|string|null $picklistId = null,
        int|string|null $valueId = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $actualPicklistId = (int) ($picklistId ?? $id);
        $actualValueId = (int) ($valueId ?? $valId);
        $ctxOrErr = $this->guardPicklistMutation($request, $context, 'delete', $actualPicklistId);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $currentRecord = $this->picklistService->findValue($actualValueId, $actualPicklistId);
        $isProtected = PicklistValuesApplicationService::isProtectedValue($currentRecord);
        $valResult = ($currentRecord && !$isProtected)
            ? $this->validationService->validateRequest($request, DeletePicklistValueRequestDto::class)
            : null;
        $dto = $valResult !== null && $valResult->isValid() && $valResult->dto instanceof DeletePicklistValueRequestDto
            ? $valResult->dto : null;
        if ($isProtected || !$currentRecord || $dto === null) {
            return $this->buildDeleteErrorResponse($currentRecord, $isProtected, $valResult?->getFirstError());
        }

        return $this->jsonResponse(
            $this->picklistService->enqueueDeletion(
                $actualPicklistId,
                $actualValueId,
                $currentRecord,
                $dto->reassignToValueId
            )
        );
    }

    /** @param array<string, mixed>|null $currentRecord */
    private function buildDeleteErrorResponse(
        ?array $currentRecord,
        bool $isProtected,
        ?string $validationError,
    ): ResponseInterface {
        if ($isProtected) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => PicklistValuesApplicationService::ERR_PROTECTED_VALUE,
            ], 403);
        }
        if ($currentRecord === null) {
            return $this->jsonResponse(['success' => false, 'error' => 'Picklist value not found.'], 404);
        }

        return $this->jsonResponse([
            'success' => false,
            'error'   => $validationError ?? 'Invalid reassignment target.',
        ], 422);
    }

    /** Reorders picklist values based on array of IDs. */
    public function reorder(
        ServerRequestInterface $request,
        int|string $id = 0,
        int|string|null $picklistId = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $actualPicklistId = (int) ($picklistId ?? $id);
        $ctxOrErr = $this->guardPicklistMutation($request, $context, 'edit', $actualPicklistId);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }

        $valResult = $this->validationService->validateRequest($request, ReorderPicklistValuesRequestDto::class);
        if (!$valResult->isValid() || !($valResult->dto instanceof ReorderPicklistValuesRequestDto)) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => $valResult->getFirstError() ?? 'Order array is required.',
            ], 422);
        }

        $this->picklistService->reorderValues($actualPicklistId, $valResult->dto->order);

        return $this->jsonResponse(['success' => true]);
    }

    private function guardPicklistMutation(
        ServerRequestInterface $request,
        ?PermissionContext $context,
        string $action,
        int $picklistId,
    ): PermissionContext|ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        $deniedMsg = null;
        if ($this->permissionGuard === null || !$this->permissionGuard->canAction($ctx, $action, self::MOD_PICKLISTS)) {
            $deniedMsg = self::ERR_ACCESS_DENIED;
        } elseif ($this->picklistService->isSystemPicklist($picklistId)) {
            $deniedMsg = self::ERR_SYSTEM_PICKLIST;
        }

        return $deniedMsg !== null ? $this->jsonResponse(['success' => false, 'error' => $deniedMsg], 403) : $ctx;
    }

    private function resolveContext(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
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

    /** @param array<string, mixed> $payload */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        return $this->buildJsonResponse($this->psr17, $payload, $status);
    }
}
