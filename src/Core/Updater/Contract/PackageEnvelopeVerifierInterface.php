<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for pre-extraction verification of update package archive envelopes.
 *
 * Verifies detached package signatures on the entire ZIP binary stream before ZipArchive access.
 *
 * @package App\Core\Updater\Contract
 */
interface PackageEnvelopeVerifierInterface
{
    /**
     * Verifies detached signature file for given ZIP archive against trusted KeyRing.
     *
     * @param string $zipFilePath Absolute path to the update package ZIP archive.
     * @param string $signatureFilePath Absolute path to detached signature file (e.g. .sig).
     * @param KeyRingInterface $keyRing Trusted keyring instance.
     * @param string|null $requiredKeyId Optional specific key ID expected to have signed envelope.
     * @return bool True if signature is valid; false otherwise.
     */
    public function verifyEnvelope(
        string $zipFilePath,
        string $signatureFilePath,
        KeyRingInterface $keyRing,
        ?string $requiredKeyId = null
    ): bool;

    /**
     * Verifies raw signature data against ZIP archive hash.
     *
     * @param string $zipFilePath Absolute path to the update package ZIP archive.
     * @param string $signatureBase64 Base64-encoded envelope signature.
     * @param string $keyId Key ID that generated signature.
     * @param KeyRingInterface $keyRing Trusted keyring instance.
     * @return bool True if valid; false otherwise.
     */
    public function verifyEnvelopeData(
        string $zipFilePath,
        string $signatureBase64,
        string $keyId,
        KeyRingInterface $keyRing
    ): bool;
}
