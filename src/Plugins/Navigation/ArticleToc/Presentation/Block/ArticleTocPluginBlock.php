<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Navigation\ArticleToc\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Application\Service\HeadingAnchorInjector;
use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Automatic Article Table of Contents (TOC) CMS Page Plugin.
 */
final readonly class ArticleTocPluginBlock extends AbstractConfigurablePluginBlock
{
    private const array ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
    private const array ALLOWED_MODES = ['scroll', 'sections'];

    public function __construct(?TranslatorInterface $translator = null, ?TwigEnvironment $twig = null)
    {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['card', 'default', 'inline', 'compact'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        /** @var list<array{id: string, text: string, level: int}> $headings */
        $headings = is_array($options['headings'] ?? null)
            ? $options['headings']
            : self::extractHeadings((string) ($options['content_html'] ?? $options['content'] ?? ''));

        $minHeadings = isset($options['min_headings']) ? max(1, (int) $options['min_headings']) : 1;
        if (count($headings) < $minHeadings) {
            return '';
        }

        $showTitle = !isset($options['show_title']) || (bool) $options['show_title'];
        $rawTitle = trim((string) ($options['title'] ?? ''));
        $locale = (string) ($options['language_code'] ?? '');
        $fallbackTitle = $this->translateWithLocale('cms_table_of_contents', 'On this page', $locale);
        $effectiveTitle = $rawTitle !== '' ? $rawTitle : $fallbackTitle;

        $rawTag = strtolower((string) ($options['heading_tag'] ?? 'h2'));
        $tag = in_array($rawTag, self::ALLOWED_HEADING_TAGS, true) ? $rawTag : 'h2';
        $variant = strtolower((string) ($options['display_variant'] ?? $options['variant'] ?? 'card'));
        $mode = strtolower(trim((string) ($options['default_mode'] ?? 'scroll')));
        $effMode = in_array($mode, self::ALLOWED_MODES, true) ? $mode : 'scroll';
        $showProgress = !isset($options['show_progress']) || (int) $options['show_progress'] !== 0;
        $collapsible = !isset($options['collapsible_subheadings']) || (int) $options['collapsible_subheadings'] !== 0;

        $boxClass = match ($variant) {
            'inline'  => 'shop-surface-inset rounded-4 p-3 mb-4',
            'compact' => 'card shop-surface-card border p-2.5 rounded-3 mb-3 small',
            default   => 'card shop-surface-card border-0 p-3 rounded-4 mb-4',
        };

        return $this->renderPluginTemplate(
            'article_toc',
            [
                'variant'       => $variant,
                'title'         => $effectiveTitle,
                'show_title'    => $showTitle,
                'heading_tag'   => $tag,
                'box_class'     => $boxClass,
                'toc_mode'      => $effMode,
                'toc_progress'  => $showProgress ? 1 : 0,
                'collapsible'   => $collapsible ? 1 : 0,
                'headings'      => $headings,
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @return array{html: string, headings: list<array{id: string, text: string, level: int}>}
     */
    public static function injectHeadingAnchors(string $html): array
    {
        return HeadingAnchorInjector::inject($html);
    }

    /**
     * @return list<array{id: string, text: string, level: int}>
     */
    public static function extractHeadings(string $html): array
    {
        return HeadingAnchorInjector::extractHeadings($html);
    }

    private function translateWithLocale(string $key, string $fallback, string $locale): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $cleanLoc = $locale !== '' && $locale !== '*' ? $locale : null;
        $out = $this->translator->translate($key, [], 'cms', $cleanLoc);

        return ($out !== '' && $out !== $key) ? $out : $fallback;
    }
}
