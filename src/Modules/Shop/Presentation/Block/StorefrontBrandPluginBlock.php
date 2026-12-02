<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Atomic Storefront Brand Logo UI Plugin Block (`brand` position in Tier 4 `shop`).
 *
 * Reads merchant logo from `StorefrontConfigService` / `sf_cfg` (backed by Shop Organizational Structure
 * `s_mod_structure_records`) via overrideable `shop/blocks/storefront_brand.twig`. Renders a single
 * proportional `<img>` when light/dark URLs match (e.g. Structure logo), or a dual-theme pair otherwise.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class StorefrontBrandPluginBlock extends AbstractConfigurablePluginBlock
{
    public function __construct(
        private ?StorefrontConfigService $configService = null,
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact', 'wcag'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $cfg = $this->resolveConfig($options);
        $brandTitle = $this->firstNonEmpty($cfg['display_company_name'] ?? null, $options['app_name'] ?? null)
            ?: 'Ammonly Store';

        $rawSingle = $this->firstNonEmpty($cfg['logo_url'] ?? null, $options['logo_url'] ?? null);
        $rawDark = $this->firstNonEmpty($cfg['logo_dark_url'] ?? null, $options['logo_dark'] ?? null, $rawSingle);
        $rawLight = $this->firstNonEmpty($cfg['logo_light_url'] ?? null, $options['logo_light'] ?? null, $rawSingle);

        $logoDark = SafeStorefrontUrlFilter::sanitize($rawDark, StorefrontConfigService::DEFAULT_LOGO_ON_DARK);
        $logoLight = SafeStorefrontUrlFilter::sanitize($rawLight, StorefrontConfigService::DEFAULT_LOGO_ON_LIGHT);
        $isSingleLogo = $logoDark === $logoLight;
        $rawBase = array_key_exists('base_path', $options) ? (string) $options['base_path'] : '/shop';
        $href = trim($rawBase) === '' ? '/' : SafeStorefrontUrlFilter::sanitize($rawBase, '/shop');

        $viewData = [
            'variant'        => $variant,
            'brand_title'    => $brandTitle,
            'logo_url'       => $logoLight,
            'logo_dark'      => $logoDark,
            'logo_light'     => $logoLight,
            'is_single_logo' => $isSingleLogo,
            'href'           => $href,
            'is_wcag'        => $this->isWcag($options) || $variant === 'wcag',
        ];

        $rendered = $this->renderBlockTemplate('shop/blocks/storefront_brand.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($href, $brandTitle, $variant, $logoDark, $logoLight, $isSingleLogo);
    }

    private function renderFallbackHtml(
        string $href,
        string $brandTitle,
        string $variant,
        string $logoDark,
        string $logoLight,
        bool $isSingleLogo,
    ): string {
        $titleEsc = $this->esc($brandTitle);
        $hrefEsc = $this->esc($href);
        $imgH = $variant === 'compact' ? '30' : '38';
        $open = sprintf(
            '<a class="navbar-brand shop-header-brand d-inline-flex align-items-center ammonly-plugin-shop-brand" '
            . 'href="%s" aria-label="%s">',
            $hrefEsc,
            $titleEsc
        );

        if ($isSingleLogo) {
            return $open . sprintf(
                '<img src="%s" height="%s" alt="%s" class="shop-brand-logo shop-brand-logo--single"></a>',
                $this->esc($logoLight),
                $imgH,
                $titleEsc
            );
        }

        return $open . sprintf(
            '<img src="%s" width="206" height="%s" alt="%s" class="shop-brand-logo shop-logo-on-dark">'
            . '<img src="%s" width="206" height="%s" alt="%s" class="shop-brand-logo shop-logo-on-light"></a>',
            $this->esc($logoDark),
            $imgH,
            $titleEsc,
            $this->esc($logoLight),
            $imgH,
            $titleEsc
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function resolveConfig(array $options): array
    {
        $fromService = $this->configService !== null
            ? [
                'display_company_name' => $this->configService->displayCompanyName(),
                'logo_url'             => $this->configService->logoUrl(),
                'logo_dark_url'        => $this->configService->logoDarkUrl(),
                'logo_light_url'       => $this->configService->logoLightUrl(),
            ]
            : [];

        if (isset($options['storefront_config']) && is_array($options['storefront_config'])) {
            return array_merge($fromService, $options['storefront_config']);
        }

        return $fromService;
    }

    private function firstNonEmpty(mixed ...$candidates): string
    {
        foreach ($candidates as $candidate) {
            if (is_scalar($candidate)) {
                $clean = trim((string) $candidate);
                if ($clean !== '') {
                    return $clean;
                }
            }
        }

        return '';
    }
}
