<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Dto\BulkUpdateModuleAccessLevelDto;
use App\Core\Access\Application\Dto\CreateAccessRuleDto;
use App\Core\Access\Application\Dto\UpdateModuleAccessLevelDto;
use App\Core\Access\Application\Service\AccessManagerServiceInterface;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Access Management REST API Controller.
 *
 * Exposes endpoints for managing module access levels, explicit sharing rules, and fast-lookup cache
 * with centralized DTO validation, fail-close CBAC, and 4-tier CrossTierBoundaryGuard enforcement.
 *
 * @package App\Core\Access\Presentation\Api
 */
final readonly class AccessApiController
{
    use ApiResponseTrait;

    private const string ERR_AUTH = 'Authentication required';
    private const string ERR_DENIED = 'Access denied.';
    private const string ERR_VALIDATION = 'Validation failed.';

    private RequestValidationService $validator;

    public function __construct(
        private AccessManagerServiceInterface $accessManager,
        private PermissionContextFactory $contextFactory,
        private ResponseFactoryInterface $responseFactory,
        private ?PermissionGuard $permissionGuard = null,
        ?RequestValidationService $validator = null
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function matrix(?ServerRequestInterface $request = null): ResponseInterface
    {
        if ($request === null) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_AUTH], 401);
        }
        $auth = $this->authorizeWithScope($request, 'view');
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }

        return $this->jsonResponse([
            'success' => true,
            'data'    => $this->accessManager->getModuleMatrix($auth['scope']),
        ]);
    }

    public function userAccessMatrix(ServerRequestInterface $request, int $userId): ResponseInterface
    {
        $scopeOrError = $this->validateUserAccess($request, $userId);
        if ($scopeOrError instanceof ResponseInterface) {
            return $scopeOrError;
        }

        return $this->jsonResponse([
            'success' => true,
            'data'    => $this->accessManager->getUserAccessMatrix($userId, $scopeOrError),
        ]);
    }

    public function updateModuleLevel(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->authorizeWithScope($request, 'edit');
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $validation = $this->validator->validateRequest($request, UpdateModuleAccessLevelDto::class);
        if (!$validation->isValid || !$validation->dto instanceof UpdateModuleAccessLevelDto) {
            return $this->validationErrorResponse($validation->errors);
        }

        return $this->executeUpdateModuleLevel($validation->dto, $auth['context'], $auth['scope']);
    }

    public function bulkUpdateModuleLevel(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->authorizeWithScope($request, 'edit');
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $validation = $this->validator->validateRequest($request, BulkUpdateModuleAccessLevelDto::class);
        if (!$validation->isValid || !$validation->dto instanceof BulkUpdateModuleAccessLevelDto) {
            return $this->validationErrorResponse($validation->errors);
        }

        return $this->executeBulkUpdateModuleLevel($validation->dto, $auth['context'], $auth['scope']);
    }

    public function listRules(ServerRequestInterface $request, string $moduleName): ResponseInterface
    {
        $auth = $this->authorizeWithScope($request, 'view');
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }

        return $this->jsonResponse([
            'success' => true,
            'data'    => $this->accessManager->getModuleRules($moduleName, $auth['scope']),
        ]);
    }

    public function createRule(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->authorizeWithScope($request, 'create');
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $validation = $this->validator->validateRequest($request, CreateAccessRuleDto::class);
        if (!$validation->isValid || !$validation->dto instanceof CreateAccessRuleDto) {
            return $this->validationErrorResponse($validation->errors);
        }

        return $this->executeCreateRule($validation->dto, $auth['context'], $auth['scope']);
    }

    public function deleteRule(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $auth = $this->authorizeWithScope($request, 'delete');
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $success = $this->accessManager->deleteRule($id, $auth['scope']);

        return $this->jsonResponse(['success' => $success], $success ? 200 : 404);
    }

    public function recompile(ServerRequestInterface $request): ResponseInterface
    {
        $auth = $this->authorizeWithScope($request, 'edit');
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $this->accessManager->recompileAll($auth['scope']);

        return $this->jsonResponse([
            'success' => true,
            'message' => 'Materialized access permissions recompiled successfully.',
            'scope'   => $auth['scope'],
        ]);
    }

    private function executeUpdateModuleLevel(
        UpdateModuleAccessLevelDto $dto,
        PermissionContext $context,
        ?string $queryScope
    ): ResponseInterface {
        $scope = $this->resolveBodyScope($dto->resolveRequestedScope(), $context, $queryScope);
        if ($scope instanceof ResponseInterface) {
            return $scope;
        }
        $newLevel = $this->accessManager->updateModuleLevel(
            $dto->moduleName,
            $dto->accessLevel,
            $context->actorUserId > 0 ? $context->actorUserId : null,
            $scope
        );

        return $this->jsonResponse([
            'success' => true,
            'data'    => [
                'module_name'  => $dto->moduleName,
                'access_level' => $newLevel->value,
                'level_label'  => $newLevel->label(),
                'scope'        => $scope,
            ],
        ]);
    }

    private function executeBulkUpdateModuleLevel(
        BulkUpdateModuleAccessLevelDto $dto,
        PermissionContext $context,
        ?string $queryScope
    ): ResponseInterface {
        $scope = $this->resolveBodyScope($dto->resolveRequestedScope(), $context, $queryScope);
        if ($scope instanceof ResponseInterface) {
            return $scope;
        }
        $count = $this->accessManager->bulkUpdateModuleLevels(
            $dto->accessLevel,
            $dto->cleanModules(),
            $context->actorUserId > 0 ? $context->actorUserId : null,
            $scope
        );

        return $this->jsonResponse([
            'success' => true,
            'data'    => [
                'access_level'  => $dto->accessLevel,
                'updated_count' => $count,
                'scope'         => $scope,
            ],
        ]);
    }

    private function executeCreateRule(
        CreateAccessRuleDto $dto,
        PermissionContext $context,
        ?string $queryScope
    ): ResponseInterface {
        if ($dto->subjectType !== 'all' && ($dto->subjectId === null || $dto->subjectId <= 0)) {
            return $this->validationErrorResponse([
                'subject_id' => ['Field subject_id is required when subject_type is not all.'],
            ]);
        }
        $scope = $this->resolveBodyScope($dto->resolveRequestedScope(), $context, $queryScope);
        if ($scope instanceof ResponseInterface) {
            return $scope;
        }
        $rule = $this->accessManager->createRule(
            $dto->toPayload(),
            $context->actorUserId > 0 ? $context->actorUserId : null,
            $scope
        );

        return $this->jsonResponse(['success' => true, 'data' => $rule->toArray()], 201);
    }

    private function validateUserAccess(ServerRequestInterface $request, int $userId): ResponseInterface|string|null
    {
        $context = $this->contextFactory->createFromRequest($request);
        $result = match (true) {
            !$context->isAuthenticated() => $this->jsonResponse(['success' => false, 'error' => self::ERR_AUTH], 401),
            $userId <= 0 => $this->jsonResponse(['success' => false, 'error' => 'Invalid user identifier.'], 400),
            $context->actorUserId !== $userId && !$this->hasCapability($context, 'view')
                => $this->jsonResponse(['success' => false, 'error' => self::ERR_DENIED], 403),
            default => null,
        };
        if ($result instanceof ResponseInterface) {
            return $result;
        }
        $scope = $this->resolveQueryScope($request, $context);

        return $scope instanceof ResponseInterface
            ? $this->jsonResponse(['success' => false, 'error' => self::ERR_DENIED], 403)
            : $scope;
    }

    /** @return array{context: PermissionContext, scope: ?string}|ResponseInterface */
    private function authorizeWithScope(ServerRequestInterface $request, string $mode): array|ResponseInterface
    {
        $context = $this->contextFactory->createFromRequest($request);
        if (!$context->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_AUTH], 401);
        }
        $allowed = $this->hasCapability($context, $mode);
        $scope = $allowed ? $this->resolveQueryScope($request, $context) : null;
        if (!$allowed || $scope instanceof ResponseInterface) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_DENIED], 403);
        }

        return ['context' => $context, 'scope' => $scope];
    }

    private function hasCapability(PermissionContext $context, string $mode): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $mode === 'view'
            ? ($this->permissionGuard->canView($context, 'matrix', 'access')
                || $this->permissionGuard->canView($context, 'access'))
            : $this->permissionGuard->canAction($context, $mode, 'access');
    }

    private function resolveQueryScope(
        ServerRequestInterface $request,
        PermissionContext $context
    ): ResponseInterface|string|null {
        $raw = \App\Core\Engine\Application\Service\SystemLevelResolver::extractRequestTier($request);

        return $this->enforceBoundary(is_string($raw) ? $raw : null, $context);
    }

    private function resolveBodyScope(
        ?string $requestedScope,
        PermissionContext $context,
        ?string $fallbackScope
    ): ResponseInterface|string|null {
        if ($requestedScope === null || trim($requestedScope) === '') {
            return $fallbackScope;
        }

        return $this->enforceBoundary($requestedScope, $context);
    }

    private function enforceBoundary(?string $requestedScope, PermissionContext $context): ResponseInterface|string|null
    {
        try {
            $safe = CrossTierBoundaryGuard::assertAndResolveLevel($requestedScope, $context);
        } catch (PermissionDeniedException) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_DENIED], 403);
        }
        if ($safe === null || trim($safe) === '') {
            return null;
        }

        return AppTier::tryFromProfile($safe)?->value;
    }

    /** @param array<string, array<int, string>> $errors */
    private function validationErrorResponse(array $errors): ResponseInterface
    {
        return $this->jsonResponse([
            'success' => false,
            'error'   => self::ERR_VALIDATION,
            'errors'  => $errors,
        ], 422);
    }

    /** @param array<string, mixed> $data */
    private function jsonResponse(array $data, int $status = 200): ResponseInterface
    {
        $isSuccess = isset($data['success']) ? (bool) $data['success'] : ($status >= 200 && $status < 300);
        $envelope = array_merge(['success' => $isSuccess, 'data' => $data['data'] ?? []], $data);
        $envelope['success'] = $isSuccess;

        return $this->buildJsonResponse($this->responseFactory, $envelope, $status);
    }
}
