<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Core\Tier\Application\DTO\ClusterHandshakeRequestDto;
use App\Core\Tier\Application\DTO\ClusterJoinTokenPayloadDto;
use App\Core\Tier\Domain\Contract\ClusterCryptoProviderInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Repository\ClusterTierRegistryRepositoryInterface;
use App\Core\Tier\Infrastructure\Crypto\NativeClusterCryptoProvider;
use App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Closure;
use UnexpectedValueException;

/**
 * Manages local node asymmetric identity (`storage/cluster/node_identity.*`), one-time Join Tokens,
 * inbound cryptographic Panel handshakes, and two-way pairing revocation.
 */
final class NodeClusterIdentityService
{
    private const string CLUSTER_SUBDIR = '/storage/cluster';
    private const int DEFAULT_TOKEN_TTL_SECONDS = 3600;
    private const int MAX_CLOCK_SKEW_SECONDS = 300;
    private const array PANEL_BRIDGE_SCOPES = ['cluster:sync', 'cluster:read', 'cluster:write'];

    private string $basePath;
    private NodeClusterStateStore $stateStore;
    private ClusterCryptoProviderInterface $crypto;
    private ClusterPeerKeyStore $peerKeyStore;
    private ClusterTierRegistryRepositoryInterface $registryRepo;

    public function __construct(
        ?string $basePath = null,
        ?ClusterCryptoProviderInterface $crypto = null,
        ?ClusterPeerKeyStore $peerKeyStore = null,
        ?ClusterTierRegistryRepositoryInterface $registryRepo = null,
        private readonly bool $allowPrivateNetworkNodes = true,
        private readonly ?Closure $dnsResolver = null,
    ) {
        $this->basePath = rtrim($basePath ?? dirname(__DIR__, 5), '/\\');
        $this->stateStore = new NodeClusterStateStore($this->basePath . self::CLUSTER_SUBDIR);
        $this->crypto = $crypto ?? new NativeClusterCryptoProvider();
        $this->peerKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore($this->basePath);
        $this->registryRepo = $registryRepo
            ?? SqlClusterTierRegistryRepository::createDefault($this->basePath, $this->resolveDetectedLocalTier());
    }

    /** @return array{node_uuid: string, algorithm: string, public_key: string, fingerprint: string, created_at: int} */
    public function ensureIdentity(): array
    {
        $existing = $this->stateStore->readExistingIdentityMeta();
        if ($existing !== null) {
            return $existing;
        }

        $generated = $this->crypto->generateKeypair();
        $meta = [
            'node_uuid' => $this->stateStore->generateUuidV4(),
            'algorithm' => $generated['algorithm'],
            'public_key' => $generated['public_key'],
            'fingerprint' => $generated['fingerprint'],
            'created_at' => time(),
        ];
        $this->stateStore->persistIdentity($generated['private_key'], $meta);

        return $meta;
    }

    /** Issues a single-use Proxmox-style `AMMONLY-JOIN-v1:...` token, storing only its SHA-256 hash on disk. */
    public function issueJoinToken(
        AppTier $tier,
        string $webUrl,
        ?string $apiBaseUrl = null,
        int $ttlSeconds = self::DEFAULT_TOKEN_TTL_SECONDS,
        ?string $tlsCertFingerprint = null,
        ?int $now = null,
    ): ClusterJoinTokenPayloadDto {
        $identity = $this->ensureIdentity();
        $currentTime = $now ?? time();
        $expiresAt = $currentTime + max(60, min(86400, $ttlSeconds));
        $joinSecret = bin2hex(random_bytes(32));
        $cleanWeb = rtrim(trim($webUrl), '/');
        $resolvedApi = $apiBaseUrl !== null && trim($apiBaseUrl) !== ''
            ? rtrim(trim($apiBaseUrl), '/')
            : $this->deriveApiBaseUrl($cleanWeb, $tier);

        $this->stateStore->withExclusiveJoinLock(function () use ($tier, $joinSecret, $currentTime, $expiresAt): void {
            $state = array_merge($this->stateStore->loadJoinState(), [
                'tier' => $tier->value,
                'join_token_hash' => hash('sha256', $joinSecret),
                'issued_at' => $currentTime,
                'expires_at' => $expiresAt,
                'consumed_at' => null,
            ]);
            $this->stateStore->saveJoinState($state);
        });

        return new ClusterJoinTokenPayloadDto(
            $tier,
            $identity['node_uuid'],
            $cleanWeb,
            $resolvedApi,
            $identity['algorithm'],
            $identity['public_key'],
            $identity['fingerprint'],
            $joinSecret,
            $expiresAt,
            $tlsCertFingerprint
        );
    }

