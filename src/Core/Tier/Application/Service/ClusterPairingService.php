<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Tier\Application\DTO\ClusterJoinTokenPayloadDto;
use App\Core\Tier\Application\DTO\TierTopologyDto;
use App\Core\Tier\Domain\Contract\ClusterCryptoProviderInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Repository\ClusterTierRegistryRepositoryInterface;
use App\Core\Tier\Infrastructure\Crypto\NativeClusterCryptoProvider;
use App\Core\Tier\Infrastructure\Http\ClusterHttpTransportClient;
use App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Control-plane service on Panel orchestrating Proxmox-style remote tier pairing,
 * mutual signature verification, heartbeat health checks, and two-way node unpairing.
 */
final class ClusterPairingService
{
    private const string JSON_MIME = 'application/json';
    private const string JSON_CONTENT_TYPE = 'Content-Type: application/json';
    private const string PAIRING_PAIRED = 'paired';
    private const string PAIRING_UNINSTALLED = 'uninstalled';
    private const string PAIRING_UNREACHABLE = 'unreachable';
    private const string CANONICAL_HEALTH_PATH = '/api/v1/cluster/health';
    private const string CANONICAL_UNPAIR_PATH = '/api/v1/cluster/unpair';
    private const string CANONICAL_INDEXING_PATH = '/api/v1/cluster/indexing';
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $basePath;
    private ClusterCryptoProviderInterface $crypto;
    private NodeClusterIdentityService $localIdentity;
    private ClusterPeerKeyStore $peerKeyStore;
    private ClusterTierRegistryRepositoryInterface $registryRepo;
    private ClusterHttpTransportClient $transport;

    public function __construct(
        ?ClusterTierRegistryRepositoryInterface $registryRepo = null,
        ?string $basePath = null,
        ?ClusterCryptoProviderInterface $crypto = null,
        ?NodeClusterIdentityService $localIdentity = null,
        ?ClusterPeerKeyStore $peerKeyStore = null,
        private readonly bool $allowPrivateNetworkNodes = true,
        private readonly string $panelBaseUrl = '',
        ?ClusterHttpTransportClient $transport = null,
    ) {
        $this->basePath = rtrim($basePath ?? dirname(__DIR__, 5), '/\\');
        $this->crypto = $crypto ?? new NativeClusterCryptoProvider();
        $this->peerKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore($this->basePath);
        $this->registryRepo = $registryRepo ?? SqlClusterTierRegistryRepository::createDefault($this->basePath);
        $this->localIdentity = $localIdentity ?? new NodeClusterIdentityService(
            $this->basePath, $this->crypto, $this->peerKeyStore, $this->registryRepo, $this->allowPrivateNetworkNodes
        );
        $this->transport = $transport ?? new ClusterHttpTransportClient(
            $this->basePath, $this->allowPrivateNetworkNodes
        );
    }

    /** @return array<string, mixed> */
    public function previewJoinToken(string $rawToken, ?int $now = null): array
    {
        $payload = ClusterJoinTokenPayloadDto::decode($rawToken);
        $fp = $this->crypto->computeFingerprint($payload->publicKey, $payload->algorithm);
        if (!hash_equals($fp, $payload->fingerprint)) {
            throw new InvalidArgumentException('Join Token public key does not match embedded fingerprint.');
        }

        return $payload->toPublicPreviewArray($now);
    }

