<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object representing a cryptographic signature entry in an update manifest.
 *
 * @package App\Core\Updater\Dto
 */
final readonly class ManifestSignatureDto
{
    /**
     * ManifestSignatureDto constructor.
     *
     * @param string $keyId Identifier of the key that generated the signature.
     * @param string $algorithm Signature algorithm (e.g. 'ed25519', 'rsa-sha256').
     * @param string $signature Base64-encoded digital signature bytes.
     */
    public function __construct(
        public string $keyId,
        public string $algorithm,
        public string $signature
    ) {
    }

    /**
     * Creates DTO from associative array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            keyId: (string) ($data['key_id'] ?? ''),
            algorithm: strtolower((string) ($data['algorithm'] ?? 'ed25519')),
            signature: (string) ($data['signature'] ?? '')
        );
    }

    /**
     * Serializes DTO into associative array.
     *
     * @return array{key_id: string, algorithm: string, signature: string}
     */
    public function toArray(): array
    {
        return [
            'key_id' => $this->keyId,
            'algorithm' => $this->algorithm,
            'signature' => $this->signature,
        ];
    }
}
