<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Service\IpCidrMatcher;
use DateTimeImmutable;

/**
 * Scoped 3-Plane API Account / Key Domain Entity.
 *
 * Binds technical API credentials (key hash, optional secret, mTLS pin, CIDR allowlist, quotas)
 * to a concrete tier identity (`boundUserId`, `profileId`, `accessId`, `ownershipMode`) compliant
 * with OWASP ASVS 5.0 V8/V14 and strict non-superuser token isolation.
 */
final readonly class ApiKey
{
    /**
     * @param list<string> $scopes
     * @param list<string> $allowedIps
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $keyPrefix,
        public string $keyHash,
        public array $scopes = [],
        public int $rateLimit = 120,
        public ?DateTimeImmutable $expiresAt = null,
        public ?DateTimeImmutable $lastUsedAt = null,
        public bool $isActive = true,
        public ?int $tierId = null,
        public int $ownerId = 0,
        public int $createdBy = 0,
        public ?ApiKeyOwner $owner = null,
        public ApiPlane $apiPlane = ApiPlane::User,
        public ?int $boundUserId = null,
        public ?int $profileId = null,
        public ?int $accessId = null,
        public ApiOwnershipMode $ownershipMode = ApiOwnershipMode::User,
        public ?string $mtlsFingerprint = null,
        public array $allowedIps = [],
        public int $maxRecordsPerHour = 10_000,
        public bool $isSystemAccount = false,
        public int $specialAccess = 1,
        public ?string $secretHash = null,
    ) {
    }

    /**
     * Resolves the effective bound tier user ID for record ownership and audit attribution.
     */
    public function resolveActorUserId(): int
    {
        if ($this->boundUserId !== null && $this->boundUserId > 0) {
            return $this->boundUserId;
        }
        if ($this->ownerId > 0) {
            return $this->ownerId;
        }

        return $this->createdBy > 0 ? $this->createdBy : 0;
    }

    /**
     * Resolves effective permission profile ID (explicit account profile overrides owner's browser profile).
     */
    public function resolveEffectiveProfileId(): ?int
    {
        if ($this->profileId !== null && $this->profileId > 0) {
            return $this->profileId;
        }

        return $this->owner?->profileId;
    }

    /**
     * Resolves effective access rule ID assigned to this API account.
     */
    public function resolveEffectiveAccessId(): ?int
    {
        return ($this->accessId !== null && $this->accessId > 0) ? $this->accessId : null;
    }

    public function hasScope(string $scope): bool
    {
        if ($this->scopes === [] || trim($scope) === '') {
            return false;
        }
        if (in_array('*', $this->scopes, true) || in_array('system', $this->scopes, true)) {
            return true;
        }

        return in_array($scope, $this->scopes, true);
    }

    public function isValid(?DateTimeImmutable $now = null): bool
    {
        if (!$this->isActive || $this->specialAccess !== 1) {
            return false;
        }
        if ($this->expiresAt === null) {
            return true;
        }

        return $this->expiresAt > ($now ?? new DateTimeImmutable());
    }

    /**
     * Enforces lifecycle validity, active owner check, and mandatory least-privilege profile binding.
     */
    public function isUsable(?DateTimeImmutable $now = null): bool
    {
        if (!$this->isValid($now)) {
            return false;
        }
        if ($this->apiPlane === ApiPlane::User && !$this->isSystemAccount) {
            return $this->owner !== null
                && $this->owner->canAuthenticate()
                && !$this->owner->isSuperuser
                && ($this->resolveEffectiveProfileId() ?? 0) > 0;
        }

        return $this->owner === null || $this->owner->canAuthenticate();
    }

    /**
     * Verifies client IP against optional IP/CIDR allowlist (empty allowlist permits all IPs).
     */
    public function isIpAllowed(string $clientIp): bool
    {
        if ($this->allowedIps === []) {
            return true;
        }

        return IpCidrMatcher::matchesAny($clientIp, $this->allowedIps);
    }

    /**
     * Verifies optional mTLS certificate SHA-256 fingerprint binding in constant time.
     */
    public function isMtlsAllowed(?string $presentedFingerprint): bool
    {
        $expected = trim((string) $this->mtlsFingerprint);
        if ($expected === '') {
            return true;
        }
        $actual = trim((string) $presentedFingerprint);

        return $actual !== '' && hash_equals(strtolower($expected), strtolower($actual));
    }

    public function verifySecret(string $rawToken): bool
    {
        return hash_equals($this->keyHash, hash('sha256', $rawToken));
    }

    public function requiresClientSecret(): bool
    {
        return $this->secretHash !== null && trim($this->secretHash) !== '';
    }

    /**
     * Verifies optional Argon2id secondary client secret (`X-API-Secret`) when configured on the account.
     */
    public function verifyClientSecret(string $rawClientSecret): bool
    {
        if (!$this->requiresClientSecret()) {
            return true;
        }
        $candidate = trim($rawClientSecret);

        return $candidate !== '' && password_verify($candidate, (string) $this->secretHash);
    }
}
