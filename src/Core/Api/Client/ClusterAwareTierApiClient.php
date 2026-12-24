<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Cryptography\ActorTokenSigner;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Tier\Application\DTO\TierTopologyDto;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Infrastructure\Http\ClusterHttpTransportClient;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Topology-aware `TierApiClientInterface` routing inter-tier calls across All-in-One and Multi-Server clusters.
 *
 * Consults `TierTopologyService` (`p_core_tiers`) first:
 * - Uninstalled / inactive tiers fail fast with HTTP 503 (`connection_status = unpaired`), zero SQL queries.
 * - Remote paired tiers (`topologyMode = remote`, `pairingStatus = paired`) dispatch over signed HTTPS
 *   using `HttpTierApiClient` + `ClusterHttpTransportClient` (SPKI TLS pin + `SsrfGuard` IP-pinning).
 * - Local active tiers (`topologyMode = local`) dispatch through `InternalSubRequestApiClient` so All-in-One
 *   and Multi-Server topologies traverse the exact same `/api/v1/*` REST API boundary.
 *
 * @package App\Core\Api\Client
 */
final readonly class ClusterAwareTierApiClient implements TierApiClientInterface
{
    private ClusterHttpTransportClient $transportClient;
    private bool $hasCustomTransport;

    public function __construct(
        private AppTier $localTier,
        private ?TierApiClientInterface $localClient,
        private TierTopologyService $topologyService,
        private ClusterPeerKeyStore $peerKeyStore,
        private TierCryptographicSigner $fallbackSigner,
        private string $basePath,
        ?ClusterHttpTransportClient $transportClient = null,
        private ?CurrentUser $currentUser = null,
        private ?ActorTokenSigner $actorSigner = null,
        private ?SessionInterface $session = null,
        private ?PermissionContext $actorContext = null,
    ) {
        $this->transportClient = $transportClient ?? new ClusterHttpTransportClient($basePath, true);
        $this->hasCustomTransport = $transportClient !== null;
    }

    public function withActorContext(?PermissionContext $actorContext): self
    {
        $local = $this->localClient instanceof InternalSubRequestApiClient
            ? $this->localClient->withActorContext($actorContext)
            : $this->localClient;

        return new self(
            $this->localTier,
            $local,
            $this->topologyService,
            $this->peerKeyStore,
            $this->fallbackSigner,
            $this->basePath,
            $this->hasCustomTransport ? $this->transportClient : null,
            $this->currentUser,
            $this->actorSigner,
            $this->session,
            $actorContext,
        );
    }

    public function get(
        AppTier $targetTier,
        string $endpoint,
        array $queryParams = [],
        ?ApiPlane $plane = null,
    ): TierApiResponse {
        $client = $this->resolveClientOrError($targetTier, $plane);

        return $client instanceof TierApiResponse
            ? $client
            : $client->get($targetTier, $endpoint, $queryParams, $plane);
    }

    public function post(
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        $client = $this->resolveClientOrError($targetTier, $plane);

        return $client instanceof TierApiResponse
            ? $client
            : $client->post($targetTier, $endpoint, $payload, $plane, $idempotencyKey);
    }

    public function put(
        AppTier $targetTier,
        string $endpoint,
        array $payload = [],
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        $client = $this->resolveClientOrError($targetTier, $plane);

        return $client instanceof TierApiResponse
            ? $client
            : $client->put($targetTier, $endpoint, $payload, $plane, $idempotencyKey);
    }

    public function delete(
        AppTier $targetTier,
        string $endpoint,
        ?ApiPlane $plane = null,
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        $client = $this->resolveClientOrError($targetTier, $plane);

        return $client instanceof TierApiResponse
            ? $client
            : $client->delete($targetTier, $endpoint, $plane, $idempotencyKey);
    }

    private function resolveClientOrError(
        AppTier $targetTier,
        ?ApiPlane $plane,
    ): TierApiClientInterface|TierApiResponse {
        $this->assertOneWayTopology($targetTier, $plane);
        if ($targetTier === $this->localTier) {
            return $this->requireLocalClient($targetTier);
        }

        $topology = $this->findTierTopology($targetTier);
        if ($topology === null || !$topology->isActive || $topology->pairingStatus === 'uninstalled') {
            return new TierApiResponse(
                503,
                [],
                ['tier' => $targetTier->value, 'connection_status' => 'unpaired'],
                sprintf('Tier "%s" is not installed or paired.', $targetTier->value),
                ''
            );
        }

        return $topology->topologyMode === 'remote'
            ? $this->buildRemoteHttpClient($targetTier, $topology)
            : ($this->tryBuildContainerIngressHttpClient($targetTier) ?? $this->requireLocalClient($targetTier));
    }

    private function assertOneWayTopology(AppTier $targetTier, ?ApiPlane $plane): void
    {
        if ($targetTier !== $this->localTier && !$this->localTier->isControlPlane()) {
            throw new DomainException(
                'Forbidden inter-tier outbound call: only Panel may initiate cross-tier API requests.'
            );
        }
        if ($plane === ApiPlane::System && !$this->localTier->isControlPlane()) {
            throw new DomainException('Forbidden plane access: only Panel may invoke System API plane.');
        }
    }

    private function requireLocalClient(AppTier $targetTier): TierApiClientInterface|TierApiResponse
    {
        if ($this->localClient !== null) {
            return $this->localClient;
        }

        return new TierApiResponse(
            503,
            [],
            ['tier' => $targetTier->value, 'connection_status' => 'unavailable'],
            'Local in-process API client is not initialized.',
            ''
        );
    }

    private function findTierTopology(AppTier $targetTier): ?TierTopologyDto
    {
        $matches = $this->topologyService->listTiers('all', $targetTier->value, true);

        return $matches[0] ?? null;
    }

    private function buildRemoteHttpClient(
        AppTier $targetTier,
        TierTopologyDto $topology,
    ): TierApiClientInterface|TierApiResponse {
        $origin = $this->extractRemoteOrigin($topology);
        if ($origin === '') {
            return new TierApiResponse(
                503,
                [],
                ['tier' => $targetTier->value, 'connection_status' => 'unreachable'],
                sprintf('Remote API base URL is not configured for tier "%s".', $targetTier->value),
                ''
            );
        }

        $peer = $this->peerKeyStore->getPeer($targetTier);
        $pairedKey = $this->peerKeyStore->resolvePairedSigningKey($targetTier);
        $pairedBearer = $this->peerKeyStore->resolvePairedBearerToken($targetTier);
        $tlsPin = is_array($peer) && is_string($peer['tls_cert_fingerprint'] ?? null)
            ? trim($peer['tls_cert_fingerprint'])
            : null;
        $signer = $pairedKey !== null
            ? new TierCryptographicSigner([$targetTier->value => $pairedKey], $this->peerKeyStore)
            : $this->fallbackSigner;

        return new HttpTierApiClient(
            baseUrl: $origin,
            signer: $signer,
            activeTier: $this->localTier,
            currentUser: $this->currentUser,
            actorSigner: $this->actorSigner,
            timeoutSeconds: 15,
            transportRunner: fn(string $url, array $headers, string $method, ?string $body): array =>
                $this->dispatchClusterHttp($this->transportClient, $method, $url, $headers, $body, $tlsPin),
            bearerToken: $pairedBearer,
            session: $this->session,
            actorContext: $this->actorContext,
        );
    }

    private function tryBuildContainerIngressHttpClient(AppTier $targetTier): ?TierApiClientInterface
    {
        $appEnv = strtolower($this->readEnv('APP_ENV'));
        $rawTierUrl = $this->readEnv('AMMONLY_' . strtoupper($targetTier->value) . '_URL');
        if (
            ($appEnv === 'test' && $this->readEnv('AMMONLY_ENABLE_CROSS_TIER_HTTP_IN_TEST') !== '1')
            || preg_match('#^https?://#i', $rawTierUrl) !== 1
        ) {
            return null;
        }
        [$baseUrl, $transport] = $this->resolveContainerIngressTarget($rawTierUrl, $targetTier);
        if ($baseUrl === '') {
            return null;
        }

        return new HttpTierApiClient(
            baseUrl: $baseUrl,
            signer: $this->fallbackSigner,
            activeTier: $this->localTier,
            currentUser: $this->currentUser,
            actorSigner: $this->actorSigner,
            timeoutSeconds: 15,
            transportRunner: fn(string $url, array $headers, string $method, ?string $body): array =>
                $this->dispatchClusterHttp($transport, $method, $url, $headers, $body, null),
            session: $this->session,
            actorContext: $this->actorContext,
        );
    }

    /** @return array{0: string, 1: ClusterHttpTransportClient} */
    private function resolveContainerIngressTarget(string $rawUrl, AppTier $targetTier): array
    {
        $scheme = strtolower((string) parse_url($rawUrl, PHP_URL_SCHEME));
        $host = strtolower(trim((string) parse_url($rawUrl, PHP_URL_HOST), '[]'));
        $port = parse_url($rawUrl, PHP_URL_PORT);
        $rawPath = rtrim((string) parse_url($rawUrl, PHP_URL_PATH), '/');
        $cleanPath = preg_replace('#/api/v1(?:/[a-z0-9_-]+)?$#i', '', $rawPath);
        $mountPath = is_string($cleanPath) && $cleanPath !== '' ? $cleanPath : ('/' . $targetTier->folderName());
        $portPart = is_int($port) ? (':' . $port) : '';
        $isInternalAlias = $host !== '' && !str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false;
        if (!$isInternalAlias) {
            return [$host !== '' ? "{$scheme}://{$host}{$portPart}{$mountPath}" : '', $this->transportClient];
        }
        $publicHost = $this->resolvePrimaryPublicDomain();
        $effectiveHost = $publicHost !== '' ? $publicHost : $host;
        $transport = $this->transportClient;
        if (!$this->hasCustomTransport && $publicHost !== '') {
            $resolvedIp = gethostbyname($host);
            if ($resolvedIp !== '' && $resolvedIp !== $host && filter_var($resolvedIp, FILTER_VALIDATE_IP) !== false) {
                $transport = new ClusterHttpTransportClient(
                    $this->basePath,
                    true,
                    dnsResolver: static fn(): array => [$resolvedIp]
                );
            }
        }

        return ["{$scheme}://{$effectiveHost}{$portPart}{$mountPath}", $transport];
    }

    private function resolvePrimaryPublicDomain(): string
    {
        foreach (explode(',', $this->readEnv('ALLOWED_DOMAINS')) as $item) {
            $candidate = ltrim(strtolower(trim(explode(':', trim($item))[0])), '*.');
            if ($candidate !== '' && str_contains($candidate, '.')) {
                return $candidate;
            }
        }
        $fallbackHost = strtolower(trim((string) parse_url(AppUrlResolver::resolveBaseUrl(), PHP_URL_HOST), '[]'));

        return str_contains($fallbackHost, '.') ? $fallbackHost : '';
    }

    private function readEnv(string $name): string
    {
        $val = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($val) ? trim($val) : '';
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string}
     */
    private function dispatchClusterHttp(
        ClusterHttpTransportClient $transport,
        string $method,
        string $url,
        array $headers,
        ?string $body,
        ?string $tlsPin,
    ): array {
        try {
            return $transport->send($method, $url, $headers, $body, $tlsPin);
        } catch (InvalidArgumentException | UnexpectedValueException | RuntimeException $e) {
            $errBody = (string) json_encode([
                'success' => false,
                'error'   => 'Remote cluster node unreachable: ' . $e->getMessage(),
                'meta'    => ['connection_status' => 'unreachable'],
            ], JSON_UNESCAPED_SLASHES);

            return ['status' => 502, 'body' => $errBody];
        }
    }

    private function extractRemoteOrigin(TierTopologyDto $topology): string
    {
        $raw = trim($topology->apiBaseUrl !== '' ? $topology->apiBaseUrl : $topology->webUrl);
        if (preg_match('#^https?://#i', $raw) !== 1) {
            return '';
        }
        $clean = rtrim($raw, '/');
        $withoutTierApi = preg_replace('#/api/v1(?:/[a-z0-9_-]+)?$#i', '', $clean);

        return is_string($withoutTierApi) ? rtrim($withoutTierApi, '/') : $clean;
    }
}
