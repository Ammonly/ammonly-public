<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Middleware\OfflineModeMiddleware;
use App\Core\Updater\Service\OfflineModeService;
use App\Modules\Panel\Server\Updates\Presentation\Dto\IssueOfflinePreviewTokenRequestDto;
use App\Modules\Panel\Server\Updates\Presentation\Dto\ToggleOfflineModeRequestDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Control-Plane REST API controller for per-tier & cluster-wide administrative Offline Mode
 * and signed preview token issuance (`/api/v1/system/updates/offline*`).
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Api
 */
final readonly class SystemOfflineModeApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validator;

    public function __construct(
        private OfflineModeService $offlineService,
        private PermissionGuard $permissionGuard,
        private ResponseFactoryInterface $responseFactory,
        ?RequestValidationService $validator = null,
        private ?SudoModeMiddleware $sudoMiddleware = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
    }

    /**
     * GET /api/v1/system/updates/offline
     */
    public function status(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeRead($ctx, $request);
        if ($denied !== null) {
            return $denied;
        }

        $query = $request->getQueryParams();
        $tierParam = isset($query['tier']) && is_string($query['tier']) ? trim($query['tier']) : '';
        if ($tierParam === '') {
            return $this->jsonResponse($this->responseFactory, [
                'success' => true,
                'data'    => ['tiers' => $this->offlineService->getAllStatuses()],
            ]);
        }

        $tier = AppTier::tryFromProfile($tierParam);

        return $tier === null
            ? $this->jsonError($this->responseFactory, 'Invalid tier filter.', 422)
            : $this->jsonResponse($this->responseFactory, [
                'success' => true,
                'data'    => $this->offlineService->getStatus($tier),
            ]);
    }

    /**
     * PUT /api/v1/system/updates/offline
     */
    public function toggle(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeMutation($ctx, $request);
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($request, ToggleOfflineModeRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof ToggleOfflineModeRequestDto) {
            return $this->jsonResponse($this->responseFactory, [
                'success' => false,
                'error'   => 'Validation failed.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        return $this->runWithOptionalSudo($request, fn(): ResponseInterface => $this->applyToggle($dto));
    }

    /**
     * POST /api/v1/system/updates/offline/preview-token
     */
    public function issuePreviewToken(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $denied = $this->authorizeMutation($ctx, $request);
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($request, IssueOfflinePreviewTokenRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof IssueOfflinePreviewTokenRequestDto) {
            return $this->jsonResponse($this->responseFactory, [
                'success' => false,
                'error'   => 'Validation failed.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        $tier = AppTier::fromProfile($dto->tier);
        $token = $this->offlineService->issuePreviewToken($tier, $dto->ttlSeconds);

        return $token === ''
            ? $this->jsonError($this->responseFactory, 'Preview signing key is not configured.', 500)
            : $this->jsonResponse($this->responseFactory, [
                'success' => true,
                'data'    => [
                    'tier'                => $tier->value,
                    'cookie_name'         => OfflineModeMiddleware::PREVIEW_COOKIE_NAME,
                    'token'               => $token,
                    'ttl_seconds'         => $dto->ttlSeconds,
                    'preview_query_param' => OfflineModeMiddleware::PREVIEW_COOKIE_NAME . '=' . rawurlencode($token),
                ],
            ]);
    }

    private function applyToggle(ToggleOfflineModeRequestDto $dto): ResponseInterface
    {
        $tiers = $dto->tier === 'all' ? AppTier::cases() : [AppTier::fromProfile($dto->tier)];
        $results = [];
        try {
            foreach ($tiers as $tier) {
                $state = $dto->enabled()
                    ? $this->offlineService->enable(
                        $tier,
                        $dto->offlineMessage,
                        $dto->retryAfterSeconds,
                        $dto->ttlSeconds
                    )
                    : $this->offlineService->disable($tier);
                $state['remote_propagated'] = $this->offlineService->propagateToRemotePeerIfPaired($tier, $state);
                $results[$tier->value] = $state;
            }
        } catch (UpdaterException $e) {
            error_log('[SystemOfflineModeApiController] Offline toggle failed: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Failed to apply or propagate offline state.', 502);
        }

        return $this->jsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => $dto->tier === 'all' ? ['tiers' => $results] : $results[$dto->tier],
        ]);
    }

    /**
     * @param callable(): ResponseInterface $operation
     */
    private function runWithOptionalSudo(ServerRequestInterface $request, callable $operation): ResponseInterface
    {
        if (
            $this->sudoMiddleware === null
            || !\App\Core\Security\StepUp\Policy\HighRiskAdminSudoGate::isOperationStepUpEnabled()
        ) {
            return $operation();
        }
        $handler = new class ($operation) implements RequestHandlerInterface {
            /** @param callable(): ResponseInterface $op */
            public function __construct(private mixed $op)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->op)();
            }
        };

        return $this->sudoMiddleware->process($request, $handler);
    }

    private function authorizeRead(
        PermissionContext $ctx,
        ?ServerRequestInterface $request = null,
    ): ?ResponseInterface {
        if (!$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        if ($ctx->actorTierId !== AppTier::panel()->tierId() || !$this->hasPermittedApiKeyScope($request, false)) {
            return $this->jsonError($this->responseFactory, 'Insufficient permissions or API key scopes.', 403);
        }
        $allowed = $this->permissionGuard->canView($ctx, SystemUpdatesApiController::MODULE_NAME)
            || $this->permissionGuard->canAction($ctx, 'edit', 'server_instances')
            || $this->permissionGuard->canTool($ctx, 'server_instances');

        return $allowed ? null : $this->jsonError($this->responseFactory, 'Insufficient permissions.', 403);
    }

    private function authorizeMutation(
        PermissionContext $ctx,
        ?ServerRequestInterface $request = null,
    ): ?ResponseInterface {
        $readDenied = $this->authorizeRead($ctx, $request);
        if ($readDenied !== null) {
            return $readDenied;
        }
        if (!$this->hasPermittedApiKeyScope($request, true)) {
            return $this->jsonError($this->responseFactory, 'Insufficient API key scopes.', 403);
        }
        $allowed = $this->permissionGuard->canAction(
            $ctx,
            SystemUpdatesApiController::ACTION_APPLY,
            SystemUpdatesApiController::MODULE_NAME
        )
            || $this->permissionGuard->canAction($ctx, 'edit', 'server_instances')
            || $this->permissionGuard->canTool($ctx, 'server_instances');

        return $allowed ? null : $this->jsonError($this->responseFactory, 'Insufficient mutation permissions.', 403);
    }

    private function hasPermittedApiKeyScope(?ServerRequestInterface $request, bool $mutation): bool
    {
        $scopes = $request?->getAttribute('api_key_scopes');
        if (!is_array($scopes)) {
            return true;
        }
        $allowed = $mutation
            ? ['*', 'system:write', 'system_updates:write']
            : ['*', 'system:read', 'system:write', 'system_updates:read', 'system_updates:write'];

        return array_intersect($allowed, $scopes) !== [];
    }
}
