<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * User Entity in Domain Layer (DDD).
 *
 * Pure PHP entity completely decoupled from framework and database details.
 *
 * @package App\Modules\Workspace\Start\Users\Domain\Model
 */
final class User
{
    /**
     * User Entity constructor.
     *
     * @param int|null $id Unique user identifier.
     * @param string $username Unique username.
     * @param string $email Unique email address.
     * @param string $passwordHash Hashed password.
     * @param bool $isActive Account active flag.
     * @param bool $isSuperuser Whether user has full superuser privileges.
     * @param DateTimeImmutable|null $createdAt Creation timestamp.
     * @param DateTimeImmutable|null $updatedAt Modification timestamp.
     * @param int $createdBy Creator user ID.
     * @param int $owner Record owner user ID.
     */
    public function __construct(
        private ?int $id,
        private string $username,
        private string $email,
        private string $passwordHash,
        private bool $isActive = true,
        private bool $isSuperuser = false,
        private string $locale = 'en',
        private ?DateTimeImmutable $createdAt = null,
        private ?DateTimeImmutable $updatedAt = null,
        private int $createdBy = 1,
        private int $owner = 1,
        private bool $isMfaEnabled = false,
        private string $status = 'active',
        private int $specialAccess = 1,
        private ?int $profileId = null,
        private string $authMode = 'local_and_sso',
        private bool $isAiAgent = false
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProfileId(): ?int
    {
        return $this->profileId;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPasswordHash(): string
    {
        return $this->passwordHash;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    /**
     * Verifies plain text password against stored hash with optional PasswordVerifier.
     *
     * @param string                                              $plainPassword Password to verify.
     * @param \App\Modules\Workspace\Start\Users\Domain\Security\PasswordVerifierInterface|null $verifier      Optional
     * verifier.
     * @return bool True if password matches hash.
     */
    public function verifyPassword(
        string $plainPassword,
        ?\App\Modules\Workspace\Start\Users\Domain\Security\PasswordVerifierInterface $verifier = null
    ): bool {
        if ($verifier !== null) {
            return $verifier->validate($plainPassword, $this->passwordHash);
        }

        return password_verify($plainPassword, $this->passwordHash);
    }

    public function isActive(): bool
    {
        return $this->isActive && $this->status === 'active' && $this->specialAccess === 1;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getSpecialAccess(): int
    {
        return $this->specialAccess;
    }

    /**
     * Returns whether the user has superuser privileges.
     *
     * @return bool True if user is a superuser.
     */
    public function isSuperuser(): bool
    {
        return $this->isSuperuser;
    }

    /**
     * Returns whether multi-factor authentication (2FA/MFA) is active on this account.
     *
     * @return bool True if MFA protection is enabled.
     */
    public function isMfaEnabled(): bool
    {
        return $this->isMfaEnabled;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCreatedBy(): int
    {
        return $this->createdBy;
    }

    public function getOwner(): int
    {
        return $this->owner;
    }

    public function getAuthMode(): string
    {
        return UserAuthMode::fromNullable($this->authMode)->value;
    }

    public function allowsLocalPasswordLogin(): bool
    {
        return !$this->isAiAgent && UserAuthMode::fromNullable($this->authMode)->allowsLocalPassword();
    }

    public function isAiAgent(): bool
    {
        return $this->isAiAgent;
    }

    public function isLocalOnly(): bool
    {
        return UserAuthMode::fromNullable($this->authMode) === UserAuthMode::LocalOnly;
    }

    /**
     * Exports normalized identity summary payload compatible with session/context hydration.
     *
     * @return array{
     *     id: int, username: string, email: string, is_superuser: bool,
     *     is_ai_agent: bool, profile_id: int|null, label: string
     * }
     */
    public function toSummaryArray(): array
    {
        return [
            'id'           => (int) $this->id,
            'username'     => $this->username,
            'email'        => $this->email,
            'is_superuser' => $this->isSuperuser,
            'is_ai_agent'  => $this->isAiAgent,
            'profile_id'   => $this->profileId,
            'label'        => sprintf('%s (%s)', $this->username, $this->email),
        ];
    }
}