    /** Executes cryptographic handshake with a standalone remote tier node and activates it in `p_core_tiers`. */
    public function pairNode(
        string $rawToken, ?string $expectedFingerprint = null, string $environment = 'production',
        ?int $now = null, ?int $actorUserId = null,
    ): TierTopologyDto {
        $currentTime = $now ?? time();
        $payload = $this->validateJoinPayload($rawToken, $expectedFingerprint, $currentTime);
        $panelMeta = $this->localIdentity->ensureIdentity();
        $pairSigningKey = bin2hex(random_bytes(32));
        $clusterBearerToken = 'amk_cluster_' . bin2hex(random_bytes(24));
        $pqcInner = ClusterPqcHandshakeCipher::wrapCredentialsWithSecret(
            ['pair_signing_key' => $pairSigningKey, 'cluster_bearer_token' => $clusterBearerToken],
            $payload->joinSecret, $payload->tier, $panelMeta['fingerprint'], $currentTime
        );
        $sealedCredentials = $this->crypto->seal($pqcInner, $payload->publicKey, $payload->algorithm);
        $joinProof = ClusterPqcHandshakeCipher::computeJoinProofFromSecret(
            $payload->joinSecret, $panelMeta['fingerprint'], $currentTime
        );

        $response = $this->transport->send(
            'POST',
            rtrim($payload->apiBaseUrl, '/') . '/cluster/handshake',
            ['Accept: ' . self::JSON_MIME, self::JSON_CONTENT_TYPE],
            (string) json_encode([
                'join_secret' => $joinProof, 'panel_node_uuid' => $panelMeta['node_uuid'],
                'panel_fingerprint' => $panelMeta['fingerprint'], 'panel_public_key' => $panelMeta['public_key'],
                'panel_algorithm' => $panelMeta['algorithm'], 'panel_url' => $this->resolvePanelApiBaseUrl(),
                'sealed_credentials' => $sealedCredentials, 'timestamp' => $currentTime,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $payload->tlsCertFingerprint
        );

        $this->verifyHandshakeAttestation($response, $payload, $panelMeta['fingerprint'], $currentTime);
        $this->persistPanelPeerState($payload, $pairSigningKey, $clusterBearerToken, $currentTime, $actorUserId);

        return $this->savePairedTierDto($payload, $environment, $currentTime);
    }

    /** @return array<string, mixed> */
    public function pingNode(int $tierId): array
    {
        $tier = AppTier::tryFromTierId($tierId);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf('Unsupported tier ID #%d.', $tierId));
        }
        if ($tier->isControlPlane()) {
            return [
                'tier_id' => 1, 'tier' => 'panel', 'reachable' => true,
                'latency_ms' => 0, 'mode' => 'local', 'status' => 'local_active',
            ];
        }

        $peer = $this->peerKeyStore->getPeer($tier);
        if ($peer === null || empty($peer['api_base_url'])) {
            return $this->probeLocalOrUnconfiguredTier($tier);
        }

        $startNs = hrtime(true);
        $apiBase = rtrim((string) $peer['api_base_url'], '/');
        $healthUrl = $this->buildEndpointUrl($apiBase, $tier, '/cluster/health');
        $headers = $this->buildSignedClusterHeaders($tier, 'GET', self::CANONICAL_HEALTH_PATH, '', $peer);
        $tlsPin = is_string($peer['tls_cert_fingerprint'] ?? null) ? $peer['tls_cert_fingerprint'] : null;

        try {
            $res = $this->transport->send('GET', $healthUrl, $headers, null, $tlsPin);
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
            $reachable = $res['status'] >= 200 && $res['status'] < 300;
        } catch (RuntimeException) {
            $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);
            $reachable = false;
        }

        $newStatus = $reachable ? self::PAIRING_PAIRED : self::PAIRING_UNREACHABLE;
        $heartbeatAt = $reachable ? date(self::SQL_DATETIME_FORMAT) : null;
        $this->registryRepo->updateHeartbeatStatus($tier, $newStatus, $heartbeatAt);

