<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\CustomHtml\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Application\Service\CmsTokenResolver;
use Twig\Environment as TwigEnvironment;
use Twig\Markup;

/**
 * Unified Custom HTML Page Plugin across all tiers (`panel`, `workspace`, `cms`).
 *
 * Sanitizes untrusted rich-text HTML through `HtmlSanitizerService::sanitizeRichText()`
 * and resolves allowlisted `{{ store.* }}` tokens via `CmsTokenResolver`.
 */
final readonly class CustomHtmlWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'card', 'compact'];

    public function __construct(
        private ?CmsConfigService $configService = null,
        private ?CmsTokenResolver $tokenResolver = null,
        ?TwigEnvironment $twig = null,
    ) {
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
        $rawHtml = trim((string) ($options['content_html'] ?? ''));
        if ($rawHtml === '') {
            $rawHtml = (string) ($options['html'] ?? $options['content'] ?? '');
        }
        $sanitizedRaw = HtmlSanitizerService::sanitizeRichText($rawHtml);
        $resolver = $this->tokenResolver ?? new CmsTokenResolver($this->configService);
        $sanitizedHtml = $resolver->resolve($sanitizedRaw);
        $showTitle = (bool) ($options['show_title'] ?? true);
        $title = $showTitle && isset($options['title']) ? trim((string) $options['title']) : '';
        $chrome = (string) ($options['chrome'] ?? 'card');

        if ($sanitizedHtml === '' && $title === '') {
            return '';
        }

        $wrappedByChrome = isset($options['register_companion']) && $chrome !== '' && $chrome !== 'inherited';

        return $this->renderPluginTemplate(
            'custom_html',
            [
                'variant'           => $this->resolveVariant($options),
                'chrome'            => $chrome,
                'title'             => $title,
                'wrapped_by_chrome' => $wrappedByChrome,
                'sanitized_html'    => new Markup($sanitizedHtml, 'UTF-8'),
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
