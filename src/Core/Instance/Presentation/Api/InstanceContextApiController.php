<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Dto\SwitchInstanceDto;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Instance Context REST API Controller.
 *
 * Provides Panel-only endpoints for retrieving active instances and switching application context
 * with centralized CBAC authorization and RequestValidationService DTO validation.
 *
 * @package App\Core\Instance\Presentation\Api
 */
final readonly class InstanceContextApiController
{
    private const string MODULE_SERVER_INSTANCES = 'server_instances';
    private const string TOOL_SYSTEM_SETTINGS = 'system_settings';

    private RequestValidationService $validationService;

    /**
     * @param InstanceContextManagerInterface $contextManager    Context manager service.
     * @param ResponseFactoryInterface        $responseFactory   PSR-7 response factory.
     * @param PermissionGuard|null            $permissionGuard   Repository-backed central CBAC guard (fail-close).
     * @param RequestValidationService|null   $validationService Central DTO validation service.
     * @param PermissionContextFactory|null   $contextFactory    Optional fallback request context factory.
     */
    public function __construct(
        private InstanceContextManagerInterface $contextManager,
        private ResponseFactoryInterface $responseFactory,
        private ?PermissionGuard $permissionGuard = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Returns list of available user instances and current active context.
     *
     * @param ServerRequestInterface|null $request Optional incoming HTTP request carrying permission_context.
     * @param PermissionContext|null      $context Optional explicit caller permission context.
     * @return ResponseInterface JSON response.
     */
    public function actionList(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $denied = $this->authorizePanelRequest($request, $context, 'read');
        if ($denied !== null) {
            return $denied;
        }

        $activeInstance = $this->contextManager->getActiveInstance();
        $instances = $this->contextManager->getAllActiveInstances();

        $instancesData = [];
        foreach ($instances as $inst) {
            $instancesData[] = $inst->toArray();
        }

        return $this->createJsonResponse([
            'success' => true,
            'data'    => [
                'active_id' => $activeInstance !== null ? $activeInstance->id : 0,
                'active'    => $activeInstance?->toArray(),
                'is_remote' => $this->contextManager->isRemote(),
                'instances' => $instancesData,
            ],
        ]);
    }

    /**
     * Switches active instance context after authenticating Panel CBAC and validating SwitchInstanceDto.
     *
     * @param ServerRequestInterface $request Incoming HTTP request with JSON body.
     * @param PermissionContext|null $context Optional explicit caller permission context.
     * @return ResponseInterface JSON response.
     */
    public function actionSwitch(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $denied = $this->authorizePanelRequest($request, $context, 'switch');
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validationService->validateRequest($request, SwitchInstanceDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof SwitchInstanceDto) {
            return $this->createJsonResponse([
                'success' => false,
                'error'   => 'Invalid instance switch payload.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        $success = $this->contextManager->switchToInstance($dto->resolvedInstanceId());

        return $this->createJsonResponse([
            'success' => $success,
            'data'    => [
                'active_id' => $this->contextManager->getActiveInstanceId() ?? 0,
                'is_remote' => $this->contextManager->isRemote(),
            ],
        ], $success ? 200 : 400);
    }

    private function authorizePanelRequest(
        ?ServerRequestInterface $request,
        ?PermissionContext $context,
        string $mode,
    ): ?ResponseInterface {
        $ctx = $this->resolvePermissionContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->createJsonResponse([
                'success' => false,
                'error'   => 'Authentication required.',
            ], 401);
        }

        $actorTier = AppTier::tryFromTierId($ctx->actorTierId);
        if ($actorTier === null || !$actorTier->isPanel()) {
            return $this->createJsonResponse([
                'success' => false,
                'error'   => 'Forbidden: Panel tier context is required.',
            ], 403);
        }

        return $this->hasInstanceCapability($ctx, $mode)
            ? null
            : $this->createJsonResponse([
                'success' => false,
                'error'   => 'Access denied to server instances context.',
            ], 403);
    }

    private function hasInstanceCapability(PermissionContext $ctx, string $mode): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        if (
            $this->permissionGuard->canTool($ctx, self::MODULE_SERVER_INSTANCES)
            || $this->permissionGuard->canTool($ctx, self::TOOL_SYSTEM_SETTINGS)
        ) {
            return true;
        }

        return $mode === 'read'
            ? ($this->permissionGuard->canView($ctx, self::MODULE_SERVER_INSTANCES)
                || $this->permissionGuard->canAction($ctx, 'read', self::MODULE_SERVER_INSTANCES))
            : ($this->permissionGuard->canAction($ctx, 'switch', self::MODULE_SERVER_INSTANCES)
                || $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_SERVER_INSTANCES));
    }

    private function resolvePermissionContext(
        ?ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?PermissionContext {
        if ($context !== null || $request === null) {
            return $context;
        }

        $attr = $request->getAttribute('permission_context');

        return $attr instanceof PermissionContext
            ? $attr
            : $this->contextFactory?->createFromRequest($request);
    }

    /**
     * Helper to create PSR-7 JSON response.
     *
     * @param array<string, mixed> $data   Data to encode.
     * @param int                  $status HTTP status code.
     * @return ResponseInterface PSR-7 response.
     */
    private function createJsonResponse(array $data, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write((string) json_encode($data, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json; charset=UTF-8');
    }
}
