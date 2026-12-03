<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Cache\Adapter\ApcuWithFileFallbackCache;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Cryptography\NonceCacheInterface;
use App\Core\Security\Cryptography\Psr16NonceCache;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Tier\Application\DTO\ClusterHandshakeRequestDto;
use App\Core\Tier\Application\DTO\ClusterOfflineStateRequestDto;
use App\Core\Tier\Application\DTO\UpdateTierIndexingRequestDto;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\NodeClusterIdentityService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Service\OfflineModeService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Yiisoft\Cache\File\FileCache;

/**
 * REST API Controller handling inbound Panel cluster handshakes, health probes, and two-way unpair revocations.
 *
 * @package App\Core\Tier\Presentation\Api
 */
final readonly class ClusterNodeHandshakeApiController
{
    private const string JSON_CONTENT_TYPE = 'application/json; charset=UTF-8';
    private const string MODULE_CLUSTER_NODES = 'cluster_nodes';
    private const string MODULE_SERVER_INSTANCES = 'server_instances';

    private const int NONCE_TTL_SECONDS = 600;

    private NodeClusterIdentityService $identityService;
    private RequestValidationService $validationService;
    private ClusterPeerKeyStore $peerKeyStore;
    private NonceCacheInterface $nonceCache;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        ?NodeClusterIdentityService $identityService = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?ClusterPeerKeyStore $peerKeyStore = null,
        ?NonceCacheInterface $nonceCache = null,
    ) {
        $this->identityService = $identityService ?? new NodeClusterIdentityService();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->peerKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore();
        $nonceDir = $this->peerKeyStore->getClusterDirectory() . '/nonces';
        $fileCache = (new FileCache($nonceDir))->withDirectoryLevel(0);
        $this->nonceCache = $nonceCache ?? new Psr16NonceCache(
            new ApcuWithFileFallbackCache($fileCache),
            $nonceDir
        );
    }

    /**
     * POST /api/v1/{tier}/cluster/handshake
     */
    public function handshake(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validationService->validateRequest($request, ClusterHandshakeRequestDto::class);
        if (!$validation->isValid() || $validation->getDto() === null) {
            return $this->jsonResponse(422, [
                'success' => false,
                'error'   => 'Invalid cluster handshake payload.',
                'errors'  => $validation->getErrors(),
            ]);
        }

        try {
            /** @var ClusterHandshakeRequestDto $dto */
            $dto = $validation->getDto();
            $localTier = $this->resolveLocalTier($request);
            $receipt = $this->identityService->acceptHandshake($dto, $localTier);

            return $this->jsonResponse(200, ['success' => true, 'data' => $receipt]);
        } catch (RuntimeException $e) {
            error_log('[ClusterNodeHandshakeApiController::handshake] ' . $e->getMessage());

            return $this->jsonResponse(403, [
                'success' => false,
                'error'   => 'Cluster handshake verification failed.',
            ]);
        }
    }

    /**
     * GET /api/v1/{tier}/cluster/health
     */
    public function health(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isPanelCaller($request)) {
            return $this->jsonResponse(403, [
                'success' => false,
                'error'   => 'Only the paired Panel control-plane may query cluster node health.',
            ]);
        }

        $localTier = $this->resolveLocalTier($request);
        $health = $this->identityService->buildHealthStatus($localTier);

        return $this->jsonResponse(200, ['success' => true, 'data' => $health]);
    }

    /**
     * POST /api/v1/{tier}/cluster/unpair
     */
    public function unpair(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAuthorizedClusterUnpair($request)) {
            return $this->jsonResponse(403, [
                'success' => false,
                'error'   => 'Only the paired Panel control-plane may revoke node pairing.',
            ]);
        }

        $localTier = $this->resolveLocalTier($request);
        $revoked = $this->identityService->revokePanelPairing($localTier);

        return $this->jsonResponse(200, ['success' => true, 'data' => $revoked]);
    }

    /**
     * POST /api/v1/{tier}/cluster/indexing
     */
    public function updateIndexing(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAuthorizedClusterUnpair($request)) {
            return $this->jsonResponse(403, [
                'success' => false,
                'error'   => 'Only the paired Panel control-plane may update node search indexing.',
            ]);
        }

        $validation = $this->validationService->validateRequest($request, UpdateTierIndexingRequestDto::class);
        if (!$validation->isValid() || $validation->getDto() === null) {
            return $this->jsonResponse(422, [
                'success' => false,
                'error'   => 'Invalid cluster indexing payload.',
                'errors'  => $validation->getErrors(),
            ]);
        }

        /** @var UpdateTierIndexingRequestDto $dto */
        $dto = $validation->getDto();
        $localTier = $this->resolveLocalTier($request);
        $applied = $this->identityService->applySearchIndexing($localTier, $dto->enabled());

        return $this->jsonResponse(200, ['success' => true, 'data' => $applied]);
    }

    /**
     * POST /api/v1/{tier}/cluster/offline
     */
    public function updateOfflineMode(
        ServerRequestInterface $request,
        ?OfflineModeService $offlineService = null,
    ): ResponseInterface {
        if (!$this->isAuthorizedClusterUnpair($request)) {
            return $this->jsonResponse(403, [
                'success' => false,
                'error'   => 'Only the paired Panel control-plane may update node offline state.',
            ]);
        }

        $validation = $this->validationService->validateRequest($request, ClusterOfflineStateRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof ClusterOfflineStateRequestDto) {
            return $this->jsonResponse(422, [
                'success' => false,
                'error'   => 'Invalid cluster offline payload.',
                'errors'  => $validation->getErrors(),
            ]);
        }

        $localTier = $this->resolveLocalTier($request);
        $svc = $offlineService ?? new OfflineModeService(dirname(__DIR__, 4), $this->peerKeyStore);
        $state = $dto->enabled()
            ? $svc->enable($localTier, $dto->offlineMessage, $dto->retryAfterSeconds, $dto->ttlSeconds)
            : $svc->disable($localTier);

        return $this->jsonResponse(200, ['success' => true, 'data' => $state]);
    }

    /**
     * POST /api/v1/system/cache/purge
     */
    public function purgeCache(ServerRequestInterface $request): ResponseInterface
    {
        $issuer = $request->getAttribute('issuer_tier');
        $isGatewayVerifiedPanel = ($issuer === AppTier::panel() || $issuer === AppTier::panel()->value)
            && $request->getAttribute('tier_signature_verified') === true;
        if (!$isGatewayVerifiedPanel && !$this->isAuthorizedClusterUnpair($request)) {
            return $this->jsonResponse(403, [
                'success' => false,
                'error'   => 'Only the paired Panel control-plane may purge runtime caches on this node.',
            ]);
        }

        $localTier = $this->resolveLocalTier($request);
        $stats = \App\Core\Cache\Service\RuntimeCachePurgerService::purgeTier(dirname(__DIR__, 4), $localTier);

        return $this->jsonResponse(200, ['success' => true, 'data' => $stats]);
    }

    public function isAuthorizedPanelControlCall(ServerRequestInterface $request): bool
    {
        return $this->isAuthorizedClusterUnpair($request);
    }

    private function isPanelCaller(ServerRequestInterface $request): bool
    {
        if (!$this->hasValidClusterRoleHeaderIfPresent($request)) {
            return false;
        }
        if ($this->hasPanelNodePermission($request) || $this->hasVerifiedPanelHmacSignature($request)) {
            return true;
        }
        $authType = $request->getAttribute('auth_type');
        $isUserAuth = is_string($authType) && in_array($authType, ['session', 'token', 'api_token'], true);
        $issuer = $request->getAttribute('issuer_tier');

        return !$isUserAuth && ($issuer === AppTier::panel() || $issuer === AppTier::panel()->value);
    }

    private function isAuthorizedClusterUnpair(ServerRequestInterface $request): bool
    {
        return $this->hasValidClusterRoleHeaderIfPresent($request)
            && ($this->hasVerifiedPanelHmacSignature($request) || $this->hasPanelNodePermission($request));
    }

    private function hasValidClusterRoleHeaderIfPresent(ServerRequestInterface $request): bool
    {
        if (!$request->hasHeader('X-Cluster-Role')) {
            return true;
        }
        $role = strtolower(trim($request->getHeaderLine('X-Cluster-Role')));

        return $role !== '' && $role === AppTier::panel()->value;
    }

    private function hasPanelNodePermission(ServerRequestInterface $request): bool
    {
        $actorTierAttr = $request->getAttribute('actor_tier_id');
        if (
            $this->permissionGuard === null
            || ($actorTierAttr !== null && (int) $actorTierAttr !== AppTier::panel()->tierId())
        ) {
            return false;
        }

        $ctxAttr = $request->getAttribute('permission_context');
        $ctx = $ctxAttr instanceof PermissionContext
            ? $ctxAttr
            : $this->contextFactory?->createFromRequest($request);
        if (
            !$ctx instanceof PermissionContext
            || !$ctx->isAuthenticated()
            || $ctx->actorTierId !== AppTier::panel()->tierId()
        ) {
            return false;
        }

        return $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_CLUSTER_NODES)
            || $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_SERVER_INSTANCES)
            || $this->permissionGuard->canTool($ctx, self::MODULE_SERVER_INSTANCES);
    }

    private function hasVerifiedPanelHmacSignature(ServerRequestInterface $request): bool
    {
        $signature = trim($request->getHeaderLine('X-Signature'));
        $timestampRaw = trim($request->getHeaderLine('X-Timestamp'));
        $nonce = trim($request->getHeaderLine('X-Nonce'));
        $signingKey = $this->peerKeyStore->resolvePairedSigningKey(AppTier::panel());
        $isEligible = $signature !== ''
            && $nonce !== ''
            && $timestampRaw !== ''
            && ctype_digit($timestampRaw)
            && abs(time() - (int) $timestampRaw) <= 300
            && $signingKey !== null
            && strlen($signingKey) >= 32;
        if (!$isEligible || $signingKey === null) {
            return false;
        }

        $matched = $this->matchesPanelSignatureForPath($request, $signingKey, (int) $timestampRaw, $nonce, $signature);

        return $matched && $this->nonceCache->recordNonce('cluster_panel:' . $nonce, self::NONCE_TTL_SECONDS);
    }

    private function matchesPanelSignatureForPath(
        ServerRequestInterface $request,
        string $signingKey,
        int $timestamp,
        string $nonce,
        string $signature,
    ): bool {
        $rawBody = $this->resolveRawBodyForHmac($request);
        $signer = new TierCryptographicSigner([AppTier::panel()->value => $signingKey]);
        $rawPath = $request->getUri()->getPath();
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        $canonicalPath = $tierAlt !== ''
            ? (string) preg_replace('#^/api/v1/(?:' . $tierAlt . ')(/|$)#', '/api/v1$1', $rawPath)
            : $rawPath;

        foreach (array_unique([$rawPath, $canonicalPath]) as $candidatePath) {
            $payload = TierSignaturePayload::fromRaw(
                $request->getMethod(),
                $candidatePath,
                $timestamp,
                $nonce,
                $rawBody
            );
            if (hash_equals($signer->sign(AppTier::panel(), $payload), $signature)) {
                return true;
            }
        }

        return false;
    }

    private function resolveRawBodyForHmac(ServerRequestInterface $request): string
    {
        $stream = $request->getBody();
        $raw = (string) $stream;
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        if ($raw !== '') {
            return $raw;
        }
        $parsed = $request->getParsedBody();

        return is_array($parsed) && $parsed !== []
            ? (string) json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : '';
    }

    private function resolveLocalTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('app_tier') ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }
        if (is_string($attr) && $attr !== '') {
            $resolved = AppTier::tryFromProfile($attr);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return (new TierPrefixResolver())->resolveTier();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(int $status, array $payload): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE);
        $response->getBody()->write((string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $response;
    }
}
