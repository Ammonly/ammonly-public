<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Captcha\PowChallengeService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;
use App\Modules\Cms\Start\Settings\Presentation\Block\SafeCmsUrlFilter;
use App\Modules\Cms\Start\Settings\Presentation\Block\CmsBlockSupport;

/**
 * Storefront Modal B2B Lead & Partner Inquiry Plugin Block (`{{ plugin:b2b_lead_modal }}` & `LayoutWidgets`).
 *
 * Renders an accessible Tabler/Bootstrap modal dialog triggered by any CTA pointing to `#lead-modal`
 * or `#lead-modal:<form_key>` (or `[data-lead-modal]`), submitting HTMX requests to `Shop`'s unified
 * `cms_forms` intake engine while `Panel` `#65 Workflows` orchestrates CRM synchronization.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class B2bLeadModalPluginBlock implements BlockInterface
{
    private const string COL_FULL_LABEL_OPEN = '<div class="col-12"><label class="form-label small fw-semibold" for="';
    public function __construct(
        private ?TwigEnvironment $twig = null,
        private ?CmsConfigService $configService = null,
        private ?PowChallengeService $powChallengeService = null,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $locale = CmsBlockSupport::locale($options);
        $base = CmsBlockSupport::shopBase($options);
        $formKey = self::normalizeFormKey((string) ($options['form_key'] ?? 'partner_application'));
        $leadType = strtolower(trim((string) ($options['lead_type'] ?? 'partner'))) === 'company'
            ? 'company'
            : 'partner';
        $campaign = trim((string) ($options['campaign_public_name'] ?? ''));
        $showMessage = !array_key_exists('show_message', $options) || self::toBool($options['show_message']);
        $showNewsletter = self::toBool($options['show_newsletter'] ?? false) && $campaign !== '';
        $showTrigger = self::toBool($options['show_trigger'] ?? false);
        $modalId = 'shop-lead-modal-' . $formKey;
        $containerId = 'shop-lead-form-box-' . $formKey;

        $context = [
            'modal_id'             => $modalId,
            'container_id'         => $containerId,
            'form_key'             => $formKey,
            'lead_type'            => $leadType,
            'campaign_public_name' => $campaign,
            'show_message'         => $showMessage,
            'show_newsletter'      => $showNewsletter,
            'show_trigger'         => $showTrigger,
            'title'                => $this->resolveText($options, 'title', 'b2b_lead_modal_title',
                'B2B & Partner Inquiry', $locale),
            'subtitle'             => $this->resolveText($options, 'subtitle', 'b2b_lead_modal_subtitle',
                'Leave your company contact details and our team will get back to you shortly.', $locale),
            'button_label'         => $this->resolveText($options, 'button_label', 'b2b_lead_submit_btn',
                'Send Inquiry', $locale),
            'trigger_label'        => $this->resolveText($options, 'trigger_label', 'b2b_lead_trigger_btn',
                'Become a Partner', $locale),
            'shop_base'            => $base,
            'current_locale'       => $locale,
            'source_url'           => trim((string) ($options['current_path'] ?? $options['source_url'] ?? '')),
            'privacy_href'         => $this->configService?->privacyUrl($locale) ?? ($base . '/privacy-policy'),
            'pow_challenge'        => $this->powChallengeService?->createChallenge(),
        ];

        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/_b2b_lead_modal.twig', $context);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallbackModal($context, $options);
    }

    private static function normalizeFormKey(string $raw): string
    {
        $clean = preg_replace('/[^a-z0-9_-]/', '_', strtolower(trim($raw))) ?? '';
        $trimmed = trim($clean, '_-');

        return $trimmed !== '' ? substr($trimmed, 0, 64) : 'partner_application';
    }

    private static function toBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true);
    }

    /** @param array<string, mixed> $options */
    private function resolveText(
        array $options,
        string $optionKey,
        string $transKey,
        string $fallback,
        string $locale,
    ): string {
        $raw = trim((string) ($options[$optionKey] ?? ''));

        return $raw !== '' ? $raw : CmsBlockSupport::t($this->translator, $transKey, $fallback, [], $locale);
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $options
     */
    private function renderFallbackModal(array $ctx, array $options): string
    {
        $e = CmsBlockSupport::esc(...);
        $base = (string) $ctx['shop_base'];
        $locale = (string) $ctx['current_locale'];
        $formKey = (string) $ctx['form_key'];
        $modalId = $e((string) $ctx['modal_id']);
        $cid = $e((string) $ctx['container_id']);
        $actionUrl = $e(SafeCmsUrlFilter::sanitize(
            (string) ($options['action_url'] ?? ($base . '/lead-inquiry/submit')),
            $base . '/lead-inquiry/submit'
        ));
        $csrfToken = trim((string) ($options['csrf_token'] ?? ''));
        $csrfField = $csrfToken !== '' ? '<input type="hidden" name="_csrf" value="' . $e($csrfToken) . '">' : '';

        $companyLbl = $e(CmsBlockSupport::t($this->translator, 'b2b_lead_company_label', 'Company Name', [], $locale));
        $nameLbl = $e(CmsBlockSupport::t($this->translator, 'b2b_lead_full_name_label', 'Full Name', [], $locale));
        $phoneLbl = $e(CmsBlockSupport::t($this->translator, 'b2b_lead_phone_label', 'Phone', [], $locale));
        $emailLbl = $e(CmsBlockSupport::t($this->translator, 'b2b_lead_email_label', 'Email', [], $locale));
        $msgLbl = $e(CmsBlockSupport::t($this->translator, 'b2b_lead_message_label', 'Short Notes', [], $locale));
        $privLbl = $e(CmsBlockSupport::t(
            $this->translator,
            'b2b_lead_privacy_consent',
            'I acknowledge the Privacy Policy and consent to contact regarding this inquiry.',
            [],
            $locale
        ));
        $nwlLbl = $e(CmsBlockSupport::t(
            $this->translator,
            'b2b_lead_newsletter_consent',
            'Also send me product briefings and partner updates (optional).',
            [],
            $locale
        ));

        $triggerHtml = !empty($ctx['show_trigger'])
            ? '<a href="#lead-modal:' . $e($formKey) . '" data-lead-modal="' . $e($formKey)
                . '" class="shop-btn shop-btn--primary">' . $e((string) $ctx['trigger_label']) . '</a>'
            : '';
        $msgHtml = !empty($ctx['show_message'])
            ? self::COL_FULL_LABEL_OPEN . $cid . '-msg">'
                . $msgLbl . '</label><textarea id="' . $cid . '-msg" name="message" rows="3" maxlength="4000" '
                . 'class="form-control shop-input"></textarea></div>'
            : '';
        $nwlHtml = !empty($ctx['show_newsletter'])
            ? '<div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" '
                . 'id="' . $cid . '-nwl" name="newsletter_opt_in" value="1">'
                . '<label class="form-check-label extra-small shop-text-muted" for="' . $cid . '-nwl">'
                . $nwlLbl . '</label></div></div>'
            : '';

        return $triggerHtml
            . '<div class="modal fade" id="' . $modalId . '" data-shop-lead-modal="' . $e($formKey)
            . '" tabindex="-1" aria-labelledby="' . $modalId . '-title" aria-hidden="true">'
            . '<div class="modal-dialog modal-dialog-centered"><div class="modal-content shop-surface-card">'
            . '<div class="modal-header border-bottom shop-border-subtle">'
            . '<div><h3 class="modal-title h5 fw-bold shop-text-heading mb-1" id="' . $modalId . '-title">'
            . $e((string) $ctx['title']) . '</h3>'
            . '<p class="extra-small shop-text-muted mb-0">' . $e((string) $ctx['subtitle']) . '</p></div>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            . '<div class="modal-body"><div id="' . $cid . '" aria-live="polite">'
            . '<form action="' . $actionUrl . '" method="POST" hx-post="' . $actionUrl
            . '" hx-target="#' . $cid . '" hx-swap="innerHTML">' . $csrfField
            . '<input type="hidden" name="form_key" value="' . $e($formKey) . '">'
            . '<input type="hidden" name="lead_type" value="' . $e((string) $ctx['lead_type']) . '">'
            . '<input type="hidden" name="campaign_public_name" value="'
            . $e((string) $ctx['campaign_public_name']) . '">'
            . '<input type="hidden" name="language_code" value="' . $e($locale) . '">'
            . '<input type="hidden" name="source_url" value="' . $e((string) $ctx['source_url']) . '">'
            . '<input type="hidden" name="pow_payload" value="">'
            . '<div class="d-none" aria-hidden="true">'
            . '<input type="text" name="website_url" value="" tabindex="-1" autocomplete="off"></div>'
            . '<div class="row g-3">'
            . self::COL_FULL_LABEL_OPEN . $cid . '-cmp">'
            . $companyLbl . ' *</label><input type="text" id="' . $cid . '-cmp" name="company_name" '
            . 'class="form-control shop-input" maxlength="191" autocomplete="organization" required></div>'
            . self::COL_FULL_LABEL_OPEN . $cid . '-fn">'
            . $nameLbl . ' *</label><input type="text" id="' . $cid . '-fn" name="full_name" '
            . 'class="form-control shop-input" maxlength="191" autocomplete="name" required></div>'
            . '<div class="col-md-6"><label class="form-label small fw-semibold" for="' . $cid . '-ph">'
            . $phoneLbl . ' *</label><input type="tel" id="' . $cid . '-ph" name="phone" '
            . 'class="form-control shop-input" maxlength="64" autocomplete="tel" required></div>'
            . '<div class="col-md-6"><label class="form-label small fw-semibold" for="' . $cid . '-em">'
            . $emailLbl . ' *</label><input type="email" id="' . $cid . '-em" name="email" '
            . 'class="form-control shop-input" maxlength="191" autocomplete="email" required></div>'
            . $msgHtml
            . '<div class="col-12"><div class="form-check">'
            . '<input class="form-check-input" type="checkbox" id="' . $cid . '-priv" '
            . 'name="privacy_accepted" value="1" required>'
            . '<label class="form-check-label extra-small shop-text-muted" for="' . $cid . '-priv">'
            . '<a href="' . $e((string) $ctx['privacy_href']) . '" class="shop-newsletter-link">'
            . $privLbl . '</a></label></div></div>'
            . $nwlHtml
            . '<div class="col-12 d-grid"><button type="submit" class="shop-btn shop-btn--primary">'
            . $e((string) $ctx['button_label']) . '</button></div>'
            . '</div></form></div></div></div></div></div>';
    }
}
