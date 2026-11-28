<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Lightweight Email CSS Inliner Service.
 *
 * Converts global CSS stylesheets and <style> declarations into inline
 * style attributes on HTML tags for email client rendering fidelity.
 *
 * @package App\Core\Template\Application\Service
 */
final class CssInlinerService
{
    /**
     * Inlines CSS stylesheet into HTML body elements.
     *
     * @param string $htmlBody   HTML document content.
     * @param string $cssContent Additional CSS rules to inline.
     * @return string Inlined HTML document.
     */
    public function inline(string $htmlBody, string $cssContent = ''): string
    {
        $allCss = $cssContent;

        if (preg_match_all('/<style\b[^>]*>(.*?)<\/style>/is', $htmlBody, $matches)) {
            foreach ($matches[1] as $styleBlock) {
                $allCss .= "\n" . $styleBlock;
            }
        }

        $rules = $this->parseCssRules($allCss);
        if ($rules === []) {
            return $htmlBody;
        }

        $inlinedHtml = $htmlBody;
        foreach ($rules as $selector => $declaration) {
            $inlinedHtml = $this->applyRuleToHtml($inlinedHtml, $selector, $declaration);
        }

        return (string)preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $inlinedHtml);
    }

    /**
     * Parses CSS text into associative map of selector => style declaration string.
     *
     * @param string $css Raw CSS stylesheet.
     * @return array<string, string> Map of selector to style attributes.
     */
    private function parseCssRules(string $css): array
    {
        $cleanCss = (string)preg_replace('/\/\*.*?\*\//s', '', $css);
        $rules = [];

        if (preg_match_all('/([^{]+)\{([^}]+)\}/s', $cleanCss, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $selector = trim($match[1]);
                $declarations = trim(preg_replace('/\s+/', ' ', $match[2]));
                if ($selector !== '' && $declarations !== '') {
                    $rules[$selector] = $declarations;
                }
            }
        }

        return $rules;
    }

    /**
     * Applies declaration to simple class, tag, or ID selectors in HTML string.
     *
     * @param string $html        Target HTML markup.
     * @param string $selector    CSS selector string.
     * @param string $declaration CSS style rule string.
     * @return string Transformed HTML markup.
     */
    private function applyRuleToHtml(string $html, string $selector, string $declaration): string
    {
        if (str_starts_with($selector, '.')) {
            $className = preg_quote(substr($selector, 1), '/');
            return (string)preg_replace_callback(
                '/<([a-z0-9]+)([^>]*?)class=(["\'])([^"\']*?\b' . $className . '\b[^"\']*?)\3([^>]*?)>/i',
                static function (array $m) use ($declaration): string {
                    $existingStyle = '';
                    if (preg_match('/style=(["\'])(.*?)\1/i', $m[0], $sm)) {
                        $existingStyle = rtrim($sm[2], '; ') . '; ';
                    }
                    $newStyle = 'style="' . htmlspecialchars($existingStyle . $declaration, ENT_QUOTES, 'UTF-8') . '"';
                    if ($existingStyle !== '') {
                        return (string)preg_replace('/style=(["\']).*?\1/i', $newStyle, $m[0]);
                    }
                    return '<' . $m[1] . $m[2] . 'class=' . $m[3] . $m[4] . $m[3] . ' ' . $newStyle . $m[5] . '>';
                },
                $html
            );
        }

        return $html;
    }
}
