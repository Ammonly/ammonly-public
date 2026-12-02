<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Tier\Application\DTO\PairTierNodeRequestDto;
use App\Core\Tier\Application\DTO\TierTopologyDto;
use App\Core\Tier\Application\DTO\UpdateTierIndexingRequestDto;
use App\Core\Tier\Application\Service\ClusterPairingService;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Yiisoft\Session\SessionInterface;

/**
 * REST API Controller serving architectural tier topology and Proxmox-style remote node pairing endpoints.
 *
 * @package App\Core\Tier\Presentation\Api
 */
final readonly class ServerInstancesApiController
{
    private const string JSON_CONTENT_TYPE = 'application/json; charset=UTF-8';
    private const string MODULE_SERVER_INSTANCES = 'server_instances';
    private const string ERR_INVALID_INSTANCE_REQ = 'Invalid cluster instance request.';
    private const int STEP_UP_WINDOW_SECONDS = 300;
    private const int STEP_UP_MAX_FUTURE_SKEW = 60;

    private ClusterPairingService $pairingService;
    private RequestValidationService $validationService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private TierTopologyService $topologyService,
        ?ClusterPairingService $pairingService = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
    ) {
        $this->pairingService = $pairingService ?? new ClusterPairingService();
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * GET /api/v1/server/instances
     */
    public function list(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        [, $denied] = $this->authorizeRequest($request, $ctx, false, 'Access denied to server instances topology.');
        if ($denied !== null) {
            return $denied;
        }

        $params = $request->getQueryParams();
        $statusFilter = isset($params['status']) && is_string($params['status'])
            ? trim($params['status'])
            : null;
        $rawTier = $params['tier'] ?? ($params['level'] ?? null);
        $tierFilter = is_string($rawTier) && trim($rawTier) !== '' ? trim($rawTier) : null;
        $includeUninstalled = ($params['include_uninstalled'] ?? '') === '1';

        try {
            $dtos = $this->topologyService->listTiers($statusFilter, $tierFilter, $includeUninstalled);
            $data = array_map(static fn(TierTopologyDto $dto): array => $dto->toArray(), $dtos);

            return $this->jsonResponse(200, [
                'success' => true,
                'data'    => $data,
                'meta'    => ['total' => count($data)],
            ]);
        } catch (\Exception $e) {
            error_log('ServerInstancesApiController::list error: ' . $e->getMessage());
            return $this->jsonResponse(500, [
                'success' => false,
                'error'   => 'Failed to retrieve server instances topology.',
            ]);
        }
    }

    /** POST /api/v1/server/instances/preview-token */
    public function previewToken(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        [, $denied] = $this->authorizeRequest(
            $request, $ctx, true, 'Access denied: insufficient permissions to pair server instances.'
        );
        if ($denied !== null) {
            return $denied;
        }
        $validation = $this->validationService->validateRequest($request, PairTierNodeRequestDto::class);
        if (!$validation->isValid() || $validation->getDto() === null) {
            return $this->jsonResponse(422, [
                'success' => false, 'error' => 'Join Token validation failed.', 'errors' => $validation->getErrors(),
            ]);
        }
        try {
            /** @var PairTierNodeRequestDto $dto */
            $dto = $validation->getDto();
            $response = $this->jsonResponse(200, [
                'success' => true, 'data' => $this->pairingService->previewJoinToken($dto->joinToken),
            ]);
        } catch (InvalidArgumentException $e) {
            $msg = DatabaseErrorSanitizer::sanitizeMessage($e, self::ERR_INVALID_INSTANCE_REQ);
            $response = $this->jsonResponse(422, ['success' => false, 'error' => $msg]);
        } catch (\Exception $e) {
            error_log('ServerInstancesApiController::previewToken error: ' . $e->getMessage());
            $response = $this->jsonResponse(500, [
                'success' => false,
                'error'   => 'Failed to preview cluster join token.',
            ]);
        }

        return $response;
    }

    /** POST /api/v1/server/instances/pair */
    public function pair(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        [$resolvedCtx, $denied] = $this->authorizeRequest(
            $request, $ctx, true, 'Access denied: insufficient permissions to pair server instances.'
        );
        if ($denied !== null || $resolvedCtx === null || !$this->hasFreshStepUpVerification($request)) {
            return $denied ?? $this->stepUpRequiredResponse();
        }
        $validation = $this->validationService->validateRequest($request, PairTierNodeRequestDto::class);
        if (!$validation->isValid() || $validation->getDto() === null) {
            return $this->jsonResponse(422, [
                'success' => false, 'error' => 'Invalid pairing payload.', 'errors' => $validation->getErrors(),
            ]);
        }
        $actorUserId = $resolvedCtx->actorUserId > 0 ? $resolvedCtx->actorUserId : null;
        return $this->executePairAction($validation->getDto(), $actorUserId);
    }

    /**
     * POST /api/v1/server/instances/{id}/ping
     */
    public function ping(ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null): ResponseInterface
    {
        [, $denied] = $this->authorizeRequest($request, $ctx, false, 'Access denied to server instance diagnostics.');
        if ($denied !== null) {
            return $denied;
        }

        try {
            $report = $this->pairingService->pingNode($id);
            $response = $this->jsonResponse(200, ['success' => true, 'data' => $report]);
        } catch (InvalidArgumentException $e) {
            $msg = DatabaseErrorSanitizer::sanitizeMessage($e, self::ERR_INVALID_INSTANCE_REQ);
            $response = $this->jsonResponse(422, ['success' => false, 'error' => $msg]);
        } catch (\Exception $e) {
            error_log('ServerInstancesApiController::ping error: ' . $e->getMessage());
            $response = $this->jsonResponse(500, [
                'success' => false,
                'error'   => 'Failed to ping cluster node.',
            ]);
        }

        return $response;
    }

    /**
     * DELETE /api/v1/server/instances/{id}/pair
     */
    public function unpair(ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null): ResponseInterface
    {
        [, $denied] = $this->authorizeRequest(
            $request,
            $ctx,
            true,
            'Access denied: insufficient permissions to unpair server instances.'
        );
        if ($denied !== null) {
            return $denied;
        }
        if (!$this->hasFreshStepUpVerification($request)) {
            return $this->stepUpRequiredResponse();
        }

        try {
            $this->pairingService->unpairNode($id);
            $response = $this->jsonResponse(200, [
                'success' => true,
                'data'    => ['tier_id' => $id, 'pairing_status' => 'uninstalled'],
            ]);
        } catch (InvalidArgumentException $e) {
            $msg = DatabaseErrorSanitizer::sanitizeMessage($e, self::ERR_INVALID_INSTANCE_REQ);
            $response = $this->jsonResponse(422, ['success' => false, 'error' => $msg]);
        } catch (\Exception $e) {
            error_log('ServerInstancesApiController::unpair error: ' . $e->getMessage());
            $response = $this->jsonResponse(500, [
                'success' => false,
                'error'   => 'Failed to unpair cluster node.',
            ]);
        }

        return $response;
    }

    /** PATCH /api/v1/server/instances/{id}/indexing */
    public function updateIndexing(
        ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null
    ): ResponseInterface {
        [, $denied] = $this->authorizeRequest(
            $request, $ctx, true, 'Access denied: insufficient permissions to update tier search indexing.'
        );
        if ($denied !== null) {
            return $denied;
        }
        $validation = $this->validationService->validateRequest($request, UpdateTierIndexingRequestDto::class);
        if (!$validation->isValid() || $validation->getDto() === null) {
            return $this->jsonResponse(422, [
                'success' => false, 'error' => 'Invalid tier indexing payload.', 'errors' => $validation->getErrors(),
            ]);
        }
        try {
            /** @var UpdateTierIndexingRequestDto $dto */
            $dto = $validation->getDto();
            $updated = $this->topologyService->updateSearchIndexing($id, $dto->enabled(), $this->pairingService);
            $response = $this->jsonResponse(200, ['success' => true, 'data' => $updated->toArray()]);
        } catch (InvalidArgumentException $e) {
            $msg = DatabaseErrorSanitizer::sanitizeMessage($e, self::ERR_INVALID_INSTANCE_REQ);
            $response = $this->jsonResponse(422, ['success' => false, 'error' => $msg]);
        } catch (RuntimeException $e) {
            error_log('ServerInstancesApiController::updateIndexing upstream error: ' . $e->getMessage());
            $response = $this->jsonResponse(502, [
                'success' => false,
                'error'   => 'Failed to propagate tier search indexing policy to remote cluster node.',
            ]);
        } catch (\Exception $e) {
            error_log('ServerInstancesApiController::updateIndexing error: ' . $e->getMessage());
            $response = $this->jsonResponse(500, [
                'success' => false, 'error' => 'Failed to update tier indexing policy.',
            ]);
        }

        return $response;
    }

    private function executePairAction(PairTierNodeRequestDto $dto, ?int $actorUserId): ResponseInterface
    {
        try {
            $expectedFp = $dto->expectedFingerprint !== '' ? $dto->expectedFingerprint : null;
            $paired = $this->pairingService->pairNode(
                $dto->joinToken,
                $expectedFp,
                $dto->environment,
                null,
                $actorUserId
            );
            $response = $this->jsonResponse(200, ['success' => true, 'data' => $paired->toArray()]);
        } catch (InvalidArgumentException $e) {
            $msg = DatabaseErrorSanitizer::sanitizeMessage($e, 'Invalid cluster pairing request.');
            $response = $this->jsonResponse(422, ['success' => false, 'error' => $msg]);
        } catch (RuntimeException $e) {
            error_log('ServerInstancesApiController::pair upstream error: ' . $e->getMessage());
            $response = $this->jsonResponse(502, [
                'success' => false,
                'error'   => 'Cluster node pairing failed due to an upstream transport error.',
            ]);
        } catch (\Exception $e) {
            error_log('ServerInstancesApiController::pair internal error: ' . $e->getMessage());
            $response = $this->jsonResponse(500, [
                'success' => false,
                'error'   => 'An internal error occurred while pairing server instance.',
            ]);
        }

        return $response;
    }

    /** @return array{0: ?PermissionContext, 1: ?ResponseInterface} */
    private function authorizeRequest(
        ServerRequestInterface $request,
        ?PermissionContext $ctx,
        bool $manage,
        string $deniedMessage,
    ): array {
        $attrCtx = $request->getAttribute('permission_context');
        $resolved = $ctx ?? ($attrCtx instanceof PermissionContext ? $attrCtx : null);
        $error = null;
        if (!$resolved instanceof PermissionContext || !$resolved->isAuthenticated()) {
            $error = $this->jsonResponse(401, ['success' => false, 'error' => 'Authentication required.']);
        } elseif ($this->permissionGuard === null) {
            $error = $this->jsonResponse(403, ['success' => false, 'error' => $deniedMessage]);
        } elseif ($resolved->actorTierId !== AppTier::panel()->tierId()) {
            $error = $this->jsonResponse(403, [
                'success' => false,
                'error'   => 'Access denied: Panel control-plane tier is required.',
            ]);
        } elseif (!($manage ? $this->canManageInstances($resolved) : $this->canViewInstances($resolved))) {
            $error = $this->jsonResponse(403, ['success' => false, 'error' => $deniedMessage]);
        }

        return $error !== null ? [null, $error] : [$resolved, null];
    }

    private function hasFreshStepUpVerification(ServerRequestInterface $request): bool
    {
        $now = time();
        $candidates = [$request->getAttribute('mfa_verified_at'), $request->getAttribute('sudo_verified_at')];
        $session = $this->resolveSession($request);
        if ($session !== null) {
            foreach ([
                ReAuthenticationService::SESSION_MFA_STEPUP_TIME_KEY,
                ReAuthenticationService::SESSION_AUTH_TIME_KEY,
                'mfa_verified_at',
                'sudo_verified_at',
                'sudo_confirmed_at',
            ] as $key) {
                $candidates[] = $session->get($key);
            }
        }

        return $request->getAttribute('sudo_verified') === true
            || array_any($candidates, fn(mixed $val): bool => $this->isFreshTimestamp($val, $now));
    }

    private function resolveSession(ServerRequestInterface $request): ?SessionInterface
    {
        $attrSession = $request->getAttribute('session');

        return $this->session ?? ($attrSession instanceof SessionInterface ? $attrSession : null);
    }

    private function isFreshTimestamp(mixed $raw, int $now): bool
    {
        $validType = is_int($raw) || (is_string($raw) && ctype_digit($raw));
        $ts = $validType ? (int) $raw : 0;

        return $ts > 0 && $ts <= ($now + self::STEP_UP_MAX_FUTURE_SKEW) && ($now - $ts) <= self::STEP_UP_WINDOW_SECONDS;
    }

    private function stepUpRequiredResponse(): ResponseInterface
    {
        return $this->jsonResponse(403, [
            'success'      => false,
            'error'        => 'SUDO_REQUIRED',
            'message'      => 'Fresh step-up sudo or MFA verification within the last 300 seconds is required.',
            'require_sudo' => true,
        ]);
    }

    private function canViewInstances(PermissionContext $ctx): bool
    {
        return $this->permissionGuard !== null && (
            $this->permissionGuard->canView($ctx, self::MODULE_SERVER_INSTANCES)
            || $this->permissionGuard->canTool($ctx, self::MODULE_SERVER_INSTANCES)
            || $this->permissionGuard->canTool($ctx, 'system_settings')
        );
    }

    private function canManageInstances(PermissionContext $ctx): bool
    {
        return $this->permissionGuard !== null && (
            $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_SERVER_INSTANCES)
            || $this->permissionGuard->canTool($ctx, self::MODULE_SERVER_INSTANCES)
            || $this->permissionGuard->canTool($ctx, 'system_settings')
        );
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(int $status, array $payload): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE);
        $response->getBody()->write((string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $response;
    }
}
