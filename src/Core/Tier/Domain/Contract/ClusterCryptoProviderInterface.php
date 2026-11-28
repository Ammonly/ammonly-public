<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Cryptographic provider contract for asymmetric node identity, detached attestation, and sealed key exchange.
 *
 * @package App\Core\Tier\Domain\Contract
 */
interface ClusterCryptoProviderInterface
{
    /**
     * Returns the preferred asymmetric algorithm identifier ('ed25519' or 'rsa-sha256').
     */
    public function preferredAlgorithm(): string;

    /**
     * Generates a new asymmetric keypair and canonical SHA-256 colon-separated fingerprint.
     *
     * @param string|null $algorithm Optional explicit algorithm override.
     * @return array{algorithm: string, public_key: string, private_key: string, fingerprint: string}
     */
    public function generateKeypair(?string $algorithm = null): array;

    /**
     * Computes canonical SHA-256 colon-separated fingerprint for a public key.
     */
    public function computeFingerprint(string $publicKey, string $algorithm): string;

    /**
     * Signs a message using the node private key and returns a base64-encoded detached signature.
     */
    public function sign(string $message, string $privateKey, string $algorithm): string;

    /**
     * Verifies a base64-encoded detached signature against the node public key.
     */
    public function verify(string $message, string $signatureBase64, string $publicKey, string $algorithm): bool;

    /**
     * Seals plaintext exclusively for the holder of the target node public key.
     */
    public function seal(string $plaintext, string $recipientPublicKey, string $algorithm): string;

    /**
     * Unseals a base64-encoded envelope using the local node keypair.
     */
    public function unseal(
        string $envelopeBase64,
        string $publicKey,
        string $privateKey,
        string $algorithm
    ): ?string;
}
