<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Security\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Security\Sso\Domain\Model\SsoLinkPolicy;
use App\Core\Security\Sso\Domain\Model\SsoMfaPolicy;
use App\Core\Security\Sso\Domain\Model\SsoProtocol;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\SsoProviderRepositoryInterface;
use App\Core\Security\Sso\Oidc\OidcDiscoveryService;
use App\Core\Security\Sso\Saml\SamlXmlSignatureVerifier;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\Application\DTO\SsoProviderDeleteRequestDto;
use App\Modules\Security\Application\DTO\SsoProviderUpsertRequestDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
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

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private SsoProviderRepositoryInterface $providerRepository,
        private OidcDiscoveryService $oidcDiscoveryService,
        private PermissionGuard $permissionGuard,
        private ?ReAuthenticationServiceInterface $reAuthService = null,
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?\Closure $dnsResolver = null
    ) {
    }

    public function list(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        [$tierId, $denied] = $this->authorizeTierRead(
            $request,
            $context,
            'Access denied to SSO provider configurations.'
        );
        if ($denied !== null) {
            return $denied;
        }

        $providers = $this->providerRepository->forTierId($tierId)->findAllManageable();
        $items = array_values(array_map(
            static fn(SsoProviderConfig $p): array => $p->toAdminSummary(),
            $providers
        ));

        return $this->jsonSuccess($this->responseFactory, ['tier_id' => $tierId, 'providers' => $items]);
    }

    public function detail(ServerRequestInterface $request, int $id, PermissionContext $context): ResponseInterface
    {
        [$tierId, $denied] = $this->authorizeTierRead(
            $request,
            $context,
            'Access denied to SSO provider configuration.'
        );
        if ($denied !== null) {
            return $denied;
        }

        $provider = $this->providerRepository->forTierId($tierId)->findById($id);

        return $provider !== null
            ? $this->jsonSuccess($this->responseFactory, ['provider' => $provider->toAdminSummary()])
            : $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
    }

    public function create(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        [$dto, $denied] = $this->validateUpsertWithStepUp(
            $request, $context, 'create', 'Insufficient permissions to create SSO providers.'
        );
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_STEP_UP, 403);
        }

        try {
            $config = $this->hydrateConfig(0, $dto, null);
            $saved = $this->providerRepository
                ->forTierId($config->tierId)
                ->save($config, max(1, $context->actorUserId));

            return $this->jsonSuccess($this->responseFactory, ['provider' => $saved->toAdminSummary()], 201);
        } catch (InvalidArgumentException|RuntimeException $e) {
            error_log('[SsoProviderManagementApiController::create] ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Invalid SSO provider configuration.', 422);
        }
    }

    public function update(
        ServerRequestInterface $request,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        [$dto, $denied] = $this->validateUpsertWithStepUp(
            $request, $context, 'edit', 'Insufficient permissions to update SSO providers.'
        );
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_STEP_UP, 403);
        }

        $repo = $this->providerRepository->forTierId($dto->tierId);
        $existing = $repo->findById($id);

        return $existing === null
            ? $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404)
            : $this->persistUpsert($repo, $id, $dto, $existing, $context->actorUserId);
    }

    private function persistUpsert(
        SsoProviderRepositoryInterface $repo,
        int $id,
        SsoProviderUpsertRequestDto $dto,
        ?SsoProviderConfig $existing,
        int $actorUserId
    ): ResponseInterface {
        try {
            $config = $this->hydrateConfig($id, $dto, $existing);
            $saved = $repo->save($config, max(1, $actorUserId));
            return $this->jsonSuccess($this->responseFactory, ['provider' => $saved->toAdminSummary()]);
        } catch (InvalidArgumentException|RuntimeException $e) {
            error_log('[SsoProviderManagementApiController::persistUpsert] ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Invalid SSO provider configuration.', 422);
        }
    }

    public function delete(ServerRequestInterface $request, int $id, PermissionContext $context): ResponseInterface
    {
        [$tierId, $denied] = $this->authorizeDeleteRequest($request, $context);
        if ($denied !== null) {
            return $denied;
        }
        return $this->providerRepository->forTierId($tierId)->markDeleted($id)
            ? $this->jsonSuccess($this->responseFactory, ['deleted' => true, 'id' => $id])
            : $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
    }

    public function testConnection(
        ServerRequestInterface $request,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        [$tierId, $denied] = $this->authorizeTierRead($request, $context, 'Access denied to test SSO provider.');
        if ($denied !== null) {
            return $denied;
        }
        $provider = $this->providerRepository->forTierId($tierId)->findById($id);
        return $provider === null
            ? $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404)
            : $this->probeProvider($provider);
    }

    /** @return array{0: int, 1: ?ResponseInterface} */
    private function authorizeTierRead(
        ServerRequestInterface $request,
        PermissionContext $context,
        string $deniedMessage
    ): array {
        $tierId = $this->resolveTargetTierId($request);
        $err = match (true) {
            !$context->isAuthenticated() => $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401),
            !$this->canRead($context) => $this->jsonError($this->responseFactory, $deniedMessage, 403),
            !$this->isCrossTierAllowed($context, $tierId) =>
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
        ServerRequestInterface $request,
        PermissionContext $context,
        string $action,
        string $deniedMessage
    ): array {
        $authErr = match (true) {
            !$context->isAuthenticated() => $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401),
            !$this->canMutate($context, $action) => $this->jsonError($this->responseFactory, $deniedMessage, 403),
            default => null,
        };
        if ($authErr !== null) {
            return [null, $authErr];
        }
        $val = $this->validationService->validateRequest($request, SsoProviderUpsertRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof SsoProviderUpsertRequestDto) {
            return [null, $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid payload.', 422)];
        }
        $dto = $val->dto;
        $err = $this->checkTierAndStepUp($request, $context, $dto->tierId, $dto->currentPassword, $dto->mfaCode);
        return $err === null ? [$dto, null] : [null, $err];
    }

    private function checkTierAndStepUp(
        ServerRequestInterface $req, PermissionContext $ctx, int $tierId, string $pw, string $code
    ): ?ResponseInterface {
        return match (true) {
            !$this->isCrossTierAllowed($ctx, $tierId) =>
                $this->jsonError($this->responseFactory, 'Cross-tier SSO mutation denied.', 403),
            !$this->verifyStepUp($req, $ctx->actorUserId, $pw, $code) =>
                $this->jsonError($this->responseFactory, self::ERR_STEP_UP, 403),
            default => null,
        };
    }

    private function probeProvider(SsoProviderConfig $provider): ResponseInterface
    {
        try {
            if ($provider->protocol === SsoProtocol::Oidc) {
                $endpoints = $this->oidcDiscoveryService->discoverEndpoints($provider);
                $jwks = $this->oidcDiscoveryService->resolveJwks($provider, true);

                return $this->jsonSuccess($this->responseFactory, [
                    'protocol'  => 'oidc',
                    'reachable' => true,
                    'endpoints' => $endpoints,
                    'jwks_keys' => count($jwks),
                ]);
            }

            $certPem = SamlXmlSignatureVerifier::normalizeX509Certificate((string) $provider->samlX509Cert);
            $parsed = openssl_x509_parse($certPem);
            $validTo = (is_array($parsed) && isset($parsed['validTo_time_t']))
                ? gmdate(DATE_ATOM, (int) $parsed['validTo_time_t'])
                : null;

            return is_array($parsed)
                ? $this->jsonSuccess($this->responseFactory, [
                    'protocol'   => 'saml2',
                    'valid_cert' => true,
                    'subject'    => $parsed['name'] ?? '',
                    'valid_to'   => $validTo,
                ])
                : $this->jsonError($this->responseFactory, 'Configured IdP X.509 certificate is invalid.', 422);
        } catch (RuntimeException $e) {
            error_log('[SsoProviderManagementApiController::probeProvider] ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'SSO provider connection probe failed.', 422);
        }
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
        $query = $request->getQueryParams();
        $tierId = (int) ($query['tier_id'] ?? 1);

        return AppTier::tryFromTierId($tierId)?->tierId() ?? 1;
    }

    private function hydrateConfig(
        int $id,
        SsoProviderUpsertRequestDto $dto,
        ?SsoProviderConfig $existing
    ): SsoProviderConfig {
        foreach ([
            $dto->issuerUrl, $dto->discoveryUrl, $dto->authorizationEndpoint,
            $dto->tokenEndpoint, $dto->userinfoEndpoint, $dto->endSessionEndpoint,
            $dto->jwksUri, $dto->samlSsoUrl, $dto->samlSloUrl,
        ] as $url) {
            if (trim($url) !== '') {
                SsrfGuard::assertUrlSafe(trim($url), false, $this->dnsResolver);
            }
        }
        $secret = trim($dto->clientSecret) !== '' ? trim($dto->clientSecret) : $existing?->clientSecret;
        $signingKey = trim($dto->spSigningKey) !== '' ? trim($dto->spSigningKey) : $existing?->spSigningKey;

        return new SsoProviderConfig(
            id: $id, tierId: AppTier::tryFromTierId($dto->tierId)?->tierId() ?? 1,
            slug: strtolower(trim($dto->slug)), protocol: SsoProtocol::from($dto->protocol),
            displayName: trim($dto->displayName),
            iconClass: trim($dto->iconClass) !== '' ? trim($dto->iconClass) : 'bi bi-shield-lock',
            issuerUrl: $this->nullIfEmpty($dto->issuerUrl), discoveryUrl: $this->nullIfEmpty($dto->discoveryUrl),
            authorizationEndpoint: $this->nullIfEmpty($dto->authorizationEndpoint),
            tokenEndpoint: $this->nullIfEmpty($dto->tokenEndpoint),
            userinfoEndpoint: $this->nullIfEmpty($dto->userinfoEndpoint),
            endSessionEndpoint: $this->nullIfEmpty($dto->endSessionEndpoint),
            jwksUri: $this->nullIfEmpty($dto->jwksUri), jwksCacheJson: $existing?->jwksCacheJson,
            clientId: $this->nullIfEmpty($dto->clientId), clientSecret: $secret,
            samlEntityId: $this->nullIfEmpty($dto->samlEntityId), samlSsoUrl: $this->nullIfEmpty($dto->samlSsoUrl),
            samlSloUrl: $this->nullIfEmpty($dto->samlSloUrl), samlX509Cert: $this->nullIfEmpty($dto->samlX509Cert),
            spEntityId: $this->nullIfEmpty($dto->spEntityId), spX509Cert: $this->nullIfEmpty($dto->spX509Cert),
            spSigningKey: $signingKey, scopes: array_values(array_filter(array_map('strval', $dto->scopes))),
            attributeMapping: $dto->attributeMapping, groupProfileMapping: $dto->groupProfileMapping,
            allowedDomains: array_values(array_filter(array_map('strval', $dto->allowedDomains))),
            jitEnabled: $dto->jitEnabled, linkPolicy: SsoLinkPolicy::from($dto->linkPolicy),
            mfaPolicy: SsoMfaPolicy::from($dto->mfaPolicy), defaultProfileId: $dto->defaultProfileId,
            defaultAccessId: $dto->defaultAccessId, defaultStructureId: $dto->defaultStructureId,
            sortOrder: max(0, $dto->sortOrder), specialAccess: $dto->specialAccess
        );
    }

    private function nullIfEmpty(string $value): ?string
    {
        return trim($value) !== '' ? trim($value) : null;
    }
}
