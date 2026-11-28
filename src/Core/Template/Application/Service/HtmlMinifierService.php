<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enterprise HTML Minifier Service.
 *
 * Optimizes HTML payloads by stripping redundant whitespace, collapsing blank lines,
 * and removing non-essential comments while strictly preserving pre, code, textarea,
 * script, and style blocks intact.
 *
 * @package App\Core\Template\Application\Service
 */
final readonly class HtmlMinifierService
{
    private const int MAX_MINIFY_BYTES = 262144;
    private const string BLOCK_TAGS = 'html|head|body|title|meta|link|style|script|header|footer|nav|aside|'
        . 'main|section|article|h1|h2|h3|h4|h5|h6|p|blockquote|ul|ol|li|table|thead|tbody|tfoot|tr|th|td|'
        . 'div|form|fieldset|legend|hr';

    /**
     * Minifies an HTML markup string while skipping multi-copy regex allocation above 256 KB.
     *
     * @param string $html Raw HTML content.
     * @return string Minified HTML content.
     */
    public function minify(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        if (strlen($html) > self::MAX_MINIFY_BYTES) {
            return trim($html);
        }

        $placeholders = [];
        $protected = $this->protectRawBlocks($html, $placeholders);

        // Strip non-conditional HTML comments using unrolled zero-backtracking pattern
        $stripped = preg_replace(
            '/<!--(?!\s*(?:\[if [^\]]+]|<!|>))[^-]*(?:-(?!->)[^-]*)*-->/',
            '',
            $protected
        ) ?? $protected;
        unset($protected);

        // Eliminate redundant spacing surrounding block-level tags
        $blockTags = self::BLOCK_TAGS;
        $tightened = preg_replace('/>\s+(<\/?(?:' . $blockTags . ')\b[^>]*>)/i', '>$1', $stripped) ?? $stripped;
        unset($stripped);
        $tightened = preg_replace('/(<\/?(?:' . $blockTags . ')\b[^>]*>)\s+</i', '$1<', $tightened) ?? $tightened;

        // Collapse multiple contiguous whitespace characters into single space
        $collapsed = preg_replace('/\s{2,}/', ' ', $tightened) ?? $tightened;
        unset($tightened);

        // Restore protected raw content blocks
        if ($placeholders !== []) {
            $collapsed = strtr($collapsed, $placeholders);
        }
        unset($placeholders);

        return trim($collapsed);
    }

    /**
     * Extracts and protects tags where whitespace and content formatting must be preserved.
     *
     * @param string $html Target HTML.
     * @param array<string, string> $placeholders Placeholder map passed by reference.
     * @return string Protected HTML with placeholder tokens.
     */
    private function protectRawBlocks(string $html, array &$placeholders): string
    {
        $pattern = '/<(textarea|pre|code|script|style)\b[^>]*>[^<]*(?:<(?!\/\\1\b)[^<]*)*<\/\\1>/i';
        do {
            $nonce = bin2hex(random_bytes(16));
            $prefix = '@@@AMMONLY_BLK_' . $nonce . '_';
        } while (str_contains($html, $prefix));

        return preg_replace_callback(
            $pattern,
            static function (array $matches) use (&$placeholders, $prefix): string {
                $token = $prefix . count($placeholders) . '@@@';
                $placeholders[$token] = $matches[0];
                return $token;
            },
            $html
        ) ?? $html;
    }
}
