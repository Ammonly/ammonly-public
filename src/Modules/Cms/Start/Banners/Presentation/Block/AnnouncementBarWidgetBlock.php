<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Banners\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Presentation\Block\SafeCmsUrlFilter;
use App\Modules\Cms\Start\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Top Storefront Announcement Bar Widget Block (`inline_bar`|`default`|`compact`) with rotating messages,
 * dismissible sessionStorage persistence, optional free-shipping progress, and countdown timer.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class AnnouncementBarWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['inline_bar', 'default', 'compact'];
    private const string ICON_CLOSE_SPACE = '" aria-hidden="true"></i> ';
    private const string CLOSE_SPAN = '</span>';
    private const string CLOSE_DIV = '</div>';

    public function __construct(
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null,
        private ?CmsConfigService $configService = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $locale = CmsBlockSupport::locale($options);
        $pillText = trim((string) ($options['pill_text'] ?? ''));
        $pillIcon = CmsBlockSupport::sanitizeIcon((string) ($options['pill_icon'] ?? ''), 'bi bi-stars');
        $messages = $this->normalizeMessages($options);
        $shippingProgress = $this->resolveShippingProgress($options, $locale);

        if ($messages === [] && $pillText === '' && $shippingProgress === null) {
            return '';
        }

        $rightBadges = $this->normalizeRightBadges($options);
        $rawBarId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($options['bar_id'] ?? '')) ?: '';
        $firstText = $messages[0]['text'] ?? $pillText;
        $barId = $rawBarId !== ''
            ? $rawBarId
            : 'store-announcement-' . substr(hash('sha256', $pillText . '|' . $firstText), 0, 8);
        $dismissible = array_key_exists('dismissible', $options) ? (bool) $options['dismissible'] : true;
        $rotateMs = max(1500, (int) ($options['rotate_ms'] ?? 5000));
        $countdown = CmsBlockSupport::sanitizeCountdownDate((string) ($options['countdown_until'] ?? ''));

        $ctx = [
            'variant'           => $variant,
            'bar_id'            => $barId,
            'pill_text'         => $pillText,
            'pill_icon'         => $pillIcon,
            'messages'          => $messages,
            'right_badges'      => $rightBadges,
            'dismissible'       => $dismissible,
            'dismiss_label'     => CmsBlockSupport::t(
                $this->translator,
                'announcement_dismiss_aria',
                'Dismiss announcement',
                [],
                $locale
            ),
            'rotate_ms'         => $rotateMs,
            'countdown_until'   => $countdown,
            'shipping_progress' => $shippingProgress,
        ];

        return CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/announcement_bar.twig', $ctx)
            ?? $this->renderFallback($ctx);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'inline_bar')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'inline_bar';
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{text: string, icon: string, url: string, cta_label: string}>
     */
    private function normalizeMessages(array $options): array
    {
        $defaultIcon = CmsBlockSupport::sanitizeIcon((string) ($options['message_icon'] ?? ''), 'bi bi-truck');
        $rawList = isset($options['messages']) && is_array($options['messages']) ? $options['messages'] : [];
        $out = [];
        foreach ($rawList as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $out[] = ['text' => trim($entry), 'icon' => $defaultIcon, 'url' => '', 'cta_label' => ''];
                continue;
            }
            if (!is_array($entry)) {
                continue;
            }
            $text = trim((string) ($entry['text'] ?? $entry['message'] ?? ''));
            if ($text === '') {
                continue;
            }
            $rawUrl = trim((string) ($entry['cta_url'] ?? $entry['url'] ?? ''));
            $out[] = [
                'text'      => $text,
                'icon'      => CmsBlockSupport::sanitizeIcon((string) ($entry['icon'] ?? ''), $defaultIcon),
                'url'       => $rawUrl !== '' ? SafeCmsUrlFilter::sanitize($rawUrl, '#') : '',
                'cta_label' => trim((string) ($entry['cta_label'] ?? '')),
            ];
        }
        if ($out !== []) {
            return $out;
        }
        $single = trim((string) ($options['message'] ?? $options['title'] ?? ''));
        if ($single === '') {
            return [];
        }
        $rawUrl = trim((string) ($options['cta_url'] ?? $options['link_url'] ?? $options['url'] ?? ''));

        return [[
            'text'      => $single,
            'icon'      => $defaultIcon,
            'url'       => $rawUrl !== '' ? SafeCmsUrlFilter::sanitize($rawUrl, '#') : '',
            'cta_label' => trim((string) ($options['cta_label'] ?? '')),
        ]];
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{text: string, icon: string}>
     */
    private function normalizeRightBadges(array $options): array
    {
        $raw = isset($options['right_badges']) && is_array($options['right_badges']) ? $options['right_badges'] : [];
        $out = [];
        foreach ($raw as $badge) {
            if (!is_array($badge)) {
                continue;
            }
            $text = trim((string) ($badge['text'] ?? ''));
            if ($text !== '') {
                $out[] = [
                    'text' => $text,
                    'icon' => CmsBlockSupport::sanitizeIcon((string) ($badge['icon'] ?? ''), 'bi bi-check2'),
                ];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{label: string, percent: int}|null
     */
    private function resolveShippingProgress(array $options, string $locale): ?array
    {
        $threshold = (float) ($options['free_shipping_threshold'] ?? 0);
        if ($threshold <= 0.0) {
            return null;
        }
        $cartTotal = max(0.0, (float) ($options['cart_total'] ?? 0));
        $fallbackCurrency = (string) ($options['storefront_config']['currency']
            ?? ($this->configService?->defaultCurrency() ?? ''));
        $currency = strtoupper(trim((string) ($options['currency'] ?? $fallbackCurrency)));
        $pct = (int) min(100, max(0, round(($cartTotal / $threshold) * 100)));
        if ($cartTotal >= $threshold) {
            $label = CmsBlockSupport::t(
                $this->translator,
                'announcement_free_shipping_unlocked',
                'Free shipping unlocked',
                [],
                $locale
            );

            return ['label' => $label, 'percent' => 100];
        }
        $remaining = CmsBlockSupport::formatPrice($threshold - $cartTotal, $currency, $locale);
        $label = CmsBlockSupport::t(
            $this->translator,
            'announcement_free_shipping_left',
            'Add {amount} for free shipping',
            ['amount' => $remaining],
            $locale
        );

        return ['label' => $label, 'percent' => $pct];
    }

    /**
     * @param array{
     *     variant: string,
     *     bar_id: string,
     *     pill_text: string,
     *     pill_icon: string,
     *     messages: list<array{text: string, icon: string, url: string, cta_label: string}>,
     *     right_badges: list<array{text: string, icon: string}>,
     *     dismissible: bool,
     *     dismiss_label: string,
     *     rotate_ms: int,
     *     countdown_until: string,
     *     shipping_progress: array{label: string, percent: int}|null
     * } $ctx
     */
    private function renderFallback(array $ctx): string
    {
        $e = CmsBlockSupport::esc(...);
        $pillHtml = $ctx['pill_text'] !== ''
            ? '<span class="shop-badge shop-badge--featured shop-announcement-pill"><i class="'
                . $e($ctx['pill_icon']) . self::ICON_CLOSE_SPACE . $e($ctx['pill_text']) . self::CLOSE_SPAN
            : '';
        $slidesHtml = '';
        foreach ($ctx['messages'] as $i => $m) {
            $hidden = $i === 0 ? '' : ' hidden';
            $cls = $i === 0 ? ' is-active' : '';
            $slidesHtml .= '<div class="shop-announcement-slide' . $cls . '" data-announcement-slide="'
                . $i . '"' . $hidden . '>' . $this->renderFallbackMsg($m) . self::CLOSE_DIV;
        }
        $cdHtml = $ctx['countdown_until'] !== ''
            ? '<span class="shop-announcement-countdown tabular-nums" data-countdown-until="'
                . $e($ctx['countdown_until']) . '"><span data-countdown-display>--:--:--</span></span>'
            : '';
        $shipping = $ctx['shipping_progress'];
        $shipHtml = $shipping !== null
            ? '<div class="shop-announcement-shipping"><span>' . $e($shipping['label'])
                . '</span><progress class="shop-announcement-progress" value="' . $shipping['percent']
                . '" max="100"></progress></div>'
            : '';
        $badgesHtml = '';
        if ($ctx['variant'] !== 'compact' && $ctx['right_badges'] !== []) {
            foreach ($ctx['right_badges'] as $b) {
                $badgesHtml .= '<span class="shop-announcement-badge"><i class="' . $e($b['icon'])
                    . self::ICON_CLOSE_SPACE . $e($b['text']) . self::CLOSE_SPAN;
            }
            $badgesHtml = '<div class="shop-announcement-badges">' . $badgesHtml . self::CLOSE_DIV;
        }
        $dismissLabel = $e($ctx['dismiss_label']);
        $dismissHtml = $ctx['dismissible']
            ? '<button type="button" class="shop-announcement-dismiss" data-announcement-dismiss '
                . 'aria-label="' . $dismissLabel . '" title="' . $dismissLabel . '">'
                . '<i class="bi bi-x-lg" aria-hidden="true"></i></button>'
            : '';

        return '<div class="shop-announcement-bar shop-announcement-bar--' . $e($ctx['variant'])
            . '" data-announcement-bar="' . $e($ctx['bar_id']) . '" data-rotate-ms="' . $ctx['rotate_ms'] . '">'
            . '<div class="container-xl shop-announcement-bar__inner">'
            . '<div class="shop-announcement-bar__main">' . $pillHtml . $slidesHtml . $cdHtml . $shipHtml
            . self::CLOSE_DIV
            . '<div class="shop-announcement-bar__aside">' . $badgesHtml . $dismissHtml . self::CLOSE_DIV
            . '</div></div>';
    }

    /** @param array{text: string, icon: string, url: string, cta_label: string} $m */
    private function renderFallbackMsg(array $m): string
    {
        $e = CmsBlockSupport::esc(...);
        if ($m['url'] !== '' && $m['cta_label'] === '') {
            return '<a href="' . $e($m['url']) . '" class="shop-announcement-msg"><i class="'
                . $e($m['icon']) . self::ICON_CLOSE_SPACE . $e($m['text']) . '</a>';
        }
        $cta = ($m['url'] !== '' && $m['cta_label'] !== '')
            ? ' <a href="' . $e($m['url']) . '" class="shop-announcement-cta">' . $e($m['cta_label']) . '</a>'
            : '';

        return '<span class="shop-announcement-msg"><i class="' . $e($m['icon'])
            . self::ICON_CLOSE_SPACE . $e($m['text']) . $cta . self::CLOSE_SPAN;
    }
}
