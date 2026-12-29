<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CmsSupplier;
use App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository\SqlCmsCatalogFacetRepository;

/**
 * Normalizes storefront catalog query parameters (search, price range, availability, single/multi-value
 * brands and dynamic attributes, sorting, view mode `grid|list|matrix`, filter pills, and ellipsis pagination).
 */
final readonly class CmsCatalogQueryFilterService
{
    private const array ALLOWED_SORTS = [
        'newest', 'price_asc', 'price_desc', 'name_asc',
        'title_asc', 'title_desc', 'featured_order', 'manual_order',
    ];
    private const array ALLOWED_VIEWS = ['grid', 'list', 'matrix'];

    public function __construct(
        private CmsCatalogService $catalogService,
        private ?SqlCmsCatalogFacetRepository $facetRepository = null
    ) {
    }

    /**
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    public function resolveCatalogViewState(
        array $queryParams,
        int $defaultPerPage = 12,
        string $baseUrl = '/cms/products',
        string $locale = '*'
    ): array {
        $categorySlug = $this->cleanString($queryParams['category'] ?? null);
        $selectedBrands = CmsCatalogFilterUrlHelper::extractBrandSlugs($queryParams);
        $singleBrandSlug = count($selectedBrands) === 1 ? $selectedBrands[0] : null;
        $search = $this->cleanString($queryParams['search'] ?? $queryParams['q'] ?? null);
        $rawSort = $this->cleanString($queryParams['sort'] ?? null) ?? 'newest';
        $sort = in_array($rawSort, self::ALLOWED_SORTS, true) ? $rawSort : 'newest';
        $minPrice = $this->parsePositiveFloat($queryParams['min_price'] ?? null);
        $maxPrice = $this->parsePositiveFloat($queryParams['max_price'] ?? null);
        $inStock = !empty($queryParams['in_stock']);
        $defaultView = strtolower((string) ($queryParams['preset'] ?? '')) === 'industrial-b2b' ? 'matrix' : 'grid';
        $rawView = strtolower((string) ($queryParams['view'] ?? $defaultView));
        $viewMode = in_array($rawView, self::ALLOWED_VIEWS, true) ? $rawView : $defaultView;
        $page = max(1, (int) ($queryParams['page'] ?? 1));
        $perPage = min(48, max(6, (int) ($queryParams['limit'] ?? $defaultPerPage)));
        $selectedAttrs = CmsCatalogFilterUrlHelper::extractAttributeFilters($queryParams);

        $rawCategories = $this->catalogService->getAllCategories();
        $categories = CmsCatalogCategoryFilter::filterTree(
            CmsCategoryHierarchyService::buildLocalizedTree($rawCategories, $locale)
        );
        $suppliers = $this->catalogService->getSuppliers();
        $currentCategory = $categorySlug !== null
            ? ($this->findCategoryInList($rawCategories, $categorySlug)
                ?? $this->catalogService->getCategoryBySlug($categorySlug))
            : null;
        [$currentSupplier, $selectedSupplierIds] = $this->resolveSelectedSuppliers($suppliers, $selectedBrands);

        $categoryIds = $currentCategory !== null
            ? $this->resolveAssociatedCategoryIds($currentCategory, $rawCategories)
            : [];
        $repoFilters = $this->buildRepoFilters(
            $categoryIds,
            $selectedSupplierIds,
            $search,
            $sort,
            $minPrice,
            $maxPrice,
            $inStock
        );
        $matchedAttrIds = $this->facetRepository?->findProductIdsMatchingAttributes($selectedAttrs);
        if ($matchedAttrIds !== null) {
            $repoFilters['product_ids'] = $matchedAttrIds;
        }
        $pageData = $this->catalogService->getCatalogPage(
            $this->withLocaleFilter($repoFilters, $locale), $page, $perPage
        );
        $products = $pageData['products'];
        $totalCount = $pageData['total'] > 0 ? $pageData['total'] : count($products);
        $totalPages = max(1, (int) ceil($totalCount / $perPage));
        $currentPage = min($page, $totalPages);

        $facetScope = [
            'query'     => $search ?? '',
            'min_price' => $minPrice,
            'max_price' => $maxPrice,
            'in_stock'  => $inStock,
        ];
        $dynamicFacets = $this->facetRepository?->loadDynamicAttributeFacets(
            $currentCategory?->id,
            $currentSupplier?->id,
            $selectedSupplierIds,
            $facetScope
        ) ?? [];
        $priceBounds = $this->facetRepository?->loadPriceRangeBounds(
            $currentCategory?->id,
            $selectedSupplierIds
        ) ?? ['min' => 0.0, 'max' => 0.0];

        $filters = [
            'category'  => $categorySlug ?? '',
            'supplier'  => $singleBrandSlug ?? '',
            'brand'     => $selectedBrands,
            'search'    => $search ?? '',
            'q'         => $search ?? '',
            'sort'      => $sort,
            'min_price' => $minPrice !== null ? (string) $minPrice : '',
            'max_price' => $maxPrice !== null ? (string) $maxPrice : '',
            'in_stock'  => $inStock,
            'view'      => $viewMode,
            'attr'      => $selectedAttrs,
        ];
        $currencyHint = isset($products[0]) && $products[0] instanceof Product
            ? $products[0]->currency
            : trim((string) ($queryParams['currency'] ?? ''));
        $pills = CmsCatalogFilterUrlHelper::buildRemovableFilterPills(
            $baseUrl,
            $filters,
            $currentCategory,
            $suppliers,
            $currencyHint
        );

        return [
            'products'            => $products,
            'categories'          => $categories,
            'suppliers'           => $suppliers,
            'current_category'    => $currentCategory,
            'current_supplier'    => $currentSupplier,
            'selected_brands'     => $selectedBrands,
            'dynamic_facets'      => $dynamicFacets,
            'price_bounds'        => $priceBounds,
            'filters'             => $filters,
            'active_filter_pills' => $pills,
            'active_filter_count' => count($pills),
            'clear_all_url'       => $this->buildClearAllUrl($baseUrl, $filters),
            'view_urls'           => [
                'grid'   => self::buildUrlWithQuery($baseUrl, $filters, ['view' => 'grid']),
                'list'   => self::buildUrlWithQuery($baseUrl, $filters, ['view' => 'list']),
                'matrix' => self::buildUrlWithQuery($baseUrl, $filters, ['view' => 'matrix']),
            ],
            'search_query'        => $search,
            'current_sort'        => $sort,
            'view_mode'           => $viewMode,
            'total_count'         => $totalCount,
            'total_pages'         => $totalPages,
            'current_page'        => $currentPage,
            'per_page'            => $perPage,
            'pagination_items'    => CmsCatalogListingEnricher::buildPaginationWindow($currentPage, $totalPages),
            'prev_page_url'       => $currentPage > 1
                ? self::buildUrlWithQuery($baseUrl, $filters, ['page' => $currentPage - 1]) : null,
            'next_page_url'       => $currentPage < $totalPages
                ? self::buildUrlWithQuery($baseUrl, $filters, ['page' => $currentPage + 1]) : null,
            'page_title'          => $this->resolveCatalogTitle($currentSupplier, $currentCategory),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $overrides
     */
    public static function buildUrlWithQuery(string $baseUrl, array $filters, array $overrides = []): string
    {
        return CmsCatalogFilterUrlHelper::buildUrlWithQuery($baseUrl, $filters, $overrides);
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function buildClearAllUrl(string $baseUrl, array $filters): string
    {
        $keep = [];
        if (str_starts_with($baseUrl, '/cms/search') && trim((string) ($filters['q'] ?? '')) !== '') {
            $keep['q'] = (string) $filters['q'];
        }
        if (($filters['view'] ?? 'grid') !== 'grid') {
            $keep['view'] = (string) $filters['view'];
        }

        return self::buildUrlWithQuery($baseUrl, $keep);
    }

    /**
     * @param list<CmsSupplier> $suppliers
     * @param list<string>       $selectedBrands
     * @return array{0: ?CmsSupplier, 1: list<int>}
     */
    private function resolveSelectedSuppliers(array $suppliers, array $selectedBrands): array
    {
        if ($selectedBrands === []) {
            return [null, []];
        }
        $ids = [];
        $matched = [];
        foreach ($selectedBrands as $slug) {
            $sup = $this->findSupplierInList($suppliers, $slug) ?? $this->catalogService->getSupplier($slug);
            if ($sup !== null) {
                $matched[] = $sup;
                $ids[] = $sup->id;
            }
        }
        $single = count($selectedBrands) === 1 ? ($matched[0] ?? null) : null;

        return [$single, array_values(array_unique($ids))];
    }

    private function resolveCatalogTitle(?CmsSupplier $supplier, ?Category $category): string
    {
        if ($supplier !== null) {
            return $supplier->name;
        }

        return $category !== null ? $category->name : 'Product Catalog';
    }

    /**
     * @param list<int> $categoryIds
     * @param list<int> $supplierIds
     * @return array<string, mixed>
     */
    private function buildRepoFilters(
        array $categoryIds,
        array $supplierIds,
        ?string $search,
        string $sort,
        ?float $minPrice,
        ?float $maxPrice,
        bool $inStock
    ): array {
        $filters = ['sort' => $sort];
        if (count($categoryIds) > 1) {
            $filters['category_ids'] = $categoryIds;
        } elseif ($categoryIds !== []) {
            $filters['category_id'] = $categoryIds[0];
        }
        if (count($supplierIds) > 1) {
            $filters['supplier_ids'] = $supplierIds;
        } elseif ($supplierIds !== []) {
            $filters['supplier_id'] = $supplierIds[0];
        }
        if ($search !== null) {
            $filters['query'] = $search;
        }
        if ($minPrice !== null) {
            $filters['min_price'] = $minPrice;
        }
        if ($maxPrice !== null) {
            $filters['max_price'] = $maxPrice;
        }
        if ($inStock) {
            $filters['in_stock'] = true;
        }

        return $filters;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function withLocaleFilter(array $filters, string $locale): array
    {
        $norm = trim($locale);
        return ($norm !== '' && $norm !== '*') ? ($filters + ['lang' => $norm]) : $filters;
    }

    /**
     * @param list<Category> $categories
     * @return list<int>
     */
    private function resolveAssociatedCategoryIds(Category $current, array $categories): array
    {
        $assoc = trim((string) ($current->associationKey ?? ''));
        if ($assoc === '') {
            return [$current->id];
        }
        $ids = [$current->id];
        $stack = $categories;
        while ($stack !== []) {
            $node = array_pop($stack);
            if (trim((string) ($node->associationKey ?? '')) === $assoc) {
                $ids[] = $node->id;
            }
            foreach ($node->children as $child) {
                $stack[] = $child;
            }
        }

        return array_values(array_unique($ids));
    }

    private function cleanString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function parsePositiveFloat(mixed $value): ?float
    {
        if (!is_scalar($value)) {
            return null;
        }
        $normalized = str_replace(',', '.', trim((string) $value));
        if ($normalized === '' || !is_numeric($normalized)) {
            return null;
        }
        $num = (float) $normalized;

        return $num >= 0.0 ? round($num, 2) : null;
    }

    /** @param list<Category> $categories */
    private function findCategoryInList(array $categories, string $slug): ?Category
    {
        foreach ($categories as $cat) {
            if ($cat->slug === $slug) {
                return $cat;
            }
            if ($cat->children !== []) {
                $found = $this->findCategoryInList($cat->children, $slug);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** @param list<CmsSupplier> $suppliers */
    private function findSupplierInList(array $suppliers, string $slug): ?CmsSupplier
    {
        foreach ($suppliers as $sup) {
            if ($sup->slug === $slug) {
                return $sup;
            }
        }

        return null;
    }
}
