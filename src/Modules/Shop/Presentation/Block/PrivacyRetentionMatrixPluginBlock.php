<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Dynamic Privacy Data Retention Matrix Plugin Block (`{{ plugin:privacy_retention_matrix }}`).
 *
 * Renders configured GDPR retention windows and Guest vs Customer control guarantees
 * directly from `StorefrontConfigService::retentionPolicy()`.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class PrivacyRetentionMatrixPluginBlock implements BlockInterface
{
    public function __construct(
        private ?StorefrontConfigService $configService = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $cfg = $this->configService ?? new StorefrontConfigService();
        $lang = strtolower(trim((string) ($options['language_code'] ?? $cfg->defaultLocale())));
        $ret = $cfg->retentionPolicy()->toArray();

        $daysUnit = $this->t('privacy_days_unit', 'days', $lang);
        $hoursUnit = $this->t('privacy_hours_unit', 'h', $lang);
        $yearsUnit = $this->t('privacy_years_unit', 'years', $lang);

        $rows = [
            [
                'privacy_matrix_row_guest_session',
                'Unauthenticated Guest Session & Telemetry',
                'privacy_matrix_scope_guest_session',
                'Guest / IP (Art. 6(1)(f) GDPR)',
                $ret['guest_session_retention_days'] . ' ' . $daysUnit,
                'privacy_matrix_ctrl_readonly_session',
                'Read-only security telemetry; cannot be deleted before expiry',
            ],
            [
                'privacy_matrix_row_auth_session',
                'Authenticated Customer Session',
                'privacy_matrix_scope_auth_session',
                'Customer (Art. 6(1)(b)/(f) GDPR)',
                $ret['session_lifetime_hours'] . ' ' . $hoursUnit,
                'privacy_matrix_ctrl_readonly_auth',
                'Read-only active session; ends automatically or on logout',
            ],
            [
                'privacy_matrix_row_cart',
                'Shopping Cart Contents & Token',
                'privacy_matrix_scope_cart',
                'Guest / Customer (Art. 6(1)(b) GDPR)',
                $ret['cart_retention_days'] . ' ' . $daysUnit,
                'privacy_matrix_ctrl_clearable',
                'View & clearable in Privacy Center / Modal',
            ],
            [
                'privacy_matrix_row_consent',
                'Cookie Consent & UI Preferences',
                'privacy_matrix_scope_consent',
                'Guest / Customer (Art. 6(1)(a)/(c) GDPR & ePrivacy)',
                $ret['cookie_consent_retention_days'] . ' ' . $daysUnit,
                'privacy_matrix_ctrl_clearable_consent',
                'Editable / resettable at any time',
            ],
            [
                'privacy_matrix_row_newsletter',
                'Newsletter Subscriptions & Category Preferences',
                'privacy_matrix_scope_newsletter',
                'Guest / Customer (Art. 6(1)(a) GDPR & PKE)',
                $ret['newsletter_retention_days'] . ' ' . $daysUnit
                . ' (DOI: ' . $ret['newsletter_doi_ttl_hours'] . ' ' . $hoursUnit . ')',
                'privacy_matrix_ctrl_newsletter',
                'Per-category toggle in Account Privacy, email link, footer or Gmail One-Click',
            ],
            [
                'privacy_matrix_row_auth_logs',
                'Customer Authentication & Login Logs',
                'privacy_matrix_scope_auth_logs',
                'Customer (Art. 6(1)(f) GDPR)',
                $ret['auth_log_retention_days'] . ' ' . $daysUnit,
                'privacy_matrix_ctrl_readonly_security',
                'Protected security telemetry (cannot be deleted by user)',
            ],
            [
                'privacy_matrix_row_audit_logs',
                'System Audit & Security Incident Logs',
                'privacy_matrix_scope_audit_logs',
                'Guest / Customer / IP (Art. 6(1)(f) GDPR)',
                $ret['security_log_retention_days'] . ' ' . $daysUnit
                . ' (' . $ret['audit_retention_days'] . ' ' . $daysUnit . ')',
                'privacy_matrix_ctrl_readonly_security',
                'Protected security telemetry (cannot be deleted by user)',
            ],
            [
                'privacy_matrix_row_ai_chat',
                'AI Product Chat (Session & localStorage tokens)',
                'privacy_matrix_scope_ai_chat',
                'Guest / Customer (Art. 6(1)(b)/(f) GDPR)',
                $ret['chat_retention_days'] . ' ' . $daysUnit,
                'privacy_matrix_ctrl_local_clear',
                'View & remove individual keys in Privacy Center',
            ],
            [
                'privacy_matrix_row_contact',
                'Contact Form Inquiries',
                'privacy_matrix_scope_contact',
                'Guest / Customer (Art. 6(1)(b)/(f) GDPR)',
                $ret['contact_inquiry_retention_days'] . ' ' . $daysUnit,
                'privacy_matrix_ctrl_contact',
                'Right of access, rectification & erasure request',
            ],
            [
                'privacy_matrix_row_orders',
                'Orders, B2B/B2C VAT Invoices & Financial Records',
                'privacy_matrix_scope_orders',
                'Customer (Art. 6(1)(c) Tax & Accounting Law)',
                $ret['order_retention_years'] . ' ' . $yearsUnit,
                'privacy_matrix_ctrl_statutory',
                'Mandatory statutory archival (Art. 6(1)(c) GDPR)',
            ],
        ];

        $tbody = '';
        foreach ($rows as [$catKey, $catDef, $scopeKey, $scopeDef, $retention, $ctrlKey, $ctrlDef]) {
            $tbody .= '<tr>'
                . $this->td('fw-semibold shop-text-heading', $this->t($catKey, $catDef, $lang))
                . $this->td('shop-text-muted small', $this->t($scopeKey, $scopeDef, $lang))
                . $this->td('fw-bold text-nowrap shop-text-heading', $retention)
                . $this->td('small shop-text-body', $this->t($ctrlKey, $ctrlDef, $lang))
                . '</tr>';
        }

        $title = $this->esc($this->t(
            'privacy_matrix_title',
            'Current Personal Data Retention Schedule (Live Settings)',
            $lang
        ));
        $hCategory = $this->esc($this->t('privacy_matrix_col_category', 'Data / Processing Category', $lang));
        $hScope = $this->esc($this->t('privacy_matrix_col_scope', 'Actor & Legal Basis', $lang));
        $hRetention = $this->esc($this->t('privacy_matrix_col_retention', 'Configured Retention', $lang));
        $hControl = $this->esc($this->t('privacy_matrix_col_control', 'User Control', $lang));

        return '<section class="shop-privacy-matrix shop-surface-card p-4 rounded-4 my-4">'
            . '<h3 class="h6 fw-bold shop-text-heading mb-3">'
            . '<i class="bi bi-clock-history text-info me-2" aria-hidden="true"></i>' . $title . '</h3>'
            . '<div class="table-responsive"><table class="table table-sm align-middle mb-0">'
            . '<thead><tr>'
            . '<th>' . $hCategory . '</th><th>' . $hScope . '</th>'
            . '<th>' . $hRetention . '</th><th>' . $hControl . '</th>'
            . '</tr></thead><tbody>' . $tbody . '</tbody></table></div></section>';
    }

    private function t(string $key, string $fallback, string $locale): string
    {
        if ($this->translator !== null) {
            $translated = $this->translator->translate($key, [], 'shop', $locale);
            if ($translated !== $key && $translated !== '') {
                return $translated;
            }
        }
        return $fallback;
    }

    private function td(string $class, string $text): string
    {
        return '<td class="' . $class . '">' . $this->esc($text) . '</td>';
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
