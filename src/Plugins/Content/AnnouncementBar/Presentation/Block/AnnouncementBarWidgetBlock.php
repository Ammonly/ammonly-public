<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\AnnouncementBar\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Top Storefront Announcement Bar Page Plugin (`inline_bar`|`default`|`compact`) with rotating messages,
 * dismissible sessionStorage persistence, optional free-shipping progress, and countdown timer.
 */
final readonly class AnnouncementBarWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['inline_bar', 'default', 'compact'];

    public function __construct(
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
        private ?CmsConfigService $configService = null,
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
        $variant = $this->resolveVariant($options, 'inline_bar');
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
                $locale,
            ),
            'rotate_ms'         => $rotateMs,
            'countdown_until'   => $countdown,
            'shipping_progress' => $shippingProgress,
        ];

        return $this->renderPluginTemplate(
            'announcement_bar',
            $ctx,
            'cms/plugins/announcement_bar.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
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
                $locale,
            );

            return ['label' => $label, 'percent' => 100];
        }
        $remaining = CmsBlockSupport::formatPrice($threshold - $cartTotal, $currency, $locale);
        $label = CmsBlockSupport::t(
            $this->translator,
            'announcement_free_shipping_left',
            'Add {amount} for free shipping',
            ['amount' => $remaining],
            $locale,
        );

        return ['label' => $label, 'percent' => $pct];
    }
}
