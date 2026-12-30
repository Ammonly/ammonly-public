<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\LookbookHotspots\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\Category;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Interactive Accessible Lookbook Hotspots ("Shop the Look") Page Plugin (`lookbook_hotspots`).
 * Snaps pin coordinates to 5% CSS step classes (`shop-hs-x-*` / `shop-hs-y-*`) for strict zero inline `style=`.
 */
final readonly class LookbookHotspotsWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'card'];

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
        $imageUrl = CmsBlockSupport::sanitizeLocalMediaUrl((string) ($options['image_url'] ?? ''), '');
        $base = CmsBlockSupport::shopBase($options);
        $locale = CmsBlockSupport::locale($options);
        $hotspots = $imageUrl !== '' ? $this->normalizeHotspots($options, $base, $locale) : [];
        if ($imageUrl === '' || $hotspots === []) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $widgetId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($options['widget_id'] ?? 'shop-lookbook'))
            ?: 'shop-lookbook';
        $eyebrow = trim((string) ($options['eyebrow'] ?? CmsBlockSupport::t(
            $this->translator,
            'lookbook_eyebrow',
            'Shop the look',
            [],
            $locale,
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'lookbook_title',
            'Featured setup',
            [],
            $locale,
        )));
        $imageAlt = trim((string) ($options['image_alt'] ?? $title));

        return $this->renderPluginTemplate(
            'lookbook_hotspots',
            [
                'variant'   => $variant,
                'widget_id' => $widgetId,
                'eyebrow'   => $eyebrow,
                'title'     => $title,
                'image_url' => $imageUrl,
                'image_alt' => $imageAlt,
                'hotspots'  => $hotspots,
            ],
            'cms/plugins/lookbook_hotspots.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{id: string, x_step: int, y_step: int, title: string, price: string, url: string}>
     */
    private function normalizeHotspots(array $options, string $base, string $locale): array
    {
        $raw = isset($options['hotspots']) && is_array($options['hotspots']) ? $options['hotspots'] : [];
        $visitorCtx = CmsBlockSupport::visitorContext($options);
        $allCats = $this->catalogService !== null ? $this->catalogService->getAllCategories() : [];
        $out = [];

        foreach (array_slice($raw, 0, 10) as $idx => $spot) {
            if (!is_array($spot)) {
                continue;
            }
            $normalized = $this->normalizeSingleHotspot($spot, $idx, $allCats, $visitorCtx, $base, $locale);
            if ($normalized !== null) {
                $out[] = $normalized;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $spot
     * @param list<Category>       $allCats
     * @param array<string, mixed> $visitorCtx
     * @return array{id: string, x_step: int, y_step: int, title: string, price: string, url: string}|null
     */
    private function normalizeSingleHotspot(
        array $spot,
        int $idx,
        array $allCats,
        array $visitorCtx,
        string $base,
        string $locale,
    ): ?array {
        $title = trim((string) ($spot['title'] ?? $spot['label'] ?? ''));
        $price = trim((string) ($spot['price'] ?? ''));
        $url = SafeCmsUrlFilter::sanitize(trim((string) ($spot['url'] ?? '')), '#');
        $enriched = $this->resolveCatalogHotspot($spot, $allCats, $visitorCtx, $base, $locale);
        if ($enriched === false) {
            return null;
        }
        if ($enriched !== null) {
            $title = $title !== '' ? $title : $enriched['title'];
            $price = $price !== '' ? $price : $enriched['price'];
            $url = $enriched['url'];
        }
        if ($title === '') {
            return null;
        }

        return [
            'id'     => 'hs-' . $idx,
            'x_step' => $this->snapCoord((float) ($spot['x'] ?? 50)),
            'y_step' => $this->snapCoord((float) ($spot['y'] ?? 50)),
            'title'  => $title,
            'price'  => $price,
            'url'    => $url,
        ];
    }

    /**
     * @param array<string, mixed> $spot
     * @param list<Category>       $allCats
     * @param array<string, mixed> $visitorCtx
     * @return array{title: string, price: string, url: string}|false|null
     */
    private function resolveCatalogHotspot(
        array $spot,
        array $allCats,
        array $visitorCtx,
        string $base,
        string $locale,
    ): array|false|null {
        $prodId = isset($spot['product_id']) ? (int) $spot['product_id'] : 0;
        $prodSlug = trim((string) ($spot['product_slug'] ?? ''));
        $lookupKey = $prodId > 0 ? $prodId : $prodSlug;
        $found = ($this->catalogService !== null && ($prodId > 0 || $prodSlug !== ''))
            ? $this->catalogService->getProduct($lookupKey)
            : null;
        if ($found === null || $this->catalogService === null) {
            return null;
        }
        $allowed = $this->catalogService->filterProductsByCategoryAccess(
            [$found],
            $allCats,
            $this->viewAccessPolicy,
            $visitorCtx,
        );

        return $allowed === [] ? false : [
            'title' => $found->productName,
            'price' => CmsBlockSupport::formatPrice($found->salesPriceGross, $found->currency, $locale),
            'url'   => $base . '/p/' . rawurlencode($found->slug),
        ];
    }

    private function snapCoord(float $percent): int
    {
        $clamped = max(0.0, min(100.0, $percent));

        return (int) (round($clamped / 5.0) * 5);
    }
}
