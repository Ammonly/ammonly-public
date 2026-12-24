<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\ClusterAwareTierApiClient;
use App\Core\Api\Client\ClusterTierClientRuntimeRegistry;
use App\Core\Api\Client\HttpTierApiClient;
use App\Core\Api\Client\InternalSubRequestApiClient;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse;
use App\Core\Assistant\Application\DTO\AiSchemaUpdateDto;
use App\Core\Assistant\Application\DTO\AiUserProvisionDto;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Cryptography\ActorTokenRuntimeFactory;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves AI Copilot runtime/admin target tiers and proxies Control-Plane AI administrative
 * requests (`/api/v1/integrations/{id}/ai-*`, `/api/v1/logs/ai-chat/{id}/payload`) to paired
 * remote workload nodes (`topology_mode = 'remote'`) over signed `ClusterAwareTierApiClient`.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class RemoteTierAiAdminProxyService
{
    private ResponseFactoryInterface $responseFactory;

    public function __construct(
        private ?AppTier $localNodeTier = null,
        private ?TierTopologyService $topologyService = null,
        private ?TierApiClientInterface $clusterClient = null,
        private ?string $basePath = null,
        ?ResponseFactoryInterface $responseFactory = null,
    ) {
        $this->responseFactory = $responseFactory ?? new Psr17Factory();
    }

    public function resolveCurrentTier(ServerRequestInterface $req, PermissionContext $ctx): AppTier
    {
        $candidate = $this->extractGatewayTierAttribute($req);
        if ($candidate === null || !$this->isActorPermittedOnTier($candidate, $ctx)) {
            $hdr = trim($req->getHeaderLine('X-App-Tier'));
            $parsedHdr = $hdr !== '' ? AppTier::tryFromProfile($hdr) : null;
            $candidate = ($parsedHdr !== null && $this->isActorPermittedOnTier($parsedHdr, $ctx))
                ? $parsedHdr
                : null;
        }
        if ($candidate !== null) {
            return $candidate;
        }

        if (
            $this->localNodeTier !== null
            && !$this->localNodeTier->isControlPlane()
            && $ctx->actorTierId === AppTier::panel()->tierId()
        ) {
            return $this->localNodeTier;
        }

        return AppTier::tryFromTierId($ctx->actorTierId) ?? ($this->localNodeTier ?? AppTier::panel());
    }

    public function resolveAdminManagedTier(ServerRequestInterface $req, PermissionContext $ctx): AppTier
    {
        if ($ctx->actorTierId !== AppTier::panel()->tierId()) {
            return AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::panel();
        }
        if ($this->localNodeTier !== null && !$this->localNodeTier->isControlPlane()) {
            return $this->localNodeTier;
        }

        return $this->resolveExplicitAdminTierOverride($req) ?? $this->resolveFallbackAdminTier($req);
    }

    public function shouldProxyToRemoteNode(AppTier $targetTier): bool
    {
        if (
            $this->localNodeTier === null
            || !$this->localNodeTier->isControlPlane()
            || $targetTier->isControlPlane()
            || $targetTier === $this->localNodeTier
        ) {
            return false;
        }

        $topology = ($this->topologyService ?? new TierTopologyService())
            ->listTiers('all', $targetTier->value, true)[0] ?? null;

        return $topology !== null && $topology->topologyMode === 'remote';
    }

    /**
     * Executes `$localAction($resolvedTier)` locally or transparently forwards to the paired remote node.
     *
     * @param Closure(AppTier): ResponseInterface $localAction
     * @param array<string, mixed>                $remotePayload
     * @param Closure(AppTier): void|null         $beforeProxyGuard
     */
    public function executeOrProxy(
        ServerRequestInterface $req,
        PermissionContext $ctx,
        string $method,
        string $endpoint,
        Closure $localAction,
        array $remotePayload = [],
        ?Closure $beforeProxyGuard = null,
    ): ResponseInterface {
        $tier = $this->resolveAdminManagedTier($req, $ctx);
        if (!$this->shouldProxyToRemoteNode($tier)) {
            return $localAction($tier);
        }
        if ($beforeProxyGuard !== null) {
            $beforeProxyGuard($tier);
        }

        return $this->forwardAdminRequest($tier, $method, $endpoint, $ctx, $remotePayload);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $query
     */
    public function forwardAdminRequest(
        AppTier $targetTier,
        string $method,
        string $endpoint,
        PermissionContext $actorContext,
        array $payload = [],
        array $query = [],
    ): ResponseInterface {
        $client = $this->bindActorContext($this->resolveClusterClient(), $actorContext);
        $upper = strtoupper($method);
        $res = match ($upper) {
            'POST'  => $client->post($targetTier, $endpoint, $payload),
            'PUT'   => $client->put($targetTier, $endpoint, $payload),
            default => $client->get($targetTier, $endpoint, $query),
        };

        return $this->toHttpResponse($res);
    }

    public static function assertProvisionCeiling(
        PermissionGuard $guard,
        AppTier $tier,
        PermissionContext $ctx,
        AiUserProvisionDto $dto,
    ): void {
        try {
            $guard->assertDelegatedIdentityCeiling(
                'integrations',
                $ctx,
                $tier->tierId(),
                $dto->profileId,
                max(1, (int) ($dto->accessId ?? 1)),
                [],
                $dto->enableChatOnProfile
            );
        } catch (PermissionDeniedException) {
            throw new AiCopilotException(
                'Forbidden: Requested AI user profile or access rule exceeds actor privilege ceiling.',
                'ai_privilege_ceiling',
                403
            );
        }
    }

    /** @return array<string, mixed> */
    public static function serializeProvisionPayload(AiUserProvisionDto $dto): array
    {
        return array_filter([
            'username'               => $dto->username,
            'first_name'             => $dto->firstName,
            'last_name'              => $dto->lastName,
            'profile_id'             => $dto->profileId,
            'access_id'              => $dto->accessId,
            'structure_id'           => $dto->structureId,
            'company_id'             => $dto->companyId,
            'visibility_scope'       => $dto->visibilityScope,
            'enable_chat_on_profile' => $dto->enableChatOnProfile,
        ], static fn(mixed $v): bool => $v !== null);
    }

    /** @return array<string, mixed> */
    public static function serializeSchemaPayload(AiSchemaUpdateDto $dto): array
    {
        return [
            'schema_json'      => $dto->schemaJson,
            'hard_policy_json' => $dto->hardPolicyJson,
            'reset_to_default' => $dto->resetToDefault,
        ];
    }

    private function resolveExplicitAdminTierOverride(ServerRequestInterface $req): ?AppTier
    {
        $q = $req->getQueryParams();
        $candidates = [
            $q['tier'] ?? null,
            $q['level'] ?? null,
            $req->getHeaderLine('X-Target-Tier'),
        ];
        foreach ($candidates as $raw) {
            $parsed = is_string($raw) && trim($raw) !== '' ? AppTier::tryFromProfile(trim($raw)) : null;
            if ($parsed !== null) {
                return $parsed;
            }
        }

        $attrTier = $this->extractGatewayTierAttribute($req);

        return ($attrTier !== null && !$attrTier->isControlPlane()) ? $attrTier : null;
    }

    private function resolveFallbackAdminTier(ServerRequestInterface $req): AppTier
    {
        $rawPath = $req->getUri()->getPath();
        $isExplicitPanelPath = str_starts_with($rawPath, '/api/v1/panel/')
            || str_starts_with($rawPath, '/panel/api/v1/');
        if (!$isExplicitPanelPath && $req->getAttribute('tier_signature_verified') !== true) {
            $sessionLevel = SystemLevelResolver::resolveSessionLevel();
            $parsedSession = is_string($sessionLevel) && trim($sessionLevel) !== ''
                ? AppTier::tryFromProfile(trim($sessionLevel))
                : null;
            if ($parsedSession !== null) {
                return $parsedSession;
            }
        }

        $attrTier = $this->extractGatewayTierAttribute($req);
        if ($attrTier !== null) {
            return $attrTier;
        }

        $hdr = trim($req->getHeaderLine('X-App-Tier'));

        return ($hdr !== '' ? AppTier::tryFromProfile($hdr) : null)
            ?? ($this->localNodeTier ?? AppTier::panel());
    }

    private function extractGatewayTierAttribute(ServerRequestInterface $req): ?AppTier
    {
        $attr = $req->getAttribute('app_tier') ?? $req->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }

        return is_string($attr) && trim($attr) !== '' ? AppTier::tryFromProfile(trim($attr)) : null;
    }

    private function isActorPermittedOnTier(AppTier $tier, PermissionContext $ctx): bool
    {
        return $tier->tierId() === $ctx->actorTierId || $ctx->actorTierId === AppTier::panel()->tierId();
    }

    private function resolveClusterClient(): TierApiClientInterface
    {
        $registered = $this->clusterClient ?? ClusterTierClientRuntimeRegistry::get();
        if ($registered !== null) {
            return $registered;
        }

        $root = $this->basePath ?? dirname(__DIR__, 5);
        $localTier = $this->localNodeTier ?? AppTier::panel();

        return new ClusterAwareTierApiClient(
            localTier: $localTier,
            localClient: null,
            topologyService: $this->topologyService ?? new TierTopologyService(),
            peerKeyStore: new ClusterPeerKeyStore($root),
            fallbackSigner: new TierCryptographicSigner(),
            basePath: $root,
            actorSigner: ActorTokenRuntimeFactory::createForTier($localTier, $root),
        );
    }

    private function bindActorContext(
        TierApiClientInterface $client,
        PermissionContext $actorContext,
    ): TierApiClientInterface {
        return match (true) {
            $client instanceof ClusterAwareTierApiClient   => $client->withActorContext($actorContext),
            $client instanceof HttpTierApiClient           => $client->withActorContext($actorContext),
            $client instanceof InternalSubRequestApiClient => $client->withActorContext($actorContext),
            default                                        => $client,
        };
    }

    private function toHttpResponse(TierApiResponse $res): ResponseInterface
    {
        $status = $res->statusCode >= 100 && $res->statusCode <= 599 ? $res->statusCode : 502;
        if ($res->rawBody !== '' && json_validate($res->rawBody)) {
            $response = $this->responseFactory->createResponse($status)->withHeader('Content-Type', 'application/json');
            $response->getBody()->write($res->rawBody);

            return $response;
        }

        $body = $status >= 400
            ? [
                'success' => false,
                'error'   => $res->error ?? ('Remote tier returned HTTP ' . $status),
                'meta'    => $res->meta,
            ]
            : ['success' => true, 'data' => $res->data];

        $response = $this->responseFactory->createResponse($status)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $response;
    }
}
