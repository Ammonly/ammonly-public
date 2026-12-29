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
 * Storefront Promotional & CTA Banner Widget Block (`default`|`card`|`minimal`|`split`)
 * with optional split artwork, 2-3 tile promo grid, countdown badge, and theme-aware surface contrast.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class PromoBannerWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'card', 'minimal', 'split'];

    public function __construct(
        private ?TwigEnvironment $twig = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $tiles = $this->normalizeTiles($options['tiles'] ?? []);
        $title = trim((string) ($options['heading'] ?? $options['title'] ?? ''));
        $description = trim((string) ($options['description'] ?? ''));
        if ($tiles === [] && $title === '' && $description === '') {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $base = CmsBlockSupport::shopBase($options);
        $badge = trim((string) ($options['badge'] ?? ''));
        $badgeIcon = CmsBlockSupport::sanitizeIcon((string) ($options['badge_icon'] ?? ''), 'bi bi-megaphone');
        $ctaLabel = trim((string) ($options['cta_label'] ?? ''));
        $ctaUrl = SafeCmsUrlFilter::sanitize(trim((string) ($options['cta_url'] ?? ($base . '/services'))), '#');
        $ctaIcon = CmsBlockSupport::sanitizeIcon((string) ($options['cta_icon'] ?? ''), 'bi bi-arrow-right');
        $imageUrl = CmsBlockSupport::sanitizeLocalMediaUrl((string) ($options['image_url'] ?? ''), '');
        $imageAlt = trim((string) ($options['image_alt'] ?? $title));
        $countdown = CmsBlockSupport::sanitizeCountdownDate((string) ($options['countdown_until'] ?? ''));
        $bullets = $this->normalizeBullets($options['bullets'] ?? []);

        $ctx = [
            'variant'         => $variant,
            'title'           => $title,
            'description'     => $description,
            'badge'           => $badge,
            'badge_icon'      => $badgeIcon,
            'bullets'         => $bullets,
            'cta_label'       => $ctaLabel,
            'cta_url'         => $ctaUrl,
            'cta_icon'        => $ctaIcon,
            'image_url'       => $imageUrl,
            'image_alt'       => $imageAlt,
            'countdown_until' => $countdown,
            'tiles'           => $tiles,
        ];
        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/promo_banner.twig', $ctx);
        $fallback = $tiles !== [] ? $this->renderTilesFallback($tiles) : $this->renderBannerFallback($ctx);

        return $twigHtml ?? $fallback;
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @return list<string>
     */
    private function normalizeBullets(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $b) {
            if (is_scalar($b) && trim((string) $b) !== '') {
                $out[] = trim((string) $b);
            }
        }

        return $out;
    }

    /**
     * @return list<array{
     *     title: string,
     *     description: string,
     *     badge: string,
     *     cta_label: string,
     *     cta_url: string,
     *     image_url: string
     * }>
     */
    private function normalizeTiles(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 3) as $tile) {
            if (!is_array($tile)) {
                continue;
            }
            $tTitle = trim((string) ($tile['title'] ?? ''));
            if ($tTitle === '') {
                continue;
            }
            $out[] = [
                'title'       => $tTitle,
                'description' => trim((string) ($tile['description'] ?? '')),
                'badge'       => trim((string) ($tile['badge'] ?? '')),
                'cta_label'   => trim((string) ($tile['cta_label'] ?? '')),
                'cta_url'     => SafeCmsUrlFilter::sanitize(trim((string) ($tile['cta_url'] ?? '#')), '#'),
                'image_url'   => CmsBlockSupport::sanitizeLocalMediaUrl((string) ($tile['image_url'] ?? ''), ''),
            ];
        }

        return $out;
    }

    /**
     * @param list<array{
     *     title: string,
     *     description: string,
     *     badge: string,
     *     cta_label: string,
     *     cta_url: string,
     *     image_url: string
     * }> $tiles
     */
    private function renderTilesFallback(array $tiles): string
    {
        $e = CmsBlockSupport::esc(...);
        $cols = count($tiles) > 2 ? 3 : 2;
        $cards = '';
        foreach ($tiles as $t) {
            $img = $t['image_url'] !== ''
                ? '<div class="shop-promo-tile__media"><img src="' . $e($t['image_url'])
                    . '" alt="' . $e($t['title']) . '" width="640" height="360" class="shop-promo-tile__img"></div>'
                : '';
            $cta = $t['cta_label'] !== ''
                ? '<a href="' . $e($t['cta_url']) . '" class="shop-btn shop-btn--primary shop-btn--sm">'
                    . $e($t['cta_label']) . '</a>'
                : '';
            $cards .= '<article class="shop-card shop-promo-tile">' . $img
                . '<div class="shop-promo-tile__body">'
                . ($t['badge'] !== '' ? '<span class="shop-badge shop-badge--sale">' . $e($t['badge']) . '</span>' : '')
                . '<h3 class="shop-promo-tile__title">' . $e($t['title']) . '</h3>'
                . ($t['description'] !== '' ? '<p class="shop-promo-tile__desc">' . $e($t['description']) . '</p>' : '')
                . $cta . '</div></article>';
        }

        return '<section class="shop-promo-tiles shop-promo-tiles--cols-' . $cols . '">' . $cards . '</section>';
    }

    /**
     * @param array{
     *     variant: string,
     *     title: string,
     *     description: string,
     *     badge: string,
     *     bullets: list<string>,
     *     cta_label: string,
     *     cta_url: string,
     *     image_url: string,
     *     image_alt: string,
     *     countdown_until: string
     * } $ctx
     */
    private function renderBannerFallback(array $ctx): string
    {
        $e = CmsBlockSupport::esc(...);
        $badgeHtml = $ctx['badge'] !== ''
            ? '<span class="shop-badge shop-badge--featured">' . $e($ctx['badge']) . '</span>'
            : '';
        $cdHtml = $ctx['countdown_until'] !== ''
            ? '<span class="shop-promo-countdown tabular-nums" data-countdown-until="' . $e($ctx['countdown_until'])
                . '"><span data-countdown-display>--:--:--</span></span>'
            : '';
        $bulletsHtml = '';
        foreach ($ctx['bullets'] as $b) {
            $bulletsHtml .= '<li><i class="bi bi-check-circle-fill" aria-hidden="true"></i> ' . $e($b) . '</li>';
        }
        $bulletsWrap = $bulletsHtml !== '' ? '<ul class="shop-promo-banner__bullets">' . $bulletsHtml . '</ul>' : '';
        $ctaHtml = $ctx['cta_label'] !== ''
            ? '<div class="shop-promo-banner__actions"><a href="' . $e($ctx['cta_url'])
                . '" class="shop-btn shop-btn--primary">' . $e($ctx['cta_label']) . '</a></div>'
            : '';
        $hasMedia = $ctx['image_url'] !== '';
        $mediaHtml = $hasMedia
            ? '<div class="shop-promo-banner__media"><img src="' . $e($ctx['image_url'])
                . '" alt="' . $e($ctx['image_alt']) . '" width="640" height="400" class="shop-promo-banner__img"></div>'
            : '';

        return '<section class="shop-promo-banner shop-promo-banner--' . $e($ctx['variant']) . '">'
            . '<div class="shop-promo-banner__grid' . ($hasMedia ? ' shop-promo-banner__grid--media' : '') . '">'
            . '<div class="shop-promo-banner__copy"><div class="shop-promo-banner__meta">' . $badgeHtml . $cdHtml
            . '</div><h3 class="shop-promo-banner__title">' . $e($ctx['title']) . '</h3>'
            . '<p class="shop-promo-banner__desc">' . $e($ctx['description']) . '</p>'
            . $bulletsWrap . $ctaHtml . '</div>' . $mediaHtml . '</div></section>';
    }
}