    /** @return array<string, mixed> */
    public function acceptHandshake(
        ClusterHandshakeRequestDto $request,
        AppTier $localTier,
        ?int $now = null,
    ): array {
        $currentTime = $now ?? time();
        if (abs($currentTime - $request->timestamp) > self::MAX_CLOCK_SKEW_SECONDS) {
            throw new UnexpectedValueException('Cluster handshake timestamp outside allowable clock skew window.');
        }
        $cleanPanelUrl = $this->assertSafePanelUrl($request->panelUrl);
        $this->assertValidPanelFingerprint($request);

        [$identity, $privateKey] = $this->stateStore->withExclusiveJoinLock(function () use (
            $request,
            $localTier,
            $currentTime,
            $cleanPanelUrl
        ): array {
            $state = $this->loadAndValidateJoinSecret($request, $localTier, $currentTime);
            $expectedHash = (string) ($state['join_token_hash'] ?? '');
            $identity = $this->ensureIdentity();
            $privateKey = $this->stateStore->readPrivateKey();
            $creds = $this->unsealCredentials(
                $request->sealedCredentials,
                $identity,
                $privateKey,
                $expectedHash,
                $localTier,
                $request
            );
            $this->persistAcceptedPeer(
                $request,
                $cleanPanelUrl,
                $creds['signing_key'],
                $creds['bearer'],
                $localTier,
                $currentTime
            );
            $state = array_merge($state, [
                'join_token_hash' => '',
                'consumed_at' => $currentTime,
                'paired_panel_fingerprint' => $request->panelFingerprint,
                'paired_panel_url' => $cleanPanelUrl,
            ]);
            $this->stateStore->saveJoinState($state);

            return [$identity, $privateKey];
        });

        $canonical = implode('|', [
            'AMMONLY-ATTEST-v1',
            $localTier->value,
            $identity['node_uuid'],
            $request->panelFingerprint,
            (string) $currentTime,
        ]);

        return [
            'node_uuid' => $identity['node_uuid'],
            'tier' => $localTier->value,
            'algorithm' => $identity['algorithm'],
            'fingerprint' => $identity['fingerprint'],
            'timestamp' => $currentTime,
            'signature' => $this->crypto->sign($canonical, $privateKey, $identity['algorithm']),
        ];
    }

    /** @return array{unpaired: bool, tier: string, timestamp: int} */
    public function revokePanelPairing(AppTier $localTier, ?int $now = null): array
    {
        $currentTime = $now ?? time();
        $this->peerKeyStore->removePeer(AppTier::from('panel'));
        $this->peerKeyStore->removePeer($localTier);
        $this->registryRepo->revokeClusterApiKey('cluster_panel_bridge', $localTier);

        $this->stateStore->withExclusiveJoinLock(function () use ($currentTime): void {
            $state = array_merge($this->stateStore->loadJoinState(), [
                'paired_panel_fingerprint' => null,
                'paired_panel_url' => null,
                'unpaired_at' => $currentTime,
            ]);
            $this->stateStore->saveJoinState($state);
        });

        return ['unpaired' => true, 'tier' => $localTier->value, 'timestamp' => $currentTime];
    }

    /** @return array{tier: string, tier_id: int, is_search_indexable: bool} */
    public function applySearchIndexing(AppTier $localTier, bool $isSearchIndexable): array
    {
        $this->registryRepo->updateTierSearchIndexing($localTier, $isSearchIndexable);

        return [
            'tier'                => $localTier->value,
            'tier_id'             => $localTier->tierId(),
            'is_search_indexable' => $isSearchIndexable,
        ];
    }

    /**
     * Resolves the local standalone tier from explicit input, `config/settings/installed.php`, or env profile.
     */
    public function resolveDetectedLocalTier(string $explicit = ''): ?AppTier
    {
        if (trim($explicit) !== '') {
            return AppTier::tryFromProfile(trim($explicit));
        }

        if (InstanceConfigPaths::isInstalled($this->basePath)) {
            $installedFile = InstanceConfigPaths::installedFile($this->basePath);
            /** @var mixed $decoded */
            $decoded = (static fn(string $path): mixed => include $path)($installedFile);
            if (is_array($decoded) && isset($decoded['profile']) && is_string($decoded['profile'])) {
                $fromInstalled = AppTier::tryFromProfile($decoded['profile']);
                if ($fromInstalled !== null && !$fromInstalled->isControlPlane()) {
                    return $fromInstalled;
                }
            }
        }

        $envProfile = (string) ($_ENV['AMMONLY_APP_PROFILE'] ?? (getenv('AMMONLY_APP_PROFILE') ?: ''));

        return $envProfile !== '' ? AppTier::tryFromProfile($envProfile) : null;
    }

    /** @return array<string, mixed> */
    public function buildHealthStatus(AppTier $localTier): array
    {
        $identity = $this->ensureIdentity();
        $state = $this->stateStore->loadJoinState();

        return [
            'status' => 'healthy',
            'tier' => $localTier->value,
            'tier_id' => $localTier->tierId(),
            'node_uuid' => $identity['node_uuid'],
            'fingerprint' => $identity['fingerprint'],
            'paired_panel_fingerprint' => $state['paired_panel_fingerprint'] ?? null,
            'timestamp' => time(),
        ];
    }

    private function assertValidPanelFingerprint(ClusterHandshakeRequestDto $request): void
    {
        $expectedFp = trim($request->panelFingerprint);
        if ($expectedFp === '' || trim($request->panelPublicKey) === '') {
            throw new UnexpectedValueException('Panel public key and fingerprint are required in cluster handshake.');
        }

        $computedFp = $this->crypto->computeFingerprint($request->panelPublicKey, $request->panelAlgorithm);
        if (!hash_equals($computedFp, $expectedFp)) {
            throw new UnexpectedValueException('Panel public key fingerprint mismatch in cluster handshake.');
        }
    }

