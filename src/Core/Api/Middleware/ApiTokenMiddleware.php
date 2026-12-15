<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Routing\ResolvedApiRouteContextResolver;
use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Api\Domain\Model\ApiLogContextHolder;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Model\ResolvedApiRouteContext;
use App\Core\Api\Domain\Repository\ApiKeyRepositoryInterface;
use App\Core\Audit\Application\Service\SecurityAuditLogger;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\ApiAuthConfigLoader;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * REST API Bearer Token Authentication Middleware.
 *
 * Validates Authorization Bearer / X-API-Key headers strictly without silent session fallback,
 * supports trusted internal sub-requests, and falls back to active web sessions only when no
 * explicit API credential header is presented (NIST AC-6 / OWASP ASVS V2.10).
 *
 * @package App\Core\Api\Middleware
 */
final readonly class ApiTokenMiddleware implements MiddlewareInterface
{
    use ApiResponseTrait;

    private ApiSessionAuthenticator $sessionAuthenticator;

    public function __construct(
        private ResponseFactoryInterface    $responseFactory,
        private SettingsRepositoryInterface $settingsRepository,
        private ?ApiKeyRepositoryInterface  $apiKeyRepository = null,
        private ?SecurityAuditLogger        $securityLogger = null,
        ?CurrentUser                        $currentUser = null,
        ?SessionInterface                   $session = null,
        private ?ClientIpResolver           $ipResolver = null,
    ) {
        $this->sessionAuthenticator = new ApiSessionAuthenticator($responseFactory, $currentUser, $session);
    }

    /** Exposes configured session instance for ApiDispatcher fallback step-up middleware wiring. */
    public function getSession(): ?SessionInterface
    {
        return $this->sessionAuthenticator->getSession();
    }

    /** Processes request and authenticates Bearer token, scoped API key, internal sub-request, or web session. */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->hasExplicitTokenHeader($request)) {
            $token = $this->extractToken($request);
            $directAuth = $token !== '' ? $this->authenticateRequest($request, $token) : null;
        } else {
            $directAuth = $this->authenticateInternalSubrequest($request)
                ?? $this->sessionAuthenticator->authenticate($request);
        }

        if ($directAuth !== null) {
            return $this->finalizeAuth($directAuth, $handler);
        }

        $this->securityLogger?->logUnauthorizedAccess('Unauthorized: Invalid or missing API Bearer token', $request);

        return $this->createUnauthorizedResponse();
    }

    private function finalizeAuth(
        ServerRequestInterface|ResponseInterface $authResult,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        if ($authResult instanceof ResponseInterface) {
            return $authResult;
        }
        $this->enrichLogHolder($authResult);

        return $handler->handle($authResult);
    }

    /** Authenticates request against Panel system master token hash or scoped ApiKey repository. */
    private function authenticateRequest(ServerRequestInterface $request, string $token): ?ServerRequestInterface
    {
        $activeTier = $this->sessionAuthenticator->resolveActiveTier($request);
        if ($this->isPanelSystemTokenPermitted($request, $activeTier) && $this->matchesPanelSystemApiToken($token)) {
            return $request
                ->withAttribute('auth_type', 'token')
                ->withAttribute('user_id', 1)
                ->withAttribute('actor_tier_id', $activeTier->tierId())
                ->withAttribute('user', [
                    'id'           => 1,
                    'username'     => 'system',
                    'email'        => 'system@internal.invalid',
                    'is_superuser' => true,
                    'is_active'    => true,
                ])
                ->withAttribute('scopes', ['system']);
        }

        $apiKeyAuth = $this->apiKeyRepository !== null ? $this->authenticateWithApiKey($request, $token) : null;

        return $apiKeyAuth ?? $this->authenticatePairedClusterBridge($request, $token, $activeTier);
    }

    private function authenticatePairedClusterBridge(
        ServerRequestInterface $request,
        string $token,
        AppTier $activeTier,
    ): ?ServerRequestInterface {
        $hasPanelSig = trim($request->getHeaderLine('X-Signature')) !== ''
            && strtolower(trim($request->getHeaderLine('X-Tier-Id'))) === AppTier::panel()->value;
        if (!$hasPanelSig || $activeTier->isControlPlane()) {
            return null;
        }
        $store = new \App\Core\Tier\Application\Service\ClusterPeerKeyStore();
        $pairedBearer = $store->resolvePairedBearerToken(AppTier::panel())
            ?? $store->resolvePairedBearerToken($activeTier);
        if ($pairedBearer === null || !hash_equals($pairedBearer, $token)) {
            return null;
        }
        $bridgeKey = new ApiKey(
            id: 0, name: 'cluster_panel_bridge', keyPrefix: substr($pairedBearer, 0, 12),
            keyHash: hash('sha256', $pairedBearer), scopes: ['cluster:sync', 'cluster:read', 'cluster:write'],
            isActive: true, tierId: AppTier::panel()->tierId(), apiPlane: ApiPlane::System, isSystemAccount: true,
        );

        return $this->isApiKeyPermittedOnPlane($request, $bridgeKey)
            ? $this->attachApiKeyAttributes($request, $bridgeKey)
            : null;
    }

    private function authenticateWithApiKey(ServerRequestInterface $request, string $token): ?ServerRequestInterface
    {
        $apiKey = $this->apiKeyRepository?->findByToken($token);
        if (
            $apiKey === null
            || !$apiKey->isUsable()
            || !$apiKey->verifyClientSecret($request->getHeaderLine('X-API-Secret'))
            || !$this->isApiKeyPermittedOnPlane($request, $apiKey)
        ) {
            return null;
        }

        $ipResolver = $this->ipResolver ?? ClientIpResolver::fromEnvironment();
        $clientIp = $ipResolver->resolve($request);
        $mtlsArg = $this->resolveClientCertFingerprint($request, $ipResolver);
        if (!$apiKey->isIpAllowed($clientIp) || !$apiKey->isMtlsAllowed($mtlsArg)) {
            return null;
        }

        $this->apiKeyRepository?->touchLastUsed($apiKey->id);

        return $this->attachApiKeyAttributes($request, $apiKey);
    }

    private function attachApiKeyAttributes(ServerRequestInterface $request, ApiKey $apiKey): ServerRequestInterface
    {
        $actorUserId = $apiKey->resolveActorUserId();
        $effectiveProfileId = $apiKey->resolveEffectiveProfileId();
        $effectiveAccessId = $apiKey->resolveEffectiveAccessId();
        $ownerEmail = $apiKey->owner !== null ? $apiKey->owner->email : '';
        $authenticated = $request
            ->withAttribute('auth_type', 'token')
            ->withAttribute('user_id', $actorUserId)
            ->withAttribute('api_key_id', $apiKey->id)
            ->withAttribute('api_plane', $apiKey->apiPlane->value)
            ->withAttribute('user', [
                'id'           => $actorUserId,
                'username'     => $apiKey->name,
                'email'        => $ownerEmail !== '' ? $ownerEmail : 'api-key@internal.invalid',
                'is_superuser' => false,
                'is_active'    => true,
                'profile_id'   => $effectiveProfileId,
                'access_id'    => $effectiveAccessId,
                'tier_id'      => $apiKey->tierId,
            ])
            ->withAttribute('api_key', $apiKey)
            ->withAttribute('scopes', $apiKey->scopes);

        if ($effectiveProfileId !== null) {
            $authenticated = $authenticated->withAttribute('profile_id', $effectiveProfileId);
        }
        if ($effectiveAccessId !== null) {
            $authenticated = $authenticated->withAttribute('access_id', $effectiveAccessId);
        }
        if ($apiKey->tierId !== null && $apiKey->tierId > 0) {
            $authenticated = $authenticated->withAttribute('actor_tier_id', $apiKey->tierId);
            $issuerTier = AppTier::tryFromTierId($apiKey->tierId);
            if ($issuerTier !== null) {
                $authenticated = $authenticated->withAttribute('issuer_tier', $issuerTier);
            }
        }

        return $authenticated;
    }

    private function resolveClientCertFingerprint(
        ServerRequestInterface $request,
        ClientIpResolver $ipResolver
    ): ?string {
        $serverParams = $request->getServerParams();
        $directFp = trim((string) ($serverParams['SSL_CLIENT_FINGERPRINT'] ?? ''));
        if ($directFp !== '') {
            return $directFp;
        }

        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? ''));
        $isTrustedPeer = $remoteAddr !== ''
            && filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false
            && $ipResolver->isTrustedProxy($remoteAddr);
        if (!$isTrustedPeer) {
            return null;
        }

        $headerFp = trim($request->getHeaderLine('X-Client-Cert-Fingerprint'));

        return $headerFp !== '' ? $headerFp : null;
    }

    private function enrichLogHolder(ServerRequestInterface $request): void
    {
        $holder = $request->getAttribute(ApiLogContextHolder::ATTRIBUTE_NAME);
        if ($holder instanceof ApiLogContextHolder) {
            $holder->enrichFromRequest($request);
        }
    }

    private function createUnauthorizedResponse(): ResponseInterface
    {
        return $this->jsonError(
            $this->responseFactory,
            'Unauthorized: Invalid or missing API Bearer token',
            401
        );
    }

    private function hasExplicitTokenHeader(ServerRequestInterface $request): bool
    {
        return str_starts_with($request->getHeaderLine('Authorization'), 'Bearer ')
            || $request->getHeaderLine('X-API-Key') !== '';
    }

    /** Extracts token strictly from Authorization Bearer or X-API-Key header (query tokens banned per ASVS V3.5.2). */
    private function extractToken(ServerRequestInterface $request): string
    {
        $authHeader = $request->getHeaderLine('Authorization');
        if (str_starts_with($authHeader, 'Bearer ')) {
            return trim(substr($authHeader, 7));
        }

        $apiKeyHeader = $request->getHeaderLine('X-API-Key');
        if ($apiKeyHeader !== '') {
            return trim($apiKeyHeader);
        }

        return '';
    }

    private function isApiKeyPermittedOnPlane(ServerRequestInterface $request, ApiKey $apiKey): bool
    {
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        if (!$resolved instanceof ResolvedApiRouteContext) {
            $path = $request->getUri()->getPath();
            if (!str_starts_with($path, '/api/v1/')) {
                return false;
            }
            $resolved = (new ResolvedApiRouteContextResolver())->resolve($request);
        }
        if ($resolved->plane === ApiPlane::System && !$apiKey->isSystemAccount) {
            return false;
        }

        return $apiKey->apiPlane === $resolved->plane;
    }

    private function authenticateInternalSubrequest(ServerRequestInterface $request): ?ServerRequestInterface
    {
        $issuer = $request->getAttribute('issuer_tier');
        if ($request->getAttribute('internal_subrequest') !== true || !$issuer instanceof AppTier) {
            return null;
        }
        $uid = max(1, (int) ($request->getAttribute('user_id') ?? 1));

        return $request
            ->withAttribute('auth_type', 'internal')
            ->withAttribute('user_id', $uid)
            ->withAttribute('actor_tier_id', $issuer->tierId())
            ->withAttribute('scopes', $issuer->isControlPlane() ? ['system', '*'] : ['*']);
    }

    private function isPanelSystemTokenPermitted(ServerRequestInterface $request, AppTier $activeTier): bool
    {
        if (!$activeTier->isControlPlane()) {
            return false;
        }
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $path = $request->getUri()->getPath();
        if (!$resolved instanceof ResolvedApiRouteContext && str_starts_with($path, '/api/v1/')) {
            $resolved = (new ResolvedApiRouteContextResolver())->resolve($request);
        }
        if ($resolved instanceof ResolvedApiRouteContext) {
            return $resolved->tier->isControlPlane()
                && (!$resolved->isExplicitThreePlaneRoute || $resolved->plane === ApiPlane::System);
        }

        return true;
    }

    private function matchesPanelSystemApiToken(string $token): bool
    {
        $candidateHash = hash('sha256', $token);
        $storedHash = strtolower(trim($this->settingsRepository->get('system_api_token_hash', '')));
        if ($storedHash !== '' && strlen($storedHash) === 64) {
            return hash_equals($storedHash, $candidateHash);
        }

        $configToken = ApiAuthConfigLoader::getSystemApiToken();

        return $configToken !== '' && hash_equals(hash('sha256', $configToken), $candidateHash);
    }
}
