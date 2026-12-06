<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Customer\Application\DTO\ShopCustomerProfileUpdateDto;
use App\Modules\Shop\Customer\Application\DTO\ShopCustomerRegisterDto;
use App\Modules\Shop\Customer\Domain\Model\ShopCustomer;
use App\Modules\Shop\Customer\Domain\Repository\ShopCustomerRepositoryInterface;
use App\Modules\Shop\Domain\Model\StorefrontOperationalPolicy;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Domain application service orchestrating customer accounts, authentication, and order access.
 *
 * @package App\Modules\Shop\Customer\Application\Service
 */
final readonly class ShopCustomerAccountService
{
    private const string TIMING_GUARD_BCRYPT_DIGEST = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    public function __construct(
        private ShopCustomerRepositoryInterface $customerRepository,
        private ?StorefrontConfigService $configService = null,
        private ?ShopSyncOutboxService $outboxService = null
    ) {
    }

    /**
     * Registers a new customer account.
     *
     * @throws InvalidArgumentException When email is already registered.
     */
    public function register(ShopCustomerRegisterDto $dto): ShopCustomer
    {
        $minLen = $this->configService?->passwordMinLength() ?? StorefrontOperationalPolicy::MIN_PASSWORD_LENGTH_FLOOR;
        if (strlen($dto->password) < $minLen) {
            throw new InvalidArgumentException(sprintf('Password must be at least %d characters long.', $minLen));
        }

        $existing = $this->customerRepository->findByEmail($dto->email);
        if ($existing !== null) {
            throw new InvalidArgumentException('Account with this email already exists.');
        }

        $accountType = ($dto->vatId !== '' || $dto->companyName !== '') ? 'b2b' : 'b2c';
        $customer = new ShopCustomer(
            id: 0,
            username: $dto->email,
            email: strtolower($dto->email),
            passwordHash: password_hash($dto->password, PASSWORD_DEFAULT),
            firstName: $dto->firstName !== '' ? $dto->firstName : null,
            lastName: $dto->lastName !== '' ? $dto->lastName : null,
            phone: $dto->phone !== '' ? $dto->phone : null,
            companyName: $dto->companyName !== '' ? $dto->companyName : null,
            vatId: $dto->vatId !== '' ? $dto->vatId : null,
            accountType: $accountType,
            termsAcceptedAt: $dto->termsAccepted ? new DateTimeImmutable() : null,
            emailVerified: false
        );
        $created = $this->customerRepository->create($customer);
        $this->outboxService?->enqueueImmediateSync('shop_customer', $created->id, 'create');

        return $created;
    }

    /**
     * Authenticates customer credentials.
     *
     * Accounts with `status !== 'active'` (including `'virtual'`, `'inactive'`, `'blocked'`) are strictly blocked.
     */
    public function authenticate(string $email, string $password): ?ShopCustomer
    {
        $customer = $this->customerRepository->findByEmail($email);
        if ($customer === null || !$customer->canAuthenticateWithPassword()) {
            password_verify($password, self::TIMING_GUARD_BCRYPT_DIGEST);

            return null;
        }

        if (!password_verify($password, $customer->passwordHash)) {
            return null;
        }

        $this->customerRepository->updateLastLogin($customer->id);

        return $customer;
    }

    /**
     * Soft-claims a verified `unverified_guest` record into a full active storefront account,
     * preserving its primary `s_mod_users_records.id` and all linked inquiries/carts.
     */
    public function activateGuestClaim(int $customerId, ShopCustomerRegisterDto $dto): ShopCustomer
    {
        $customer = $this->customerRepository->findById($customerId);
        if ($customer === null) {
            throw new InvalidArgumentException('Customer not found.');
        }
        if (!$customer->isUnverifiedGuest()) {
            throw new InvalidArgumentException('Customer account is already active.');
        }
        $minLen = $this->configService?->passwordMinLength() ?? StorefrontOperationalPolicy::MIN_PASSWORD_LENGTH_FLOOR;
        if (strlen($dto->password) < $minLen) {
            throw new InvalidArgumentException(sprintf('Password must be at least %d characters long.', $minLen));
        }

        $customer->passwordHash = password_hash($dto->password, PASSWORD_DEFAULT);
        $customer->status = ShopCustomer::STATUS_ACTIVE;
        $customer->firstName = $dto->firstName !== '' ? $dto->firstName : $customer->firstName;
        $customer->lastName = $dto->lastName !== '' ? $dto->lastName : $customer->lastName;
        $customer->phone = $dto->phone !== '' ? $dto->phone : $customer->phone;
        $customer->companyName = $dto->companyName !== '' ? $dto->companyName : $customer->companyName;
        $customer->vatId = $dto->vatId !== '' ? $dto->vatId : $customer->vatId;
        if ($dto->termsAccepted && $customer->termsAcceptedAt === null) {
            $customer->termsAcceptedAt = new DateTimeImmutable();
        }
        if ($dto->vatId !== '' || $dto->companyName !== '') {
            $customer->accountType = 'b2b';
        }
        $this->customerRepository->update($customer);
        $this->outboxService?->enqueueImmediateSync('shop_customer', $customer->id, 'update');

        return $customer;
    }

    public function promoteVerifiedGuestStatus(int $customerId): void
    {
        $customer = $this->customerRepository->findById($customerId);
        if ($customer !== null && $customer->isUnverifiedGuest()) {
            $customer->status = ShopCustomer::STATUS_ACTIVE;
            $this->customerRepository->update($customer);
            $this->outboxService?->enqueueImmediateSync('shop_customer', $customer->id, 'update');
        }
    }

    /**
     * Records proof of mailbox control after a link e-mailed to the account address was redeemed.
     *
     * Sessions opened before the proof are ended: whoever registered the address is not necessarily its owner.
     */
    public function confirmEmailOwnership(int $customerId): void
    {
        $this->promoteVerifiedGuestStatus($customerId);
        if ($this->customerRepository->markEmailVerified($customerId)) {
            $this->customerRepository->revokeOtherSessions($customerId);
        }
    }

    public function getCustomer(int $id): ?ShopCustomer
    {
        return $this->customerRepository->findById($id);
    }

    public function findCustomerByEmail(string $email): ?ShopCustomer
    {
        $normalized = strtolower(trim($email));

        return $normalized !== '' ? $this->customerRepository->findByEmail($normalized) : null;
    }

    public function getProfile(int $id): ?ShopCustomer
    {
        return $this->getCustomer($id);
    }

    /**
     * Updates customer profile fields and handles credential rotation.
     */
    public function updateProfile(
        int $customerId,
        ShopCustomerProfileUpdateDto $dto,
        ?string $currentSessionToken = null
    ): ShopCustomer {
        $customer = $this->customerRepository->findById($customerId);
        if ($customer === null) {
            throw new InvalidArgumentException('Customer not found.');
        }

        if ($dto->firstName !== '') {
            $customer->firstName = $dto->firstName;
        }
        if ($dto->lastName !== '') {
            $customer->lastName = $dto->lastName;
        }
        if ($dto->phone !== '') {
            $customer->phone = $dto->phone;
        }
        if ($dto->companyName !== '') {
            $customer->companyName = $dto->companyName;
        }
        if ($dto->vatId !== '') {
            $cleanVat = \App\Modules\Shop\Checkout\Application\Service\ShopInputSanitizer::validateAndFormatVatId(
                $dto->vatId
            );
            if ($cleanVat === '') {
                throw new InvalidArgumentException('Invalid VAT / NIP identification number.');
            }
            $customer->vatId = $cleanVat;
            $customer->accountType = 'b2b';
        }

        $passwordChanged = false;
        if ($dto->newPassword !== '') {
            if ($dto->currentPassword === ''
                || !password_verify($dto->currentPassword, $customer->passwordHash)) {
                throw new InvalidArgumentException('Current password is required to set a new password.');
            }
            $minLen = $this->configService?->passwordMinLength()
                ?? StorefrontOperationalPolicy::MIN_PASSWORD_LENGTH_FLOOR;
            if (strlen($dto->newPassword) < $minLen) {
                throw new InvalidArgumentException(
                    sprintf('New password must be at least %d characters long.', $minLen)
                );
            }
            $customer->passwordHash = password_hash($dto->newPassword, PASSWORD_DEFAULT);
            $passwordChanged = true;
        }

        $this->customerRepository->update($customer);
        $this->outboxService?->enqueueImmediateSync('shop_customer', $customer->id, 'update');
        if ($passwordChanged) {
            $this->customerRepository->revokeOtherSessions($customerId, $currentSessionToken);
        }

        return $customer;
    }

    /**
     * Retrieves orders strictly belonging to authenticated customer ID.
     *
     * @return list<array<string, mixed>>
     */
    public function getCustomerOrders(int $customerId, int $limit = 50, int $offset = 0): array
    {
        return $this->customerRepository->getCustomerOrders($customerId, $limit, $offset);
    }

    public function countCustomerOrders(int $customerId): int
    {
        return $this->customerRepository->countCustomerOrders($customerId);
    }

    /**
     * Retrieves single order detail strictly scoped to customer ID.
     *
     * @return array<string, mixed>|null
     */
    public function getCustomerOrderDetail(int $customerId, int $orderId): ?array
    {
        return $this->customerRepository->getCustomerOrderById($customerId, $orderId);
    }
}
