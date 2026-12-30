<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\Testimonials\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Accessible Customer Testimonials & Reviews Carousel/Grid Page Plugin (`testimonials`)
 * using Design System v2 `.shop-stars` (`data-value="0.5..5"`).
 */
final readonly class TestimonialsWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'carousel', 'grid', 'compact'];

    public function __construct(
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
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
            $locale,
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'testimonials_title',
            'Trusted by B2B & B2C buyers',
            [],
            $locale,
        )));

        return $this->renderPluginTemplate(
            'testimonials',
            [
                'variant'     => $variant,
                'eyebrow'     => $eyebrow,
                'title'       => $title,
                'items'       => $items,
                'is_carousel' => in_array($variant, ['default', 'carousel'], true) && count($items) > 1,
            ],
            'cms/plugins/testimonials.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<mixed> $raw
     * @return list<array{
     *     author: string,
     *     role: string,
     *     quote: string,
     *     rating: float,
     *     rating_str: string,
     *     verified: bool
     * }>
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
            $ratingStr = fmod($snapped, 1.0) === 0.0
                ? (string) (int) $snapped
                : number_format($snapped, 1, '.', '');
            $out[] = [
                'author'     => $author,
                'role'       => trim((string) ($entry['role'] ?? $entry['company'] ?? '')),
                'quote'      => $quote,
                'rating'     => $snapped,
                'rating_str' => $ratingStr,
                'verified'   => !array_key_exists('verified', $entry) || (bool) $entry['verified'],
            ];
        }

        return $out;
    }
}
