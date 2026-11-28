<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\InventoryFieldRepositoryInterface;
use App\Core\Engine\Presentation\Api\Dto\InventoryFieldPayloadDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Inventory Fields Management API Controller.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class InventoryFieldsApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validationService;

    public function __construct(
        private InventoryFieldRepositoryInterface $inventoryFieldRepo,
        private InventoryApplicationService $inventoryService,
        private Psr17Factory $psr17,
        private ?PermissionGuard $guard = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Lists inventory fields for a module. */
    public function list(
        int $moduleId,
        ?PermissionContext $context = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctxOrErr = $this->guardBuilderAccess($context, $request);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }

        return $this->buildJsonResponse($this->psr17, [
            'success' => true,
            'data'    => $this->inventoryFieldRepo->findByModule($moduleId),
        ]);
    }

    /** Adds a new inventory field to a module. */
    public function create(
        ServerRequestInterface $request,
        int $moduleId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctxOrErr = $this->guardBuilderAccess($context, $request);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $dtoOrErr = $this->validateInventoryPayload($request);
        if ($dtoOrErr instanceof ResponseInterface) {
            return $dtoOrErr;
        }

        return $this->runInventoryMutation(function () use ($moduleId, $dtoOrErr, $ctxOrErr): ResponseInterface {
            $id = $this->inventoryService->addInventoryField($moduleId, $dtoOrErr->toPayloadArray(), $ctxOrErr);

            return $this->buildJsonResponse($this->psr17, ['success' => true, 'data' => ['id' => $id]], 201);
        }, $dtoOrErr->fieldKey);
    }

    /** Updates an inventory field. */
    public function update(
        ServerRequestInterface $request,
        int $fieldId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctxOrErr = $this->guardBuilderAccess($context, $request);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $dtoOrErr = $this->validateInventoryPayload($request);
        if ($dtoOrErr instanceof ResponseInterface) {
            return $dtoOrErr;
        }

        return $this->runInventoryMutation(function () use ($fieldId, $dtoOrErr, $ctxOrErr): ResponseInterface {
            $this->inventoryService->updateInventoryField($fieldId, $dtoOrErr->toPayloadArray(), $ctxOrErr);

            return $this->buildJsonResponse($this->psr17, ['success' => true]);
        }, $dtoOrErr->fieldKey);
    }

    private function validateInventoryPayload(
        ServerRequestInterface $request
    ): InventoryFieldPayloadDto|ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, InventoryFieldPayloadDto::class);
        $dto = $valResult->getDto();

        return ($valResult->isValid() && $dto instanceof InventoryFieldPayloadDto)
            ? $dto
            : $this->buildJsonResponse($this->psr17, [
                'success' => false,
                'error'   => $valResult->getFirstError() ?? 'Invalid inventory field payload.',
            ], 422);
    }

    /** @param callable(): ResponseInterface $action */
    private function runInventoryMutation(callable $action, ?string $fieldKey): ResponseInterface
    {
        try {
            if ($fieldKey !== null && $fieldKey !== '') {
                SqlIdentifierValidator::assertIdentifier($fieldKey);
            }

            return $action();
        } catch (Exception $e) {
            return $this->buildJsonResponse($this->psr17, [
                'success' => false,
                'error'   => DatabaseErrorSanitizer::sanitizeMessage($e),
            ], 400);
        }
    }

    /** Deletes an inventory field. */
    public function delete(
        int $fieldId,
        ?PermissionContext $context = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctxOrErr = $this->guardBuilderAccess($context, $request);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }

        try {
            $this->inventoryService->deleteInventoryField($fieldId, $ctxOrErr);
            return $this->buildJsonResponse($this->psr17, ['success' => true]);
        } catch (Exception $e) {
            return $this->buildJsonResponse($this->psr17, [
                'success' => false,
                'error'   => DatabaseErrorSanitizer::sanitizeMessage($e),
            ], 400);
        }
    }

    private function guardBuilderAccess(
        ?PermissionContext $context,
        ?ServerRequestInterface $request
    ): PermissionContext|ResponseInterface {
        $ctx = $this->resolveContext($context, $request);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->buildJsonResponse($this->psr17, [
                'success' => false,
                'error'   => 'Authentication required.',
            ], 401);
        }
        if ($this->guard === null || !$this->guard->canTool($ctx, 'module_builder')) {
            return $this->buildJsonResponse($this->psr17, [
                'success' => false,
                'error'   => 'Forbidden: module_builder permission is required.',
            ], 403);
        }

        return $ctx;
    }

    private function resolveContext(
        ?PermissionContext $context,
        ?ServerRequestInterface $request
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        $attr = $request?->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : null;
    }
}
