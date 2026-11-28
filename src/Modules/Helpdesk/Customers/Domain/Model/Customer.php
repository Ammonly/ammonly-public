<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Helpdesk Customer Entity in Pure Domain Layer (DDD).
 *
 * Models a customer account with access to the helpdesk customer portal.
 */
final class Customer
{
    public function __construct(
        private ?int $id,
        private string $username,
        private string $email,
        private string $passwordHash,
        private ?string $firstName = null,
        private ?string $lastName = null,
        private ?string $phone = null,
        private ?string $avatarUrl = null,
        private string $locale = 'pl',
        private string $timezone = 'Europe/Warsaw',
        private string $status = 'active',
        private string $role = 'customer',
        private int $specialAccess = 1,
        private ?DateTimeImmutable $createdAt = null,
        private ?DateTimeImmutable $updatedAt = null,
        private int $createdBy = 1,
        private int $owner = 1,
        private ?string $coOwners = null,
        private string $authMode = 'local',
        private ?int $companyId = null,
        private ?int $profileId = null,
        private ?int $accessId = null,
        private bool $isSuperuser = false,
        private bool $isMfaEnabled = false,
        private bool $isAiAgent = false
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

    public function getFirstName(): ?string
    {
        return $this->firstName;
    }

    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    public function getDisplayName(): string
    {
        $fullName = trim(($this->firstName ?? '') . ' ' . ($this->lastName ?? ''));
        return $fullName !== '' ? $fullName : $this->username;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function getAvatarUrl(): ?string
    {
        return $this->avatarUrl;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function getSpecialAccess(): int
    {
        return $this->specialAccess;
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

    public function getCoOwners(): ?string
    {
        return $this->coOwners;
    }

    public function getAuthMode(): string
    {
        return $this->authMode;
    }

    public function getCompanyId(): ?int
    {
        return $this->companyId;
    }

    public function getProfileId(): ?int
    {
        return $this->profileId;
    }

    public function getAccessId(): ?int
    {
        return $this->accessId;
    }

    public function isSuperuser(): bool
    {
        return $this->isSuperuser;
    }

    public function isMfaEnabled(): bool
    {
        return $this->isMfaEnabled;
    }

    public function isAiAgent(): bool
    {
        return $this->isAiAgent;
    }

    public function isActive(): bool
    {
        return $this->specialAccess === 1 && $this->status === 'active';
    }

    public function verifyPassword(string $plainPassword): bool
    {
        return password_verify($plainPassword, $this->passwordHash);
    }
}

if (!class_exists('App\Modules\Tenant\Moderators\Domain\Model\Moderator', false)) {
    class_alias(Customer::class, 'App\Modules\Tenant\Moderators\Domain\Model\Moderator');
}
if (!class_exists('App\Modules\Helpdesk\Customers\Domain\Model\Moderator', false)) {
    class_alias(Customer::class, 'App\Modules\Helpdesk\Customers\Domain\Model\Moderator');
}
if (!class_exists('App\Modules\Helpdesk\Customers\Domain\Model\HelpdeskUser', false)) {
    class_alias(Customer::class, 'App\Modules\Helpdesk\Customers\Domain\Model\HelpdeskUser');
}
