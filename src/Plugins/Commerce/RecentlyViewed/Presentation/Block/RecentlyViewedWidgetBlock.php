<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\RecentlyViewed\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\Product;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Recently Viewed Products horizontal scroll-snap carousel Page Plugin (`recently_viewed`).
 */
final readonly class RecentlyViewedWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'carousel', 'compact'];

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
        $products = $this->resolveProducts($options, $limit);
        if ($products === []) {
            return '';
        }

        $variant = $this->resolveVariant($options, 'carousel');
        $locale = CmsBlockSupport::locale($options);
        $base = CmsBlockSupport::shopBase($options);
        $eyebrow = trim((string) ($options['eyebrow'] ?? CmsBlockSupport::t(
            $this->translator,
            'recently_viewed_eyebrow',
            'Continue browsing',
            [],
            $locale,
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'recently_viewed_title',
            'Recently viewed',
            [],
            $locale,
        )));

        $cardTemplate = $this->twig !== null && $this->twig->getLoader()->exists('cms/partials/_product_card.twig')
            ? 'cms/partials/_product_card.twig'
            : '';

        $normalized = [];
        foreach ($products as $p) {
            $normalized[] = [
                'name'      => $p->productName,
                'href'      => $base . '/p/' . rawurlencode($p->slug),
                'image_url' => $p->primaryImageUrl(),
                'price'     => CmsBlockSupport::formatPrice($p->salesPriceGross, $p->currency, $locale),
            ];
        }

        return $this->renderPluginTemplate(
            'recently_viewed',
            [
                'variant'          => $variant,
                'eyebrow'          => $eyebrow,
                'title'            => $title,
                'products'         => $products,
                'normalized_items' => $normalized,
                'shop_base'        => $base,
                'card_template'    => $cardTemplate,
            ],
            'cms/plugins/recently_viewed.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return list<Product>
     */
    private function resolveProducts(array $options, int $limit): array
    {
        $candidates = $this->collectCandidateProducts($options, $limit);
        if ($candidates === []) {
            return [];
        }
        if ($this->catalogService !== null) {
            $candidates = $this->catalogService->filterProductsByCategoryAccess(
                $candidates,
                $this->catalogService->getAllCategories(),
                $this->viewAccessPolicy,
                CmsBlockSupport::visitorContext($options),
            );
        }

        return array_slice($candidates, 0, $limit);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<Product>
     */
    private function collectCandidateProducts(array $options, int $limit): array
    {
        if (isset($options['products']) && is_array($options['products'])) {
            return array_values(array_filter($options['products'], static fn(mixed $p): bool => $p instanceof Product));
        }
        if (!isset($options['product_ids']) || !is_array($options['product_ids']) || $this->catalogService === null) {
            return [];
        }
        $foundList = [];
        foreach (array_slice($options['product_ids'], 0, $limit) as $rawId) {
            $id = (int) $rawId;
            $found = $id > 0 ? $this->catalogService->getProduct($id) : null;
            if ($found !== null) {
                $foundList[] = $found;
            }
        }

        return $foundList;
    }
}
