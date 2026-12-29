<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Administrator\Domain\Security\PasswordVerifierInterface;
use DateTimeImmutable;

/**
 * Platform Administrator Entity in Pure Domain Layer (DDD).
 *
 * Models a cloud platform operator account with administrative access to platform.
 * Decoupled from tenant SaaS users and framework runtime.
 *
 * @package App\Modules\Panel\Identity\Administrator\Domain\Model
 */
final class Administrator
{
    /**
     * Administrator Entity constructor.
     *
     * @param int|null                $id           Unique administrator identifier.
     * @param string                  $username     Unique username.
     * @param string                  $email        Unique email address.
     * @param string                  $passwordHash Hashed password.
     * @param bool                    $isActive     Account active flag.
     * @param bool                    $isSuperuser  Whether account possesses root privileges.
     * @param string                  $locale       Preferred UI locale.
     * @param DateTimeImmutable|null  $createdAt    Creation timestamp.
     * @param DateTimeImmutable|null  $updatedAt    Modification timestamp.
     * @param int                     $createdBy    Creator administrator ID.
     * @param int                     $owner        Record owner administrator ID.
     * @param bool                    $isMfaEnabled Multi-factor authentication flag.
     * @param string                  $status       Operational status ('active', 'inactive', 'locked').
     * @param int                     $specialAccess Special access level flag.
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
        private int $specialAccess = 1
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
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
     * @param string                         $plainPassword Password to verify.
     * @param PasswordVerifierInterface|null $verifier      Optional PasswordVerifier instance.
     * @return bool True if password matches hash.
     */
    public function verifyPassword(string $plainPassword, ?PasswordVerifierInterface $verifier = null): bool
    {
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

    public function isSuperuser(): bool
    {
        return $this->isSuperuser;
    }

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
}
