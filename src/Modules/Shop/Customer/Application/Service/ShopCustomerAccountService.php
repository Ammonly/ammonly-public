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
use App\Core\Security\Password\PasswordTimingEqualizer;

/**
 * Domain application service orchestrating customer accounts, authentication, and order access.
 *
 * @package App\Modules\Shop\Customer\Application\Service
 */
final readonly class ShopCustomerAccountService
{
    public function __construct(
        private ShopCustomerRepositoryInterface $customerRepository,
        private ?StorefrontConfigService $configService = null,
        private ?ShopSyncOutboxService $outboxService = null,
        private ?\App\Modules\Security\Application\Service\AccountLockoutManager $lockoutManager = null,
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
            passwordHash: password_hash($dto->password, PasswordTimingEqualizer::defaultAlgorithm()),
            firstName: $dto->firstName !== '' ? $dto->firstName : null,
            lastName: $dto->lastName !== '' ? $dto->lastName : null,
            phone: $dto->phone !== '' ? $dto->phone : null,
            companyName: $dto->companyName !== '' ? $dto->companyName : null,
            vatId: $dto->vatId !== '' ? $dto->vatId : null,
            accountType: $accountType,
            termsAcceptedAt: $dto->termsAccepted ? new DateTimeImmutable() : null,
            emailVerified: false
        );

        return $this->customerRepository->create($customer);
    }

    /**
     * Authenticates customer credentials.
     *
     * Accounts with `status !== 'active'` or unconfirmed e-mail ownership (when required by policy) are blocked.
     */
    public function authenticate(string $email, string $password): ?ShopCustomer
    {
        $customer = $this->authenticatePasswordOnly($email, $password);
        $requireVerified = $this->configService?->requireEmailVerificationBeforeLogin() ?? true;
        if ($customer === null || ($requireVerified && !$customer->emailVerified)) {
            return null;
        }

        $this->customerRepository->updateLastLogin($customer->id);

        return $customer;
    }

    /**
     * Verifies password credentials without updating `last_login_at`, allowing atomic token-bound e-mail confirmation.
     */
    public function authenticatePasswordOnly(string $email, string $password): ?ShopCustomer
    {
        $customer = $this->customerRepository->findByEmail($email);
        if ($customer === null || !$customer->canAuthenticateWithPassword()) {
            PasswordTimingEqualizer::equalize($password, PasswordTimingEqualizer::defaultDigest());

            return null;
        }
        if (!password_verify($password, $customer->passwordHash)) {
            return null;
        }
        $algo = PasswordTimingEqualizer::defaultAlgorithm();
        if (password_needs_rehash($customer->passwordHash, $algo)) {
            $customer->passwordHash = password_hash($password, $algo);
            $this->customerRepository->update($customer);
        }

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

        $customer->passwordHash = password_hash($dto->password, PasswordTimingEqualizer::defaultAlgorithm());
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
    public function confirmEmailOwnership(int $customerId, ?string $keepSessionToken = null): void
    {
        $this->promoteVerifiedGuestStatus($customerId);
        if ($this->customerRepository->markEmailVerified($customerId)) {
            $this->customerRepository->revokeOtherSessions($customerId, $keepSessionToken);
            $this->outboxService?->enqueueImmediateSync('shop_customer', $customerId, 'create');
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
        ?string $currentSessionToken = null,
        string $ipAddress = '127.0.0.1',
        string $userAgent = '',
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

        $passwordChanged = $dto->newPassword !== ''
            && $this->applyNewPasswordRotation($customer, $dto, $ipAddress, $userAgent);

        $this->customerRepository->update($customer);
        $this->outboxService?->enqueueImmediateSync('shop_customer', $customer->id, 'update');
        if ($passwordChanged) {
            $this->customerRepository->revokeOtherSessions($customerId, $currentSessionToken);
        }

        return $customer;
    }

    private function applyNewPasswordRotation(
        ShopCustomer $customer,
        ShopCustomerProfileUpdateDto $dto,
        string $ipAddress,
        string $userAgent,
    ): bool {
        if ($this->lockoutManager?->checkActiveLockout($customer->email, $customer->id) !== null) {
            throw new InvalidArgumentException(
                'Account is temporarily locked due to multiple failed password attempts.'
            );
        }
        if ($dto->currentPassword === '' || !password_verify($dto->currentPassword, $customer->passwordHash)) {
            $this->lockoutManager?->logAndEvaluateFailedPasswordCheck(
                $customer->email, $ipAddress, $userAgent, $customer->id, 4
            );
            throw new InvalidArgumentException('Current password is required to set a new password.');
        }
        $minLen = $this->configService?->passwordMinLength()
            ?? StorefrontOperationalPolicy::MIN_PASSWORD_LENGTH_FLOOR;
        if (strlen($dto->newPassword) < $minLen) {
            throw new InvalidArgumentException(
                sprintf('New password must be at least %d characters long.', $minLen)
            );
        }
        $customer->passwordHash = password_hash($dto->newPassword, PasswordTimingEqualizer::defaultAlgorithm());

        return true;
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
