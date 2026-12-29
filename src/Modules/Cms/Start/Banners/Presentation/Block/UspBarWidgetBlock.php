<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Banners\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use Twig\Environment as TwigEnvironment;
use App\Modules\Cms\Start\Settings\Presentation\Block\SafeCmsUrlFilter;
use App\Modules\Cms\Start\Settings\Presentation\Block\CmsBlockSupport;

/**
 * Horizontal Storefront USP / Trust Benefits Bar Widget Block (`usp_bar`).
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class UspBarWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'compact', 'card'];

    public function __construct(
        private ?TwigEnvironment $twig = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $fallbackItems = isset($options['pillars']) && is_array($options['pillars']) ? $options['pillars'] : [];
        $rawItems = isset($options['items']) && is_array($options['items']) ? $options['items'] : $fallbackItems;
        $items = $this->normalizeItems($rawItems);
        if ($items === []) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/usp_bar.twig', [
            'variant' => $variant,
            'items'   => $items,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($variant, $items);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param array<mixed> $rawItems
     * @return list<array{icon: string, title: string, subtitle: string, url: string}>
     */
    private function normalizeItems(array $rawItems): array
    {
        $out = [];
        foreach (array_slice($rawItems, 0, 6) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $title = trim((string) ($entry['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $rawUrl = trim((string) ($entry['url'] ?? ''));
            $out[] = [
                'icon'     => CmsBlockSupport::sanitizeIcon((string) ($entry['icon'] ?? ''), 'bi bi-shield-check'),
                'title'    => $title,
                'subtitle' => trim((string) ($entry['subtitle'] ?? $entry['description'] ?? '')),
                'url'      => $rawUrl !== '' ? SafeCmsUrlFilter::sanitize($rawUrl, '#') : '',
            ];
        }

        return $out;
    }

    /**
     * @param list<array{icon: string, title: string, subtitle: string, url: string}> $items
     */
    private function renderFallback(string $variant, array $items): string
    {
        $e = CmsBlockSupport::esc(...);
        $li = '';
        foreach ($items as $it) {
            $body = '<span class="shop-usp-bar__icon" aria-hidden="true"><i class="' . $e($it['icon'])
                . '"></i></span><span class="shop-usp-bar__text"><strong class="shop-usp-bar__title">'
                . $e($it['title']) . '</strong>'
                . ($it['subtitle'] !== '' ? '<span class="shop-usp-bar__sub">' . $e($it['subtitle']) . '</span>' : '')
                . '</span>';
            $inner = $it['url'] !== ''
                ? '<a href="' . $e($it['url']) . '" class="shop-usp-bar__link">' . $body . '</a>'
                : '<div class="shop-usp-bar__content">' . $body . '</div>';
            $li .= '<li class="shop-usp-bar__item">' . $inner . '</li>';
        }

        return '<section class="shop-usp-bar shop-usp-bar--' . $e($variant) . '">'
            . '<ul class="shop-usp-bar__list">' . $li . '</ul></section>';
    }
}
