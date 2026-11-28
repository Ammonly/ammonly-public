<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dav\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Dav\Application\DTO\DavCreateDeviceDto;
use App\Modules\Dav\Domain\Repository\DavDeviceRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * REST API Controller for DAV Mobile and Desktop Synchronization Devices.
 *
 * Exposes endpoints for managing enrolled devices, pairing tokens, and configuration links
 * guarded by CBAC `canView`/`canAction` authorization.
 *
 * @package App\Modules\Dav\Presentation\Api
 */
final readonly class DavDeviceApiController
{
    use ApiResponseTrait;

    private RequestValidationService $requestValidator;

    public function __construct(
        private DavDeviceRepositoryInterface $deviceRepository,
        private SessionInterface $session,
        private CurrentUser $currentUser,
        private Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?RequestValidationService $requestValidator = null,
    ) {
        $this->requestValidator = $requestValidator ?? new RequestValidationService();
    }

    /**
     * Lists all enrolled devices for the currently authenticated user (sync_token masked).
     */
    public function listDevices(ServerRequestInterface $request): ResponseInterface
    {
        [$userId, $denied] = $this->authorizeDavRequest($request);
        if ($denied !== null) {
            return $denied;
        }

        $baseUrl = $this->resolveBaseUrl($request);
        $devices = $this->deviceRepository->listByUser($userId);

        $items = [];
        foreach ($devices as $device) {
            $items[] = $device->toArray($baseUrl, false);
        }

        return $this->jsonResponse($this->psr17Factory, ['data' => $items], 200);
    }

    /**
     * Creates a new device pairing enrollment (returns plaintext sync_token once).
     */
    public function createDevice(ServerRequestInterface $request): ResponseInterface
    {
        [$userId, $denied] = $this->authorizeDavRequest($request, 'create');
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->requestValidator->validateRequest($request, DavCreateDeviceDto::class);
        if (!$validation->isValid()) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['error' => 'Validation failed.', 'errors' => $validation->getErrors()],
                422
            );
        }
        $dto = $validation->getDto();
        $deviceName = $dto instanceof DavCreateDeviceDto ? $dto->device_name : '';
        $deviceType = $dto instanceof DavCreateDeviceDto ? $dto->device_type : 'ios';

        $device = $this->deviceRepository->create($userId, $deviceName, $deviceType);
        $baseUrl = $this->resolveBaseUrl($request);

        return $this->jsonResponse($this->psr17Factory, [
            'message' => 'Device enrolled successfully.',
            'data'    => $device->toArray($baseUrl, true),
        ], 201);
    }

    /**
     * Deletes and revokes an enrolled device.
     */
    public function deleteDevice(ServerRequestInterface $request, int $deviceId): ResponseInterface
    {
        [$userId, $denied] = $this->authorizeDavRequest($request, 'delete');
        if ($denied !== null) {
            return $denied;
        }

        $deleted = $this->deviceRepository->delete($deviceId, $userId);
        if (!$deleted) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['error' => 'Device not found or not owned by current user.'],
                404
            );
        }

        return $this->jsonResponse($this->psr17Factory, ['message' => 'Device removed successfully.'], 200);
    }

    /**
     * @return array{0: int, 1: ?ResponseInterface}
     */
    private function authorizeDavRequest(ServerRequestInterface $request, ?string $requiredAction = null): array
    {
        $userId = $this->resolveCurrentUserId($request, $this->session, $this->currentUser);
        $attrCtx = $request->getAttribute(PermissionContext::class) ?? $request->getAttribute('permission_context');
        $ctx = $attrCtx instanceof PermissionContext
            ? $attrCtx
            : ($this->contextFactory ?? new PermissionContextFactory($this->session))->createFromRequest($request);

        if ($userId <= 0 || !$ctx->isAuthenticated()) {
            return [0, $this->jsonResponse($this->psr17Factory, ['error' => 'Unauthorized'], 401)];
        }

        $guard = $this->permissionGuard;
        $allowed = $guard !== null && (
            $requiredAction !== null
                ? ($guard->canAction($ctx, $requiredAction, 'dav') || $guard->canTool($ctx, 'dav'))
                : ($guard->canView($ctx, 'dav', 'dav') || $guard->canView($ctx, 'dav') || $guard->canTool($ctx, 'dav'))
        );

        return $allowed
            ? [$userId, null]
            : [0, $this->jsonResponse($this->psr17Factory, ['error' => 'Forbidden'], 403)];
    }
}
