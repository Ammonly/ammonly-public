<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Data Transfer Object representing a single trusted key configuration inside an UpdateKeyRing.
 *
 * @package App\Core\Updater\Dto
 */
final readonly class KeyRingEntryDto
{
    public const string ROLE_ROOT = 'root';
    public const string ROLE_RELEASE = 'release';
    public const string ROLE_SECURITY_OFFICER = 'security_officer';

    public const string STATUS_ACTIVE = 'active';
    public const string STATUS_DEPRECATED = 'deprecated';
    public const string STATUS_REVOKED = 'revoked';

    /**
     * KeyRingEntryDto constructor.
     *
     * @param string $keyId Unique key identifier.
     * @param string $algorithm Signature algorithm identifier (e.g. 'ed25519', 'rsa-sha256').
     * @param string $publicKey Public key material (PEM string or hex-encoded raw key).
     * @param string $role Key authorization role (root, release, security_officer).
     * @param string $status Operational lifecycle status (active, deprecated, revoked).
     * @param string|null $validFrom Optional ISO 8601 start timestamp of key validity.
     * @param string|null $validUntil Optional ISO 8601 expiry timestamp of key validity.
     */
    public function __construct(
        public string $keyId,
        public string $algorithm,
        public string $publicKey,
        public string $role = self::ROLE_RELEASE,
        public string $status = self::STATUS_ACTIVE,
        public ?string $validFrom = null,
        public ?string $validUntil = null
    ) {
    }

    /**
     * Creates DTO from associative configuration array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            keyId: (string) ($data['key_id'] ?? ''),
            algorithm: strtolower((string) ($data['algorithm'] ?? 'ed25519')),
            publicKey: trim((string) ($data['public_key'] ?? '')),
            role: (string) ($data['role'] ?? self::ROLE_RELEASE),
            status: (string) ($data['status'] ?? self::STATUS_ACTIVE),
            validFrom: isset($data['valid_from']) ? (string) $data['valid_from'] : null,
            validUntil: isset($data['valid_until']) ? (string) $data['valid_until'] : null
        );
    }

    /**
     * Checks if the key is currently active and unrevoked.
     */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * Checks if the key has been permanently revoked.
     */
    public function isRevoked(): bool
    {
        return $this->status === self::STATUS_REVOKED;
    }

    /**
     * Checks whether the key has expired or is not yet valid at a specified timestamp.
     *
     * @param string|null $isoTimestamp Optional ISO 8601 comparison timestamp; defaults to now UTC.
     */
    public function isTimeValid(?string $isoTimestamp = null): bool
    {
        try {
            $utc = new DateTimeZone('UTC');
            $now = new DateTimeImmutable($isoTimestamp ?? 'now', $utc);

            return ($this->validFrom === null || $now >= new DateTimeImmutable($this->validFrom, $utc))
                && ($this->validUntil === null || $now <= new DateTimeImmutable($this->validUntil, $utc));
        } catch (Exception $e) {
            error_log('Invalid timestamp during KeyRingEntryDto time evaluation: ' . $e->getMessage());
            return false;
        }
    }
}
