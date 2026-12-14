<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Validates incoming inter-tier REST API cryptographic request signatures.
 *
 * Enforces timing-safe signature comparison, timestamp freshness, and replay-attack immunity.
 *
 * @package App\Core\Security\Cryptography
 */
final readonly class TierSignatureValidator
{
    private const int DEFAULT_MAX_CLOCK_SKEW_SECONDS = 60;

    /**
     * TierSignatureValidator constructor.
     *
     * @param TierCryptographicSigner  $signer              Cryptographic signer.
     * @param NonceCacheInterface|null $nonceCache          Optional nonce cache for replay protection.
     * @param int                      $maxClockSkewSeconds Allowed timestamp difference in seconds.
     */
    public function __construct(
        private TierCryptographicSigner $signer,
        private ?NonceCacheInterface $nonceCache = null,
        private int $maxClockSkewSeconds = self::DEFAULT_MAX_CLOCK_SKEW_SECONDS
    ) {
    }

    /**
     * Validates cryptographic signature and anti-replay constraints.
     *
     * @param AppTier              $tier      Issuing tier.
     * @param TierSignaturePayload $payload   Canonical request payload.
     * @param string               $signature Hexadecimal signature sent in request header.
     * @param int|null             $nowTime   Optional current timestamp override for testing.
     * @return TierSignatureVerificationResult Verification outcome.
     */
    public function verify(
        AppTier $tier,
        TierSignaturePayload $payload,
        string $signature,
        ?int $nowTime = null
    ): TierSignatureVerificationResult {
        return $this->verifyForTarget($tier, $tier, $payload, $signature, $nowTime);
    }

    /**
     * Validates cryptographic signature for an issuer->target tier channel and enforces anti-replay nonces.
     */
    public function verifyForTarget(
        AppTier $issuerTier,
        AppTier $targetTier,
        TierSignaturePayload $payload,
        string $signature,
        ?int $nowTime = null
    ): TierSignatureVerificationResult {
        $freshnessFailure = $this->verifyTimestampFreshness($payload->timestamp, $nowTime ?? time());
        if ($freshnessFailure !== null) {
            return $freshnessFailure;
        }

        $normalizedSig = strtolower(trim($signature));
        $expectedSignature = $this->signer->signForTarget($issuerTier, $targetTier, $payload);
        $matches = hash_equals($expectedSignature, $normalizedSig);
        if (
            !$matches
            && $issuerTier->isControlPlane()
            && !$targetTier->isControlPlane()
            && $this->signer->hasExplicitInMemoryKey(AppTier::from('panel'))
        ) {
            $matches = hash_equals($this->signer->sign(AppTier::from('panel'), $payload), $normalizedSig);
        }

        if (!$matches) {
            return TierSignatureVerificationResult::invalidSignature(
                'Invalid cryptographic request signature for the specified tier.'
            );
        }

        $nonceTtl = $this->maxClockSkewSeconds * 2;
        $isReplayed = $this->nonceCache !== null && !$this->nonceCache->recordNonce($payload->nonce, $nonceTtl);

        return $isReplayed
            ? TierSignatureVerificationResult::duplicateNonce(
                sprintf('Cryptographic nonce [%s] has already been used.', $payload->nonce)
            )
            : TierSignatureVerificationResult::valid();
    }

    private function verifyTimestampFreshness(int $timestamp, int $now): ?TierSignatureVerificationResult
    {
        if ($timestamp < ($now - $this->maxClockSkewSeconds)) {
            return TierSignatureVerificationResult::expired(
                sprintf(
                    'Request timestamp has expired (age: %ds, max allowed: %ds).',
                    $now - $timestamp,
                    $this->maxClockSkewSeconds
                )
            );
        }
        if ($timestamp > ($now + $this->maxClockSkewSeconds)) {
            return TierSignatureVerificationResult::futureTimestamp(
                sprintf('Request timestamp is too far in the future (%ds ahead).', $timestamp - $now)
            );
        }

        return null;
    }
}
