<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;

/**
 * Automatic Article Table of Contents (TOC) CMS Plugin Block.
 *
 * Extracts semantic H2 and H3 headings from article content, injects anchor IDs when needed,
 * and renders a structured Table of Contents block.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class ArticleTocPluginBlock implements BlockInterface
{
    private const ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        /** @var list<array{id: string, text: string, level: int}> $headings */
        $headings = is_array($options['headings'] ?? null)
            ? $options['headings']
            : self::extractHeadings((string) ($options['content_html'] ?? $options['content'] ?? ''));

        if ($headings === []) {
            return '';
        }

        $title = htmlspecialchars((string) ($options['title'] ?? 'Table of Contents'), ENT_QUOTES, 'UTF-8');
        $rawTag = strtolower((string) ($options['heading_tag'] ?? 'h2'));
        $tag = in_array($rawTag, self::ALLOWED_HEADING_TAGS, true) ? $rawTag : 'h2';
        $variant = (string) ($options['display_variant'] ?? $options['variant'] ?? 'card');

        $listHtml = '';
        foreach ($headings as $heading) {
            $id = htmlspecialchars($heading['id'], ENT_QUOTES, 'UTF-8');
            $text = htmlspecialchars($heading['text'], ENT_QUOTES, 'UTF-8');
            $indentClass = $heading['level'] >= 3 ? ' ps-3 small' : ' fw-medium';
            $listHtml .= sprintf(
                '<li class="py-1%s"><a href="#%s" class="text-secondary text-decoration-none '
                . 'd-inline-flex align-items-center gap-2"><i class="bi bi-hash text-primary small" '
                . 'aria-hidden="true"></i><span>%s</span></a></li>',
                $indentClass,
                $id,
                $text
            );
        }

        $boxClass = $variant === 'inline'
            ? 'shop-surface-inset rounded-4 p-3 mb-4'
            : 'card shop-surface-card border-0 p-3 rounded-4 mb-4';

        return sprintf(
            '<nav aria-label="%s" class="cms-plugin-toc %s">'
            . '<%s class="h6 fw-bold text-uppercase tracking-wide text-secondary mb-2">'
            . '<i class="bi bi-list-nested me-2 text-primary" aria-hidden="true"></i>%s</%s>'
            . '<ol class="list-unstyled mb-0">%s</ol></nav>',
            $title,
            $boxClass,
            $tag,
            $title,
            $tag,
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
        if (!str_contains($html, '<h2') && !str_contains($html, '<h3')) {
            return ['html' => $html, 'headings' => []];
        }

        $headings = [];
        $index = 0;

        $modifiedHtml = (string) preg_replace_callback(
            '/<h([23])([^>]*)>(.*?)<\/h\1>/is',
            static function (array $matches) use (&$headings, &$index): string {
                $index++;
                $level = (int) $matches[1];
                $attrs = $matches[2];
                $innerHtml = $matches[3];
                $plainText = trim(html_entity_decode(strip_tags($innerHtml), ENT_QUOTES, 'UTF-8'));
                if ($plainText === '') {
                    return $matches[0];
                }

                if (preg_match('/\bid=["\']([^"\']+)["\']/i', $attrs, $idMatch) === 1) {
                    $anchorId = $idMatch[1];
                } else {
                    $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $plainText));
                    $slug = trim($slug, '-');
                    $anchorId = ($slug !== '' ? $slug : 'section') . '-' . $index;
                    $attrs .= ' id="' . htmlspecialchars($anchorId, ENT_QUOTES, 'UTF-8') . '"';
                }

                $headings[] = [
                    'id'    => $anchorId,
                    'text'  => $plainText,
                    'level' => $level,
                ];

                return sprintf('<h%d%s>%s</h%d>', $level, $attrs, $innerHtml, $level);
            },
            $html
        );

        return ['html' => $modifiedHtml, 'headings' => $headings];
    }

    /**
     * @return list<array{id: string, text: string, level: int}>
     */
    public static function extractHeadings(string $html): array
    {
        return self::injectHeadingAnchors($html)['headings'];
    }
}
