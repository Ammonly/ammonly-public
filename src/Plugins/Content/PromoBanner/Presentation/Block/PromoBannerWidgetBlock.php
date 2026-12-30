<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\PromoBanner\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;

/**
 * Storefront Promotional & CTA Banner Page Plugin (`default`|`card`|`minimal`|`split`)
 * with optional split artwork, 2-3 tile promo grid, countdown badge, and theme-aware surface contrast.
 */
final readonly class PromoBannerWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'card', 'minimal', 'split'];

    public function __construct(?TwigEnvironment $twig = null)
    {
        parent::__construct($twig);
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

        return $this->renderPluginTemplate(
            'promo_banner',
            [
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
                'tile_cols'       => count($tiles) > 2 ? 3 : 2,
            ],
            'cms/plugins/promo_banner.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /** @return list<string> */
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
}
