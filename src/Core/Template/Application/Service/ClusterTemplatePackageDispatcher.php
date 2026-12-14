<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Template\Application\Importer\TemplatePackageImportException;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Infrastructure\Http\ClusterHttpTransportClient;

/**
 * Forwards staged `.zip` shell template packages from the `panel` Control Plane to paired remote
 * workload tier nodes (`helpdesk`, `crm`, `shop`, or custom tiers) over signed cluster HTTP transport.
 */
final readonly class ClusterTemplatePackageDispatcher
{
    private const int MAX_ARCHIVE_BYTES = 26_214_400;
    private const string CANONICAL_CLUSTER_IMPORT_PATH = '/api/v1/cluster/view-templates/import';

    private ClusterPeerKeyStore $peerKeyStore;

    public function __construct(
        private string $basePath,
        ?ClusterPeerKeyStore $peerKeyStore = null,
        private ?ClusterHttpTransportClient $transport = null,
    ) {
        $this->peerKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore($this->basePath);
    }

    /**
     * Dispatches `$stagedZipPath` to `$targetTier` if paired as a remote cluster node; returns `null` when local.
     *
     * @return array<string, mixed>|null
     */
    public function dispatchToRemoteTierIfPaired(
        AppTier $targetTier,
        string $stagedZipPath,
        ?string $slugOverride = null,
    ): ?array {
        $peer = $targetTier->isControlPlane() ? null : $this->peerKeyStore->getPeer($targetTier);
        $apiBase = is_array($peer) ? rtrim(trim((string) ($peer['api_base_url'] ?? '')), '/') : '';
        $signingKey = is_array($peer) ? (string) ($peer['pair_signing_key'] ?? '') : '';
        if ($apiBase === '' || $signingKey === '') {
            return null;
        }

        $body = $this->encodeArchiveRequestBody($stagedZipPath, $slugOverride);
        $bearer = (string) ($peer['cluster_bearer_token'] ?? '');
        $headers = $this->buildSignedHeaders($targetTier, $signingKey, $bearer, $body);
        $tierSeg = '/api/v1/' . $targetTier->folderName();
        $url = (str_ends_with($apiBase, $tierSeg) ? $apiBase : $apiBase . $tierSeg) . '/cluster/view-templates/import';
        $tlsPin = is_string($peer['tls_cert_fingerprint'] ?? null) ? $peer['tls_cert_fingerprint'] : null;
        $client = $this->transport ?? new ClusterHttpTransportClient($this->basePath, true);

        return $this->parseRemoteResponse($client->send('POST', $url, $headers, $body, $tlsPin));
    }

    private function encodeArchiveRequestBody(string $stagedZipPath, ?string $slugOverride): string
    {
        $rawZip = is_file($stagedZipPath) ? file_get_contents($stagedZipPath) : false;
        if (!is_string($rawZip) || $rawZip === '' || strlen($rawZip) > self::MAX_ARCHIVE_BYTES) {
            throw new TemplatePackageImportException('Archive must be non-empty and <= 25 MB.', 422);
        }
        $payload = ['archive_base64' => base64_encode($rawZip)];
        if ($slugOverride !== null && trim($slugOverride) !== '') {
            $payload['slug'] = trim($slugOverride);
        }

        return (string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array{status: int, body: string} $res
     * @return array<string, mixed>
     */
    private function parseRemoteResponse(array $res): array
    {
        $decoded = json_validate($res['body']) ? json_decode($res['body'], true) : null;
        if ($res['status'] >= 200 && $res['status'] < 300 && is_array($decoded) && is_array($decoded['data'] ?? null)) {
            return $decoded['data'];
        }
        $errStatus = ($res['status'] >= 400 && $res['status'] < 500) ? $res['status'] : 502;
        $errMsg = is_array($decoded) && is_string($decoded['error'] ?? null) && $decoded['error'] !== ''
            ? $decoded['error']
            : 'Remote tier node rejected template package import.';

        throw new TemplatePackageImportException($errMsg, $errStatus);
    }

    /** @return list<string> */
    private function buildSignedHeaders(AppTier $targetTier, string $signingKey, string $bearer, string $body): array
    {
        $panel = AppTier::from('panel');
        $signer = new TierCryptographicSigner([$panel->value => $signingKey]);
        $ts = time();
        $nonce = $signer->generateNonce();
        $sig = $signer->sign(
            $panel,
            TierSignaturePayload::fromRaw('POST', self::CANONICAL_CLUSTER_IMPORT_PATH, $ts, $nonce, $body)
        );
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'X-Tier-Id: panel',
            'X-Cluster-Role: panel',
            'X-App-Tier: ' . $targetTier->value,
            'X-Signature: ' . $sig,
            'X-Timestamp: ' . $ts,
            'X-Nonce: ' . $nonce,
        ];

        return $bearer !== '' ? [...$headers, 'Authorization: Bearer ' . $bearer] : $headers;
    }
}
