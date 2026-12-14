<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\ApiAuthConfigLoader;

/**
 * Signs inter-tier REST API requests using HMAC-SHA256 asymmetric-ready cryptographic signatures.
 *
 * @package App\Core\Security\Cryptography
 */
final readonly class TierCryptographicSigner
{
    /**
     * TierCryptographicSigner constructor.
     *
     * @param array<string, string> $tierSecretKeys Map of tier machine name => secret key.
     */
    public function __construct(
        private array $tierSecretKeys = [],
        private ?ClusterPeerKeyStore $peerKeyStore = null,
    ) {
    }

    /**
     * Generates a cryptographically strong 32-character hexadecimal single-use nonce.
     *
     * @return string Secure random nonce.
     */
    public function generateNonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Computes cryptographic signature for the given payload and tier.
     *
     * @param AppTier              $tier    Signing architectural tier.
     * @param TierSignaturePayload $payload Canonical request payload.
     * @return string Hexadecimal HMAC-SHA256 signature string.
     */
    public function sign(AppTier $tier, TierSignaturePayload $payload): string
    {
        $key = $this->resolveSecretKey($tier);
        $canonical = $payload->toCanonicalString();

        return hash_hmac('sha256', $canonical, $key);
    }

    /**
     * Signs an inter-tier request using the pairwise target-tier channel key when Panel calls a worker tier,
     * falling back to the issuer tier key when no dedicated target key is configured.
     */
    public function signForTarget(AppTier $issuerTier, AppTier $targetTier, TierSignaturePayload $payload): string
    {
        if (
            $issuerTier->isControlPlane()
            && !$targetTier->isControlPlane()
            && $this->hasDedicatedKeyForTier($targetTier)
        ) {
            return $this->sign($targetTier, $payload);
        }

        return $this->sign($issuerTier, $payload);
    }

    /**
     * Checks whether an explicit in-memory secret key was passed for the specified tier.
     */
    public function hasExplicitInMemoryKey(AppTier $tier): bool
    {
        $key = $this->tierSecretKeys[strtolower($tier->value)] ?? '';

        return $key !== '';
    }

    /**
     * Checks whether a dedicated compartmentalized signing key is configured for the target tier.
     */
    public function hasDedicatedKeyForTier(AppTier $tier): bool
    {
        $tierName = strtolower($tier->value);
        $hasPaired = AppSecretKeyResolver::resolveEnvValue('APP_ENV') !== 'test'
            && ($this->peerKeyStore ?? new ClusterPeerKeyStore())->resolvePairedSigningKey($tier) !== null;

        return $this->hasExplicitInMemoryKey($tier)
            || $hasPaired
            || AppSecretKeyResolver::resolveConfiguredTierKey($tierName) !== null
            || AppSecretKeyResolver::resolveEnvValue('AMMONLY_TIER_KEY_' . strtoupper($tierName)) !== '';
    }

    /**
     * Resolves signing secret key for tier from configured map, `security.php`, or environment variables.
     *
     * @param AppTier $tier Target tier.
     * @return string Resolved secret key.
     */
    public function resolveSecretKey(AppTier $tier): string
    {
        $tierName = strtolower($tier->value);
        $explicitKey = $this->tierSecretKeys[$tierName] ?? null;
        if ($explicitKey === null && AppSecretKeyResolver::resolveEnvValue('APP_ENV') !== 'test') {
            $pairedKey = ($this->peerKeyStore ?? new ClusterPeerKeyStore())->resolvePairedSigningKey($tier);
            if ($pairedKey !== null) {
                $explicitKey = $pairedKey;
            }
        }
        $explicitKey ??= AppSecretKeyResolver::resolveConfiguredTierKey($tierName);
        $dedicatedEnvKey = 'AMMONLY_TIER_KEY_' . strtoupper($tierName);
        $domainInfo = 'tier_signing:' . $tierName;

        if (
            $explicitKey === null
            && AppSecretKeyResolver::resolveEnvValue($dedicatedEnvKey) === ''
            && AppSecretKeyResolver::resolveEnvValue('SYSTEM_API_TOKEN') === ''
            && AppSecretKeyResolver::resolveEnvValue('APP_ENV') !== 'test'
        ) {
            $sharedToken = ApiAuthConfigLoader::getSystemApiToken();
            if ($sharedToken !== '') {
                return bin2hex(hash_hkdf('sha256', $sharedToken, 32, $domainInfo));
            }
        }

        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: $domainInfo,
            dedicatedEnvKeys: [$dedicatedEnvKey],
            explicitKey: $explicitKey,
            missingErrorMessage: "Signing key for tier '{$tierName}' is not configured and "
                . 'config/settings/security.php is missing.',
            fallbackMasterKeys: ['SYSTEM_API_TOKEN']
        );
    }
}