    /**
     * @param array{algorithm: string, public_key: string} $identity
     * @return array{signing_key: string, bearer: string}
     */
    private function unsealCredentials(
        string $sealed,
        array $identity,
        string $privateKey,
        string $expectedJoinTokenHash,
        AppTier $localTier,
        ClusterHandshakeRequestDto $request,
    ): array {
        $unsealedJson = $this->crypto->unseal($sealed, $identity['public_key'], $privateKey, $identity['algorithm']);
        if ($unsealedJson === null) {
            throw new UnexpectedValueException('Failed to unseal cluster credentials envelope.');
        }

        return ClusterPqcHandshakeCipher::unwrapCredentialsOrLegacy(
            $unsealedJson,
            $expectedJoinTokenHash,
            $localTier,
            $request->panelFingerprint,
            $request->timestamp
        );
    }

    /** @return array<string, mixed> */
    private function loadAndValidateJoinSecret(
        ClusterHandshakeRequestDto $request,
        AppTier $localTier,
        int $now,
    ): array {
        $state = $this->stateStore->loadJoinState();
        $expectedHash = (string) ($state['join_token_hash'] ?? '');
        if ($expectedHash === '' || ($state['consumed_at'] ?? null) !== null) {
            throw new UnexpectedValueException('Join Token has already been consumed or no active Join Token exists.');
        }
        $persistedTier = is_string($state['tier'] ?? null) ? trim($state['tier']) : '';
        if ($persistedTier === '' || $persistedTier !== $localTier->value) {
            throw new UnexpectedValueException('Join Token tier does not match local node tier.');
        }
        if ((int) ($state['expires_at'] ?? 0) < $now) {
            throw new UnexpectedValueException(
                'Join Token has expired. Generate a fresh token via cluster:join-token.'
            );
        }
        if (!ClusterPqcHandshakeCipher::verifyJoinProofOrLegacySecret(
            $request->joinSecret,
            $expectedHash,
            $request->panelFingerprint,
            $request->timestamp
        )) {
            throw new UnexpectedValueException('Invalid Join Token secret rejected.');
        }

        return $state;
    }

    private function persistAcceptedPeer(
        ClusterHandshakeRequestDto $request,
        string $cleanPanelUrl,
        string $pairSigningKey,
        string $bearerToken,
        AppTier $localTier,
        int $now,
    ): void {
        $pairedAt = date('Y-m-d H:i:s', $now);
        $this->peerKeyStore->savePeer(AppTier::from('panel'), [
            'tier' => AppTier::from('panel')->value,
            'node_uuid' => $request->panelNodeUuid,
            'fingerprint' => $request->panelFingerprint,
            'public_key' => $request->panelPublicKey,
            'algorithm' => $request->panelAlgorithm,
            'api_base_url' => $cleanPanelUrl,
            'pair_signing_key' => $pairSigningKey,
            'cluster_bearer_token' => $bearerToken,
            'paired_at' => $pairedAt,
        ]);
        $this->peerKeyStore->savePeer($localTier, [
            'tier' => $localTier->value,
            'pair_signing_key' => $pairSigningKey,
            'cluster_bearer_token' => $bearerToken,
            'paired_at' => $pairedAt,
        ]);
        $this->registryRepo->upsertClusterApiKey(
            'cluster_panel_bridge',
            $bearerToken,
            $localTier,
            self::PANEL_BRIDGE_SCOPES,
            AppTier::from('panel')->tierId(),
            null
        );
        $this->peerKeyStore->appendTrustedHost($cleanPanelUrl);
    }

    private function assertSafePanelUrl(string $panelUrl): string
    {
        $clean = rtrim(trim($panelUrl), '/');
        if ($clean === '' || preg_match('/[\r\n\0]/', $clean) === 1) {
            throw new UnexpectedValueException('Invalid Panel URL in cluster handshake.');
        }
        $scheme = strtolower((string) parse_url($clean, PHP_URL_SCHEME));
        $host = SafeUriParser::extractHost($clean);
        if (!in_array($scheme, ['http', 'https'], true) || $host === null || $host === '') {
            throw new UnexpectedValueException('Invalid Panel URL scheme or host in cluster handshake.');
        }
        if (!SsrfGuard::isUrlSafe($clean, $this->allowPrivateNetworkNodes, $this->dnsResolver)) {
            throw new UnexpectedValueException('Invalid Panel URL rejected by SSRF protection.');
        }

        return $clean;
    }

    private function deriveApiBaseUrl(string $cleanWebUrl, AppTier $tier): string
    {
        $suffix = '/' . $tier->folderName();
        if (str_ends_with($cleanWebUrl, $suffix)) {
            return substr($cleanWebUrl, 0, -strlen($suffix)) . '/api/v1/' . $tier->folderName();
        }

        return $cleanWebUrl . '/api/v1/' . $tier->folderName();
    }
}
