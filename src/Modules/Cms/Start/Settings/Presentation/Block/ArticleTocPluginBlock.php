<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\HeadingAnchorInjector;
use App\Core\Layout\Domain\Contract\BlockInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Automatic Article Table of Contents (TOC) CMS Plugin Block across all tiers (`1..N`).
 *
 * Extracts semantic H2 and H3 headings from article content, injects anchor IDs when needed,
 * localizes headings via `TranslatorInterface`, and emits `data-toc-*` attributes consumed by
 * `public/assets/js/cms-toc-navigator.js` (ScrollSpy, reading progress, and section switcher).
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class ArticleTocPluginBlock implements BlockInterface
{
    private const array ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
    private const array ALLOWED_MODES = ['scroll', 'sections'];

    public function __construct(private ?TranslatorInterface $translator = null)
    {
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
        $fallbackTitle = $this->translate('cms_table_of_contents', 'On this page', $locale);
        $effectiveTitle = $rawTitle !== '' ? $rawTitle : $fallbackTitle;
        $safeTitle = htmlspecialchars($effectiveTitle, ENT_QUOTES, 'UTF-8');

        $rawTag = strtolower((string) ($options['heading_tag'] ?? 'h2'));
        $tag = in_array($rawTag, self::ALLOWED_HEADING_TAGS, true) ? $rawTag : 'h2';
        $variant = strtolower((string) ($options['display_variant'] ?? $options['variant'] ?? 'card'));
        $mode = strtolower(trim((string) ($options['default_mode'] ?? 'scroll')));
        $effMode = in_array($mode, self::ALLOWED_MODES, true) ? $mode : 'scroll';
        $showProgress = !isset($options['show_progress']) || (int) $options['show_progress'] !== 0;
        $collapsible = !isset($options['collapsible_subheadings']) || (int) $options['collapsible_subheadings'] !== 0;

        $listHtml = '';
        foreach ($headings as $heading) {
            $id = htmlspecialchars($heading['id'], ENT_QUOTES, 'UTF-8');
            $text = htmlspecialchars($heading['text'], ENT_QUOTES, 'UTF-8');
            $level = $heading['level'];
            $indentClass = $level >= 3 ? ' ps-3 small' : ' fw-semibold';
            $listHtml .= sprintf(
                '<li class="py-1%s" data-toc-level="%d"><a href="#%s" class="shop-tree-link text-body '
                . 'text-decoration-none d-inline-flex align-items-center gap-2 px-2 py-1 rounded-2">'
                . '<i class="bi bi-hash text-info small" aria-hidden="true"></i><span>%s</span></a></li>',
                $indentClass,
                $level,
                $id,
                $text
            );
        }

        $boxClass = match ($variant) {
            'inline'  => 'shop-surface-inset rounded-4 p-3 mb-4',
            'compact' => 'card shop-surface-card border p-2.5 rounded-3 mb-3 small',
            default   => 'card shop-surface-card border-0 p-3 rounded-4 mb-4',
        };
        $headerHtml = $showTitle
            ? sprintf(
                '<%s class="h6 fw-bold text-uppercase tracking-wide text-body-secondary mb-2">'
                . '<i class="bi bi-list-nested me-2 text-info" aria-hidden="true"></i>%s</%s>',
                $tag,
                $safeTitle,
                $tag
            )
            : '';

        return sprintf(
            '<nav aria-label="%s" class="cms-plugin-toc %s" data-toc-mode="%s" '
            . 'data-toc-progress="%d" data-toc-collapsible="%d">'
            . '%s<ol class="list-unstyled mb-0">%s</ol></nav>',
            $safeTitle,
            $boxClass,
            $effMode,
            $showProgress ? 1 : 0,
            $collapsible ? 1 : 0,
            $headerHtml,
            $listHtml
        );
    }

    /**
     * Injects deterministic anchor IDs into `<h2>` and `<h3>` tags and returns both modified HTML and heading list.
     *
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

    private function translate(string $key, string $fallback, string $locale): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $cleanLoc = $locale !== '' && $locale !== '*' ? $locale : null;
        $out = $this->translator->translate($key, [], 'cms', $cleanLoc);

        return ($out !== '' && $out !== $key) ? $out : $fallback;
    }
}
