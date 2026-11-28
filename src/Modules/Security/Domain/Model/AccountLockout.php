<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Security\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * AccountLockout Domain Entity.
 *
 * Represents an adaptive lockout event imposed on an administrator or user account
 * in compliance with NIST SP 800-63B (§5.2.2) and OWASP ASVS 5.0 (V2.2).
 */
final class AccountLockout
{
    /**
     * AccountLockout constructor.
     *
     * @param int|null $id Unique identifier.
     * @param string $subjectType Subject type ('admin' or 'user').
     * @param int $subjectId Associated user or administrator ID.
     * @param string $loginIdentifier Identifier entered during login attempts.
     * @param LockoutType $lockoutType Categorization of lockout trigger.
     * @param LockoutStatus $status Current status of the lockout.
     * @param int $failedAttemptsCount Number of failed attempts recorded.
     * @param list<string> $sourceIps List of source IP addresses recorded.
     * @param string|null $lastUserAgent Last detected user agent string.
     * @param DateTimeImmutable $lockedAt Timestamp when the lockout was triggered.
     * @param DateTimeImmutable|null $lockedUntil Expiration timestamp, or null if permanent.
     * @param DateTimeImmutable|null $unlockedAt Timestamp when unlocked.
     * @param int|null $unlockedByUserId ID of user/administrator who authorized unlock.
     * @param string|null $unlockNote Optional note describing unlock reason.
     */
    public function __construct(
        private ?int $id,
        private readonly string $subjectType,
        private readonly ?int $subjectId,
        private readonly string $loginIdentifier,
        private readonly LockoutType $lockoutType,
        private LockoutStatus $status = LockoutStatus::ACTIVE,
        private int $failedAttemptsCount = 10,
        private array $sourceIps = [],
        private ?string $lastUserAgent = null,
        private readonly DateTimeImmutable $lockedAt = new DateTimeImmutable(),
        private ?DateTimeImmutable $lockedUntil = null,
        private ?DateTimeImmutable $unlockedAt = null,
        private ?int $unlockedByUserId = null,
        private ?string $unlockNote = null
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

    public function getSubjectId(): ?int
    {
        return $this->subjectId;
    }

    public function getLoginIdentifier(): string
    {
        return $this->loginIdentifier;
    }

    public function getLockoutType(): LockoutType
    {
        return $this->lockoutType;
    }

    public function getStatus(): LockoutStatus
    {
        return $this->status;
    }

    public function getFailedAttemptsCount(): int
    {
        return $this->failedAttemptsCount;
    }

    /**
     * @return list<string>
     */
    public function getSourceIps(): array
    {
        return $this->sourceIps;
    }

    public function getLastUserAgent(): ?string
    {
        return $this->lastUserAgent;
    }

    public function getLockedAt(): DateTimeImmutable
    {
        return $this->lockedAt;
    }

    public function getLockedUntil(): ?DateTimeImmutable
    {
        return $this->lockedUntil;
    }

    public function getUnlockedAt(): ?DateTimeImmutable
    {
        return $this->unlockedAt;
    }

    public function getUnlockedByUserId(): ?int
    {
        return $this->unlockedByUserId;
    }

    public function getUnlockNote(): ?string
    {
        return $this->unlockNote;
    }

    /**
     * Checks whether this lockout is currently active at the given timestamp.
     */
    public function isCurrentlyActive(?DateTimeImmutable $now = null): bool
    {
        if ($this->status !== LockoutStatus::ACTIVE) {
            return false;
        }

        if ($this->lockedUntil === null) {
            return true;
        }

        $current = $now ?? new DateTimeImmutable();
        return $this->lockedUntil > $current;
    }

    /**
     * Checks whether an active lockout has passed its expiration timestamp.
     */
    public function hasExpired(?DateTimeImmutable $now = null): bool
    {
        if ($this->status === LockoutStatus::EXPIRED) {
            return true;
        }

        if ($this->status !== LockoutStatus::ACTIVE || $this->lockedUntil === null) {
            return false;
        }

        $current = $now ?? new DateTimeImmutable();
        return $current >= $this->lockedUntil;
    }

    /**
     * Calculates remaining seconds until lockout expiration, or -1 if permanent.
     */
    public function getRemainingSeconds(?DateTimeImmutable $now = null): int
    {
        if ($this->lockedUntil === null) {
            return -1;
        }

        $current = $now ?? new DateTimeImmutable();
        $diff = $this->lockedUntil->getTimestamp() - $current->getTimestamp();
        return max(0, $diff);
    }

    /**
     * Marks the lockout as unlocked by an administrative superuser.
     */
    public function unlockByAdmin(
        int $adminUserId,
        ?string $note = null,
        ?DateTimeImmutable $now = null
    ): void {
        $this->status = LockoutStatus::UNLOCKED_BY_ADMIN;
        $this->unlockedAt = $now ?? new DateTimeImmutable();
        $this->unlockedByUserId = $adminUserId;
        $this->unlockNote = $note ?? 'Manual unlock by superuser';
    }

    /**
     * Marks the lockout as unlocked through self-service verification.
     */
    public function unlockByUser(?string $note = null, ?DateTimeImmutable $now = null): void
    {
        $this->status = LockoutStatus::UNLOCKED_BY_USER;
        $this->unlockedAt = $now ?? new DateTimeImmutable();
        $this->unlockedByUserId = $this->subjectId;
        $this->unlockNote = $note ?? 'Self-service unlock token verification';
    }

    /**
     * Extends an active lockout duration and records additional failed attempt metadata.
     */
    public function extendLockout(
        int $additionalSeconds,
        string $ipAddress,
        ?string $userAgent = null,
        ?DateTimeImmutable $now = null
    ): void {
        $this->failedAttemptsCount++;
        if ($ipAddress !== '' && !in_array($ipAddress, $this->sourceIps, true)) {
            $this->sourceIps[] = $ipAddress;
        }
        if ($userAgent !== null && $userAgent !== '') {
            $this->lastUserAgent = $userAgent;
        }
        if ($this->lockedUntil !== null && $additionalSeconds > 0) {
            $current = $now ?? new DateTimeImmutable();
            $base = $this->lockedUntil > $current ? $this->lockedUntil : $current;
            $this->lockedUntil = $base->modify("+{$additionalSeconds} seconds");
        }
    }

    /**
     * Transitions an expired lockout to EXPIRED status.
     */
    public function expire(): void
    {
        $this->status = LockoutStatus::EXPIRED;
    }
}
