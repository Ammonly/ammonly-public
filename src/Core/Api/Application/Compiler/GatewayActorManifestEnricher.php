<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ActorCompiledManifest;
use App\Core\Api\Domain\Model\ApiActorIdentity;
use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Model\ResolvedApiRouteContext;
use App\Core\Api\Domain\Model\TierCompiledManifest;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Runtime gateway collaborator resolving `ApiActorIdentity` and enforcing Level-1/Level-2
 * compiled API manifests (`TierCompiledManifest` & `ActorCompiledManifest`) on live HTTP calls.
 *
 * @package App\Core\Api\Application\Compiler
 */
final readonly class GatewayActorManifestEnricher
{
    use ApiResponseTrait;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private TierApiCompilerService $tierCompiler,
        private ActorApiCompilerService $actorCompiler,
        private PermissionContextFactory $contextFactory = new PermissionContextFactory(),
    ) {
    }

    /**
     * Enforces active-module visibility (`404` on disabled modules) and actor manifest boundaries,
     * enriching the request with `actor_compiled_manifest` and `api_actor_identity`.
     */
    public function enrichAndVerify(
        ServerRequestInterface $request,
        AppTier $targetTier,
        string $catalogPath,
    ): ServerRequestInterface|ResponseInterface {
        $tierManifest = $this->tierCompiler->loadOrCompile($targetTier);
        $targetModule = $this->extractEngineModuleName($catalogPath);
        $managedTier = $this->resolveManagedTier($request, $targetTier);
        $useManagedManifest = $managedTier !== null
            && $targetModule !== null
            && !$tierManifest->hasActiveModule($targetModule);
        $moduleManifest = $useManagedManifest ? $this->tierCompiler->loadOrCompile($managedTier) : $tierManifest;
        if ($targetModule !== null && $moduleManifest->isDisabledModule($targetModule)) {
            $msg = sprintf(
                'Endpoint unavailable: Module "%s" is disabled on tier "%s".',
                $targetModule,
                $moduleManifest->tier->value
            );

            return $this->jsonError($this->responseFactory, $msg, 404, ['code' => 'MODULE_API_DISABLED']);
        }

        $actor = $this->resolveActorIdentity($request, $targetTier);
        if ($actor === null) {
            return $this->jsonError(
                $this->responseFactory,
                'Authenticated actor identity is required for non-guest API access.',
                401,
                ['code' => 'ACTOR_IDENTITY_REQUIRED']
            );
        }

        return $this->attachOrRejectActorManifest($request, $actor, $tierManifest, $catalogPath);
    }

    private function attachOrRejectActorManifest(
        ServerRequestInterface $request,
        ApiActorIdentity $actor,
        TierCompiledManifest $tierManifest,
        string $catalogPath,
    ): ServerRequestInterface|ResponseInterface {
        $actorManifest = $this->actorCompiler->loadOrCompileForActor($actor);
        $apiKey = $request->getAttribute('api_key');
        $isUncatalogedExtension = $request->getAttribute('extension_api_route_matched') === true
            && !$this->isTierPlaneEndpointCataloged($request, $tierManifest, $actor->plane, $catalogPath);

        if (
            $apiKey instanceof ApiKey
            && !$apiKey->isSystemAccount
            && !$isUncatalogedExtension
            && !$this->isActorEndpointPermitted($request, $actorManifest, $catalogPath)
        ) {
            return $this->jsonError(
                $this->responseFactory,
                'Endpoint is not exposed in the compiled manifest for this API actor.',
                404,
                ['code' => 'ACTOR_ENDPOINT_NOT_EXPOSED']
            );
        }

        if (
            $apiKey === null
            && $actor->plane === ApiPlane::User
            && !$actor->hasSystemRootContext
            && $this->actorCompiler->hasPermissionGuard()
            && $this->isTierPlaneEndpointCataloged($request, $tierManifest, $actor->plane, $catalogPath)
            && !$this->isActorEndpointPermitted($request, $actorManifest, $catalogPath)
        ) {
            return $this->jsonError(
                $this->responseFactory,
                'Access denied by compiled actor capability manifest.',
                403,
                ['code' => 'ACTOR_CAPABILITY_DENIED']
            );
        }

        return $request
            ->withAttribute('api_actor_identity', $actor)
            ->withAttribute('actor_compiled_manifest', $actorManifest);
    }

    private function resolveActorIdentity(ServerRequestInterface $request, AppTier $targetTier): ?ApiActorIdentity
    {
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $plane = $resolved instanceof ResolvedApiRouteContext ? $resolved->plane : ApiPlane::User;
        $hasTierAttr = ($request->getAttribute('request_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('app_tier')) !== null;
        $permCtx = $this->contextFactory->createFromRequest(
            $hasTierAttr ? $request : $request->withAttribute('app_tier', $targetTier)
        );
        $apiKey = $request->getAttribute('api_key');

        if ($apiKey instanceof ApiKey) {
            return ApiActorIdentity::fromApiKey($apiKey, $permCtx->actorStructureIds, $targetTier);
        }
        if ($plane === ApiPlane::Guest) {
            return ApiActorIdentity::forGuestTier($targetTier);
        }

        return $this->resolveSessionOrRootIdentity($request, $targetTier, $plane, $permCtx);
    }

    private function resolveSessionOrRootIdentity(
        ServerRequestInterface $request,
        AppTier $targetTier,
        ApiPlane $plane,
        \App\Core\Engine\Domain\Model\PermissionContext $permCtx,
    ): ?ApiActorIdentity {
        $issuerTier = $request->getAttribute('issuer_tier');
        $actorTokenVerified = $request->getAttribute('actor_token_verified') === true;
        $hasRootContext = $issuerTier === AppTier::from('panel')
            && (!$actorTokenVerified || $permCtx->isSuperuser)
            && ($request->getAttribute('tier_signature_verified') === true
                || $request->getAttribute('auth_type') === 'internal');
        $uid = $permCtx->actorUserId;
        if ($uid <= 0 && !$hasRootContext) {
            return null;
        }
        $boundUserId = $uid > 0 ? $uid : 1;
        $actorPrefix = $hasRootContext ? 'root_' : 'user_t' . $permCtx->actorTierId . '_';

        return new ApiActorIdentity(
            actorKey:             $actorPrefix . $targetTier->value . '_' . max(0, $uid),
            tier:                 $targetTier,
            plane:                $plane,
            boundUserId:          $boundUserId,
            profileId:            $permCtx->actorProfileId,
            accessId:             $permCtx->actorAccessId,
            structureIds:         $permCtx->actorStructureIds,
            hasSystemRootContext: $hasRootContext,
            isSuperuserContext:   $permCtx->isSuperuser,
        );
    }

    private function isActorEndpointPermitted(
        ServerRequestInterface $request,
        ActorCompiledManifest $manifest,
        string $catalogPath,
    ): bool {
        $method = $request->getMethod();
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $rawPath = $resolved instanceof ResolvedApiRouteContext ? $resolved->rawPath : $request->getUri()->getPath();

        return $manifest->matchEndpoint($method, $rawPath) !== null
            || $manifest->matchEndpoint($method, $catalogPath) !== null;
    }

    private function isTierPlaneEndpointCataloged(
        ServerRequestInterface $request,
        TierCompiledManifest $tierManifest,
        ApiPlane $plane,
        string $catalogPath,
    ): bool {
        $method = $request->getMethod();
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $rawPath = $resolved instanceof ResolvedApiRouteContext ? $resolved->rawPath : $request->getUri()->getPath();

        return $tierManifest->matchEndpoint($plane, $method, $rawPath) !== null
            || $tierManifest->matchEndpoint($plane, $method, $catalogPath) !== null;
    }

    private function resolveManagedTier(ServerRequestInterface $request, AppTier $targetTier): ?AppTier
    {
        if (!$targetTier->isControlPlane() || $request->getAttribute('api_key') !== null) {
            return null;
        }
        $q = $request->getQueryParams();
        $raw = $q['tier'] ?? $q['level'] ?? $request->getHeaderLine('X-Admin-Tier');
        $tier = is_string($raw) && trim($raw) !== '' ? AppTier::tryFromProfile(trim($raw)) : null;

        return ($tier !== null && $tier !== $targetTier) ? $tier : null;
    }

    private function extractEngineModuleName(string $catalogPath): ?string
    {
        $pattern = '#^/api/v1/(?:(?:system|user|guest)/)?engine/([a-z][a-z0-9_]*)(?:/|$)#';
        if (preg_match($pattern, $catalogPath, $m) !== 1) {
            return null;
        }

        return $m[1];
    }
}
