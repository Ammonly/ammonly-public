<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\FeaturedProducts\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\Product;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;

/**
 * Featured Products Storefront Page Plugin (`default`|`grid`|`carousel`|`compact`|`card`).
 */
final readonly class FeaturedProductsWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'grid', 'carousel', 'compact', 'card'];

    public function __construct(
        private ?CmsCatalogService $catalogService = null,
        private TierVisibilityAccessPolicy $viewAccessPolicy = new TierVisibilityAccessPolicy(),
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
        $limit = max(1, min(24, (int) ($options['limit'] ?? 4)));
        $columns = max(1, min(4, (int) ($options['columns'] ?? 4)));
        $variant = $this->resolveVariant($options);
        $title = trim((string) ($options['title'] ?? 'Featured Products'));
        $base = CmsBlockSupport::shopBase($options);
        $locale = CmsBlockSupport::locale($options);
        $visitorCtx = CmsBlockSupport::visitorContext($options);

        $products = $this->resolveProducts($visitorCtx, $limit);
        if ($products === []) {
            return '';
        }

        return $this->renderPluginTemplate(
            'featured_products',
            [
                'title'             => $title,
                'variant'           => $variant,
                'columns'           => $columns,
                'products'          => $products,
                'normalized_items'  => $this->normalizeProducts($products, $base, $locale),
                'shop_base'         => $base,
                'card_template'     => $this->resolveCardTemplate($options),
                'wrapped_by_chrome' => CmsBlockSupport::isWrappedByChrome($options),
            ],
            'cms/plugins/featured_products.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param list<Product> $products
     * @return list<array{name: string, href: string, image_url: string, price: string}>
     */
    private function normalizeProducts(array $products, string $base, string $locale): array
    {
        $items = [];
        foreach ($products as $p) {
            $items[] = [
                'name'      => $p->productName,
                'href'      => $base . '/p/' . rawurlencode($p->slug),
                'image_url' => $p->primaryImageUrl(),
                'price'     => CmsBlockSupport::formatPrice($p->salesPriceGross, $p->currency, $locale),
            ];
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return list<Product>
     */
    private function resolveProducts(array $visitorCtx, int $limit): array
    {
        if ($this->catalogService === null) {
            return [];
        }
        $allCategories = $this->catalogService->getAllCategories();
        $visible = $this->catalogService->filterProductsByCategoryAccess(
            $this->catalogService->getFeaturedProducts($limit),
            $allCategories,
            $this->viewAccessPolicy,
            $visitorCtx,
        );

        return array_slice($visible, 0, $limit);
    }

    /** @param array<string, mixed> $options */
    private function resolveCardTemplate(array $options): string
    {
        if ($this->twig === null) {
            return '';
        }
        $themeKey = preg_replace('/[^a-z0-9_\-]/i', '', (string) ($options['theme_key'] ?? '')) ?: '';
        $defaultCard = 'cms/partials/_product_card.twig';
        $themeCard = $themeKey !== ''
            ? str_replace('cms/', 'cms/themes/' . $themeKey . '/', $defaultCard)
            : '';
        $candidates = $themeCard !== '' ? [$themeCard, $defaultCard] : [$defaultCard];
        foreach ($candidates as $tpl) {
            if ($this->twig->getLoader()->exists($tpl)) {
                return $tpl;
            }
        }

        return '';
    }
}
