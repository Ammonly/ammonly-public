<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Domain entity representing a registered storefront customer account.
 *
 * Fully segregated from backend administrative users and employees.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Domain\Model
 */
final class CmsCustomer
{
    public const string STATUS_ACTIVE = 'active';
    public const string STATUS_VIRTUAL = 'virtual';
    public const string STATUS_UNVERIFIED_GUEST = 'virtual';

    public function __construct(
        public int $id,
        public string $username,
        public string $email,
        public string $passwordHash,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $phone = null,
        public ?string $companyName = null,
        public ?string $vatId = null,
        public string $accountType = 'b2c',
        public bool $isActive = true,
        public string $locale = 'en-US',
        public ?DateTimeImmutable $lastLoginAt = null,
        public ?DateTimeImmutable $createdAt = null,
        public ?DateTimeImmutable $termsAcceptedAt = null,
        public string $authMode = 'local_and_sso',
        public string $status = self::STATUS_ACTIVE,
        public bool $isAiAgent = false,
        public bool $emailVerified = true,
        public ?DateTimeImmutable $emailVerifiedAt = null,
        public bool $b2bMembershipVerified = false,
        public ?int $profileId = null,
        public ?int $accessId = null,
    ) {
        $this->createdAt ??= new DateTimeImmutable();
    }

    public function isVirtual(): bool
    {
        return in_array($this->status, [self::STATUS_VIRTUAL, 'unverified_guest'], true);
    }

    public function isUnverifiedGuest(): bool
    {
        return $this->isVirtual();
    }

    public function canAccessAuthenticatedAccount(): bool
    {
        return !$this->isAiAgent && $this->isActive && $this->status === self::STATUS_ACTIVE;
    }

    public function canAuthenticateWithPassword(): bool
    {
        return $this->canAccessAuthenticatedAccount() && $this->authMode !== 'sso_only';
    }

    /**
     * E-mail address usable as proof of ownership (orders shared with the address, mirrored tickets).
     *
     * @return ?string NULL until the customer has proven control of the mailbox.
     */
    public function verifiedEmail(): ?string
    {
        $email = strtolower(trim($this->email));

        return $this->emailVerified && $email !== '' ? $email : null;
    }

    public function fullName(): string
    {
        $name = trim(($this->firstName ?? '') . ' ' . ($this->lastName ?? ''));
        return $name !== '' ? $name : $this->username;
    }

    public function isB2b(): bool
    {
        return $this->accountType === 'b2b' || ($this->vatId !== null && trim($this->vatId) !== '');
    }
}
