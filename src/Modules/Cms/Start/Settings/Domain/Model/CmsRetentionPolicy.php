<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable retention policy configuration resolved from Tier 4 (`s_core_settings_records`).
 *
 * @package App\Modules\Cms\Start\Settings\Domain\Model
 */
final readonly class CmsRetentionPolicy
{
    public const int DEFAULT_SESSION_LIFETIME_SECONDS = 7200;
    public const int DEFAULT_GUEST_SESSION_DAYS = 7;
    public const int DEFAULT_CART_DAYS = 30;
    public const int DEFAULT_COOKIE_CONSENT_DAYS = 365;
    public const int DEFAULT_AUTH_LOG_DAYS = 365;
    public const int DEFAULT_AUDIT_LOG_DAYS = 180;
    public const int DEFAULT_SECURITY_LOG_DAYS = 365;
    public const int DEFAULT_CHAT_DAYS = 90;
    public const int DEFAULT_CONTACT_INQUIRY_DAYS = 180;
    public const int DEFAULT_ORDER_YEARS = 6;
    public const int DEFAULT_NEWSLETTER_RETENTION_DAYS = 1095;
    public const int DEFAULT_NEWSLETTER_DOI_TTL_HOURS = 24;
    public const int DEFAULT_NEWSLETTER_UNSUB_TTL_HOURS = 24;
    public const int DEFAULT_NEWSLETTER_UNSUB_LINK_TTL_DAYS = 365;

    public function __construct(
        public int $sessionLifetimeSeconds = self::DEFAULT_SESSION_LIFETIME_SECONDS,
        public int $guestSessionRetentionDays = self::DEFAULT_GUEST_SESSION_DAYS,
        public int $cartRetentionDays = self::DEFAULT_CART_DAYS,
        public int $cookieConsentRetentionDays = self::DEFAULT_COOKIE_CONSENT_DAYS,
        public int $authLogRetentionDays = self::DEFAULT_AUTH_LOG_DAYS,
        public int $auditRetentionDays = self::DEFAULT_AUDIT_LOG_DAYS,
        public int $securityLogRetentionDays = self::DEFAULT_SECURITY_LOG_DAYS,
        public int $chatRetentionDays = self::DEFAULT_CHAT_DAYS,
        public int $contactInquiryRetentionDays = self::DEFAULT_CONTACT_INQUIRY_DAYS,
        public int $orderRetentionYears = self::DEFAULT_ORDER_YEARS,
        public int $newsletterRetentionDays = self::DEFAULT_NEWSLETTER_RETENTION_DAYS,
        public int $newsletterDoiTtlHours = self::DEFAULT_NEWSLETTER_DOI_TTL_HOURS,
        public int $newsletterUnsubTtlHours = self::DEFAULT_NEWSLETTER_UNSUB_TTL_HOURS,
        public int $newsletterUnsubLinkTtlDays = self::DEFAULT_NEWSLETTER_UNSUB_LINK_TTL_DAYS,
    ) {
    }

    /**
     * Hydrates validated positive retention periods from raw `s_core_settings_records` map.
     *
     * @param array<string, string> $settings
     */
    public static function fromSettings(array $settings): self
    {
        return new self(
            sessionLifetimeSeconds: self::parseInt($settings, 'session_lifetime_seconds', 7200, 60, 604800),
            guestSessionRetentionDays: self::parseInt($settings, 'cms.guest_session_retention_days', 7, 1, 365),
            cartRetentionDays: self::parseInt($settings, 'cms.cart_retention_days', 30, 1, 365),
            cookieConsentRetentionDays: self::parseInt($settings, 'cms.cookie_consent_retention_days', 365, 1, 1095),
            authLogRetentionDays: self::parseInt($settings, 'auth_log_retention_days', 365, 1, 3650),
            auditRetentionDays: self::parseInt($settings, 'audit_retention_days', 180, 1, 3650),
            securityLogRetentionDays: self::parseInt($settings, 'security_log_retention_days', 365, 1, 3650),
            chatRetentionDays: self::parseInt($settings, 'cms.chat_retention_days', 90, 1, 3650),
            contactInquiryRetentionDays: self::parseInt($settings, 'cms.contact_inquiry_retention_days', 180, 1, 3650),
            orderRetentionYears: self::parseInt($settings, 'cms.order_retention_years', 6, 1, 20),
            newsletterRetentionDays: self::parseInt($settings, 'cms.newsletter_retention_days', 1095, 30, 3650),
            newsletterDoiTtlHours: self::parseInt($settings, 'cms.newsletter_doi_ttl_hours', 24, 1, 168),
            newsletterUnsubTtlHours: self::parseInt($settings, 'cms.newsletter_unsub_token_ttl_hours', 24, 1, 168),
            newsletterUnsubLinkTtlDays: self::parseInt(
                $settings,
                isset($settings['newsletter.unsubscribe_link_ttl_days'])
                    ? 'newsletter.unsubscribe_link_ttl_days'
                    : 'cms.newsletter_unsubscribe_link_ttl_days',
                self::DEFAULT_NEWSLETTER_UNSUB_LINK_TTL_DAYS,
                1,
                3650
            ),
        );
    }

    /**
     * Exports normalized retention metrics for Twig views and privacy disclosures.
     *
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'session_lifetime_seconds'        => $this->sessionLifetimeSeconds,
            'session_lifetime_hours'          => max(1, (int) round($this->sessionLifetimeSeconds / 3600)),
            'guest_session_retention_days'    => $this->guestSessionRetentionDays,
            'cart_retention_days'             => $this->cartRetentionDays,
            'cookie_consent_retention_days'   => $this->cookieConsentRetentionDays,
            'auth_log_retention_days'         => $this->authLogRetentionDays,
            'audit_retention_days'            => $this->auditRetentionDays,
            'security_log_retention_days'     => $this->securityLogRetentionDays,
            'chat_retention_days'             => $this->chatRetentionDays,
            'contact_inquiry_retention_days'  => $this->contactInquiryRetentionDays,
            'order_retention_years'           => $this->orderRetentionYears,
            'newsletter_retention_days'       => $this->newsletterRetentionDays,
            'newsletter_doi_ttl_hours'        => $this->newsletterDoiTtlHours,
            'newsletter_unsub_token_ttl_hours' => $this->newsletterUnsubTtlHours,
            'newsletter_unsub_link_ttl_days'  => $this->newsletterUnsubLinkTtlDays,
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    private static function parseInt(array $settings, string $key, int $default, int $min, int $max): int
    {
        if (!isset($settings[$key]) || !is_numeric(trim($settings[$key]))) {
            return $default;
        }

        $value = (int) trim($settings[$key]);
        if ($value < $min || $value > $max) {
            return $default;
        }

        return $value;
    }
}
