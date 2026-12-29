<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Reversible 50/50 Media (Image or Local Video) + Copy + CTA Split Widget Block (`media_text_split`).
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class MediaTextSplitWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'reversed', 'card'];

    public function __construct(
        private ?TwigEnvironment $twig = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $title = trim((string) ($options['heading'] ?? $options['title'] ?? ''));
        $body = trim((string) ($options['body'] ?? $options['description'] ?? ''));
        $imageUrl = CmsBlockSupport::sanitizeLocalMediaUrl((string) ($options['image_url'] ?? ''), '');
        $videoUrl = CmsBlockSupport::sanitizeLocalMediaUrl((string) ($options['video_url'] ?? ''), '');

        if ($title === '' && $body === '' && $imageUrl === '' && $videoUrl === '') {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $mediaPos = strtolower(trim((string) ($options['media_position'] ?? 'left')));
        $isReversed = $variant === 'reversed' || $mediaPos === 'right';
        $eyebrow = trim((string) ($options['eyebrow'] ?? ''));
        $mediaAlt = trim((string) ($options['media_alt'] ?? $options['image_alt'] ?? $title));
        $ctaLabel = trim((string) ($options['cta_label'] ?? ''));
        $ctaUrl = SafeCmsUrlFilter::sanitize(trim((string) ($options['cta_url'] ?? '#')), '#');
        $bullets = $this->normalizeBullets($options['bullets'] ?? []);

        $ctx = [
            'variant'     => $variant,
            'is_reversed' => $isReversed,
            'eyebrow'     => $eyebrow,
            'title'       => $title,
            'body'        => $body,
            'bullets'     => $bullets,
            'image_url'   => $imageUrl,
            'video_url'   => $videoUrl,
            'media_alt'   => $mediaAlt,
            'cta_label'   => $ctaLabel,
            'cta_url'     => $ctaUrl,
        ];

        return CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/media_text_split.twig', $ctx)
            ?? $this->renderFallback($ctx);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /** @return list<string> */
    private function normalizeBullets(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $entry) {
            if (is_scalar($entry) && trim((string) $entry) !== '') {
                $out[] = trim((string) $entry);
            }
        }

        return $out;
    }

    /**
     * @param array{
     *     variant: string,
     *     is_reversed: bool,
     *     eyebrow: string,
     *     title: string,
     *     body: string,
     *     bullets: list<string>,
     *     image_url: string,
     *     video_url: string,
     *     media_alt: string,
     *     cta_label: string,
     *     cta_url: string
     * } $ctx
     */
    private function renderFallback(array $ctx): string
    {
        $e = CmsBlockSupport::esc(...);
        $media = '';
        if ($ctx['video_url'] !== '') {
            $poster = $ctx['image_url'] !== '' ? ' poster="' . $e($ctx['image_url']) . '"' : '';
            $media = '<video class="shop-media-split__video" controls muted playsinline preload="metadata"'
                . $poster . '><source src="' . $e($ctx['video_url']) . '"></video>';
        } elseif ($ctx['image_url'] !== '') {
            $media = '<img src="' . $e($ctx['image_url']) . '" alt="' . $e($ctx['media_alt'])
                . '" width="720" height="540" loading="lazy" class="shop-media-split__img">';
        }
        $bulletsHtml = '';
        foreach ($ctx['bullets'] as $b) {
            $bulletsHtml .= '<li>' . $e($b) . '</li>';
        }
        $revCls = $ctx['is_reversed'] ? ' shop-media-split--reversed' : '';

        $eyebrowHtml = $ctx['eyebrow'] !== ''
            ? '<span class="shop-section-head__eyebrow">' . $e($ctx['eyebrow']) . '</span>'
            : '';

        return '<section class="shop-media-split shop-media-split--' . $e($ctx['variant']) . $revCls . '">'
            . '<div class="shop-media-split__grid">'
            . '<div class="shop-media-split__media">' . $media . '</div>'
            . '<div class="shop-media-split__copy">'
            . $eyebrowHtml
            . ($ctx['title'] !== '' ? '<h3 class="shop-media-split__title">' . $e($ctx['title']) . '</h3>' : '')
            . ($ctx['body'] !== '' ? '<p class="shop-media-split__body">' . $e($ctx['body']) . '</p>' : '')
            . ($bulletsHtml !== '' ? '<ul class="shop-media-split__bullets">' . $bulletsHtml . '</ul>' : '')
            . ($ctx['cta_label'] !== '' ? '<a href="' . $e($ctx['cta_url']) . '" class="shop-btn shop-btn--primary">'
                . $e($ctx['cta_label']) . '</a>' : '')
            . '</div></div></section>';
    }
}
