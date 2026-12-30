<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\{ApiPlane, ResolvedApiRouteContext};
use App\Core\Security\Cryptography\{
    ActorTokenSigner, NonceCacheInterface, TierSignaturePayload, TierSignatureValidator
};
use App\Core\Tier\Application\Service\{RequestTierResolver, TierResolutionResult};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};
use App\Core\Api\Application\Compiler\GatewayActorManifestEnricher;
use App\Core\Api\Application\Service\TierApiAuthorizationService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;

/** Enterprise Tier API Gateway Middleware enforcing per-tier access, signatures, and actor attribution. */
final readonly class TierApiGatewayMiddleware implements MiddlewareInterface
{
    use ApiResponseTrait;

    private const string ERR_CODE_ACTOR_REQUIRES_SIG = 'ACTOR_TOKEN_REQUIRES_TIER_SIGNATURE';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private RequestTierResolver $tierResolver,
        private IdentityTierBindingGuard $identityGuard,
        private TierApiAuthorizationService $authorizationService,
        private ?TierSignatureValidator $signatureValidator = null,
        private ?ActorTokenSigner $actorTokenSigner = null,
        private ?NonceCacheInterface $actorJtiCache = null,
        private ?string $localNodeUuid = null,
        private ?GatewayActorManifestEnricher $actorEnricher = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!str_starts_with($request->getUri()->getPath(), '/api/v1/')) {
            return $handler->handle($request);
        }
        $guardResult = $this->verifyAndEnrichTierRequest($request);

        return $guardResult instanceof ResponseInterface ? $guardResult : $handler->handle($guardResult);
    }

    private function verifyAndEnrichTierRequest(
        ServerRequestInterface $request
    ): ServerRequestInterface|ResponseInterface {
        $resolution = $this->tierResolver->resolve($request);
        $resError = $this->resolveTierError($resolution);
        if ($resError !== null) {
            return $resError;
        }

        /** @var AppTier $targetTier */
        $targetTier = $resolution->tier;
        $validationResult = $this->validateTierAccess($resolution, $targetTier, $request);
        if ($validationResult instanceof ResponseInterface) {
            return $validationResult;
        }

        return $validationResult
            ->withUri($validationResult->getUri()->withPath($resolution->normalizedPath))
            ->withAttribute('app_tier', $targetTier)
            ->withAttribute('tier_id', $targetTier->tierId())
            ->withAttribute('tier_normalized_path', $resolution->normalizedPath);
    }

    private function validateTierAccess(
        TierResolutionResult $resolution,
        AppTier $targetTier,
        ServerRequestInterface $request
    ): ServerRequestInterface|ResponseInterface {
        $sigHeader = $request->getHeaderLine('X-Signature');
        $tierHeader = $request->getHeaderLine('X-Tier-Id');

        if ($sigHeader !== '' || $tierHeader !== '') {
            $cryptoResult = $this->verifyCryptographicSignature(
                $request, $resolution->normalizedPath, $targetTier, $tierHeader, $sigHeader
            );
            if ($cryptoResult instanceof ResponseInterface) {
                return $cryptoResult;
            }
            $request = $cryptoResult;
        }

        $actorResult = $this->applyActorTokenIfPresent($request, $targetTier);
        if ($actorResult instanceof ResponseInterface) {
            return $actorResult;
        }

        return $this->assertCrossTierChannelPolicy($actorResult, $targetTier, $resolution->normalizedPath)
            ?? $this->authorizeBindingAndCatalog($actorResult, $targetTier, $resolution->normalizedPath);
    }

    private function applyActorTokenIfPresent(
        ServerRequestInterface $request,
        AppTier $targetTier,
    ): ServerRequestInterface|ResponseInterface {
        $actorTokenHeader = trim($request->getHeaderLine('X-Actor-Token'));
        if ($actorTokenHeader === '') {
            return $request;
        }
        $verified = $this->verifyAndConsumeActorToken($request, $targetTier, $actorTokenHeader);
        if ($verified instanceof ResponseInterface) {
            return $verified;
        }
        $profileId = $verified['profile_id'] > 0 ? $verified['profile_id'] : null;
        $isSuper = ($verified['is_superuser'] ?? false) === true && $verified['tier_id'] === AppTier::panel()->tierId();

        return $request
            ->withAttribute('actor_token_verified', true)
            ->withAttribute('user_id', $verified['user_id'])
            ->withAttribute('actor_tier_id', $verified['tier_id'])
            ->withAttribute('profile_id', $verified['profile_id'])
            ->withAttribute('user', [
                'id' => $verified['user_id'], 'profile_id' => $profileId,
                'tier_id' => $verified['tier_id'], 'is_superuser' => $isSuper, 'is_active' => true,
            ]);
    }

    private function assertCrossTierChannelPolicy(
        ServerRequestInterface $request, AppTier $targetTier, string $normalizedPath,
    ): ?ResponseInterface {
        $issuer = $request->getAttribute('issuer_tier');
        $isPanelSigned = $request->getAttribute('tier_signature_verified') === true
            && $issuer instanceof AppTier && $issuer->isControlPlane() && !$targetTier->isControlPlane();
        if (
            !$isPanelSigned
            || $request->getAttribute('actor_token_verified') === true
            || $this->isSystemPlaneOrDiagnosticsEndpoint($request, $normalizedPath)
        ) {
            return null;
        }

        return $this->jsonError(
            $this->responseFactory,
            'ACTOR_TOKEN_REQUIRED: User-plane cross-tier requests require a signed X-Actor-Token.',
            403,
            ['code' => 'ACTOR_TOKEN_REQUIRED']
        );
    }

    private function isSystemPlaneOrDiagnosticsEndpoint(
        ServerRequestInterface $request,
        string $normalizedPath,
    ): bool {
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        if ($resolved instanceof ResolvedApiRouteContext && $resolved->plane === ApiPlane::System) {
            return true;
        }

        return str_starts_with($normalizedPath, '/api/v1/system/')
            || str_starts_with($normalizedPath, '/api/v1/cluster/')
            || preg_match('#^/api/v1/(?:[a-z][a-z0-9_-]{0,31}/)?system(?:/|$)#i', $request->getUri()->getPath()) === 1
            || in_array($normalizedPath, ['/api/v1/about/requirements', '/api/v1/security/lockouts'], true);
    }

    /** @return array<string, mixed>|ResponseInterface */
    private function verifyAndConsumeActorToken(
        ServerRequestInterface $request,
        AppTier $targetTier,
        string $actorTokenHeader,
    ): array|ResponseInterface {
        if ($request->getAttribute('tier_signature_verified') !== true) {
            return $this->jsonError(
                $this->responseFactory,
                self::ERR_CODE_ACTOR_REQUIRES_SIG . ': X-Actor-Token requires a verified tier signature.',
                401,
                ['code' => self::ERR_CODE_ACTOR_REQUIRES_SIG]
            );
        }
        $expectedAud = ($this->localNodeUuid !== null && trim($this->localNodeUuid) !== '')
            ? ($targetTier->value . ':' . trim($this->localNodeUuid))
            : $targetTier->value;
        $actorData = $this->actorTokenSigner?->verifyToken($actorTokenHeader, null, $expectedAud);
        if ($actorData === null) {
            return $this->jsonError($this->responseFactory, 'Invalid or expired X-Actor-Token.', 401);
        }
        $jtiKey = 'actor_jti:' . $actorData['jti'];
        $replayed = $this->actorJtiCache !== null
            && !$this->actorJtiCache->recordNonce($jtiKey, ActorTokenSigner::DEFAULT_TTL_SECONDS);

        return $replayed
            ? $this->jsonError(
                $this->responseFactory,
                'ACTOR_TOKEN_REPLAYED: X-Actor-Token jti has already been consumed.',
                401,
                ['code' => 'ACTOR_TOKEN_REPLAYED']
            )
            : $actorData;
    }

    private function authorizeBindingAndCatalog(
        ServerRequestInterface $request,
        AppTier $targetTier,
        string $normalizedPath
    ): ServerRequestInterface|ResponseInterface {
        if (!$this->identityGuard->isIdentityBoundToTier($targetTier, $request)) {
            return $this->jsonError(
                $this->responseFactory,
                'Cross-tier access denied: Authenticated identity is not bound to this tier.',
                403
            );
        }

        $grantedScopes = $request->getAttribute('scopes');
        $scopesList = is_array($grantedScopes) ? $grantedScopes : null;
        $issuerAttr = $request->getAttribute('issuer_tier');
        $verifiedPanelIssuer = ($issuerAttr instanceof AppTier && $issuerAttr->isControlPlane()
            && $request->getAttribute('tier_signature_verified') === true) ? AppTier::panel() : null;
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $catalogPath = $resolved instanceof ResolvedApiRouteContext
            ? $resolved->normalizedHandlerPath : $normalizedPath;
        $authError = $this->checkAuthorization(
            $targetTier, $request->getMethod(), $catalogPath, $scopesList, $verifiedPanelIssuer, $request
        );
        if ($authError !== null) {
            return $authError;
        }

        return $this->actorEnricher !== null
            ? $this->actorEnricher->enrichAndVerify($request, $targetTier, $catalogPath)
            : $request;
    }

    private function verifyCryptographicSignature(
        ServerRequestInterface $request,
        string $normalizedPath,
        AppTier $targetTier,
        string $tierHeader,
        string $sigHeader
    ): ServerRequestInterface|ResponseInterface {
        $issuerOrError = $this->resolveVerifiedIssuerTier($tierHeader, $sigHeader, $targetTier);
        if ($issuerOrError instanceof ResponseInterface) {
            return $issuerOrError;
        }

        $sigError = $this->validateSignaturePayload(
            $request, $normalizedPath, $issuerOrError, $targetTier, $sigHeader
        );
        if ($sigError !== null) {
            return $sigError;
        }

        $verified = $request
            ->withAttribute('issuer_tier', $issuerOrError)
            ->withAttribute('actor_tier_id', $issuerOrError->tierId())
            ->withAttribute('tier_signature_verified', true);

        if ($verified->getAttribute('auth_type') === null && $issuerOrError->isControlPlane()) {
            $verified = $verified
                ->withAttribute('auth_type', 'tier_signature')
                ->withAttribute('user_id', 1)
                ->withAttribute('scopes', ['system', '*'])
                ->withAttribute('user', [
                    'id' => 1, 'username' => 'panel_control_plane',
                    'email' => 'system@internal.invalid', 'is_superuser' => true, 'is_active' => true,
                ]);
        }

        return $verified;
    }

    private function resolveVerifiedIssuerTier(
        string $tierHeader,
        string $sigHeader,
        AppTier $targetTier
    ): AppTier|ResponseInterface {
        $issuerTier = ($sigHeader !== '' && $tierHeader !== '') ? AppTier::tryFromProfile($tierHeader) : null;

        return match (true) {
            $sigHeader === '' || $tierHeader === '' => $this->jsonError(
                $this->responseFactory,
                'Cryptographic inter-tier headers X-Signature and X-Tier-Id are required together.',
                400
            ),
            $issuerTier === null => $this->jsonError(
                $this->responseFactory,
                sprintf('Invalid issuer tier [%s] in X-Tier-Id header.', $tierHeader),
                400
            ),
            !$issuerTier->isControlPlane() && $issuerTier !== $targetTier => $this->jsonError(
                $this->responseFactory,
                sprintf(
                    'Cross-tier access denied: Issuer tier [%s] cannot access target tier [%s].',
                    $issuerTier->value,
                    $targetTier->value
                ),
                403
            ),
            default => $issuerTier,
        };
    }

    private function validateSignaturePayload(
        ServerRequestInterface $request,
        string $normalizedPath,
        AppTier $issuerTier,
        AppTier $targetTier,
        string $sigHeader
    ): ?ResponseInterface {
        if ($this->signatureValidator === null) {
            return $this->jsonError(
                $this->responseFactory,
                'TIER_SIGNATURE_VALIDATOR_UNAVAILABLE: Cryptographic tier signature validator is not configured.',
                401,
                ['code' => 'TIER_SIGNATURE_VALIDATOR_UNAVAILABLE']
            );
        }

        $payload = TierSignaturePayload::fromRaw(
            $request->getMethod(), $normalizedPath, (int) $request->getHeaderLine('X-Timestamp'),
            $request->getHeaderLine('X-Nonce'), (string) $request->getBody(),
            $request->getUri()->getQuery(), $request->getHeaderLine('X-Actor-Token')
        );

        $verification = $this->signatureValidator->verifyForTarget($issuerTier, $targetTier, $payload, $sigHeader);

        return !$verification->isValid
            ? $this->jsonError($this->responseFactory, $verification->errorMessage, $verification->httpStatus)
            : null;
    }

    private function resolveTierError(TierResolutionResult $resolution): ?ResponseInterface
    {
        if ($resolution->isError()) {
            return $this->jsonError(
                $this->responseFactory,
                $resolution->reason ?? 'Target architectural tier is required.',
                400
            );
        }

        return $resolution->tier === null
            ? $this->jsonError($this->responseFactory, 'Unable to resolve target architectural tier.', 400)
            : null;
    }

    private function resolveControlPlaneManagedTier(ServerRequestInterface $request, AppTier $tier): ?AppTier
    {
        $isSessionUser = $request->getAttribute('api_key') === null
            && ((int) ($request->getAttribute('user_id') ?? 0) > 0 || is_array($request->getAttribute('user')));
        if (!$tier->isControlPlane() || !$isSessionUser) {
            return null;
        }
        $q = $request->getQueryParams();
        $raw = $q['tier'] ?? $q['level'] ?? $request->getHeaderLine('X-Admin-Tier');
        $candidate = is_string($raw) && trim($raw) !== '' ? AppTier::tryFromProfile(trim($raw)) : null;

        return ($candidate !== null && $candidate !== $tier) ? $candidate : null;
    }

    /** @param list<string>|null $grantedScopes */
    private function checkAuthorization(
        AppTier $tier, string $httpMethod, string $normalizedPath,
        ?array $grantedScopes = null, ?AppTier $issuerTier = null,
        ?ServerRequestInterface $request = null,
    ): ?ResponseInterface {
        $managedTier = ($issuerTier === null && $request !== null)
            ? $this->resolveControlPlaneManagedTier($request, $tier)
            : null;
        $res = match (true) {
            $managedTier !== null => $this->authorizationService->authorize(
                $tier, $httpMethod, $normalizedPath, $grantedScopes, null, $managedTier
            ),
            $issuerTier !== null => $this->authorizationService->authorize(
                $tier, $httpMethod, $normalizedPath, $grantedScopes, $issuerTier
            ),
            default => $this->authorizationService->authorize($tier, $httpMethod, $normalizedPath, $grantedScopes),
        };
        $isExt = $request?->getAttribute('extension_api_route_matched') === true;
        if ($res->errorCode === 'API_METHOD_UNKNOWN' && $isExt) {
            return null;
        }

        return $res->isForbidden()
            ? $this->jsonError($this->responseFactory, $res->errorMessage, $res->httpStatus)
            : null;
    }
}

