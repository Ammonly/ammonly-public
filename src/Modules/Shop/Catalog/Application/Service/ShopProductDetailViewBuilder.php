<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Catalog\Application\DTO\ShopOmnibusPriceDto;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Chat\Application\Service\ShopProductChatService;
use App\Modules\Shop\Reviews\Application\DTO\ShopReviewFormRequestDto;
use App\Modules\Shop\Reviews\Application\Service\ShopProductReviewService;
use Exception;
use InvalidArgumentException;

/**
 * Builds enriched Product Detail Page (PDP) view context including Omnibus 30-day lowest price,
 * GPSR (EU 2023/988) manufacturer & safety metadata, gallery media, per-axis variant matrix,
 * reviews, Q&A FAQ, and JSON-LD graph.
 */
final readonly class ShopProductDetailViewBuilder
{
    private ShopPdpMediaAndVariantPresenter $presenter;

    public function __construct(
        private ?ShopOmnibusPriceService $omnibusService = null,
        private ?ShopGpsrComplianceService $gpsrService = null,
        private ?SchemaOrgAndHreflangBuilder $seoBuilder = null,
        private ?ShopProductReviewService $reviewService = null,
        private ?ShopProductChatService $chatService = null,
        private ?ShopPdpMerchandisingService $pdpMerchandising = null,
        ?ShopPdpMediaAndVariantPresenter $presenter = null
    ) {
        $this->presenter = $presenter ?? new ShopPdpMediaAndVariantPresenter($omnibusService);
    }

    /**
     * @param array<string, mixed>      $queryParams
     * @param array<string, mixed>|null $visitorContext
     * @return array<string, mixed>
     */
    public function buildFullProductContext(
        Product $product,
        string $canonicalUrl,
        ?int $customerId,
        array $queryParams = [],
        string $recentCookie = '',
        ?\App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy $viewAccessPolicy = null,
        ?array $visitorContext = null
    ): array {
        $selectedVarId = isset($queryParams['variant']) ? (int) $queryParams['variant'] : null;
        $activeVariant = $this->presenter->resolveActiveVariant($product, $selectedVarId);
        $resolvedVarId = $activeVariant !== null ? $activeVariant->id : $selectedVarId;
        $base = $this->buildComplianceAndSeoContext($product, $canonicalUrl, $resolvedVarId);
        $reviewsData = $this->reviewService?->getProductReviews($product->id);
        $eligibility = ($customerId !== null && $this->reviewService !== null)
            ? $this->reviewService->canCustomerReview($product->id, $customerId)
            : ['can_review' => false, 'reason' => 'login_required', 'order_id' => null];
        $faq = $this->chatService?->getPublicProductFaq($product->id) ?? [];
        $effectiveVisitor = $visitorContext ?? ['is_authenticated' => $customerId !== null, 'user_id' => $customerId];
        $recent = $this->pdpMerchandising?->resolveRecentlyViewed(
            $recentCookie,
            $product->id,
            $viewAccessPolicy,
            $effectiveVisitor
        ) ?? ['products' => [], 'cookie_value' => ''];

        $variantAxes = $this->pdpMerchandising?->resolveVariantAxes($product)
            ?? $this->presenter->extractAxesFromVariants($product);
        $regularGross = is_float($base['regular_price_gross']) ? $base['regular_price_gross'] : null;
        $baseOmnibus = $base['omnibus'] instanceof ShopOmnibusPriceDto ? $base['omnibus'] : null;
        $effGross = ($activeVariant !== null && $activeVariant->priceOverrideGross !== null)
            ? $activeVariant->priceOverrideGross
            : $product->salesPriceGross;
        $effNet = $this->presenter->resolveVariantNetPrice($product, $activeVariant, $effGross);
        $discountPct = ($regularGross !== null && $regularGross > $effGross && $regularGross > 0.0)
            ? (int) round((($regularGross - $effGross) / $regularGross) * 100)
            : null;

        return array_merge($base, [
            'reviews'             => $reviewsData['reviews'] ?? [],
            'reviews_count'       => $reviewsData['count'] ?? 0,
            'average_rating'      => $reviewsData['average_rating'] ?? 0.0,
            'rating_distribution' => $reviewsData['rating_distribution'] ?? [],
            'can_review'          => $eligibility['can_review'],
            'review_reason'       => $eligibility['reason'],
            'is_logged_in'        => $customerId !== null,
            'faq'                 => $faq,
            'faq_count'           => count($faq),
            'volume_tiers'        => $this->pdpMerchandising?->loadVolumePriceTiers($product->id) ?? [],
            'product_attributes'  => $this->pdpMerchandising?->loadProductAttributes($product->id) ?? [],
            'cpq_fields'          => $this->pdpMerchandising?->loadCpqFields($product->id) ?? [],
            'kb_manuals'          => $this->pdpMerchandising?->loadLinkedKnowledgeBaseArticles(
                $product->crmProductId,
                $product->id
            ) ?? [],
            'bundle_services'     => $this->pdpMerchandising?->loadBundleServices($product) ?? [],
            'variant_axes'        => $variantAxes,
            'variant_axis_specs'  => $this->presenter->buildVariantAxisSpecs($product, $variantAxes),
            'variant_matrix'      => $this->presenter->buildVariantMatrix($product, $regularGross, $baseOmnibus),
            'active_variant'      => $activeVariant,
            'selected_variant_id' => $selectedVarId,
            'gallery_media'       => $this->presenter->buildGalleryMedia($product),
            'low_stock_count'     => $this->presenter->resolveLowStockCount($product, $activeVariant),
            'pdp_effective_gross' => $effGross,
            'pdp_effective_net'   => $effNet,
            'pdp_discount_pct'    => $discountPct,
            'recently_viewed'     => $recent['products'],
            'recent_cookie_value' => $recent['cookie_value'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildComplianceAndSeoContext(
        Product $product,
        string $canonicalUrl,
        ?int $selectedVarId = null
    ): array {
        $gpsr = $this->gpsrService?->resolveProductCompliance($product);
        $regularGross = is_array($gpsr) && isset($gpsr['regular_price_gross'])
            ? (float) $gpsr['regular_price_gross']
            : null;
        $effectiveGross = $this->resolveEffectiveGross($product, $selectedVarId);
        $omnibus = $this->omnibusService?->resolveOmnibusPrice(
            $product->id,
            $selectedVarId,
            $effectiveGross,
            $regularGross,
            $product->currency
        );

        $unitPriceDisplay = null;
        if (is_array($gpsr) && isset($gpsr['unit_price_factor']) && (float) $gpsr['unit_price_factor'] > 0.0) {
            $perUnit = round($effectiveGross / (float) $gpsr['unit_price_factor'], 2);
            $unitBase = (string) ($gpsr['unit_price_base'] ?? $product->unit);
            $unitPriceDisplay = sprintf(
                '%s %s / %s',
                number_format($perUnit, 2, ',', ' '),
                $product->currency,
                $unitBase
            );
        }

        $seo = $this->seoBuilder ?? new SchemaOrgAndHreflangBuilder();

        return [
            'omnibus'             => $omnibus,
            'gpsr'                => $gpsr,
            'regular_price_gross' => ($regularGross !== null && $regularGross > $effectiveGross)
                ? $regularGross
                : null,
            'unit_price_display'  => $unitPriceDisplay,
            'canonical_url'       => $canonicalUrl,
            'schema_json_ld'      => $seo->buildProductJsonLd($product, $canonicalUrl),
        ];
    }

    private function resolveEffectiveGross(Product $product, ?int $selectedVarId): float
    {
        if ($selectedVarId !== null && $selectedVarId > 0) {
            foreach ($product->variants as $v) {
                if ($v->id === $selectedVarId && $v->priceOverrideGross !== null) {
                    return $v->priceOverrideGross;
                }
            }
        }

        return $product->salesPriceGross;
    }

    /** Submits a validated product review and returns null on success or a safe error message on failure. */
    public function submitProductReview(ShopReviewFormRequestDto $dto, int $productId, int $customerId): ?string
    {
        try {
            $this->reviewService?->submitReview($dto->toSubmitDto($productId, $customerId));

            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        } catch (Exception $e) {
            error_log('[ShopProductDetailViewBuilder] submitProductReview failed: ' . $e->getMessage());

            return 'Could not submit product review.';
        }
    }
}
