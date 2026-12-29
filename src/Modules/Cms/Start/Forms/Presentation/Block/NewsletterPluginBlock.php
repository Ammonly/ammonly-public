<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Captcha\PowChallengeService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Forms\Domain\Service\CampaignPublicNameListParser;
use App\Modules\Cms\Start\Forms\Domain\Service\NewsletterPluginFieldSpecParser;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;
use App\Modules\Cms\Start\Settings\Presentation\Block\SafeCmsUrlFilter;
use App\Modules\Cms\Start\Settings\Presentation\Block\CmsBlockSupport;

/**
 * Newsletter, Announcement Bar & Support Hotline UI Plugin Block (`{{ plugin:newsletter }}` & `LayoutWidgets`).
 *
 * Supports configurable `campaign_names` (comma `,` or semicolon `;` separated public campaign names)
 * and `form_fields` (safe Contact fields defaulting to required `first_name`, `last_name`, `email`).
 * Always keeps GDPR consent / campaign checkboxes UNCHECKED by default.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class NewsletterPluginBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = [
        'default',
        'compact',
        'footer_form',
        'inline',
        'announcement_bar',
        'support_hotline',
    ];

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
        $rawVariant = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'footer_form')));
        $variant = in_array($rawVariant, self::SUPPORTED_VARIANTS, true) ? $rawVariant : 'footer_form';

        return match ($variant) {
            'announcement_bar' => $this->renderAnnouncementBar($options),
            'support_hotline'  => $this->renderSupportHotline($options),
            default            => $this->renderNewsletterForm($options, $variant),
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderNewsletterForm(array $options, string $variant): string
    {
        $locale = CmsBlockSupport::locale($options);
        $base = CmsBlockSupport::shopBase($options);
        $campaigns = $this->resolveCampaignNames($options);
        $primaryCampaign = $campaigns[0];
        $containerId = preg_replace(
            '/[^A-Za-z0-9_\-]/',
            '',
            (string) ($options['container_id'] ?? 'shop-newsletter-plugin-box')
        ) ?: 'shop-newsletter-plugin-box';
        $showLastName = $variant !== 'compact'
            && (!array_key_exists('show_last_name', $options) || (bool) $options['show_last_name']);
        $formFields = $this->resolveFormFields($options, $variant, $showLastName);
        $campaignLabels = $this->resolveCampaignLabels($campaigns, $options, $locale);

        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/_newsletter_form.twig', [
            'container_id'    => $containerId,
            'campaigns'       => $campaigns,
            'campaign_labels' => $campaignLabels,
            'category_code'   => $primaryCampaign,
            'category_label'  => $campaignLabels[$primaryCampaign] ?? $primaryCampaign,
            'form_fields'     => $formFields,
            'show_last_name'  => $showLastName,
            'form_variant'    => $variant,
            'shop_base'       => $base,
            'current_locale'  => $locale,
            'form_source'     => (string) ($options['source'] ?? 'shop_plugin'),
            'privacy_href'    => $this->configService?->privacyUrl($locale) ?? ($base . '/privacy-policy'),
            'pow_challenge'   => $this->powChallengeService?->createChallenge(),
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallbackHtmlForm(
            $options,
            $variant,
            $containerId,
            $campaigns,
            $campaignLabels,
            $formFields,
            $locale
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function resolveCampaignNames(array $options): array
    {
        $raw = $options['campaign_names']
            ?? $options['campaigns']
            ?? $options['category_code']
            ?? $options['category']
            ?? null;
        $parsed = CampaignPublicNameListParser::parse($raw);
        if ($parsed !== []) {
            return $parsed;
        }

        $fallback = CampaignPublicNameListParser::parse(
            $this->configService?->newsletterDefaultCategory() ?? 'Store News'
        );

        return $fallback !== [] ? $fallback : ['Store News'];
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{
     *     field_key: string,
     *     label: string,
     *     required: bool,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }>
     */
    private function resolveFormFields(array $options, string $variant, bool $showLastName): array
    {
        $rawFields = $options['form_fields'] ?? null;
        $hasExplicit = (is_string($rawFields) && trim($rawFields) !== '')
            || (is_array($rawFields) && $rawFields !== []);
        if ($hasExplicit) {
            return NewsletterPluginFieldSpecParser::parse($rawFields, $showLastName);
        }
        if ($variant === 'compact') {
            return NewsletterPluginFieldSpecParser::parse('email:Email address:1', false);
        }

        return NewsletterPluginFieldSpecParser::defaultFields($showLastName);
    }

    /**
     * @param list<string>         $campaigns
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    private function resolveCampaignLabels(array $campaigns, array $options, string $locale): array
    {
        $explicitSingle = trim((string) ($options['category_label'] ?? ''));
        $labels = [];
        foreach ($campaigns as $idx => $campaign) {
            if ($idx === 0 && count($campaigns) === 1 && $explicitSingle !== '') {
                $labels[$campaign] = $explicitSingle;
            } else {
                $labels[$campaign] = $this->translateCampaignLabel($campaign, count($campaigns) === 1, $locale);
            }
        }

        return $labels;
    }

    private function translateCampaignLabel(string $campaign, bool $isSingle, string $locale): string
    {
        if (!$isSingle) {
            return $this->translator?->translate($campaign, [], 'picklist', $locale) ?: $campaign;
        }
        if (in_array(strtolower($campaign), ['store news', 'shop_news'], true)) {
            $defaultConsent = 'Notify me about store news';
            $tr = $this->translator?->translate($defaultConsent, [], 'picklist', $locale) ?? '';

            return $tr !== '' ? $tr : $defaultConsent;
        }

        return CmsBlockSupport::t(
            $this->translator,
            'newsletter_campaign_single_consent',
            'I want to subscribe to: {campaign}',
            ['{campaign}' => $campaign],
            $locale
        );
    }

    /**
     * @param array<string, mixed>  $options
     * @param list<string>          $campaigns
     * @param array<string, string> $campaignLabels
     * @param list<array{
     *     field_key: string,
     *     label: string,
     *     required: bool,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }> $formFields
     */
    private function renderFallbackHtmlForm(
        array $options,
        string $variant,
        string $containerId,
        array $campaigns,
        array $campaignLabels,
        array $formFields,
        string $locale,
    ): string {
        $e = CmsBlockSupport::esc(...);
        $base = CmsBlockSupport::shopBase($options);
        $title = $e((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'newsletter_title',
            'Newsletter',
            [],
            $locale
        )));
        $subtitle = $e((string) ($options['subtitle'] ?? CmsBlockSupport::t(
            $this->translator,
            'newsletter_inline_subtitle',
            'Receive product briefings, seasonal offers, and B2B updates.',
            [],
            $locale
        )));
        $buttonLabel = $e((string) ($options['button_label'] ?? CmsBlockSupport::t(
            $this->translator,
            'subscribe_btn',
            'Subscribe',
            [],
            $locale
        )));
        $unsubLabel = $e(CmsBlockSupport::t(
            $this->translator,
            'footer_newsletter_unsubscribe',
            'Unsubscribe from newsletter',
            [],
            $locale
        ));
        $rawAction = trim((string) ($options['action_url'] ?? ($base . '/newsletter/subscribe')));
        $safeAction = $e(SafeCmsUrlFilter::sanitize($rawAction, $base . '/newsletter/subscribe'));
        $unsubUrl = $e($this->configService?->newsletterUnsubscribeUrl() ?? ($base . '/newsletter/unsubscribe'));
        $csrfToken = trim((string) ($options['csrf_token'] ?? ''));
        $csrfField = $csrfToken !== '' ? '<input type="hidden" name="_csrf" value="' . $e($csrfToken) . '">' : '';
        $cid = $e($containerId);
        $extraInputs = $this->renderFallbackNonEmailInputs($formFields, $options);
        $emailPlaceholder = $e((string) ($options['placeholder'] ?? 'name@example.com'));
        $checksHtml = $this->renderFallbackCampaignCheckboxes($cid, $campaigns, $campaignLabels);

        return '<div id="' . $cid . '" class="cms-plugin-newsletter cms-plugin-newsletter--' . $e($variant)
            . '" aria-live="polite">'
            . '<h3 class="shop-widget-title">' . $title . '</h3>'
            . '<p class="shop-text-muted small mb-3">' . $subtitle . '</p>'
            . '<form action="' . $safeAction . '" method="POST" hx-post="' . $safeAction . '" '
            . 'hx-target="#' . $cid . '" hx-swap="innerHTML">' . $csrfField
            . '<input type="hidden" name="source" value="shop_plugin">'
            . '<input type="hidden" name="language_code" value="' . $e($locale) . '">'
            . '<div class="d-none" aria-hidden="true">'
            . '<input type="text" name="website_url" value="" tabindex="-1" autocomplete="off"></div>'
            . $extraInputs
            . '<div class="shop-newsletter-input-row mb-2">'
            . '<input type="email" name="email" class="form-control shop-input" '
            . 'placeholder="' . $emailPlaceholder . '" aria-label="' . $title . '" required>'
            . '<button type="submit" class="shop-btn shop-btn--primary">' . $buttonLabel . '</button></div>'
            . $checksHtml
            . '<div class="extra-small"><a href="' . $unsubUrl . '" '
            . 'class="shop-text-muted text-decoration-underline">' . $unsubLabel . '</a></div>'
            . '</form></div>';
    }

    /**
     * @param list<array{
     *     field_key: string,
     *     label: string,
     *     required: bool,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }> $formFields
     * @param array<string, mixed> $options
     */
    private function renderFallbackNonEmailInputs(array $formFields, array $options): string
    {
        $e = CmsBlockSupport::esc(...);
        $nonEmail = array_values(array_filter(
            $formFields,
            static fn(array $f): bool => $f['field_key'] !== 'email'
        ));
        if ($nonEmail === []) {
            return '';
        }
        unset($options);
        $colClass = count($nonEmail) >= 2 ? 'col-6' : 'col-12';
        $cols = '';
        foreach ($nonEmail as $field) {
            $key = $field['field_key'];
            $inputName = in_array($key, ['first_name', 'last_name'], true)
                ? $key
                : ('contact_payload[' . $key . ']');
            $reqAttr = $field['required'] ? ' required' : '';
            $lbl = $e($field['label']);
            $cols .= '<div class="' . $colClass . '"><input type="' . $e($field['input_type'])
                . '" name="' . $e($inputName) . '" maxlength="' . $field['max_length']
                . '" autocomplete="' . $e($field['autocomplete'])
                . '" class="form-control form-control-sm shop-input" placeholder="' . $lbl
                . '" aria-label="' . $lbl . '"' . $reqAttr . '></div>';
        }

        return '<div class="row g-2 mb-2">' . $cols . '</div>';
    }

    /**
     * @param list<string>          $campaigns
     * @param array<string, string> $campaignLabels
     */
    private function renderFallbackCampaignCheckboxes(string $cid, array $campaigns, array $campaignLabels): string
    {
        $e = CmsBlockSupport::esc(...);
        $reqAttr = count($campaigns) === 1 ? ' required' : '';
        $html = '';
        foreach ($campaigns as $idx => $cmp) {
            $inputId = $cid . '-cmp-' . $idx;
            $lbl = $campaignLabels[$cmp] ?? $cmp;
            $html .= '<div class="form-check mb-2">'
                . '<input class="form-check-input" type="checkbox" name="campaigns[]" id="' . $inputId . '" '
                . 'value="' . $e($cmp) . '"' . $reqAttr . '>'
                . '<label class="form-check-label extra-small shop-text-muted" for="' . $inputId . '">'
                . $e($lbl) . '</label></div>';
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderAnnouncementBar(array $options): string
    {
        $e = CmsBlockSupport::esc(...);
        $badge = $e((string) ($options['badge'] ?? 'B2B & B2C'));
        $text = $e((string) ($options['text'] ?? 'Fast dispatch & dedicated B2B support'));

        return '<div class="shop-newsletter-announcement">'
            . '<span class="shop-badge shop-badge--featured">' . $badge . '</span>'
            . '<span class="shop-newsletter-announcement__text">' . $text . '</span></div>';
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderSupportHotline(array $options): string
    {
        $e = CmsBlockSupport::esc(...);
        $base = CmsBlockSupport::shopBase($options);
        $title = $e((string) ($options['title'] ?? 'Need assistance?'));
        $subtitle = $e((string) ($options['subtitle'] ?? 'Our consultants are ready to help.'));
        $rawLinkUrl = trim((string) ($options['link_url'] ?? ($base . '/contact')));
        $linkUrl = $e(SafeCmsUrlFilter::sanitize($rawLinkUrl, '#'));
        $linkLabel = $e((string) ($options['link_label'] ?? 'Contact Support'));

        return '<div class="shop-card shop-support-hotline">'
            . '<div class="shop-support-hotline__head">'
            . '<span class="shop-pillar__icon" aria-hidden="true"><i class="bi bi-headset"></i></span>'
            . '<div><strong class="shop-support-hotline__title">' . $title . '</strong>'
            . '<div class="shop-support-hotline__sub">' . $subtitle . '</div></div></div>'
            . '<a href="' . $linkUrl . '" class="shop-btn shop-btn--secondary shop-btn--sm shop-btn--block">'
            . '<i class="bi bi-envelope" aria-hidden="true"></i><span>' . $linkLabel . '</span></a></div>';
    }
}
