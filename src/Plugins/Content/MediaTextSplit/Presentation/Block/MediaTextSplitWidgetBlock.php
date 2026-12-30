<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\MediaTextSplit\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;

/**
 * Reversible 50/50 Media (Image or Local Video) + Copy + CTA Split Page Plugin (`media_text_split`).
 */
final readonly class MediaTextSplitWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'reversed', 'card'];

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

        return $this->renderPluginTemplate(
            'media_text_split',
            [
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
            ],
            'cms/plugins/media_text_split.twig',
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
        foreach ($raw as $entry) {
            if (is_scalar($entry) && trim((string) $entry) !== '') {
                $out[] = trim((string) $entry);
            }
        }

        return $out;
    }
}
