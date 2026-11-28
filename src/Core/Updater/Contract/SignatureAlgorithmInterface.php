<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Strategy contract for verifying digital signatures using specific cryptographic algorithms.
 *
 * @package App\Core\Updater\Contract
 */
interface SignatureAlgorithmInterface
{
    /**
     * Checks if this algorithm handler supports the specified algorithm identifier.
     *
     * @param string $algorithm Algorithm name (e.g. 'ed25519', 'rsa-sha256').
     */
    public function supports(string $algorithm): bool;

    /**
     * Verifies digital signature against payload and public key material.
     *
     * @param string $payload Serialized signable payload bytes.
     * @param string $signatureBase64 Base64-encoded digital signature bytes.
     * @param string $publicKey Public key material (PEM string, raw hex, or binary).
     * @return bool True if signature is cryptographically valid; false otherwise.
     */
    public function verify(string $payload, string $signatureBase64, string $publicKey): bool;
}
