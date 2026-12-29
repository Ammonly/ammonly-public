<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Core\Translation\Domain\Support\LocalePluralAndDateFormatter;
use App\Modules\Cms\Ecommerce\Catalog\Application\DTO\CmsOmnibusPriceDto;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository\SqlCmsCatalogListingMetricsRepository;
use DateTimeImmutable;
use PDO;

/**
 * Batch-enriches storefront product listings with ratings, regular/discount pricing,
 * volume tier floor prices, and "New" badge flags in O(1) queries (zero N+1).
 *
 * @package App\Modules\Cms\Ecommerce\Catalog\Application\Service
 */
final readonly class CmsCatalogListingEnricher
{
    private const int NEW_PRODUCT_DAYS = 30;
    private SqlCmsCatalogListingMetricsRepository $repository;

    public function __construct(PDO|SqlCmsCatalogListingMetricsRepository $pdoOrRepository)
    {
        $this->repository = $pdoOrRepository instanceof SqlCmsCatalogListingMetricsRepository
            ? $pdoOrRepository
            : new SqlCmsCatalogListingMetricsRepository($pdoOrRepository);
    }

    /**
     * Batch-resolves `ratings_map` and `listing_meta_map` across one or more `Product[]` collections.
     *
     * @param array<int, CmsOmnibusPriceDto> $omnibusMap
     * @param list<mixed>                     ...$productLists
     * @return array{
     *     ratings_map: array<int, array{avg: float, count: int}>,
     *     listing_meta_map: array<int, array{
     *         regular_price_gross: ?float,
     *         regular_price_net: ?float,
     *         discount_percent: ?int,
     *         volume_min_price: ?float,
     *         volume_min_price_net: ?float,
     *         is_new: bool
     *     }>
     * }
     */
    public function enrichProductLists(
        array $omnibusMap = [],
        ?DateTimeImmutable $now = null,
        array ...$productLists
    ): array {
        $productsById = $this->indexUniqueProducts($productLists);
        if ($productsById === []) {
            return ['ratings_map' => [], 'listing_meta_map' => []];
        }

        $ids = array_keys($productsById);
        $ratingsMap = $this->repository->fetchBatchRatings($ids);
        $pricingMeta = $this->repository->fetchBatchProductPricingMeta($ids);
        $volumeTiers = $this->repository->fetchBatchVolumeMinPrices($ids);
        $newCutoff = ($now ?? new DateTimeImmutable())->modify('-' . self::NEW_PRODUCT_DAYS . ' days');

        $listingMetaMap = [];
        foreach ($productsById as $pid => $product) {
            $listingMetaMap[$pid] = $this->buildProductMeta(
                $product,
                $pricingMeta[$pid] ?? null,
                $volumeTiers[$pid] ?? null,
                $omnibusMap[$pid] ?? null,
                $newCutoff
            );
        }

        return [
            'ratings_map'      => $ratingsMap,
            'listing_meta_map' => $listingMetaMap,
        ];
    }

    /**
     * Resolves min/max gross price bounds for the catalog dual-range price slider.
     *
     * @param list<int> $supplierIds
     * @return array{min: float, max: float}
     */
    public function resolvePriceBounds(?int $categoryId = null, array $supplierIds = []): array
    {
        return $this->repository->fetchPriceRangeBounds($categoryId, $supplierIds);
    }

    /**
     * Resolves Polish/English plural form suffix (`one`, `few`, `many`) for an integer count.
     */
    public static function pluralFormSuffix(int $count, string $locale = 'pl'): string
    {
        return LocalePluralAndDateFormatter::resolvePluralSuffix($count, $locale);
    }

    /**
     * Builds compact ellipsis pagination tokens (e.g. `[1, '...', 4, 5, 6, '...', 12]`).
     *
     * @return list<int|string>
     */
    public static function buildPaginationWindow(int $currentPage, int $totalPages): array
    {
        if ($totalPages <= 1) {
            return [];
        }
        if ($totalPages <= 7) {
            return range(1, $totalPages);
        }

        $cur = max(1, min($totalPages, $currentPage));
        $pages = [1 => true, $totalPages => true];
        for ($i = max(1, $cur - 1); $i <= min($totalPages, $cur + 1); $i++) {
            $pages[$i] = true;
        }
        if ($cur <= 3) {
            $pages[2] = true;
            $pages[3] = true;
            $pages[4] = true;
        } elseif ($cur >= $totalPages - 2) {
            $pages[$totalPages - 1] = true;
            $pages[$totalPages - 2] = true;
            $pages[$totalPages - 3] = true;
        }

        $sorted = array_keys($pages);
        sort($sorted);

        $window = [];
        $prev = 0;
        foreach ($sorted as $pageNum) {
            if ($prev > 0 && $pageNum - $prev > 1) {
                $window[] = '...';
            }
            $window[] = $pageNum;
            $prev = $pageNum;
        }

        return $window;
    }

    /**
     * Builds lightweight compare-tray item summaries from visible product collections or catalog lookup.
     *
     * @param list<int>            $compareIds
     * @param list<mixed>          $visibleProducts
     * @param array<string, mixed> $visitorCtx
     * @return list<array{id: int, name: string, slug: string, image: string}>
     */
    public static function buildCompareTrayItems(
        array $compareIds,
        array $visibleProducts = [],
        ?CmsCatalogService $catalogService = null,
        array $visitorCtx = []
    ): array {
        if ($compareIds === []) {
            return [];
        }
        $byId = [];
        foreach ($visibleProducts as $item) {
            if ($item instanceof Product) {
                $byId[$item->id] = $item;
            }
        }
        $policy = new CmsViewAccessPolicy();
        $items = [];
        foreach (array_slice($compareIds, 0, CmsProductComparisonService::MAX_COMPARE_ITEMS) as $cid) {
            $prod = $byId[$cid] ?? $catalogService?->getVisibleProduct($cid, $policy, $visitorCtx);
            if ($prod instanceof Product) {
                $items[] = [
                    'id'    => $prod->id,
                    'name'  => $prod->productName,
                    'slug'  => $prod->slug,
                    'image' => $prod->primaryImageUrl(),
                ];
            }
        }

        return $items;
    }

    /**
     * Enriches Twig view parameters in-place with O(1) batch `omnibus_map`, `ratings_map`,
     * `listing_meta_map`, and `compare_tray_items`.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function enrichViewParams(
        array $params,
        ?CmsOmnibusPriceService $omnibusService = null,
        ?CmsCatalogService $catalogService = null
    ): array {
        $lists = [
            (array) ($params['products'] ?? []),
            (array) ($params['featured_products'] ?? []),
            (array) ($params['newest_products'] ?? []),
            (array) ($params['related_products'] ?? []),
        ];
        if (!isset($params['omnibus_map']) && $omnibusService !== null) {
            $params['omnibus_map'] = $omnibusService->resolveBatchForProductLists(...$lists);
        }
        /** @var array<int, CmsOmnibusPriceDto> $omnibusMap */
        $omnibusMap = is_array($params['omnibus_map'] ?? null) ? $params['omnibus_map'] : [];
        if (!isset($params['ratings_map']) || !isset($params['listing_meta_map'])) {
            $batch = $this->enrichProductLists($omnibusMap, null, ...$lists);
            $params['ratings_map'] ??= $batch['ratings_map'];
            $params['listing_meta_map'] ??= $batch['listing_meta_map'];
        }
        $hasCompareIds = !empty($params['compare_ids']) && is_array($params['compare_ids']);
        if (!isset($params['compare_tray_items']) && $hasCompareIds) {
            /** @var list<int> $compareIds */
            $compareIds = $params['compare_ids'];
            $hasCustomer = !empty($params['customer']);
            $visitorCtx = is_array($params['visitor_ctx'] ?? null)
                ? $params['visitor_ctx']
                : ['is_authenticated' => $hasCustomer, 'identity_space' => 'customer'];
            $params['compare_tray_items'] = self::buildCompareTrayItems(
                $compareIds,
                array_merge(...$lists),
                $catalogService,
                $visitorCtx
            );
        }

        return $params;
    }

    /**
     * Builds full faceted catalog product-card state for `/cms/search` alongside SmartSearch results.
     *
     * @param array<string, mixed>                         $queryParams
     * @param array{is_authenticated: bool, user_id: ?int} $visitorCtx
     * @return array<string, mixed>
     */
    public static function buildSearchCatalogState(
        ?CmsCatalogService $catalogService,
        ?CmsCatalogQueryFilterService $filterService,
        CmsViewAccessPolicy $policy,
        array $queryParams,
        array $visitorCtx,
        string $locale,
        int $perPage = 12
    ): array {
        if ($catalogService === null) {
            return [];
        }
        $q = trim((string) ($queryParams['q'] ?? $queryParams['search'] ?? ''));
        if ($q === '') {
            return [];
        }
        $effectiveFilter = $filterService ?? new CmsCatalogQueryFilterService($catalogService);
        $state = $effectiveFilter->resolveCatalogViewState(
            array_merge($queryParams, ['q' => $q]),
            $perPage,
            '/cms/search',
            $locale
        );
        $allCats = is_array($state['categories'] ?? null) ? $state['categories'] : [];
        $currCat = $state['current_category'] ?? null;
        if ($currCat instanceof Category && !$policy->canAccess($currCat->viewAccess, $visitorCtx)) {
            $state['current_category'] = null;
            $state['products'] = [];
            $state['total_count'] = 0;
            $state['total_pages'] = 1;
        } else {
            $rawProds = is_array($state['products'] ?? null) ? $state['products'] : [];
            $visProds = $catalogService->filterProductsByCategoryAccess($rawProds, $allCats, $policy, $visitorCtx);
            $delta = max(0, count($rawProds) - count($visProds));
            if ($delta > 0) {
                $adjTotal = max(count($visProds), ((int) ($state['total_count'] ?? 0)) - $delta);
                $state['total_count'] = $adjTotal;
                $state['total_pages'] = max(1, (int) ceil($adjTotal / max(1, $perPage)));
            }
            $state['products'] = $visProds;
        }
        $state['categories'] = $catalogService->filterAccessibleCategories($allCats, $policy, $visitorCtx);
        $state['pagination_base_url'] = '/cms/search';

        return $state;
    }

    /**
     * @param array<int, list<mixed>> $productLists
     * @return array<int, Product>
     */
    private function indexUniqueProducts(array $productLists): array
    {
        $indexed = [];
        foreach ($productLists as $list) {
            foreach ($list as $item) {
                if ($item instanceof Product && $item->id > 0) {
                    $indexed[$item->id] = $item;
                }
            }
        }

        return $indexed;
    }

    /**
     * @param array{regular_price_gross: ?float, created_at: ?string}|null $dbMeta
     * @param array{min_gross: float, min_net: float}|null                 $tierMeta
     * @return array{
     *     regular_price_gross: ?float,
     *     regular_price_net: ?float,
     *     discount_percent: ?int,
     *     volume_min_price: ?float,
     *     volume_min_price_net: ?float,
     *     is_new: bool
     * }
     */
    private function buildProductMeta(
        Product $product,
        ?array $dbMeta,
        ?array $tierMeta,
        ?CmsOmnibusPriceDto $omnibus,
        DateTimeImmutable $newCutoff
    ): array {
        $currentGross = $product->salesPriceGross;
        $regularGross = null;
        if ($dbMeta !== null && $dbMeta['regular_price_gross'] !== null
            && $dbMeta['regular_price_gross'] > $currentGross
        ) {
            $regularGross = $dbMeta['regular_price_gross'];
        } elseif ($omnibus !== null && $omnibus->isDiscounted && $omnibus->lowestPrice30DaysGross > $currentGross) {
            $regularGross = round($omnibus->lowestPrice30DaysGross, 2);
        }

        $regularNet = null;
        $discountPercent = null;
        if ($regularGross !== null && $regularGross > $currentGross) {
            $divisor = $product->taxRate > 0.0 ? (1.0 + ($product->taxRate / 100.0)) : 1.0;
            $regularNet = round($regularGross / $divisor, 2);
            $rawPct = (int) round((($regularGross - $currentGross) / $regularGross) * 100.0);
            $discountPercent = max(1, min(99, $rawPct));
        }

        $volMinGross = ($tierMeta !== null && $tierMeta['min_gross'] > 0.0 && $tierMeta['min_gross'] < $currentGross)
            ? $tierMeta['min_gross']
            : null;
        $volMinNet = $volMinGross !== null && $tierMeta !== null && $tierMeta['min_net'] > 0.0
            ? $tierMeta['min_net']
            : null;

        return [
            'regular_price_gross'  => $regularGross,
            'regular_price_net'    => $regularNet,
            'discount_percent'     => $discountPercent,
            'volume_min_price'     => $volMinGross,
            'volume_min_price_net' => $volMinNet,
            'is_new'               => $this->isRecentTimestamp($dbMeta['created_at'] ?? null, $newCutoff),
        ];
    }

    private function isRecentTimestamp(?string $createdAt, DateTimeImmutable $cutoff): bool
    {
        if ($createdAt === null || trim($createdAt) === '') {
            return false;
        }
        $ts = strtotime($createdAt);

        return $ts !== false && $ts >= $cutoff->getTimestamp();
    }
}
