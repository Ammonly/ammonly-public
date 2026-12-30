<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tier-agnostic heading anchor injector and Table-of-Contents heading extractor for CMS articles.
 */
final readonly class HeadingAnchorInjector
{
    /**
     * Injects deterministic anchor IDs into `<h2>` and `<h3>` tags and returns modified HTML + heading list.
     *
     * @return array{html: string, headings: list<array{id: string, text: string, level: int}>}
     */
    public static function inject(string $html): array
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
                    $slug = trim(strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $plainText)), '-');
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
        return self::inject($html)['headings'];
    }
}
