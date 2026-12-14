<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Exception\SystemConfigurationException;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Infrastructure\Http\ClusterHttpTransportClient;
use App\Core\Updater\Exception\UpdaterException;

/**
 * Manages persistent per-tier administrative Offline Mode (`storage/updates/offline_mode_{tier}.json`),
 * timing-safe signed Control Plane preview tokens, and paired cluster node state propagation.
 *
 * @package App\Core\Updater\Service
 */
final readonly class OfflineModeService
{
    private const string PREVIEW_DOMAIN_INFO = 'ammonly-offline-preview-hmac-v1';
    private const string CANONICAL_CLUSTER_OFFLINE_PATH = '/api/v1/cluster/offline';
    private const int DEFAULT_RETRY_AFTER = 120;
    private const int DEFAULT_PREVIEW_TTL = 900;
    private const int MAX_PREVIEW_TTL = 3600;
    private const int MAX_MESSAGE_CHARS = 500;

    private string $updatesDir;
    private ClusterPeerKeyStore $peerKeyStore;

    public function __construct(
        private string $projectRoot,
        ?ClusterPeerKeyStore $peerKeyStore = null,
        private ?ClusterHttpTransportClient $transport = null,
        private ?string $explicitSecretKey = null,
    ) {
        $normRoot = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $this->updatesDir = $normRoot . '/storage/updates';
        $this->peerKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore($normRoot);
    }

    /**
     * Activates Offline Mode for a specific tier with optional TTL auto-expiration.
     *
     * @return array<string, mixed>
     */
    public function enable(
        AppTier $tier,
        string $message = '',
        int $retryAfterSeconds = self::DEFAULT_RETRY_AFTER,
        ?int $ttlSeconds = null,
        ?int $now = null,
    ): array {
        $timestamp = $now ?? time();
        $cleanRetry = min(86400, max(5, $retryAfterSeconds));
        $expiresAt = ($ttlSeconds !== null && $ttlSeconds > 0)
            ? $timestamp + min(604800, $ttlSeconds)
            : null;
        $cleanMessage = $this->sanitizeMessage($message);

        $filePath = $this->stateFilePath($tier);
        AtomicFileWriter::ensureSafeDirectory($this->updatesDir, 0700);
        if (is_link($filePath)) {
            throw new UpdaterException('Refusing to write offline state over symlinked file.');
        }

        $payload = [
            'tier'                => $tier->value,
            'is_offline'          => true,
            'offline_message'     => $cleanMessage,
            'retry_after_seconds' => $cleanRetry,
            'activated_at'        => $timestamp,
            'expires_at'          => $expiresAt,
        ];
        AtomicFileWriter::writeAtomically(
            $filePath,
            (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            0600
        );

        return $payload;
    }

    /**
     * Deactivates Offline Mode for a specific tier.
     *
     * @return array<string, mixed>
     */
    public function disable(AppTier $tier): array
    {
        $filePath = $this->stateFilePath($tier);
        if (is_link($filePath)) {
            throw new UpdaterException('Refusing to unlink symlinked offline state file.');
        }
        if (is_file($filePath)) {
            @unlink($filePath);
        }

        return $this->defaultOnlineStatus($tier);
    }

    /**
     * Reads active Offline Mode state for a tier, automatically expiring stale TTL states.
     *
     * @return array<string, mixed>
     */
    public function getStatus(AppTier $tier, ?int $now = null): array
    {
        $filePath = $this->stateFilePath($tier);
        $decoded = (!is_link($filePath) && is_file($filePath)) ? $this->readDecodedJson($filePath) : null;
        if (!is_array($decoded) || ($decoded['is_offline'] ?? false) !== true) {
            return $this->defaultOnlineStatus($tier);
        }

        $currentTime = $now ?? time();
        $expiresAt = isset($decoded['expires_at']) && is_int($decoded['expires_at'])
            ? $decoded['expires_at']
            : null;
        if ($expiresAt !== null && $expiresAt <= $currentTime) {
            @unlink($filePath);

            return $this->defaultOnlineStatus($tier);
        }

        return [
            'tier'                => $tier->value,
            'is_offline'          => true,
            'offline_message'     => $this->sanitizeMessage((string) ($decoded['offline_message'] ?? '')),
            'retry_after_seconds' => min(86400, max(5, (int) ($decoded['retry_after_seconds'] ?? 120))),
            'activated_at'        => isset($decoded['activated_at']) ? (int) $decoded['activated_at'] : null,
            'expires_at'          => $expiresAt,
        ];
    }

    /** @return array<string, mixed>|null */
    private function readDecodedJson(string $filePath): ?array
    {
        $raw = @file_get_contents($filePath);
        $decoded = ($raw !== false && json_validate($raw)) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getAllStatuses(?int $now = null): array
    {
        $statuses = [];
        foreach (AppTier::cases() as $tier) {
            $statuses[$tier->value] = $this->getStatus($tier, $now);
        }

        return $statuses;
    }

    /**
     * Issues a short-lived HMAC-SHA256 preview token scoped to the target tier.
     */
    public function issuePreviewToken(
        AppTier $tier,
        int $ttlSeconds = self::DEFAULT_PREVIEW_TTL,
        ?int $now = null,
    ): string {
        $key = $this->resolveSigningKeyForTier($tier);
        if ($key === null) {
            return '';
        }

        $timestamp = $now ?? time();
        $clampedTtl = min(self::MAX_PREVIEW_TTL, max(60, $ttlSeconds));
        $expiresAt = $timestamp + $clampedTtl;

        return $expiresAt . '.' . $this->computePreviewHmac($key, $tier, $expiresAt);
    }

    /**
     * Verifies a `<expiresAt>.<hmac>` offline preview token in constant time.
     */
    public function verifyPreviewToken(AppTier $tier, ?string $token, ?int $now = null): bool
    {
        $key = $this->resolveSigningKeyForTier($tier);
        $clean = trim((string) $token);
        if ($key === null || $clean === '' || !str_contains($clean, '.')) {
            return false;
        }

        [$expPart, $sigPart] = explode('.', $clean, 2);
        $currentTime = $now ?? time();
        $validFormat = ctype_digit($expPart) && strlen($sigPart) === 64 && ctype_xdigit($sigPart);
        if (!$validFormat || ((int) $expPart) <= $currentTime) {
            return false;
        }

        $expected = $this->computePreviewHmac($key, $tier, (int) $expPart);

        return hash_equals($expected, strtolower($sigPart));
    }

    /**
     * Propagates offline state to a paired remote workload tier over signed Control Plane HTTP.
     *
     * @param array<string, mixed> $state
     */
    public function propagateToRemotePeerIfPaired(AppTier $tier, array $state): bool
    {
        if ($tier->isControlPlane()) {
            return false;
        }
        $peer = $this->peerKeyStore->getPeer($tier);
        $apiBase = is_array($peer) ? rtrim(trim((string) ($peer['api_base_url'] ?? '')), '/') : '';
        $signingKey = is_array($peer) ? (string) ($peer['pair_signing_key'] ?? '') : '';
        if ($apiBase === '' || $signingKey === '') {
            return false;
        }

        $ttlSeconds = null;
        if (isset($state['expires_at'], $state['activated_at']) && is_int($state['expires_at'])) {
            $ttlSeconds = max(5, $state['expires_at'] - (int) $state['activated_at']);
        }
        $body = (string) json_encode([
            'is_offline'          => (bool) ($state['is_offline'] ?? false),
            'offline_message'     => (string) ($state['offline_message'] ?? ''),
            'retry_after_seconds' => (int) ($state['retry_after_seconds'] ?? self::DEFAULT_RETRY_AFTER),
            'ttl_seconds'         => $ttlSeconds,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $bearer = (string) ($peer['cluster_bearer_token'] ?? '');
        $headers = $this->buildClusterHeaders($tier, $signingKey, $bearer, $body);
        $tierSeg = '/api/v1/' . $tier->folderName();
        $url = (str_ends_with($apiBase, $tierSeg) ? $apiBase : $apiBase . $tierSeg) . '/cluster/offline';
        $tlsPin = is_string($peer['tls_cert_fingerprint'] ?? null) ? $peer['tls_cert_fingerprint'] : null;
        $client = $this->transport ?? new ClusterHttpTransportClient($this->projectRoot, true);
        $res = $client->send('POST', $url, $headers, $body, $tlsPin);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new UpdaterException(sprintf(
                'Remote node "%s" rejected offline state sync (HTTP %d).',
                $tier->value,
                $res['status']
            ));
        }

        return true;
    }

    /** @return list<string> */
    private function buildClusterHeaders(AppTier $tier, string $signingKey, string $bearer, string $body): array
    {
        $panel = AppTier::from('panel');
        $signer = new TierCryptographicSigner([$panel->value => $signingKey]);
        $ts = time();
        $nonce = $signer->generateNonce();
        $sig = $signer->sign(
            $panel,
            TierSignaturePayload::fromRaw('POST', self::CANONICAL_CLUSTER_OFFLINE_PATH, $ts, $nonce, $body)
        );
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'X-Tier-Id: panel',
            'X-Cluster-Role: panel',
            'X-App-Tier: ' . $tier->value,
            'X-Signature: ' . $sig,
            'X-Timestamp: ' . $ts,
            'X-Nonce: ' . $nonce,
        ];

        return $bearer !== '' ? [...$headers, 'Authorization: Bearer ' . $bearer] : $headers;
    }

    private function resolveSigningKeyForTier(AppTier $tier): ?string
    {
        $pairedKey = $this->peerKeyStore->resolvePairedSigningKey($tier);
        if ($pairedKey !== null) {
            return hash_hkdf('sha256', $pairedKey, 32, self::PREVIEW_DOMAIN_INFO);
        }

        try {
            return AppSecretKeyResolver::resolveDomainSigningKey(
                self::PREVIEW_DOMAIN_INFO,
                ['AMMONLY_OFFLINE_PREVIEW_KEY'],
                $this->explicitSecretKey,
                fallbackMasterKeys: ['APP_SECRET']
            );
        } catch (SystemConfigurationException) {
            return null;
        }
    }

    private function computePreviewHmac(string $key, AppTier $tier, int $expiresAt): string
    {
        return hash_hmac('sha256', 'offline_preview:v1:' . $tier->value . ':' . $expiresAt, $key);
    }

    private function stateFilePath(AppTier $tier): string
    {
        return $this->updatesDir . '/offline_mode_' . $tier->value . '.json';
    }

    /** @return array<string, mixed> */
    private function defaultOnlineStatus(AppTier $tier): array
    {
        return [
            'tier'                => $tier->value,
            'is_offline'          => false,
            'offline_message'     => '',
            'retry_after_seconds' => self::DEFAULT_RETRY_AFTER,
            'activated_at'        => null,
            'expires_at'          => null,
        ];
    }

    private function sanitizeMessage(string $raw): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', trim($raw));

        return mb_substr((string) $clean, 0, self::MAX_MESSAGE_CHARS, 'UTF-8');
    }
}
