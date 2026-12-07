<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Captcha\PowChallengeService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Newsletter, Announcement Bar & Support Hotline UI Plugin Block (`{{ plugin:newsletter }}` & `LayoutWidgets`).
 *
 * Supports display variants: `default`, `compact`, `footer_form`, `inline`, `announcement_bar`, `support_hotline`.
 * Always keeps GDPR consent checkbox UNCHECKED by default.
 *
 * @package App\Modules\Shop\Presentation\Block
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
        private ?StorefrontConfigService $configService = null,
        private ?PowChallengeService $powChallengeService = null,
        private ?TranslatorInterface $translator = null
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
        $locale = ShopBlockSupport::locale($options);
        $base = ShopBlockSupport::shopBase($options);
        $rawCat = strtolower(trim((string) ($options['category_code'] ?? $options['category'] ?? '')));
        $categoryCode = preg_match('/^[a-z0-9_\-]{1,64}$/', $rawCat) === 1
            ? $rawCat
            : ($this->configService?->newsletterDefaultCategory() ?? 'shop_news');
        $containerId = preg_replace(
            '/[^A-Za-z0-9_\-]/',
            '',
            (string) ($options['container_id'] ?? 'shop-newsletter-plugin-box')
        ) ?: 'shop-newsletter-plugin-box';
        $showLastName = $variant !== 'compact'
            && (!array_key_exists('show_last_name', $options) || (bool) $options['show_last_name']);
        $categoryLabel = (string) ($options['category_label'] ?? $this->translateCategoryLabel($categoryCode, $locale));

        $twigHtml = ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/_newsletter_form.twig', [
            'container_id'   => $containerId,
            'category_code'  => $categoryCode,
            'category_label' => $categoryLabel,
            'show_last_name' => $showLastName,
            'form_variant'   => $variant,
            'shop_base'      => $base,
            'current_locale' => $locale,
            'form_source'    => (string) ($options['source'] ?? 'shop_plugin'),
            'privacy_href'   => $this->configService?->privacyUrl($locale) ?? ($base . '/privacy-policy'),
            'pow_challenge'  => $this->powChallengeService?->createChallenge(PowChallengeService::DIFFICULTY_EASY),
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallbackHtmlForm($options, $variant, $containerId, $categoryCode, $categoryLabel, $locale);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderFallbackHtmlForm(
        array $options,
        string $variant,
        string $containerId,
        string $categoryCode,
        string $categoryLabel,
        string $locale
    ): string {
        $e = ShopBlockSupport::esc(...);
        $base = ShopBlockSupport::shopBase($options);
        $title = $e((string) ($options['title'] ?? ShopBlockSupport::t(
            $this->translator,
            'newsletter_title',
            'Newsletter',
            [],
            $locale
        )));
        $subtitle = $e((string) ($options['subtitle'] ?? ShopBlockSupport::t(
            $this->translator,
            'newsletter_inline_subtitle',
            'Receive product briefings, seasonal offers, and B2B updates.',
            [],
            $locale
        )));
        $fnPlaceholder = $e(ShopBlockSupport::t(
            $this->translator,
            'newsletter_first_name_placeholder',
            'First name',
            [],
            $locale
        ));
        $lnPlaceholder = $e(ShopBlockSupport::t(
            $this->translator,
            'newsletter_last_name_placeholder',
            'Last name',
            [],
            $locale
        ));
        $placeholder = $e((string) ($options['placeholder'] ?? 'name@example.com'));
        $buttonLabel = $e((string) ($options['button_label'] ?? ShopBlockSupport::t(
            $this->translator,
            'subscribe_btn',
            'Subscribe',
            [],
            $locale
        )));
        $unsubLabel = $e(ShopBlockSupport::t(
            $this->translator,
            'footer_newsletter_unsubscribe',
            'Unsubscribe from newsletter',
            [],
            $locale
        ));
        $rawAction = trim((string) ($options['action_url'] ?? ($base . '/newsletter/subscribe')));
        $safeAction = $e(SafeStorefrontUrlFilter::sanitize($rawAction, $base . '/newsletter/subscribe'));
        $unsubUrl = $e($this->configService?->newsletterUnsubscribeUrl() ?? ($base . '/newsletter/unsubscribe'));
        $csrfToken = trim((string) ($options['csrf_token'] ?? ''));
        $csrfField = $csrfToken !== ''
            ? '<input type="hidden" name="_csrf" value="' . $e($csrfToken) . '">'
            : '';
        $cid = $e($containerId);
        $nameRow = $variant !== 'compact'
            ? '<div class="row g-2 mb-2"><div class="col-6"><input type="text" name="first_name" maxlength="64" '
                . 'class="form-control form-control-sm shop-input" placeholder="' . $fnPlaceholder . '" '
                . 'aria-label="' . $fnPlaceholder . '"></div><div class="col-6"><input type="text" name="last_name" '
                . 'maxlength="64" class="form-control form-control-sm shop-input" placeholder="' . $lnPlaceholder
                . '" aria-label="' . $lnPlaceholder . '"></div></div>'
            : '';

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
            . $nameRow
            . '<div class="shop-newsletter-input-row mb-2">'
            . '<input type="email" name="email" class="form-control shop-input" '
            . 'placeholder="' . $placeholder . '" aria-label="' . $title . '" required>'
            . '<button type="submit" class="shop-btn shop-btn--primary">' . $buttonLabel . '</button></div>'
            . '<div class="form-check mb-2">'
            . '<input class="form-check-input" type="checkbox" name="categories[]" id="' . $cid . '-cat" '
            . 'value="' . $e($categoryCode) . '" required>'
            . '<label class="form-check-label extra-small shop-text-muted" for="' . $cid . '-cat">'
            . $e($categoryLabel) . '</label></div>'
            . '<div class="extra-small"><a href="' . $unsubUrl . '" '
            . 'class="shop-text-muted text-decoration-underline">' . $unsubLabel . '</a></div>'
            . '</form></div>';
    }

    private function translateCategoryLabel(string $code, string $locale): string
    {
        $englishMap = [
            'shop_news'       => 'Notify me about store news',
            'shop_promotions' => 'Promotions and discount codes',
            'product_updates' => 'Product updates and releases',
            'b2b_partner'     => 'B2B partner communications',
            'company_blog'    => 'Articles and knowledge base',
        ];
        $key = $englishMap[$code] ?? 'Notify me about store news';
        if ($this->translator === null) {
            return $key;
        }
        $translated = $this->translator->translate($key, [], 'picklist', $locale);

        return $translated !== '' ? $translated : $key;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderAnnouncementBar(array $options): string
    {
        $e = ShopBlockSupport::esc(...);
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
        $e = ShopBlockSupport::esc(...);
        $base = ShopBlockSupport::shopBase($options);
        $title = $e((string) ($options['title'] ?? 'Need assistance?'));
        $subtitle = $e((string) ($options['subtitle'] ?? 'Our consultants are ready to help.'));
        $rawLinkUrl = trim((string) ($options['link_url'] ?? ($base . '/contact')));
        $linkUrl = $e(SafeStorefrontUrlFilter::sanitize($rawLinkUrl, '#'));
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