        return [
            'tier_id' => $tier->tierId(), 'tier' => $tier->value, 'reachable' => $reachable,
            'latency_ms' => $latencyMs, 'mode' => 'remote', 'status' => $newStatus,
        ];
    }

    /**
     * Unpairs a remote tier node, sending a best-effort signed revocation to the remote node,
     * removing stored cluster keys locally, and marking the tier inactive in `p_core_tiers`.
     */
    public function unpairNode(int $tierId): void
    {
        $tier = AppTier::tryFromTierId($tierId);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf('Unsupported tier ID #%d.', $tierId));
        }
        if ($tier->isControlPlane()) {
            throw new InvalidArgumentException('Control-plane Panel tier cannot be unpaired.');
        }

        $peer = $this->peerKeyStore->getPeer($tier);
        if ($peer !== null && !empty($peer['api_base_url'])) {
            $this->notifyRemoteNodeUnpair($tier, $peer);
        }

        $this->peerKeyStore->removePeer($tier);
        $this->registryRepo->markTierUninstalled($tier);
    }

    /**
     * Propagates `is_search_indexable` to a paired remote workload node via signed cluster API.
     */
    public function syncRemoteSearchIndexing(AppTier $tier, bool $isSearchIndexable): void
    {
        if ($tier->isControlPlane()) {
            return;
        }
        $peer = $this->peerKeyStore->getPeer($tier);
        if ($peer === null || empty($peer['api_base_url'])) {
            throw new UnexpectedValueException(
                sprintf('Missing paired peer credentials for remote tier "%s".', $tier->value)
            );
        }

        $url = $this->buildEndpointUrl(rtrim((string) $peer['api_base_url'], '/'), $tier, '/cluster/indexing');
        $body = (string) json_encode(['is_search_indexable' => $isSearchIndexable], JSON_THROW_ON_ERROR);
        $headers = [
            ...$this->buildSignedClusterHeaders($tier, 'POST', self::CANONICAL_INDEXING_PATH, $body, $peer),
            self::JSON_CONTENT_TYPE,
        ];
        $tlsPin = is_string($peer['tls_cert_fingerprint'] ?? null) ? $peer['tls_cert_fingerprint'] : null;
        $res = $this->transport->send('POST', $url, $headers, $body, $tlsPin);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new UnexpectedValueException(
                sprintf('Remote cluster indexing sync returned HTTP %d.', $res['status'])
            );
        }
    }

    /** @param array<string, mixed> $peer */
    private function notifyRemoteNodeUnpair(AppTier $tier, array $peer): string
    {
        $unpairUrl = $this->buildEndpointUrl(rtrim((string) $peer['api_base_url'], '/'), $tier, '/cluster/unpair');
        $body = '{"action":"unpair"}';
        $headers = [
            ...$this->buildSignedClusterHeaders($tier, 'POST', self::CANONICAL_UNPAIR_PATH, $body, $peer),
            self::JSON_CONTENT_TYPE,
        ];
        $tlsPin = is_string($peer['tls_cert_fingerprint'] ?? null) ? $peer['tls_cert_fingerprint'] : null;

        try {
            $res = $this->transport->send('POST', $unpairUrl, $headers, $body, $tlsPin);
            return $res['status'] >= 200 && $res['status'] < 300 ? 'revoked' : 'http_' . $res['status'];
        } catch (RuntimeException $e) {
            return 'offline:' . $e->getMessage();
        }
    }

    private function validateJoinPayload(
        string $rawToken, ?string $expectedFingerprint, int $now
    ): ClusterJoinTokenPayloadDto {
        $payload = ClusterJoinTokenPayloadDto::decode($rawToken);
        if ($payload->tier->isControlPlane()) {
            throw new InvalidArgumentException('Cannot pair another Panel control-plane node.');
        }
        if ($payload->isExpired($now)) {
            throw new InvalidArgumentException('Join Token has expired. Generate a new token on the target server.');
        }

        $computedFp = $this->crypto->computeFingerprint($payload->publicKey, $payload->algorithm);
        if (!hash_equals($computedFp, $payload->fingerprint)) {
            throw new InvalidArgumentException('Join Token fingerprint verification failed (tampered public key).');
        }
        $cleanExpected = $expectedFingerprint !== null ? trim($expectedFingerprint) : '';
        if ($cleanExpected !== '' && !hash_equals($cleanExpected, $payload->fingerprint)) {
            throw new InvalidArgumentException('Provided expected fingerprint does not match Join Token.');
        }

        SsrfGuard::assertUrlSafe($payload->webUrl, $this->allowPrivateNetworkNodes);
        SsrfGuard::assertUrlSafe($payload->apiBaseUrl, $this->allowPrivateNetworkNodes);

        return $payload;
    }

    /** @param array{status: int, body: string} $response */
    private function verifyHandshakeAttestation(
        array $response,
        ClusterJoinTokenPayloadDto $payload,
        string $panelFingerprint,
        int $currentTime,
    ): void {
        if ($response['status'] < 200 || $response['status'] >= 300 || !json_validate($response['body'])) {
            throw new UnexpectedValueException(
                sprintf('Remote cluster handshake failed with HTTP %d.', $response['status'])
            );
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response['body'], true);
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;
        $sig = (string) ($data['signature'] ?? '');
        $tsInt = (int) ($data['timestamp'] ?? 0);
        if ($tsInt <= 0 || abs($currentTime - $tsInt) > 300) {
            throw new UnexpectedValueException('Remote node handshake attestation timestamp is stale or invalid.');
        }
        $ts = (string) $tsInt;
        $uuid = (string) ($data['node_uuid'] ?? '');
        $canonical = implode('|', ['AMMONLY-ATTEST-v1', $payload->tier->value, $uuid, $panelFingerprint, $ts]);

        if (
            !hash_equals($payload->nodeUuid, $uuid)
            || !$this->crypto->verify($canonical, $sig, $payload->publicKey, $payload->algorithm)
        ) {
            throw new UnexpectedValueException('Remote node cryptographic attestation signature verification failed.');
        }
    }

    private function persistPanelPeerState(
        ClusterJoinTokenPayloadDto $payload,
        string $pairSigningKey,
        string $clusterBearerToken,
        int $now,
        ?int $actorUserId = null,
    ): void {
        $this->peerKeyStore->savePeer($payload->tier, [
            'tier' => $payload->tier->value, 'node_uuid' => $payload->nodeUuid,
            'fingerprint' => $payload->fingerprint, 'public_key' => $payload->publicKey,
            'algorithm' => $payload->algorithm, 'web_url' => $payload->webUrl,
            'api_base_url' => $payload->apiBaseUrl, 'tls_cert_fingerprint' => $payload->tlsCertFingerprint,
            'pair_signing_key' => $pairSigningKey, 'cluster_bearer_token' => $clusterBearerToken,
            'paired_at' => date(self::SQL_DATETIME_FORMAT, $now),
        ]);
        $ownerId = ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null;
        $this->registryRepo->upsertClusterApiKey(
            'cluster_peer_' . $payload->tier->value, $clusterBearerToken,
            AppTier::from('panel'), ['cluster:sync'], $payload->tier->tierId(), $ownerId
        );
        $this->peerKeyStore->appendTrustedHost($payload->webUrl);
    }

    private function savePairedTierDto(
        ClusterJoinTokenPayloadDto $payload, string $environment, int $now
    ): TierTopologyDto {
        $pairedAt = date(self::SQL_DATETIME_FORMAT, $now);
        $attrs = [
            'id' => $payload->tier->tierId(), 'code' => $payload->tier->value,
            'name' => $payload->tier->displayName(), 'environment' => $environment,
            'topology_mode' => 'remote', 'pairing_status' => self::PAIRING_PAIRED,
            'web_url' => $payload->webUrl, 'api_base_url' => $payload->apiBaseUrl,
            'api_doc_url' => rtrim($payload->webUrl, '/') . '/api', 'node_uuid' => $payload->nodeUuid,
            'node_fingerprint' => $payload->fingerprint, 'node_public_key' => $payload->publicKey,
            'tls_cert_fingerprint' => $payload->tlsCertFingerprint, 'paired_at' => $pairedAt,
            'last_heartbeat_at' => $pairedAt, 'is_active' => 1, 'special_access' => 1,
        ];
        $this->registryRepo->savePairedRemoteTier($payload->tier, $attrs);

        return TierTopologyDto::fromRow($attrs);
    }

    /** @return array<string, mixed> */
    private function probeLocalOrUnconfiguredTier(AppTier $tier): array
    {
        $matched = null;
        foreach ($this->registryRepo->fetchTierRows($tier) as $row) {
            if ((int) ($row['id'] ?? 0) === $tier->tierId()) {
                $matched = TierTopologyDto::fromRow($row);
                break;
            }
        }
        $isActive = $matched !== null && $matched->isActive;
        $fallbackStatus = $isActive ? 'local_active' : self::PAIRING_UNINSTALLED;

        return [
            'tier_id' => $tier->tierId(), 'tier' => $tier->value, 'reachable' => $isActive, 'latency_ms' => 0,
            'mode' => $matched !== null ? $matched->topologyMode : 'local',
            'status' => $matched !== null ? $matched->pairingStatus : $fallbackStatus,
        ];
    }

    /** @param array<string, mixed> $peer @return list<string> */
    private function buildSignedClusterHeaders(
        AppTier $tier, string $method, string $path, string $body, array $peer
    ): array {
        $signingKey = (string) ($peer['pair_signing_key'] ?? '');
        $bearer = (string) ($peer['cluster_bearer_token'] ?? '');
        $signer = new TierCryptographicSigner([AppTier::from('panel')->value => $signingKey]);
        $ts = time();
        $nonce = $signer->generateNonce();
        $sig = $signer->sign(AppTier::from('panel'), TierSignaturePayload::fromRaw($method, $path, $ts, $nonce, $body));
        $headers = [
            'Accept: ' . self::JSON_MIME, 'X-Tier-Id: panel', 'X-App-Tier: ' . $tier->value,
            'X-Signature: ' . $sig, 'X-Timestamp: ' . $ts, 'X-Nonce: ' . $nonce,
        ];

        return $bearer !== '' ? [...$headers, 'Authorization: Bearer ' . $bearer] : $headers;
    }

    private function buildEndpointUrl(string $apiBase, AppTier $tier, string $suffix): string
    {
        $tierSeg = '/api/v1/' . $tier->folderName();

        return str_ends_with($apiBase, $tierSeg) ? $apiBase . $suffix : $apiBase . $tierSeg . $suffix;
    }

    private function resolvePanelApiBaseUrl(): string
    {
        if ($this->panelBaseUrl !== '') {
            return rtrim($this->panelBaseUrl, '/');
        }
        $base = AppUrlResolver::resolveBaseUrl(null, false);

        return ($base !== '' ? rtrim($base, '/') : 'https://localhost') . '/api/v1/panel';
    }
}
