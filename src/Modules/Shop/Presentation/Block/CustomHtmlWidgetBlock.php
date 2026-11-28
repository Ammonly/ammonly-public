<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Application\Service\StorefrontTokenResolver;

/**
 * Custom HTML Widget Block inspired by Joomla 6 mod_custom with allowlisted `{{ store.* }}` token resolution.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class CustomHtmlWidgetBlock implements BlockInterface
{
    private const string CLOSE_DIV = '</div>';

    public function __construct(
        private ?StorefrontConfigService $configService = null,
        private ?StorefrontTokenResolver $tokenResolver = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $rawHtml = trim((string) ($options['content_html'] ?? ''));
        if ($rawHtml === '') {
            $rawHtml = (string) ($options['html'] ?? $options['content'] ?? '');
        }
        $sanitizedRaw = HtmlSanitizerService::sanitizeRichText($rawHtml);
        $resolver = $this->tokenResolver ?? new StorefrontTokenResolver($this->configService);
        $sanitizedHtml = $resolver->resolve($sanitizedRaw);
        $showTitle = (bool) ($options['show_title'] ?? true);
        $title = $showTitle && isset($options['title']) ? trim((string) $options['title']) : '';
        $chrome = (string) ($options['chrome'] ?? 'card');

        if ($sanitizedHtml === '' && $title === '') {
            return '';
        }
        if ($chrome === 'raw' || $chrome === 'none') {
            return $sanitizedHtml;
        }

        $bodyHtml = '<div class="shop-custom-widget-body">' . $sanitizedHtml . self::CLOSE_DIV;
        $headerHtml = $title !== ''
            ? '<h3 class="h6 fw-bold shop-text-heading mb-2">'
                . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h3>'
            : '';

        return (isset($options['register_companion']) && $chrome !== '' && $chrome !== 'inherited')
            ? $bodyHtml
            : '<div class="shop-custom-widget card shop-surface-card border-0 p-3 rounded-4 mb-3">'
                . $headerHtml . $bodyHtml . self::CLOSE_DIV;
    }
}
