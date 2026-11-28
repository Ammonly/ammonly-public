<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Dto\CreateAccessDefinitionDto;
use App\Core\Access\Application\Dto\CreateAccessRuleDto;
use App\Core\Access\Application\Dto\UpdateAccessDefinitionDto;
use App\Core\Access\Application\Dto\UpdateAccessDefinitionModuleDto;
use App\Core\Access\Application\Service\AccessDefinitionService;
use App\Core\Access\Application\Service\AccessDefinitionServiceInterface;
use App\Core\Access\Domain\Model\AccessEntity;
use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Access Definition REST API Controller.
 *
 * Exposes endpoints for managing named access definitions, module access levels, and scoping rules
 * with centralized DTO validation, fail-close CBAC, and CrossTierBoundaryGuard enforcement.
 *
 * @package App\Core\Access\Presentation\Api
 */
final readonly class AccessDefinitionApiController
{
    private const string CONTENT_TYPE = 'Content-Type';
    private const string APP_JSON = 'application/json';
    private const string ERR_AUTH = 'Authentication required.';
    private const string ERR_DENIED = 'Insufficient capability permissions for access management.';
    private const string ERR_VALIDATION = 'Validation failed.';

    private RequestValidationService $validator;

    public function __construct(
        private AccessDefinitionServiceInterface $service,
        private PermissionContextFactory $contextFactory,
        private ResponseFactoryInterface $responseFactory,
        private ?PermissionGuard $permissionGuard = null,
        ?RequestValidationService $validator = null
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'view');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $data = array_map(
            static fn(AccessEntity $a): array => $a->toArray(),
            $resolved['service']->getAllDefinitions()
        );

        return $this->jsonResponse(['success' => true, 'data' => $data]);
    }

    public function detail(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'view');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $definition = $resolved['service']->getDefinitionById($id);
        if ($definition === null) {
            return $this->jsonResponse(['success' => false, 'error' => 'Access definition not found.'], 404);
        }

        return $this->jsonResponse(['success' => true, 'data' => $definition->toArray()]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'create');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $validation = $this->validator->validateRequest($request, CreateAccessDefinitionDto::class);
        if (!$validation->isValid || !$validation->dto instanceof CreateAccessDefinitionDto) {
            return $this->validationErrorResponse($validation->errors);
        }

        return $this->executeCreate($validation->dto, $resolved['context'], $resolved['service']);
    }

    public function update(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'edit');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $validation = $this->validator->validateRequest($request, UpdateAccessDefinitionDto::class);
        if (!$validation->isValid || !$validation->dto instanceof UpdateAccessDefinitionDto) {
            return $this->validationErrorResponse($validation->errors);
        }

        return $this->executeUpdate($id, $validation->dto, $resolved['context'], $resolved['service']);
    }

    public function delete(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'delete');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $success = $resolved['service']->deleteDefinition($id);

        return $this->jsonResponse(['success' => $success], $success ? 200 : 404);
    }

    public function modules(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'view');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $data = [];
        foreach ($resolved['service']->getAccessModules($id) as $mod => $lvl) {
            $data[] = [
                'module_name'  => $mod,
                'access_level' => $lvl->value,
                'level_label'  => $lvl->label(),
            ];
        }

        return $this->jsonResponse(['success' => true, 'data' => $data]);
    }

    public function updateModule(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'edit');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $validation = $this->validator->validateRequest($request, UpdateAccessDefinitionModuleDto::class);
        if (!$validation->isValid || !$validation->dto instanceof UpdateAccessDefinitionModuleDto) {
            return $this->validationErrorResponse($validation->errors);
        }

        return $this->executeUpdateModule($id, $validation->dto, $resolved['context'], $resolved['service']);
    }

    public function rules(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'view');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $params = $request->getQueryParams();
        $module = isset($params['module']) && is_string($params['module']) && trim($params['module']) !== ''
            ? trim($params['module'])
            : null;
        $data = array_map(
            static fn(AccessRule $r): array => $r->toArray(),
            $resolved['service']->getAccessRules($id, $module)
        );

        return $this->jsonResponse(['success' => true, 'data' => $data]);
    }

    public function createRule(ServerRequestInterface $request, int $id): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'create');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $validation = $this->validator->validateRequest($request, CreateAccessRuleDto::class);
        if (!$validation->isValid || !$validation->dto instanceof CreateAccessRuleDto) {
            return $this->validationErrorResponse($validation->errors);
        }

        return $this->executeCreateRule($id, $validation->dto, $resolved['context'], $resolved['service']);
    }

    public function deleteRule(ServerRequestInterface $request, int $id, int $ruleId): ResponseInterface
    {
        $resolved = $this->authorizeAndResolveService($request, 'delete');
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        if ($id <= 0 || $ruleId <= 0) {
            return $this->jsonResponse(['success' => false, 'error' => 'Invalid identifier.'], 400);
        }

        return $this->executeDeleteRule($resolved['service'], $id, $ruleId);
    }

    private function executeCreate(
        CreateAccessDefinitionDto $dto,
        PermissionContext $context,
        AccessDefinitionServiceInterface $fallbackService
    ): ResponseInterface {
        $service = $this->resolveBodyTierService($dto->resolveRequestedTier(), $context, $fallbackService);
        if ($service === null) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_DENIED], 403);
        }
        $entity = $service->createDefinition($dto->toPayload(), $context->actorUserId);

        return $this->jsonResponse(['success' => true, 'data' => $entity->toArray()], 201);
    }

    private function executeUpdate(
        int $id,
        UpdateAccessDefinitionDto $dto,
        PermissionContext $context,
        AccessDefinitionServiceInterface $fallbackService
    ): ResponseInterface {
        $service = $this->resolveBodyTierService($dto->resolveRequestedTier(), $context, $fallbackService);
        if ($service === null) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_DENIED], 403);
        }
        try {
            $entity = $service->updateDefinition($id, $dto->toPayload());

            return $this->jsonResponse(['success' => true, 'data' => $entity->toArray()]);
        } catch (InvalidArgumentException $e) {
            $status = str_contains(strtolower($e->getMessage()), 'not found') ? 404 : 422;

            return $this->jsonResponse(['success' => false, 'error' => $e->getMessage()], $status);
        }
    }

    private function executeUpdateModule(
        int $id,
        UpdateAccessDefinitionModuleDto $dto,
        PermissionContext $context,
        AccessDefinitionServiceInterface $fallbackService
    ): ResponseInterface {
        $service = $this->resolveBodyTierService($dto->resolveRequestedTier(), $context, $fallbackService);
        if ($service === null) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_DENIED], 403);
        }
        $batchModules = $dto->cleanModules();
        if ($batchModules === [] && ($dto->moduleName === null || $dto->moduleName === '')) {
            return $this->validationErrorResponse([
                'module_name' => ['Either module_name or non-empty modules list is required.'],
            ]);
        }
        if ($batchModules !== []) {
            $service->setAccessModuleLevelsBatch($id, $batchModules, $dto->accessLevel, $context->actorUserId);
        } else {
            $service->setAccessModuleLevel($id, (string) $dto->moduleName, $dto->accessLevel, $context->actorUserId);
        }

        return $this->jsonResponse(['success' => true]);
    }

    private function executeCreateRule(
        int $id,
        CreateAccessRuleDto $dto,
        PermissionContext $context,
        AccessDefinitionServiceInterface $fallbackService
    ): ResponseInterface {
        $service = $this->resolveBodyTierService($dto->resolveRequestedScope(), $context, $fallbackService);
        if ($service === null) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_DENIED], 403);
        }
        $rule = $service->createAccessRule($dto->toPayload($id), $context->actorUserId);

        return $this->jsonResponse(['success' => true, 'data' => $rule->toArray()], 201);
    }

    private function executeDeleteRule(
        AccessDefinitionServiceInterface $service,
        int $accessId,
        int $ruleId
    ): ResponseInterface {
        $rule = $service->getAccessRuleById($ruleId);
        if ($rule === null || $rule->accessId !== $accessId) {
            return $this->jsonResponse(['success' => false, 'error' => 'Access rule not found.'], 404);
        }
        $success = $service->deleteAccessRule($ruleId, $accessId);

        return $this->jsonResponse(['success' => $success], $success ? 200 : 404);
    }

    /** @return array{context: PermissionContext, service: AccessDefinitionServiceInterface}|ResponseInterface */
    private function authorizeAndResolveService(ServerRequestInterface $request, string $mode): array|ResponseInterface
    {
        $context = $this->contextFactory->createFromRequest($request);
        if (!$context->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_AUTH], 401);
        }
        $params = $request->getQueryParams();
        $rawTier = $params['tier'] ?? $params['level'] ?? $params['scope'] ?? null;
        $tierParam = is_string($rawTier) ? $rawTier : null;
        $service = $this->hasCapability($context, $mode)
            ? $this->resolveServiceForTier($tierParam, $context)
            : null;
        if ($service === null) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_DENIED], 403);
        }

        return ['context' => $context, 'service' => $service];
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

    private function resolveBodyTierService(
        ?string $requestedTier,
        PermissionContext $context,
        AccessDefinitionServiceInterface $fallbackService
    ): ?AccessDefinitionServiceInterface {
        if ($requestedTier === null || trim($requestedTier) === '') {
            return $fallbackService;
        }

        return $this->resolveServiceForTier($requestedTier, $context);
    }

    private function resolveServiceForTier(
        ?string $requestedTier,
        PermissionContext $context
    ): ?AccessDefinitionServiceInterface {
        try {
            $safeTier = CrossTierBoundaryGuard::assertAndResolveLevel($requestedTier, $context);
            if ($safeTier !== null && $safeTier !== '' && $this->service instanceof AccessDefinitionService) {
                return $this->service->forTier($safeTier);
            }

            return $this->service;
        } catch (PermissionDeniedException) {
            return null;
        }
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

        $response = $this->responseFactory->createResponse($status)
            ->withHeader(self::CONTENT_TYPE, self::APP_JSON);
        $response->getBody()->write(json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $response;
    }
}
