<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\BrandMarquee\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\CmsSupplier;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Brand & Manufacturer Logo Marquee / Strip Page Plugin (`brand_marquee`)
 * backed by `CmsCatalogService::getSuppliers()`.
 */
final readonly class BrandMarqueeWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'grid', 'compact'];

    public function __construct(
        private ?CmsCatalogService $catalogService = null,
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($twig, $translator);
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
        $limit = max(1, min(24, (int) ($options['limit'] ?? 12)));
        $base = CmsBlockSupport::shopBase($options);
        $allBrands = $this->resolveBrands($options, $base);
        if ($allBrands === []) {
            return '';
        }

        $brands = array_slice($allBrands, 0, $limit);
        $variant = $this->resolveVariant($options);
        $locale = CmsBlockSupport::locale($options);
        $eyebrow = trim((string) ($options['eyebrow'] ?? CmsBlockSupport::t(
            $this->translator,
            'brand_marquee_eyebrow',
            'Trusted partners',
            [],
            $locale,
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'brand_marquee_title',
            'Authorized brands & manufacturers',
            [],
            $locale,
        )));

        return $this->renderPluginTemplate(
            'brand_marquee',
            [
                'variant'     => $variant,
                'eyebrow'     => $eyebrow,
                'title'       => $title,
                'brands'      => $brands,
                'total_count' => count($allBrands),
                'shop_base'   => $base,
            ],
            'cms/plugins/brand_marquee.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{name: string, slug: string, logo_url: string, href: string}>
     */
    private function resolveBrands(array $options, string $base): array
    {
        $fallbackBrands = $this->catalogService !== null ? $this->catalogService->getSuppliers() : [];
        $source = isset($options['suppliers']) && is_array($options['suppliers']) && $options['suppliers'] !== []
            ? $options['suppliers']
            : $fallbackBrands;

        $out = [];
        foreach ($source as $entry) {
            if ($entry instanceof CmsSupplier) {
                $out[] = [
                    'name'     => $entry->name,
                    'slug'     => $entry->slug,
                    'logo_url' => CmsBlockSupport::sanitizeLocalMediaUrl((string) ($entry->logoUrl ?? ''), ''),
                    'href'     => $base . '/supplier/' . rawurlencode($entry->slug),
                ];
                continue;
            }
            if (!is_array($entry)) {
                continue;
            }
            $name = trim((string) ($entry['name'] ?? ''));
            $slug = trim((string) ($entry['slug'] ?? ''));
            if ($name !== '' && $slug !== '') {
                $out[] = [
                    'name'     => $name,
                    'slug'     => $slug,
                    'logo_url' => CmsBlockSupport::sanitizeLocalMediaUrl((string) ($entry['logo_url'] ?? ''), ''),
                    'href'     => $base . '/supplier/' . rawurlencode($slug),
                ];
            }
        }

        return $out;
    }
}
