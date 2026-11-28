<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Domain\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;

/**
 * Canonical Core Layout Custom HTML Widget Block.
 *
 * Sanitizes untrusted rich-text HTML through `HtmlSanitizerService::sanitizeRichText()`
 * so `<script>`, inline event handlers (`onerror=`), and `javascript:` links are stripped.
 *
 * @package App\Core\Layout\Domain\Block
 */
final readonly class CustomHtmlWidgetBlock implements BlockInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $rawHtml = (string) ($options['html'] ?? $options['content'] ?? $options['content_html'] ?? '');
        $sanitizedHtml = HtmlSanitizerService::sanitizeRichText($rawHtml);
        $showTitle = (bool) ($options['show_title'] ?? true);
        $title = $showTitle && isset($options['title']) ? trim((string) $options['title']) : '';
        $chrome = (string) ($options['chrome'] ?? 'card');

        if ($sanitizedHtml === '' && $title === '') {
            return '';
        }

        if ($chrome === 'raw' || $chrome === 'none') {
            return $sanitizedHtml;
        }

        $headerHtml = $title !== ''
            ? '<h3 class="h6 fw-bold mb-2">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h3>'
            : '';

        return '<div class="core-custom-widget card border-0 shadow-sm p-3 rounded-3 mb-3">'
            . $headerHtml
            . '<div class="core-custom-widget-body">' . $sanitizedHtml . '</div>'
            . '</div>';
    }
}
