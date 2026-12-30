<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\HomeMerchandisingTabs\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\Product;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Modular Home Merchandising Tabs Page Plugin (`home_merchandising_tabs`)
 * rendering Featured / New Arrivals / Bestsellers / Promotions tabs for `home-main`.
 */
final readonly class HomeMerchandisingTabsWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'carousel', 'grid'];

    public function __construct(
        private ?CmsCatalogService $catalogService = null,
        private TierVisibilityAccessPolicy $viewAccessPolicy = new TierVisibilityAccessPolicy(),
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
        $limit = max(1, min(16, (int) ($options['limit'] ?? 8)));
        $locale = CmsBlockSupport::locale($options);
        $base = CmsBlockSupport::shopBase($options);
        $tabs = $this->resolveTabs($options, $limit, $locale, $base);
        if ($tabs === []) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $widgetId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($options['widget_id'] ?? 'homeMerchWidget'))
            ?: 'homeMerchWidget';
        $eyebrow = trim((string) ($options['eyebrow'] ?? CmsBlockSupport::t(
            $this->translator,
            'home_merch_eyebrow',
            'Curated assortment',
            [],
            $locale,
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'home_merch_title',
            'Featured products',
            [],
            $locale,
        )));
        $cardTemplate = $this->twig !== null && $this->twig->getLoader()->exists('cms/partials/_product_card.twig')
            ? 'cms/partials/_product_card.twig'
            : '';

        return $this->renderPluginTemplate(
            'home_merchandising_tabs',
            [
                'variant'       => $variant,
                'widget_id'     => $widgetId,
                'eyebrow'       => $eyebrow,
                'title'         => $title,
                'tabs'          => $tabs,
                'shop_base'     => $base,
                'card_template' => $cardTemplate,
            ],
            'cms/plugins/home_merchandising_tabs.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{
     *     key: string,
     *     label: string,
     *     products: list<Product>,
     *     normalized_items: list<array{name: string, href: string, price: string}>
     * }>
     */
    private function resolveTabs(array $options, int $limit, string $locale, string $base): array
    {
        $visitorCtx = CmsBlockSupport::visitorContext($options);
        $definitions = [
            'featured'    => [
                'opt'   => 'featured_products',
                'label' => CmsBlockSupport::t($this->translator, 'home_merch_featured', 'Featured', [], $locale),
                'sort'  => null,
            ],
            'newest'      => [
                'opt'   => 'newest_products',
                'label' => CmsBlockSupport::t($this->translator, 'home_merch_new', 'New arrivals', [], $locale),
                'sort'  => 'newest',
            ],
            'bestsellers' => [
                'opt'   => 'bestseller_products',
                'label' => CmsBlockSupport::t($this->translator, 'home_merch_bestsellers', 'Bestsellers', [], $locale),
                'sort'  => 'bestsellers',
            ],
            'promotions'  => [
                'opt'   => 'promo_products',
                'label' => CmsBlockSupport::t($this->translator, 'home_merch_promotions', 'Promotions', [], $locale),
                'sort'  => 'price_asc',
            ],
        ];

        $allCats = $this->catalogService !== null ? $this->catalogService->getAllCategories() : [];
        $tabs = [];
        foreach ($definitions as $key => $def) {
            $items = $this->extractProductList($options[$def['opt']] ?? null);
            if ($items === [] && $this->catalogService !== null) {
                $items = $key === 'featured'
                    ? $this->catalogService->getFeaturedProducts($limit)
                    : $this->catalogService->getActiveProducts(sortBy: (string) $def['sort'], limit: $limit);
            }
            if ($items !== [] && $this->catalogService !== null) {
                $items = $this->catalogService->filterProductsByCategoryAccess(
                    $items,
                    $allCats,
                    $this->viewAccessPolicy,
                    $visitorCtx,
                );
            }
            $sliced = array_slice($items, 0, $limit);
            if ($sliced !== []) {
                $tabs[] = [
                    'key'              => $key,
                    'label'            => $def['label'],
                    'products'         => $sliced,
                    'normalized_items' => $this->normalizeTabItems($sliced, $base, $locale),
                ];
            }
        }

        return $tabs;
    }

    /**
     * @param list<Product> $products
     * @return list<array{name: string, href: string, price: string}>
     */
    private function normalizeTabItems(array $products, string $base, string $locale): array
    {
        $normalized = [];
        foreach ($products as $p) {
            $normalized[] = [
                'name'  => $p->productName,
                'href'  => $base . '/p/' . rawurlencode($p->slug),
                'price' => CmsBlockSupport::formatPrice($p->salesPriceGross, $p->currency, $locale),
            ];
        }

        return $normalized;
    }

    /** @return list<Product> */
    private function extractProductList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $entry) {
            if ($entry instanceof Product) {
                $out[] = $entry;
            }
        }

        return $out;
    }
}
