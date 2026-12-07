<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\StorefrontPackageTemplateResolver;
use App\Core\Template\Application\Service\StorefrontPreviewTokenService;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * Twig extension registering `safe_storefront_url`, `shop_theme_template`, and `storefront_preview_token`
 * without eagerly initializing Twig's `ExtensionSet` before storefront globals are seeded.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final class SafeStorefrontUrlTwigExtension extends AbstractAttributeTwigExtension
{
    private StorefrontPackageTemplateResolver $packageResolver;
    private StorefrontPreviewTokenService $previewTokenService;

    public function __construct(
        ?StorefrontPackageTemplateResolver $packageResolver = null,
        ?StorefrontPreviewTokenService $previewTokenService = null
    ) {
        $this->packageResolver = $packageResolver ?? new StorefrontPackageTemplateResolver();
        $this->previewTokenService = $previewTokenService ?? new StorefrontPreviewTokenService();
    }

    #[AsTwigFilter('safe_storefront_url')]
    public static function sanitizeUrl(mixed $url, string $fallback = '#'): string
    {
        return SafeStorefrontUrlFilter::sanitize($url, $fallback);
    }

    #[AsTwigFunction('storefront_preview_token')]
    public function issuePreviewToken(int $templateId = 0, string $code = '*'): string
    {
        return $this->previewTokenService->sign($templateId, $code, 14400);
    }

    /**
     * Resolves a storefront template/partial against the active physical package (`shop/themes/{slug}/...`),
     * falling back cleanly to `shop/...`.
     *
     * @param array<string, mixed> $context
     */
    #[AsTwigFunction('shop_theme_template', needsContext: true)]
    public function resolveThemeTemplate(array $context, string $logicalTwigPath): string
    {
        $uiTheme = strtolower(trim((string) ($context['ui_theme'] ?? $context['shop_ui_theme'] ?? '')));
        if ($uiTheme === 'wcag') {
            return $this->packageResolver->resolve($logicalTwigPath, 'template_storefront_wcag', 'wcag-aaa');
        }

        $activeTheme = is_array($context['active_storefront_theme'] ?? null)
            ? $context['active_storefront_theme']
            : [];
        $baseStyle = is_array($context['storefront_base_style'] ?? null)
            ? $context['storefront_base_style']
            : [];
        $packageCode = is_string($activeTheme['package_code'] ?? null) ? $activeTheme['package_code'] : null;
        $parentPkg = is_string($baseStyle['parent_package_code'] ?? null) ? $baseStyle['parent_package_code'] : null;
        $preset = null;
        if (is_string($baseStyle['preset'] ?? null)) {
            $preset = $baseStyle['preset'];
        } elseif (is_string($context['shop_preset'] ?? null)) {
            $preset = $context['shop_preset'];
        }

        return $this->packageResolver->resolve($logicalTwigPath, $packageCode, $preset, $parentPkg);
    }
}
