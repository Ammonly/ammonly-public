<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\SsoProviders\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Sso\Oidc\OidcDiscoveryService;
use App\Core\Security\StepUp\{
    Exception\MfaStepUpRequiredException, Http\MfaStepUpResponseBuilder,
    ReAuthenticationService, ReAuthenticationServiceInterface,
};
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\SsoProviders\Application\DTO\{
    SsoProviderDeleteRequestDto, SsoProviderUpsertRequestDto,
};
use App\Modules\Panel\Security\SsoProviders\Application\Service\SsoProviderManagementApplicationService;
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Closure;
use InvalidArgumentException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use RuntimeException;
use Yiisoft\Session\SessionInterface;

/**
 * Administrative Panel REST API controller for managing multi-tier SSO Identity Providers
 * (`/api/v1/system/sso-providers*`), protected by CBAC `PermissionGuard` and step-up authentication.
 */
final readonly class SsoProviderManagementApiController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'sso_providers';
    private const string ERR_AUTH_REQUIRED = 'Authentication required.';
    private const string ERR_NOT_FOUND = 'SSO provider not found.';
    private const string ERR_STEP_UP = 'Step-up re-authentication required.';

    private SsoProviderManagementApplicationService $managementService;

    /**
     * @param SsoProviderManagementApplicationService|object $providerRepository
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $providerRepository,
        ?OidcDiscoveryService $oidcDiscoveryService,
        private PermissionGuard $permissionGuard,
        private ?ReAuthenticationServiceInterface $reAuthService = null,
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        ?Closure $dnsResolver = null,
    ) {
        $this->managementService = SsoProviderManagementApplicationService::fromControllerArgs(
            $providerRepository,
            $oidcDiscoveryService,
            $dnsResolver
        );
    }

    public function list(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        [$tierId, $denied] = $this->authorizeTierRead(
            $request, $context, 'Access denied to SSO provider configurations.'
        );
        if ($denied !== null) {
            return $denied;
        }
        $items = $this->managementService->listManageableSummaries($tierId);

        return $this->jsonSuccess($this->responseFactory, ['tier_id' => $tierId, 'providers' => $items]);
    }

    public function detail(ServerRequestInterface $request, int $id, PermissionContext $context): ResponseInterface
    {
        [$tierId, $denied] = $this->authorizeTierRead(
            $request, $context, 'Access denied to SSO provider configuration.'
        );
        if ($denied !== null) {
            return $denied;
        }
        $provider = $this->managementService->findProvider($tierId, $id);

        return $provider !== null
            ? $this->jsonSuccess($this->responseFactory, ['provider' => $provider->toAdminSummary()])
            : $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
    }

    public function create(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        [$dto, $denied] = $this->validateUpsertWithStepUp(
            $request,
            $context,
            'create',
            'Insufficient permissions to create SSO providers.'
        );
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_STEP_UP, 403);
        }
        try {
            $saved = $this->managementService->createProvider($dto, $context->actorUserId);

            return $this->jsonSuccess($this->responseFactory, ['provider' => $saved->toAdminSummary()], 201);
        } catch (InvalidArgumentException|RuntimeException $e) {
            error_log('[SsoProviderManagementApiController::create] ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Invalid SSO provider configuration.', 422);
        }
    }

    public function update(ServerRequestInterface $request, int $id, PermissionContext $context): ResponseInterface
    {
        [$dto, $denied] = $this->validateUpsertWithStepUp(
            $request,
            $context,
            'edit',
            'Insufficient permissions to update SSO providers.'
        );
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_STEP_UP, 403);
        }
        $existing = $this->managementService->findProvider($dto->tierId, $id);
        if ($existing === null) {
            return $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
        }

        return $this->persistUpdatedProvider($id, $dto, $existing, $context->actorUserId);
    }

    private function persistUpdatedProvider(
        int $id,
        SsoProviderUpsertRequestDto $dto,
        \App\Core\Security\Sso\Domain\Model\SsoProviderConfig $existing,
        int $actorUserId,
    ): ResponseInterface {
        try {
            $saved = $this->managementService->updateProvider($id, $dto, $existing, $actorUserId);
            return $this->jsonSuccess($this->responseFactory, ['provider' => $saved->toAdminSummary()]);
        } catch (InvalidArgumentException|RuntimeException $e) {
            error_log('[SsoProviderManagementApiController::update] ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Invalid SSO provider configuration.', 422);
        }
    }

    public function delete(ServerRequestInterface $request, int $id, PermissionContext $context): ResponseInterface
    {
        [$tierId, $denied] = $this->authorizeDeleteRequest($request, $context);
        if ($denied !== null) {
            return $denied;
        }

        return $this->managementService->markDeleted($tierId, $id)
            ? $this->jsonSuccess($this->responseFactory, ['deleted' => true, 'id' => $id])
            : $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
    }

    public function testConnection(
        ServerRequestInterface $req, int $id, PermissionContext $ctx
    ): ResponseInterface {
        [$tierId, $denied] = $this->authorizeTierRead($req, $ctx, 'Access denied to test SSO provider.');
        if ($denied === null && !$this->canMutate($ctx, 'edit')) {
            $denied = $this->jsonError($this->responseFactory, 'Access denied to test SSO provider.', 403);
        }
        if ($denied !== null) {
            return $denied;
        }

        $provider = $this->managementService->findProvider($tierId, $id);
        if ($provider === null) {
            return $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
        }

        return $this->executeConnectionProbe($provider);
    }

    private function executeConnectionProbe(
        \App\Core\Security\Sso\Domain\Model\SsoProviderConfig $provider,
    ): ResponseInterface {
        try {
            $probe = $this->managementService->probeProvider($provider);

            return $probe['ok']
                ? $this->jsonSuccess($this->responseFactory, $probe['data'] ?? [])
                : $this->jsonError($this->responseFactory, $probe['error'] ?? 'Invalid certificate.', 422);
        } catch (RuntimeException $e) {
            error_log('[SsoProviderManagementApiController::testConnection] ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'SSO provider connection probe failed.', 422);
        }
    }

    /** @return array{0: int, 1: ?ResponseInterface} */
    private function authorizeTierRead(
        ServerRequestInterface $req, PermissionContext $ctx, string $deniedMsg
    ): array {
        $tierId = $this->resolveTargetTierId($req);
        $err = match (true) {
            !$ctx->isAuthenticated() => $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401),
            !$this->canRead($ctx) => $this->jsonError($this->responseFactory, $deniedMsg, 403),
            !$this->isCrossTierAllowed($ctx, $tierId) =>
                $this->jsonError($this->responseFactory, 'Cross-tier SSO access denied.', 403),
            default => null,
        };

        return [$tierId, $err];
    }

    /** @return array{0: int, 1: ?ResponseInterface} */
    private function authorizeDeleteRequest(ServerRequestInterface $request, PermissionContext $context): array
    {
        $authErr = match (true) {
            !$context->isAuthenticated() => $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401),
            !$this->canMutate($context, 'delete') =>
                $this->jsonError($this->responseFactory, 'Insufficient permissions to delete SSO providers.', 403),
            default => null,
        };
        if ($authErr !== null) {
            return [1, $authErr];
        }
        $val = $this->validationService->validateRequest($request, SsoProviderDeleteRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof SsoProviderDeleteRequestDto) {
            return [1, $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid payload.', 422)];
        }
        $dto = $val->dto;
        $tierId = isset($request->getQueryParams()['tier_id']) ? $this->resolveTargetTierId($request) : $dto->tierId;

        return [$tierId, $this->checkTierAndStepUp($request, $context, $tierId, $dto->currentPassword, $dto->mfaCode)];
    }

    /** @return array{0: ?SsoProviderUpsertRequestDto, 1: ?ResponseInterface} */
    private function validateUpsertWithStepUp(
        ServerRequestInterface $req, PermissionContext $ctx, string $action, string $deniedMsg
    ): array {
        $authErr = match (true) {
            !$ctx->isAuthenticated() => $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401),
            !$this->canMutate($ctx, $action) => $this->jsonError($this->responseFactory, $deniedMsg, 403),
            default => null,
        };
        if ($authErr !== null) {
            return [null, $authErr];
        }
        $val = $this->validationService->validateRequest($req, SsoProviderUpsertRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof SsoProviderUpsertRequestDto) {
            return [null, $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid payload.', 422)];
        }
        $dto = $val->dto;
        $err = $this->checkTierAndStepUp($req, $ctx, $dto->tierId, $dto->currentPassword, $dto->mfaCode, $action)
            ?? $this->checkDelegatedProfileCeiling($ctx, $dto);

        return $err === null ? [$dto, null] : [null, $err];
    }

    private function checkDelegatedProfileCeiling(
        PermissionContext $ctx, SsoProviderUpsertRequestDto $dto,
    ): ?ResponseInterface {
        $targetTierId = AppTier::tryFromTierId($dto->tierId)?->tierId() ?? 1;
        /** @var list<array{0: ?int, 1: ?int}> $targets */
        $targets = ($dto->defaultProfileId !== null || $dto->defaultAccessId !== null)
            ? [[$dto->defaultProfileId, $dto->defaultAccessId]]
            : [];
        foreach ($dto->groupProfileMapping as $entry) {
            $pid = isset($entry['profile_id']) && $entry['profile_id'] > 0 ? $entry['profile_id'] : null;
            $aid = isset($entry['access_id']) && $entry['access_id'] > 0 ? $entry['access_id'] : null;
            if ($pid !== null || $aid !== null) {
                $targets[] = [$pid, $aid];
            }
        }
        try {
            foreach ($targets as [$pid, $aid]) {
                $this->permissionGuard->assertDelegatedIdentityCeiling(
                    self::MODULE_NAME, $ctx, $targetTierId, $pid, $aid
                );
            }
        } catch (PermissionDeniedException) {
            return $this->jsonError(
                $this->responseFactory, 'Requested SSO profile exceeds actor privilege ceiling.', 403
            );
        }
        return null;
    }

    private function checkTierAndStepUp(
        ServerRequestInterface $req, PermissionContext $ctx, int $tierId, string $pw, string $code,
        string $operation = 'delete',
    ): ?ResponseInterface {
        try {
            $this->permissionGuard->assertOperationMfaStepUp($ctx, self::MODULE_NAME, $operation);
        } catch (MfaStepUpRequiredException $e) {
            return MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $req);
        }
        return match (true) {
            !$this->isCrossTierAllowed($ctx, $tierId) =>
                $this->jsonError($this->responseFactory, 'Cross-tier SSO mutation denied.', 403),
            !$this->verifyStepUp($req, $ctx->actorUserId, $pw, $code) =>
                $this->jsonError($this->responseFactory, self::ERR_STEP_UP, 403),
            default => null,
        };
    }

    private function isCrossTierAllowed(PermissionContext $context, int $targetTierId): bool
    {
        return $context->actorTierId === AppTier::panel()->tierId() || $targetTierId === $context->actorTierId;
    }

    private function canRead(PermissionContext $context): bool
    {
        return $context->isAuthenticated() && (
            $this->permissionGuard->canView($context, self::MODULE_NAME, self::MODULE_NAME)
            || $this->permissionGuard->canAction($context, 'read', self::MODULE_NAME)
            || $this->permissionGuard->canView($context, 'system.settings', 'system')
        );
    }

    private function canMutate(PermissionContext $context, string $action): bool
    {
        return $context->isAuthenticated() && (
            $this->permissionGuard->canAction($context, $action, self::MODULE_NAME)
            || $this->permissionGuard->canAction($context, $action, 'system')
        );
    }

    private function verifyStepUp(ServerRequestInterface $request, int $userId, string $pw, string $code): bool
    {
        if ($this->reAuthService === null || $this->session === null) {
            return false;
        }
        if ($this->reAuthService->hasFreshAuth($this->session)) {
            return true;
        }
        $p = $pw !== '' ? $pw : null;
        $c = $code !== '' ? $code : null;

        return $this->reAuthService instanceof ReAuthenticationService
            ? $this->reAuthService->verifyStepUpForRequest($userId, $this->session, $request, $p, $c)
            : $this->reAuthService->verifyStepUp($userId, $this->session, $p, $c);
    }

    private function resolveTargetTierId(ServerRequestInterface $request): int
    {
        $tierId = (int) ($request->getQueryParams()['tier_id'] ?? 1);
        return AppTier::tryFromTierId($tierId)?->tierId() ?? 1;
    }
}
