<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * AccountUnlockToken Domain Entity.
 *
 * Models a single-use cryptographic token dispatched to a user's verified email address
 * to facilitate self-service account unlocking in compliance with OWASP ASVS 5.0.
 */
final class AccountUnlockToken
{
    /**
     * AccountUnlockToken constructor.
     *
     * @param int|null $id Unique identifier.
     * @param string $subjectType Subject type ('admin' or 'user').
     * @param int $subjectId Associated user or administrator ID.
     * @param int $lockoutId Associated lockout record ID.
     * @param string $tokenHash SHA-256 hash of the secret raw token.
     * @param DateTimeImmutable $createdAt Token generation timestamp.
     * @param DateTimeImmutable $expiresAt Token expiration timestamp.
     * @param DateTimeImmutable|null $consumedAt Timestamp when the token was consumed.
     */
    public function __construct(
        private ?int $id,
        private readonly string $subjectType,
        private readonly int $subjectId,
        private readonly int $lockoutId,
        private readonly string $tokenHash,
        private readonly DateTimeImmutable $createdAt,
        private readonly DateTimeImmutable $expiresAt,
        private ?DateTimeImmutable $consumedAt = null
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function getSubjectType(): string
    {
        return $this->subjectType;
    }

    public function getSubjectId(): int
    {
        return $this->subjectId;
    }

    public function getLockoutId(): int
    {
        return $this->lockoutId;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getConsumedAt(): ?DateTimeImmutable
    {
        return $this->consumedAt;
    }

    public function isConsumed(): bool
    {
        return $this->consumedAt !== null;
    }

    public function isExpired(?DateTimeImmutable $now = null): bool
    {
        $current = $now ?? new DateTimeImmutable();
        return $current >= $this->expiresAt;
    }

    public function isValid(?DateTimeImmutable $now = null): bool
    {
        return !$this->isConsumed() && !$this->isExpired($now);
    }

    public function consume(?DateTimeImmutable $now = null): void
    {
        $this->consumedAt = $now ?? new DateTimeImmutable();
    }

    /**
     * Factory method creating a new token entity along with its secret raw string.
     *
     * @param string $subjectType Subject type ('admin' or 'user').
     * @param int $subjectId Subject record identifier.
     * @param int $lockoutId Associated lockout record ID.
     * @param int $ttlSeconds Time to live in seconds (default 900 = 15 minutes).
     * @param DateTimeImmutable|null $now Base creation timestamp.
     * @return array{0: self, 1: string} Token entity and raw token string.
     */
    public static function createWithRawToken(
        string $subjectType,
        int $subjectId,
        int $lockoutId,
        int $ttlSeconds = 900,
        ?DateTimeImmutable $now = null
    ): array {
        $rawBytes = random_bytes(32);
        $rawToken = bin2hex($rawBytes);
        $tokenHash = hash('sha256', $rawToken);

        $created = $now ?? new DateTimeImmutable();
        $expires = $created->modify("+{$ttlSeconds} seconds");

        $entity = new self(
            id:          null,
            subjectType: $subjectType,
            subjectId:   $subjectId,
            lockoutId:   $lockoutId,
            tokenHash:   $tokenHash,
            createdAt:   $created,
            expiresAt:   $expires
        );

        return [$entity, $rawToken];
    }
}
