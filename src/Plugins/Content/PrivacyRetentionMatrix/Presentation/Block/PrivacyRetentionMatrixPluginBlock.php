<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\PrivacyRetentionMatrix\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Dynamic Privacy Data Retention Matrix Page Plugin (`{{ plugin:privacy_retention_matrix }}`).
 *
 * Renders configured GDPR retention windows and Guest vs Customer control guarantees
 * directly from `CmsConfigService::retentionPolicy()`.
 */
final readonly class PrivacyRetentionMatrixPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default'];

    public function __construct(
        private ?CmsConfigService $configService = null,
        ?TranslatorInterface $translator = null,
        ?TwigEnvironment $twig = null,
    ) {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $cfg = $this->configService ?? new CmsConfigService();
        $lang = strtolower(trim((string) ($options['language_code'] ?? $cfg->defaultLocale())));
        $ret = $cfg->retentionPolicy()->toArray();

        $daysUnit = $this->t('privacy_days_unit', 'days', $lang);
        $hoursUnit = $this->t('privacy_hours_unit', 'h', $lang);
        $yearsUnit = $this->t('privacy_years_unit', 'years', $lang);

        $definitions = [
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

        $rows = [];
        foreach ($definitions as [$catKey, $catDef, $scopeKey, $scopeDef, $retention, $ctrlKey, $ctrlDef]) {
            $rows[] = [
                'category'  => $this->t($catKey, $catDef, $lang),
                'scope'     => $this->t($scopeKey, $scopeDef, $lang),
                'retention' => $retention,
                'control'   => $this->t($ctrlKey, $ctrlDef, $lang),
            ];
        }

        return $this->renderPluginTemplate(
            'privacy_retention_matrix',
            [
                'variant'     => 'default',
                'title'       => $this->t(
                    'privacy_matrix_title',
                    'Current Personal Data Retention Schedule (Live Settings)',
                    $lang,
                ),
                'h_category'  => $this->t('privacy_matrix_col_category', 'Data / Processing Category', $lang),
                'h_scope'     => $this->t('privacy_matrix_col_scope', 'Actor & Legal Basis', $lang),
                'h_retention' => $this->t('privacy_matrix_col_retention', 'Configured Retention', $lang),
                'h_control'   => $this->t('privacy_matrix_col_control', 'User Control', $lang),
                'rows'        => $rows,
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    private function t(string $key, string $fallback, string $locale): string
    {
        if ($this->translator !== null) {
            $translated = $this->translator->translate($key, [], 'cms', $locale);
            if ($translated !== $key && $translated !== '') {
                return $translated;
            }
        }

        return $fallback;
    }
}
