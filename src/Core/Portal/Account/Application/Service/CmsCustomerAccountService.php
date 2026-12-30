<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Portal\Account\Application\DTO\CmsCustomerProfileUpdateDto;
use App\Core\Portal\Account\Application\DTO\CmsCustomerRegisterDto;
use App\Core\Portal\Account\Domain\Model\CmsCustomer;
use App\Core\Portal\Account\Domain\Repository\CmsCustomerRepositoryInterface;
use App\Core\Portal\Account\Infrastructure\Repository\SqlTierCustomerRepository;
use App\Core\Content\Settings\Domain\Model\CmsOperationalPolicy;
use DateTimeImmutable;
use InvalidArgumentException;
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Core\Commerce\Checkout\Application\Service\CmsInputSanitizer;

/**
 * Domain application service orchestrating customer accounts, authentication, and order access.
 *
 * @package App\Core\Portal\Account\Application\Service
 */
final readonly class CmsCustomerAccountService
{
    public function __construct(
        private CmsCustomerRepositoryInterface $customerRepository,
        private ?CmsConfigService $configService = null,
        private ?CmsSyncOutboxService $outboxService = null,
        private ?AccountLockoutManager $lockoutManager = null,
    ) {
    }

    /**
     * Registers a new customer account.
     *
     * @throws InvalidArgumentException When email is already registered.
     */
    public function register(CmsCustomerRegisterDto $dto): CmsCustomer
    {
        $minLen = $this->configService?->passwordMinLength() ?? CmsOperationalPolicy::MIN_PASSWORD_LENGTH_FLOOR;
        if (strlen($dto->password) < $minLen) {
            throw new InvalidArgumentException(sprintf('Password must be at least %d characters long.', $minLen));
        }

        $existing = $this->customerRepository->findByEmail($dto->email);
        if ($existing !== null) {
            throw new InvalidArgumentException('Account with this email already exists.');
        }

        $accountType = ($dto->vatId !== '' || $dto->companyName !== '') ? 'b2b' : 'b2c';
        $customer = new CmsCustomer(
            id: 0,
            username: $dto->email,
            email: strtolower($dto->email),
            passwordHash: PasswordTimingEqualizer::hash($dto->password),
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
    public function authenticate(string $email, string $password): ?CmsCustomer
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
    public function authenticatePasswordOnly(string $email, string $password): ?CmsCustomer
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
            $customer->passwordHash = PasswordTimingEqualizer::hash($password);
            $this->customerRepository->update($customer);
        }

        return $customer;
    }

    /**
     * Soft-claims a verified `unverified_guest` record into a full active storefront account,
     * preserving its primary `s_mod_users_records.id` and all linked inquiries/carts.
     */
    public function activateGuestClaim(int $customerId, CmsCustomerRegisterDto $dto): CmsCustomer
    {
        $customer = $this->customerRepository->findById($customerId);
        if ($customer === null) {
            throw new InvalidArgumentException('Customer not found.');
        }
        if (!$customer->isUnverifiedGuest()) {
            throw new InvalidArgumentException('Customer account is already active.');
        }
        $minLen = $this->configService?->passwordMinLength() ?? CmsOperationalPolicy::MIN_PASSWORD_LENGTH_FLOOR;
        if (strlen($dto->password) < $minLen) {
            throw new InvalidArgumentException(sprintf('Password must be at least %d characters long.', $minLen));
        }

        $customer->passwordHash = PasswordTimingEqualizer::hash($dto->password);
        $customer->status = CmsCustomer::STATUS_ACTIVE;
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
        $this->outboxService?->enqueueImmediateSync('cms_customer', $customer->id, 'update');

        return $customer;
    }

    public function promoteVerifiedGuestStatus(int $customerId): void
    {
        $customer = $this->customerRepository->findById($customerId);
        if ($customer !== null && $customer->isUnverifiedGuest()) {
            $customer->status = CmsCustomer::STATUS_ACTIVE;
            $this->customerRepository->update($customer);
            $this->outboxService?->enqueueImmediateSync('cms_customer', $customer->id, 'update');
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
            $this->outboxService?->enqueueImmediateSync('cms_customer', $customerId, 'create');
        }
    }

    public function getCustomer(int $id): ?CmsCustomer
    {
        return $this->customerRepository->findById($id);
    }

    public function findCustomerByEmail(string $email): ?CmsCustomer
    {
        $normalized = strtolower(trim($email));

        return $normalized !== '' ? $this->customerRepository->findByEmail($normalized) : null;
    }

    public function getProfile(int $id): ?CmsCustomer
    {
        return $this->getCustomer($id);
    }

    /**
     * Updates customer profile fields and handles credential rotation.
     */
    public function updateProfile(
        int $customerId,
        CmsCustomerProfileUpdateDto $dto,
        ?string $currentSessionToken = null,
        string $ipAddress = '127.0.0.1',
        string $userAgent = '',
    ): CmsCustomer {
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
            $cleanVat = CmsInputSanitizer::validateAndFormatVatId(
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
        $this->outboxService?->enqueueImmediateSync('cms_customer', $customer->id, 'update');
        if ($passwordChanged) {
            $this->customerRepository->revokeOtherSessions($customerId, $currentSessionToken);
        }

        return $customer;
    }

    private function applyNewPasswordRotation(
        CmsCustomer $customer,
        CmsCustomerProfileUpdateDto $dto,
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
            ?? CmsOperationalPolicy::MIN_PASSWORD_LENGTH_FLOOR;
        if (strlen($dto->newPassword) < $minLen) {
            throw new InvalidArgumentException(
                sprintf('New password must be at least %d characters long.', $minLen)
            );
        }
        $customer->passwordHash = PasswordTimingEqualizer::hash($dto->newPassword);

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

    /** @return array<string, mixed>|null */
    public function getDefaultCustomerAddress(int $customerId): ?array
    {
        return $this->customerRepository instanceof SqlTierCustomerRepository
            ? $this->customerRepository->getDefaultCustomerAddress($customerId)
            : null;
    }
}
