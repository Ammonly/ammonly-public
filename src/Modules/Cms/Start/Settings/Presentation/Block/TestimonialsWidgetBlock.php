<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Accessible Customer Testimonials & Reviews Carousel/Grid Widget Block (`testimonials`)
 * using Design System v2 `.shop-stars` (`data-value="0.5..5"`).
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class TestimonialsWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'carousel', 'grid', 'compact'];

    public function __construct(
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $fallbackItems = isset($options['testimonials']) && is_array($options['testimonials'])
            ? $options['testimonials']
            : [];
        $raw = isset($options['items']) && is_array($options['items']) ? $options['items'] : $fallbackItems;
        $items = $this->normalizeItems($raw);
        if ($items === []) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $locale = CmsBlockSupport::locale($options);
        $eyebrow = trim((string) ($options['eyebrow'] ?? CmsBlockSupport::t(
            $this->translator,
            'testimonials_eyebrow',
            'Customer reviews',
            [],
            $locale
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'testimonials_title',
            'Trusted by B2B & B2C buyers',
            [],
            $locale
        )));

        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/testimonials.twig', [
            'variant' => $variant,
            'eyebrow' => $eyebrow,
            'title'   => $title,
            'items'   => $items,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($variant, $title, $items);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param array<mixed> $raw
     * @return list<array{author: string, role: string, quote: string, rating: float, verified: bool}>
     */
    private function normalizeItems(array $raw): array
    {
        $out = [];
        foreach (array_slice($raw, 0, 12) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $quote = trim((string) ($entry['quote'] ?? $entry['text'] ?? ''));
            $author = trim((string) ($entry['author'] ?? $entry['name'] ?? ''));
            if ($quote === '' || $author === '') {
                continue;
            }
            $rating = max(0.5, min(5.0, (float) ($entry['rating'] ?? 5.0)));
            $snapped = round($rating * 2.0) / 2.0;
            $out[] = [
                'author'   => $author,
                'role'     => trim((string) ($entry['role'] ?? $entry['company'] ?? '')),
                'quote'    => $quote,
                'rating'   => $snapped,
                'verified' => !array_key_exists('verified', $entry) || (bool) $entry['verified'],
            ];
        }

        return $out;
    }

    /**
     * @param list<array{author: string, role: string, quote: string, rating: float, verified: bool}> $items
     */
    private function renderFallback(string $variant, string $title, array $items): string
    {
        $e = CmsBlockSupport::esc(...);
        $cards = '';
        foreach ($items as $idx => $it) {
            $dataVal = fmod($it['rating'], 1.0) === 0.0
                ? (string) (int) $it['rating']
                : number_format($it['rating'], 1, '.', '');
            $cards .= '<article class="shop-card shop-testimonial-card" data-testimonial-item="' . $idx . '">'
                . '<div class="shop-testimonial-card__rating">'
                . '<span class="shop-stars" data-value="' . $e($dataVal) . '" role="img" '
                . 'aria-label="Rated ' . $e($dataVal) . ' out of 5"><span class="shop-stars__icons" '
                . 'aria-hidden="true"></span></span></div>'
                . '<blockquote class="shop-testimonial-card__quote">' . $e($it['quote']) . '</blockquote>'
                . '<footer class="shop-testimonial-card__author"><strong>' . $e($it['author']) . '</strong>'
                . ($it['role'] !== '' ? '<span>' . $e($it['role']) . '</span>' : '')
                . '</footer></article>';
        }
        $carouselAttr = in_array($variant, ['default', 'carousel'], true) && count($items) > 1
            ? ' data-testimonials-carousel="1"'
            : '';

        return '<section class="shop-testimonials shop-testimonials--' . $e($variant) . '"' . $carouselAttr . '>'
            . ($title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '')
            . '<div class="shop-testimonials__track" data-testimonial-track>' . $cards . '</div></section>';
    }
}
