<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mail\UnconfirmedRecipientMailGuard;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\CmsCustomerRepositoryInterface;

/**
 * Provisions or resolves storefront customer identities during unauthenticated guest inquiries.
 *
 * Security invariants:
 * - Newly created guest records use `status = 'unverified_guest'` with a high-entropy random password hash.
 * - Never auto-logs in the browser session or exposes whether an email was already registered.
 * - Never attaches unverified anonymous inquiries to an already verified (`active`) customer ID.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\Service
 */
final readonly class CmsGuestCustomerProvisioner
{
    public const int GUEST_ACTIVATION_TTL_MINUTES = 1440;
    public const string MODE_NONE = 'none';
    public const string MODE_OPT_IN_EMAIL = 'opt_in_email';

    public function __construct(
        private CmsCustomerRepositoryInterface $customerRepository,
        private ?CmsCustomerRegistrationMailerService $registrationMailer = null,
        private ?string $guestAccountMode = null
    ) {
    }

    /**
     * Resolves canonical sender identity and provisions an `unverified_guest` customer when absent.
     *
     * @return array{
     *     customer_id: ?int,
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     full_name: string,
     *     phone: ?string,
     *     should_send_activation: bool,
     *     guest_customer: ?CmsCustomer
     * }
     */
    public function resolveOrProvisionForInquiry(
        string $email,
        string $firstName,
        string $lastName,
        string $phone = '',
        ?int $authenticatedCustomerId = null,
        string $locale = 'pl'
    ): array {
        $cleanEmail = strtolower(trim($email));
        $cleanFirst = trim($firstName);
        $cleanLast = trim($lastName);
        $cleanPhone = trim($phone) !== '' ? trim($phone) : null;

        if ($authenticatedCustomerId !== null && $authenticatedCustomerId > 0) {
            return $this->resolveAuthenticatedIdentity(
                $authenticatedCustomerId,
                $cleanEmail,
                $cleanFirst,
                $cleanLast,
                $cleanPhone
            );
        }

        if ($this->resolveEffectiveGuestMode() !== self::MODE_OPT_IN_EMAIL) {
            return [
                'customer_id'            => null,
                'email'                  => $cleanEmail,
                'first_name'             => $cleanFirst,
                'last_name'              => $cleanLast,
                'full_name'              => $this->composeFullName($cleanFirst, $cleanLast, $cleanEmail),
                'phone'                  => $cleanPhone,
                'should_send_activation' => false,
                'guest_customer'         => null,
            ];
        }

        $existing = $cleanEmail !== '' ? $this->customerRepository->findByEmail($cleanEmail) : null;

        return $existing !== null
            ? $this->resolveExistingGuestOrRegistered($existing, $cleanEmail, $cleanFirst, $cleanLast, $cleanPhone)
            : $this->buildProvisionedUnverifiedGuestResult($cleanEmail, $cleanFirst, $cleanLast, $cleanPhone, $locale);
    }

    /**
     * @return array{
     *     customer_id: int,
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     full_name: string,
     *     phone: ?string,
     *     should_send_activation: true,
     *     guest_customer: CmsCustomer
     * }
     */
    private function buildProvisionedUnverifiedGuestResult(
        string $cleanEmail,
        string $cleanFirst,
        string $cleanLast,
        ?string $cleanPhone,
        string $locale
    ): array {
        $created = $this->createUnverifiedGuest($cleanEmail, $cleanFirst, $cleanLast, $cleanPhone, $locale);

        return [
            'customer_id'            => $created->id,
            'email'                  => $created->email,
            'first_name'             => $cleanFirst,
            'last_name'              => $cleanLast,
            'full_name'              => $this->composeFullName($cleanFirst, $cleanLast, $created->email),
            'phone'                  => $cleanPhone,
            'should_send_activation' => true,
            'guest_customer'         => $created,
        ];
    }

    /**
     * Dispatches account activation / set-password instructions once the inquiry reference number is persisted.
     */
    public function notifyGuestActivationIfNeeded(
        ?CmsCustomer $guestCustomer,
        bool $shouldSendActivation,
        string $inquiryNumber,
        string $ipAddress = '',
        string $userAgent = '',
        string $locale = 'pl',
        ?string $requestHost = null
    ): bool {
        if (!$shouldSendActivation || $guestCustomer === null || $this->registrationMailer === null) {
            return false;
        }
        if (!UnconfirmedRecipientMailGuard::tryAcquire($guestCustomer->email, 'shop_guest_inquiry_activation')) {
            return false;
        }

        return $this->registrationMailer->sendGuestInquiryActivationEmail(
            guest: $guestCustomer,
            inquiryNumber: $inquiryNumber,
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            locale: $locale,
            requestHost: $requestHost,
            ttlMinutes: self::GUEST_ACTIVATION_TTL_MINUTES
        );
    }

    /**
     * @return array{
     *     customer_id: ?int,
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     full_name: string,
     *     phone: ?string,
     *     should_send_activation: bool,
     *     guest_customer: ?CmsCustomer
     * }
     */
    private function resolveAuthenticatedIdentity(
        int $customerId,
        string $fallbackEmail,
        string $fallbackFirst,
        string $fallbackLast,
        ?string $fallbackPhone
    ): array {
        $customer = $this->customerRepository->findById($customerId);
        if ($customer === null) {
            return [
                'customer_id'            => $customerId,
                'email'                  => $fallbackEmail,
                'first_name'             => $fallbackFirst,
                'last_name'              => $fallbackLast,
                'full_name'              => $this->composeFullName($fallbackFirst, $fallbackLast, $fallbackEmail),
                'phone'                  => $fallbackPhone,
                'should_send_activation' => false,
                'guest_customer'         => null,
            ];
        }

        $first = trim((string) ($customer->firstName ?? '')) ?: $fallbackFirst;
        $last = trim((string) ($customer->lastName ?? '')) ?: $fallbackLast;
        $phone = trim((string) ($customer->phone ?? '')) ?: $fallbackPhone;

        return [
            'customer_id'            => $customer->id,
            'email'                  => $customer->email,
            'first_name'             => $first,
            'last_name'              => $last,
            'full_name'              => $this->composeFullName($first, $last, $customer->email),
            'phone'                  => $phone,
            'should_send_activation' => false,
            'guest_customer'         => null,
        ];
    }

    /**
     * @return array{
     *     customer_id: ?int,
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     full_name: string,
     *     phone: ?string,
     *     should_send_activation: bool,
     *     guest_customer: ?CmsCustomer
     * }
     */
    private function resolveExistingGuestOrRegistered(
        CmsCustomer $existing,
        string $email,
        string $first,
        string $last,
        ?string $phone
    ): array {
        if ($existing->isUnverifiedGuest()) {
            $updated = false;
            if (($existing->firstName === null || trim($existing->firstName) === '') && $first !== '') {
                $existing->firstName = $first;
                $updated = true;
            }
            if (($existing->lastName === null || trim($existing->lastName) === '') && $last !== '') {
                $existing->lastName = $last;
                $updated = true;
            }
            if (($existing->phone === null || trim($existing->phone) === '') && $phone !== null) {
                $existing->phone = $phone;
                $updated = true;
            }
            if ($updated) {
                $this->customerRepository->update($existing);
            }

            return [
                'customer_id'            => $existing->id,
                'email'                  => $existing->email,
                'first_name'             => $first,
                'last_name'              => $last,
                'full_name'              => $this->composeFullName($first, $last, $existing->email),
                'phone'                  => $phone,
                'should_send_activation' => true,
                'guest_customer'         => $existing,
            ];
        }

        // Security invariant: never attach an unauthenticated form submission to a verified active account
        // and never expose in HTTP responses that this email already belongs to a registered customer.
        return [
            'customer_id'            => null,
            'email'                  => $email,
            'first_name'             => $first,
            'last_name'              => $last,
            'full_name'              => $this->composeFullName($first, $last, $email),
            'phone'                  => $phone,
            'should_send_activation' => false,
            'guest_customer'         => null,
        ];
    }

    private function createUnverifiedGuest(
        string $email,
        string $firstName,
        string $lastName,
        ?string $phone,
        string $locale
    ): CmsCustomer {
        $normLocale = match (strtolower(substr(trim($locale), 0, 2))) {
            'pl'    => 'pl-PL',
            default => 'en-US',
        };
        $randomPasswordHash = PasswordTimingEqualizer::hashRandomUnusable();

        $guest = new CmsCustomer(
            id: 0,
            username: $email,
            email: $email,
            passwordHash: $randomPasswordHash,
            firstName: $firstName !== '' ? $firstName : null,
            lastName: $lastName !== '' ? $lastName : null,
            phone: $phone,
            accountType: 'b2c',
            isActive: true,
            locale: $normLocale,
            termsAcceptedAt: null,
            authMode: 'local_and_sso',
            status: CmsCustomer::STATUS_UNVERIFIED_GUEST
        );

        return $this->customerRepository->create($guest);
    }

    private function resolveEffectiveGuestMode(): string
    {
        $raw = strtolower(trim(
            $this->guestAccountMode
            ?? RuntimeSettingResolver::getString('cms.inquiry_guest_account_mode', default: self::MODE_NONE)
        ));

        return $raw === self::MODE_OPT_IN_EMAIL ? self::MODE_OPT_IN_EMAIL : self::MODE_NONE;
    }

    private function composeFullName(string $first, string $last, string $fallbackEmail): string
    {
        $combined = trim($first . ' ' . $last);

        return $combined !== '' ? $combined : $fallbackEmail;
    }
}
