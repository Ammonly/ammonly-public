<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use App\Core\Translation\Infrastructure\Storage\SafeTranslationFileStorage;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlPasswordResetRepository;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use DateInterval;
use Exception;
use InvalidArgumentException;
use Nyholm\Psr7\ServerRequest;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Dispatches localized Storefront registration welcome emails and anti-enumeration
 * existing-account recovery notices containing a 15-minute password reset link.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\Service
 */
final readonly class CmsCustomerRegistrationMailerService
{
    public const string TEMPLATE_WELCOME = 'CMS_WELCOME_REGISTRATION';
    public const string TEMPLATE_EXISTING_ACCOUNT = 'CMS_REGISTRATION_EXISTING_ACCOUNT';
    public const int RESET_TOKEN_TTL_MINUTES = 15;
    private const string HTTPS_SCHEME = 'https://';

    private string $translationsDir;

    public function __construct(
        private SystemMailSenderServiceInterface $mailSender,
        private SqlPasswordResetRepository $tokenRepository,
        private NtpTimeSyncServiceInterface $timeService,
        private CmsConfigService $configService = new CmsConfigService(),
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
        private ?TranslatorInterface $translator = null,
        ?string $translationsDir = null,
        private ?CmsCustomerEmailVerificationService $emailVerification = null
    ) {
        $this->translationsDir = $translationsDir ?? dirname(__DIR__, 7) . '/resources/translations';
    }

    /**
     * Sends the registration welcome e-mail; for an account whose e-mail ownership is not confirmed yet it carries
     * the confirmation link instead of a plain account link.
     */
    public function sendWelcomeEmail(
        CmsCustomer $customer,
        string $locale = 'pl',
        ?string $requestHost = null
    ): bool {
        $baseUrl = $this->resolveSafeBaseUrl($requestHost);
        if ($baseUrl === '') {
            return false;
        }
        $token = $customer->emailVerified ? null : $this->emailVerification?->issueToken($customer->id);

        return $this->dispatchWelcome($customer, $locale, $baseUrl, $token);
    }

    /**
     * Sends a fresh e-mail ownership confirmation link.
     *
     * @return bool FALSE when nothing is pending, the resend cooldown applies or the dispatch failed.
     */
    public function sendEmailVerification(
        CmsCustomer $customer,
        string $locale = 'pl',
        ?string $requestHost = null
    ): bool {
        $baseUrl = $this->resolveSafeBaseUrl($requestHost);
        if ($baseUrl === '') {
            return false;
        }
        $token = $this->emailVerification?->issueToken($customer->id);

        return $token !== null && $this->dispatchWelcome($customer, $locale, $baseUrl, $token);
    }

    private function dispatchWelcome(
        CmsCustomer $customer,
        string $locale,
        string $baseUrl,
        ?string $verificationToken
    ): bool {
        $normLocale = $this->normalizeLocale($locale);
        $appName = $this->configService->appName();
        $displayName = $this->resolveDisplayName($customer);

        $vars = [
            'app_name'            => $appName,
            'email_subject'       => $this->tr('reg_email_welcome_subject', $normLocale, ['{shop}' => $appName]),
            'email_heading'       => $this->tr('reg_email_welcome_heading', $normLocale, ['{shop}' => $appName]),
            'email_greeting'      => $this->tr('newsletter_email_greeting', $normLocale, ['{name}' => $displayName]),
            'email_intro'         => $this->tr('reg_email_welcome_intro', $normLocale),
            'email_cta_label'     => $this->tr('reg_email_welcome_cta', $normLocale),
            'account_url'         => $baseUrl . '/cms/account',
            'email_security_note' => $this->tr(
                'reg_email_welcome_security_note',
                $normLocale,
                ['{shop}' => $appName]
            ),
        ];
        if ($verificationToken !== null) {
            $ttl = ['{hours}' => (string) CmsCustomerEmailVerificationService::TOKEN_TTL_HOURS];
            $vars['email_subject'] = $this->tr('reg_email_verify_subject', $normLocale, ['{shop}' => $appName]);
            $vars['email_intro'] = $this->tr('reg_email_verify_intro', $normLocale, ['{shop}' => $appName]);
            $vars['email_cta_label'] = $this->tr('reg_email_verify_cta', $normLocale);
            $vars['account_url'] = $baseUrl . '/cms/verify-email?token=' . rawurlencode($verificationToken);
            $vars['email_security_note'] = $this->tr('reg_email_verify_security_note', $normLocale, $ttl);
        }

        return $this->dispatchSafely($customer->email, $displayName, self::TEMPLATE_WELCOME, $vars, $normLocale);
    }

    public function sendExistingAccountRecoveryEmail(
        CmsCustomer $existing,
        string $ipAddress,
        string $userAgent,
        string $locale = 'pl',
        ?string $requestHost = null
    ): bool {
        $baseUrl = ($existing->isActive && $existing->id > 0) ? $this->resolveSafeBaseUrl($requestHost) : '';
        if ($baseUrl === '') {
            return false;
        }
        $normLocale = $this->normalizeLocale($locale);
        $appName = $this->configService->appName();
        $displayName = $this->resolveDisplayName($existing);

        try {
            $rawToken = bin2hex(random_bytes(32));
            $expiresAt = $this->timeService
                ->getAdjustedDateTime()
                ->add(new DateInterval('PT' . self::RESET_TOKEN_TTL_MINUTES . 'M'));

            $this->tokenRepository->insertResetToken(
                userId: $existing->id,
                tokenHash: hash('sha256', $rawToken),
                expiresAt: $expiresAt,
                ipAddress: $ipAddress,
                userAgent: substr(strip_tags($userAgent), 0, 512),
                userType: 'cms_customer',
                actorTierId: CmsTierContext::tier()->tierId()
            );
        } catch (Exception $e) {
            error_log('[CmsCustomerRegistrationMailerService] Token persistence failed: ' . $e->getMessage());
            return false;
        }

        $vars = [
            'app_name'            => $appName,
            'email_subject'       => $this->tr('reg_email_existing_subject', $normLocale, ['{shop}' => $appName]),
            'email_heading'       => $this->tr('reg_email_existing_heading', $normLocale),
            'email_greeting'      => $this->tr('newsletter_email_greeting', $normLocale, ['{name}' => $displayName]),
            'email_intro'         => $this->tr('reg_email_existing_intro', $normLocale, ['{shop}' => $appName]),
            'email_cta_label'     => $this->tr('reg_email_existing_cta', $normLocale),
            'reset_url'           => $baseUrl . '/cms/reset-password?token=' . rawurlencode($rawToken),
            'email_ttl_notice'    => $this->tr(
                'reg_email_existing_ttl_notice',
                $normLocale,
                ['{minutes}' => (string) self::RESET_TOKEN_TTL_MINUTES]
            ),
            'email_ignore_notice' => $this->tr('reg_email_existing_ignore_notice', $normLocale),
        ];

        return $this->dispatchSafely(
            $existing->email,
            $displayName,
            self::TEMPLATE_EXISTING_ACCOUNT,
            $vars,
            $normLocale
        );
    }

    /**
     * Sends a single-use account activation & password setup link to a newly provisioned guest inquirer.
     */
    public function sendGuestInquiryActivationEmail(
        CmsCustomer $guest,
        string $inquiryNumber,
        string $ipAddress = '',
        string $userAgent = '',
        string $locale = 'pl',
        ?string $requestHost = null,
        int $ttlMinutes = 1440
    ): bool {
        $baseUrl = ($guest->isActive && $guest->id > 0) ? $this->resolveSafeBaseUrl($requestHost) : '';
        if ($baseUrl === '') {
            return false;
        }
        $normLocale = $this->normalizeLocale($locale);
        $appName = $this->configService->appName();
        $displayName = $this->resolveDisplayName($guest);

        try {
            $rawToken = bin2hex(random_bytes(32));
            $expiresAt = $this->timeService
                ->getAdjustedDateTime()
                ->add(new DateInterval('PT' . max(15, $ttlMinutes) . 'M'));

            $this->tokenRepository->insertResetToken(
                userId: $guest->id,
                tokenHash: hash('sha256', $rawToken),
                expiresAt: $expiresAt,
                ipAddress: $ipAddress,
                userAgent: substr(strip_tags($userAgent), 0, 512),
                userType: 'cms_customer',
                actorTierId: CmsTierContext::tier()->tierId()
            );
        } catch (Exception $e) {
            error_log('[CmsCustomerRegistrationMailerService] Guest token error: ' . $e->getMessage());
            return false;
        }

        $vars = [
            'app_name'            => $appName,
            'email_subject'       => $this->tr(
                'inquiry_guest_activation_subject',
                $normLocale,
                ['{shop}' => $appName, '{ref}' => $inquiryNumber]
            ),
            'email_heading'       => $this->tr(
                'inquiry_guest_activation_heading',
                $normLocale,
                ['{ref}' => $inquiryNumber]
            ),
            'email_greeting'      => $this->tr('newsletter_email_greeting', $normLocale, ['{name}' => $displayName]),
            'email_intro'         => $this->tr(
                'inquiry_guest_activation_intro',
                $normLocale,
                ['{shop}' => $appName, '{ref}' => $inquiryNumber]
            ),
            'email_cta_label'     => $this->tr('inquiry_guest_activation_cta', $normLocale),
            'reset_url'           => $baseUrl . '/cms/reset-password?token=' . rawurlencode($rawToken),
            'email_ttl_notice'    => $this->tr(
                'inquiry_guest_activation_ttl_notice',
                $normLocale,
                ['{hours}' => (string) max(1, intdiv($ttlMinutes, 60))]
            ),
            'email_ignore_notice' => $this->tr('reg_email_existing_ignore_notice', $normLocale),
        ];

        return $this->dispatchSafely(
            $guest->email,
            $displayName,
            self::TEMPLATE_EXISTING_ACCOUNT,
            $vars,
            $normLocale
        );
    }

    public function resolveSafeBaseUrl(?string $requestHost = null): string
    {
        $rawHost = trim((string) $requestHost);
        $request = $this->buildHostProbeRequest($rawHost);
        $tierUrl = AppUrlResolver::resolveTierUrl(
            CmsTierContext::tier(),
            $request,
            requireAbsolute: true,
            requireExplicitWildcard: true,
            trustedDomainService: $this->trustedDomainService
        );
        if ($tierUrl !== null && $tierUrl !== '') {
            return $this->stripTrailingShopSegment($tierUrl);
        }
        if ($rawHost !== '' && $this->trustedDomainService->isHostTrusted($rawHost, true)) {
            $cleanHost = strtolower(trim(explode(':', $rawHost)[0]));
            return $cleanHost !== '' ? self::HTTPS_SCHEME . $cleanHost : '';
        }

        return $this->resolveConfiguredFallbackBaseUrl();
    }

    private function buildHostProbeRequest(string $rawHost): ?ServerRequest
    {
        if ($rawHost === '' || preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', $rawHost) !== 1) {
            return null;
        }
        try {
            return new ServerRequest('GET', self::HTTPS_SCHEME . $rawHost . '/');
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function stripTrailingShopSegment(string $url): string
    {
        $clean = rtrim($url, '/');
        $lower = strtolower($clean);
        if (str_ends_with($lower, '/shop')) {
            return substr($clean, 0, -5);
        }

        return str_ends_with($lower, '/cms') ? substr($clean, 0, -4) : $clean;
    }

    private function resolveConfiguredFallbackBaseUrl(): string
    {
        foreach ($this->trustedDomainService->getAllowedDomains() as $domain) {
            $clean = strtolower(trim($domain));
            if ($clean !== '' && !str_starts_with($clean, '*.')) {
                return self::HTTPS_SCHEME . $clean;
            }
        }

        return '';
    }

    /** @param array<string, mixed> $variables */
    private function dispatchSafely(
        string $email,
        string $displayName,
        string $templateCode,
        array $variables,
        string $locale
    ): bool {
        try {
            return $this->mailSender->sendTemplateEmail(
                recipientEmail: $email,
                recipientName: $displayName,
                templateCode: $templateCode,
                variables: $variables,
                locale: $locale
            );
        } catch (Exception $e) {
            error_log('[CmsCustomerRegistrationMailerService] Mail dispatch failed: ' . $e->getMessage());
            return false;
        }
    }

    private function resolveDisplayName(CmsCustomer $customer): string
    {
        $first = trim((string) ($customer->firstName ?? ''));

        return $first !== '' ? $first : $customer->email;
    }

    /** @param array<string, string> $replacements */
    private function tr(string $key, string $locale, array $replacements = []): string
    {
        $translated = $this->translator?->translate($key, [], 'cms', $locale) ?? $key;
        if ($translated === $key) {
            $catalog = $this->loadShopCatalog($locale);
            $translated = $catalog[$key] ?? $this->loadShopCatalog('en')[$key] ?? $key;
        }

        return $replacements !== [] ? strtr($translated, $replacements) : $translated;
    }

    /** @return array<string, string> */
    private function loadShopCatalog(string $locale): array
    {
        if (!is_dir($this->translationsDir)) {
            return [];
        }

        return (new SafeTranslationFileStorage())->loadCatalog($this->translationsDir, $locale, 'cms');
    }

    private function normalizeLocale(string $locale): string
    {
        $clean = strtolower(substr(trim($locale), 0, 2));

        return preg_match('/^[a-z]{2}$/', $clean) === 1 ? $clean : $this->configService->defaultLocale();
    }
}
