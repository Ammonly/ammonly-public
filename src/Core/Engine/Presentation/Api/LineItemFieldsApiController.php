<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LineItemsApplicationService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\Dto\LineItemFieldPayloadDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Line Item Fields Management API Controller.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class LineItemFieldsApiController
{
    use ApiResponseTrait;

    private LineItemsApplicationService $lineItemsService;
    private RequestValidationService $validationService;

    public function __construct(
        object $lineItemFieldRepo,
        ?LineItemsApplicationService $lineItemsService = null,
        private Psr17Factory $psr17 = new Psr17Factory(),
        private ?PermissionGuard $guard = null,
        ?RequestValidationService $validationService = null,
    ) {
        if ($lineItemsService !== null) {
            $this->lineItemsService = $lineItemsService;
        } elseif ($lineItemFieldRepo instanceof LineItemsApplicationService) {
            $this->lineItemsService = $lineItemFieldRepo;
        } else {
            throw new \InvalidArgumentException('LineItemsApplicationService instance is required.');
        }
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Lists line-item fields for a module. */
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
            'data'    => $this->lineItemsService->getLineItemFields($moduleId),
        ]);
    }

    /** Adds a new line-item field to a module. */
    public function create(
        ServerRequestInterface $request,
        int $moduleId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctxOrErr = $this->guardBuilderAccess($context, $request);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $dtoOrErr = $this->validateLineItemPayload($request);
        if ($dtoOrErr instanceof ResponseInterface) {
            return $dtoOrErr;
        }

        return $this->runLineItemMutation(function () use ($moduleId, $dtoOrErr, $ctxOrErr): ResponseInterface {
            $id = $this->lineItemsService->addLineItemField($moduleId, $dtoOrErr->toPayloadArray(), $ctxOrErr);

            return $this->buildJsonResponse($this->psr17, ['success' => true, 'data' => ['id' => $id]], 201);
        }, $dtoOrErr->fieldKey);
    }

    /** Updates a line-item field. */
    public function update(
        ServerRequestInterface $request,
        int $fieldId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctxOrErr = $this->guardBuilderAccess($context, $request);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $dtoOrErr = $this->validateLineItemPayload($request);
        if ($dtoOrErr instanceof ResponseInterface) {
            return $dtoOrErr;
        }

        return $this->runLineItemMutation(function () use ($fieldId, $dtoOrErr, $ctxOrErr): ResponseInterface {
            $this->lineItemsService->updateLineItemField($fieldId, $dtoOrErr->toPayloadArray(), $ctxOrErr);

            return $this->buildJsonResponse($this->psr17, ['success' => true]);
        }, $dtoOrErr->fieldKey);
    }

    private function validateLineItemPayload(
        ServerRequestInterface $request
    ): LineItemFieldPayloadDto|ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, LineItemFieldPayloadDto::class);
        $dto = $valResult->getDto();

        return ($valResult->isValid() && $dto instanceof LineItemFieldPayloadDto)
            ? $dto
            : $this->buildJsonResponse($this->psr17, [
                'success' => false,
                'error'   => $valResult->getFirstError() ?? 'Invalid line item field payload.',
            ], 422);
    }

    /** @param callable(): ResponseInterface $action */
    private function runLineItemMutation(callable $action, ?string $fieldKey): ResponseInterface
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

    /** Deletes a line-item field. */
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
            $this->lineItemsService->deleteLineItemField($fieldId, $ctxOrErr);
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
