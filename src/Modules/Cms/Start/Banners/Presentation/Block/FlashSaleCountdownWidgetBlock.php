<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Banners\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use DateTimeImmutable;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;
use App\Modules\Cms\Start\Settings\Presentation\Block\SafeCmsUrlFilter;
use App\Modules\Cms\Start\Settings\Presentation\Block\CmsBlockSupport;

/**
 * Flash Sale Countdown Widget Block (`flash_sale_countdown`) with live JS countdown ticker
 * driven by product `saleStartDate`/`saleEndDate` or explicit `deadline`/`countdown_until` parameter.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class FlashSaleCountdownWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'banner', 'compact'];

    public function __construct(
        private ?CmsCatalogService $catalogService = null,
        private CmsViewAccessPolicy $viewAccessPolicy = new CmsViewAccessPolicy(),
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $now = isset($options['now']) && $options['now'] instanceof DateTimeImmutable
            ? $options['now']
            : new DateTimeImmutable();

        $limit = max(1, min(8, (int) ($options['limit'] ?? 4)));
        $saleProducts = $this->resolveSaleProducts($options, $now, $limit);
        $deadline = $this->resolveDeadline($options, $saleProducts, $now);
        if ($deadline === '') {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $locale = CmsBlockSupport::locale($options);
        $base = CmsBlockSupport::shopBase($options);
        $eyebrow = trim((string) ($options['eyebrow'] ?? CmsBlockSupport::t(
            $this->translator,
            'flash_sale_eyebrow',
            'Limited-time offer',
            [],
            $locale
        )));
        $title = trim((string) ($options['title'] ?? CmsBlockSupport::t(
            $this->translator,
            'flash_sale_title',
            'Flash sale',
            [],
            $locale
        )));
        $subtitle = trim((string) ($options['subtitle'] ?? ''));
        $ctaLabel = trim((string) ($options['cta_label'] ?? CmsBlockSupport::t(
            $this->translator,
            'flash_sale_cta',
            'Shop offer',
            [],
            $locale
        )));
        $ctaUrl = SafeCmsUrlFilter::sanitize(
            trim((string) ($options['cta_url'] ?? ($base . '/products'))),
            $base . '/products'
        );

        $ctx = [
            'variant'   => $variant,
            'eyebrow'   => $eyebrow,
            'title'     => $title,
            'subtitle'  => $subtitle,
            'deadline'  => $deadline,
            'cta_label' => $ctaLabel,
            'cta_url'   => $ctaUrl,
            'products'  => $saleProducts,
            'shop_base' => $base,
        ];

        return CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/flash_sale_countdown.twig', $ctx)
            ?? $this->renderFallback($ctx);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param array<string, mixed> $options
     * @return list<Product>
     */
    private function resolveSaleProducts(array $options, DateTimeImmutable $now, int $limit): array
    {
        $pool = $this->collectCandidateProducts($options, $limit);
        $active = array_values(array_filter(
            $pool,
            fn(Product $p): bool => $this->isInSaleWindow($p, $now)
        ));

        return array_slice($active, 0, $limit);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<Product>
     */
    private function collectCandidateProducts(array $options, int $limit): array
    {
        if (isset($options['products']) && is_array($options['products'])) {
            $supplied = array_values(array_filter(
                $options['products'],
                static fn(mixed $p): bool => $p instanceof Product
            ));
            return $this->catalogService === null
                ? $supplied
                : $this->catalogService->filterProductsByCategoryAccess(
                    $supplied,
                    $this->catalogService->getAllCategories(),
                    $this->viewAccessPolicy,
                    CmsBlockSupport::visitorContext($options)
                );
        }
        if ($this->catalogService === null) {
            return [];
        }

        return $this->catalogService->filterProductsByCategoryAccess(
            $this->catalogService->getFeaturedProducts($limit * 2),
            $this->catalogService->getAllCategories(),
            $this->viewAccessPolicy,
            CmsBlockSupport::visitorContext($options)
        );
    }

    private function isInSaleWindow(Product $product, DateTimeImmutable $now): bool
    {
        if ($product->saleEndDate === null || $now > $product->saleEndDate) {
            return false;
        }

        return $product->saleStartDate === null || $now >= $product->saleStartDate;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<Product>        $saleProducts
     */
    private function resolveDeadline(array $options, array $saleProducts, DateTimeImmutable $now): string
    {
        $explicit = CmsBlockSupport::sanitizeCountdownDate(
            (string) ($options['deadline'] ?? $options['countdown_until'] ?? '')
        );
        if ($explicit !== '') {
            $ts = strtotime($explicit);
            if ($ts !== false && $ts > $now->getTimestamp()) {
                return $explicit;
            }

            return '';
        }

        $earliest = null;
        foreach ($saleProducts as $p) {
            if ($p->saleEndDate !== null && ($earliest === null || $p->saleEndDate < $earliest)) {
                $earliest = $p->saleEndDate;
            }
        }

        return $earliest !== null ? $earliest->format('Y-m-d\TH:i:s\Z') : '';
    }

    /**
     * @param array{
     *     variant: string,
     *     title: string,
     *     subtitle: string,
     *     deadline: string,
     *     cta_label: string,
     *     cta_url: string,
     *     products: list<Product>,
     *     shop_base: string
     * } $ctx
     */
    private function renderFallback(array $ctx): string
    {
        $e = CmsBlockSupport::esc(...);
        $prodsHtml = '';
        if ($ctx['variant'] !== 'compact' && $ctx['products'] !== []) {
            foreach ($ctx['products'] as $p) {
                $href = $ctx['shop_base'] . '/p/' . rawurlencode($p->slug);
                $prodsHtml .= '<article class="shop-card shop-mini-product-card">'
                    . '<a href="' . $e($href) . '" class="shop-mini-product-card__link">'
                    . $e($p->productName) . '</a></article>';
            }
            $prodsHtml = '<div class="shop-flash-sale__products">' . $prodsHtml . '</div>';
        }

        return '<section class="shop-flash-sale shop-flash-sale--' . $e($ctx['variant']) . '">'
            . '<div class="shop-flash-sale__header"><div class="shop-flash-sale__copy">'
            . '<h3 class="shop-flash-sale__title">' . $e($ctx['title']) . '</h3>'
            . ($ctx['subtitle'] !== '' ? '<p class="shop-flash-sale__sub">' . $e($ctx['subtitle']) . '</p>' : '')
            . '</div><div class="shop-flash-sale__ticker" data-countdown-until="' . $e($ctx['deadline']) . '">'
            . '<span class="shop-flash-sale__clock tabular-nums" data-countdown-display>--:--:--</span></div>'
            . ($ctx['cta_label'] !== '' ? '<a href="' . $e($ctx['cta_url']) . '" class="shop-btn shop-btn--primary">'
                . $e($ctx['cta_label']) . '</a>' : '')
            . '</div>' . $prodsHtml . '</section>';
    }
}
