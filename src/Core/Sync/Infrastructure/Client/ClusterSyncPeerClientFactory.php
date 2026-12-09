<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Security\ClusterPeerTransportPolicy;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;

/**
 * Resolves authenticated TierRestApiClient instances from paired cluster peers (`ClusterPeerKeyStore`)
 * with fail-closed cluster peer credentials and strictly scoped local single-host fallback.
 */
final readonly class ClusterSyncPeerClientFactory
{
    private ClusterPeerKeyStore $peerKeyStore;

    public function __construct(?ClusterPeerKeyStore $peerKeyStore = null)
    {
        $this->peerKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore();
    }

    public function createForTier(AppTier $tier, bool $allowLocalSystemFallback = true): TierRestApiClient
    {
        $peer = $this->peerKeyStore->getPeer($tier);
        [$baseUrl, $bearerToken] = $this->resolveEndpointAndToken($tier);
        $signingKey = $this->peerKeyStore->resolvePairedSigningKey($tier);
        $allowSystemFallback = $allowLocalSystemFallback
            && $peer === null
            && $bearerToken === ''
            && $this->isSingleHostLocalEndpoint($baseUrl);

        return new TierRestApiClient(
            systemApiToken: $bearerToken,
            baseUrl: $baseUrl !== '' ? $baseUrl : null,
            allowSystemFallback: $allowSystemFallback,
            signingKey: $signingKey,
        );
    }

    public function createOptionalForTier(AppTier $tier): ?TierRestApiClient
    {
        $peer = $this->peerKeyStore->getPeer($tier);
        [$baseUrl, $bearerToken] = $this->resolveEndpointAndToken($tier);
        if ($baseUrl === '') {
            return null;
        }

        if ($peer !== null && $bearerToken === '') {
            return null;
        }

        $signingKey = $this->peerKeyStore->resolvePairedSigningKey($tier);
        $allowSystemFallback = $peer === null
            && $bearerToken === ''
            && $this->isSingleHostLocalEndpoint($baseUrl);

        return new TierRestApiClient(
            systemApiToken: $bearerToken,
            baseUrl: $baseUrl,
            allowSystemFallback: $allowSystemFallback,
            signingKey: $signingKey,
        );
    }

    /**
     * @return array{0: string, 1: string} `[baseUrl, bearerToken]`
     */
    public function resolveEndpointAndToken(AppTier $tier): array
    {
        $peer = $this->peerKeyStore->getPeer($tier);
        if (is_array($peer)) {
            $peerUrl = trim((string) ($peer['web_url'] ?? ($peer['api_base_url'] ?? '')));
            $peerToken = trim((string) ($peer['cluster_bearer_token'] ?? ''));
            if ($peerUrl !== '') {
                return [$peerUrl, $peerToken];
            }
        }

        $cfg = InstallerConfigLoader::load();
        $syncCfg = is_array($cfg['sync'] ?? null) ? $cfg['sync'] : [];
        $cfgKey = $tier->value . '_url';
        $envKey = 'AMMONLY_' . strtoupper($tier->value) . '_URL';
        $tokenEnvKey = 'AMMONLY_' . strtoupper($tier->value) . '_TOKEN';
        $fallbackUrl = trim((string) (
            $syncCfg[$cfgKey]
            ?? $_ENV[$envKey]
            ?? (getenv($envKey) ?: '')
        ));
        $fallbackToken = trim((string) (
            $_ENV[$tokenEnvKey]
            ?? (getenv($tokenEnvKey) ?: '')
        ));

        return [$fallbackUrl, $fallbackToken];
    }

    private function isSingleHostLocalEndpoint(string $url): bool
    {
        if ($url === '') {
            return false;
        }

        $host = strtolower(trim(SafeUriParser::extractHost($url) ?? '', '[]'));

        return ClusterPeerTransportPolicy::isAllowedInternalHttpHost($host);
    }
}
