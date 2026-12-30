<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\CmsBrand\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Atomic Storefront Brand Logo Page Plugin (`brand` position in `cms`).
 */
final readonly class CmsBrandPluginBlock extends AbstractConfigurablePluginBlock
{
    public function __construct(
        private ?CmsConfigService $configService = null,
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

        $logoDark = SafeCmsUrlFilter::sanitize($rawDark, CmsConfigService::DEFAULT_LOGO_ON_DARK);
        $logoLight = SafeCmsUrlFilter::sanitize($rawLight, CmsConfigService::DEFAULT_LOGO_ON_LIGHT);
        $rawBase = array_key_exists('base_path', $options) ? (string) $options['base_path'] : '/cms';
        $href = trim($rawBase) === '' ? '/' : SafeCmsUrlFilter::sanitize($rawBase, '/cms');

        $viewData = [
            'variant'        => $variant,
            'brand_title'    => $brandTitle,
            'logo_url'       => $logoLight,
            'logo_dark'      => $logoDark,
            'logo_light'     => $logoLight,
            'is_single_logo' => $logoDark === $logoLight,
            'href'           => $href,
            'is_wcag'        => $this->isWcag($options) || $variant === 'wcag',
        ];

        return $this->renderPluginTemplate(
            'storefront_brand',
            $viewData,
            'cms/blocks/storefront_brand.twig',
            dirname(__DIR__, 2) . '/Resources/views',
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
