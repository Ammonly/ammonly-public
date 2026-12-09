<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Catalog\Domain\Model\ShopService;
use App\Modules\Shop\Catalog\Domain\Model\ShopSupplier;
use App\Modules\Shop\Catalog\Domain\Repository\ShopCatalogRepositoryInterface;
use App\Modules\Shop\Catalog\Domain\Repository\ShopCatalogTranslationRepositoryInterface;

/**
 * Application service orchestrating catalog browsing, search, and PDP view state.
 *
 * @package App\Modules\Shop\Catalog\Application\Service
 */
final class ShopCatalogService
{
    /** @var list<Category>|null */
    private ?array $categoriesCache = null;

    /** @var list<ShopSupplier>|null */
    private ?array $suppliersCache = null;

    /** @var array<int, list<Product>> */
    private array $featuredCache = [];

    private readonly ?ShopCatalogTranslationService $translationService;

    public function __construct(
        private readonly ShopCatalogRepositoryInterface $catalogRepo,
        ?ShopCatalogTranslationRepositoryInterface $translationRepo = null,
    ) {
        $this->translationService = $translationRepo !== null
            ? new ShopCatalogTranslationService($translationRepo) : null;
    }

    public function translations(): ?ShopCatalogTranslationService
    {
        return $this->translationService;
    }

    /**
     * @param array<string, mixed> $filters
     * @param int                  $page
     * @param int                  $limit
     * @return array{
     *     products: list<Product>,
     *     total: int,
     *     page: int,
     *     limit: int,
     *     pages: int
     * }
     */
    public function getCatalogPage(array $filters = [], int $page = 1, int $limit = 24): array
    {
        $safePage = max(1, $page);
        $safeLimit = min(100, max(1, $limit));
        $offset = ($safePage - 1) * $safeLimit;

        $lang = trim((string) ($filters['lang'] ?? ''));
        $repoFilters = $filters;
        unset($repoFilters['lang']);
        $total = $this->catalogRepo->countProducts($repoFilters);
        $products = $this->catalogRepo->findProducts($repoFilters, $safeLimit, $offset);
        if ($lang !== '' && $lang !== '*' && $this->translationService !== null) {
            $products = $this->translationService->overlayProducts($products, $lang);
        }
        $pages = (int) ceil($total / $safeLimit);

        return [
            'products' => $products,
            'total'    => $total,
            'page'     => $safePage,
            'limit'    => $safeLimit,
            'pages'    => max(1, $pages),
        ];
    }

    /** Resolves product details by ID or URL slug. */
    public function getProduct(string|int $identifier): ?Product
    {
        return is_numeric($identifier)
            ? $this->catalogRepo->findProductById((int) $identifier)
            : $this->catalogRepo->findProductBySlug((string) $identifier);
    }

    /**
     * Resolves an active, within-sale-window product ONLY when its category chain is visible to `$visitorContext`.
     *
     * @param array<string, mixed> $visitorContext
     */
    public function getVisibleProduct(
        string|int $identifier,
        ?StorefrontViewAccessPolicy $policy = null,
        array $visitorContext = []
    ): ?Product {
        $prod = $this->getProduct($identifier);
        if ($prod === null) {
            return null;
        }
        $effPolicy = $policy ?? new StorefrontViewAccessPolicy();

        return $this->isCategoryIdAccessible($prod->categoryId, $this->getAllCategories(), $effPolicy, $visitorContext)
            ? $prod
            : null;
    }

    /** @param array<string, mixed> $visitorContext */
    public function isProductVisibleToVisitor(
        int $productId,
        ?StorefrontViewAccessPolicy $policy = null,
        array $visitorContext = []
    ): bool {
        return $productId > 0 && $this->getVisibleProduct($productId, $policy, $visitorContext) !== null;
    }

    /** @return list<Category> */
    public function getCategories(): array
    {
        return $this->categoriesCache ??= $this->catalogRepo->findCategories();
    }

    public function getCategory(string $slug): ?Category { return $this->catalogRepo->findCategoryBySlug($slug); }

    /** @return list<Product> */
    public function getFeaturedProducts(int $limit = 8): array
    {
        return $this->featuredCache[$limit] ??= $this->catalogRepo->findFeaturedProducts($limit);
    }

    /** @return list<Product> */
    public function getActiveProducts(
        ?int $categoryId = null, ?string $searchQuery = null, string $sortBy = 'newest',
        int $limit = 24, int $offset = 0, ?int $supplierId = null
    ): array {
        $filters = [];
        if ($categoryId !== null) { $filters['category_id'] = $categoryId; }
        if ($supplierId !== null) { $filters['supplier_id'] = $supplierId; }
        if ($searchQuery !== null && $searchQuery !== '') { $filters['query'] = $searchQuery; }
        if ($sortBy !== '') { $filters['sort'] = $sortBy; }

        return $this->catalogRepo->findProducts($filters, $limit, $offset);
    }

    /** @return list<ShopSupplier> */
    public function getSuppliers(): array
    {
        return $this->suppliersCache ??= $this->catalogRepo->findSuppliers();
    }

    public function getSupplier(string $slug): ?ShopSupplier { return $this->catalogRepo->findSupplierBySlug($slug); }
    /** @return list<Category> */
    public function getAllCategories(): array { return $this->getCategories(); }
    public function getCategoryBySlug(string $slug): ?Category { return $this->getCategory($slug); }
    public function getProductBySlug(string $slug): ?Product { return $this->getProduct($slug); }
    /** @return list<ShopService> */
    public function getCategoryServices(int $categoryId, int $limit = 24): array
    {
        return $this->catalogRepo->findServicesByCategoryId($categoryId, $limit);
    }
    /** @return list<ShopService> */
    public function getAllServices(int $limit = 24): array { return $this->catalogRepo->findServices([], $limit); }

    public function getService(string|int $identifier): ?ShopService
    {
        return is_numeric($identifier)
            ? $this->catalogRepo->findServiceById((int) $identifier)
            : $this->catalogRepo->findServiceBySlug((string) $identifier);
    }

    public function getServiceBySlug(string $slug): ?ShopService
    {
        return $this->catalogRepo->findServiceBySlug($slug);
    }

    /**
     * Recursively filters categories and their children by StorefrontViewAccessPolicy,
     * verifying full ancestor chain access plus `isActive` and `specialAccess === 1`.
     *
     * @param list<Category>       $categories
     * @param array<string, mixed> $visitorContext
     * @param list<Category>|null  $rootCategories
     * @return list<Category>
     */
    public function filterAccessibleCategories(
        array $categories,
        StorefrontViewAccessPolicy $policy,
        array $visitorContext,
        ?array $rootCategories = null
    ): array {
        $allCats = $rootCategories ?? $categories;
        $visible = [];
        foreach ($categories as $cat) {
            if (!$this->isCategoryIdAccessible($cat->id, $allCats, $policy, $visitorContext)) {
                continue;
            }
            if ($cat->children !== []) {
                $cloned = clone $cat;
                $cloned->children = $this->filterAccessibleCategories(
                    $cat->children,
                    $policy,
                    $visitorContext,
                    $allCats
                );
                $visible[] = $cloned;
            } else {
                $visible[] = $cat;
            }
        }

        return $visible;
    }

    /**
     * Checks whether a category ID is accessible when present in the loaded taxonomy tree.
     *
     * @param list<Category> $allCategories
     * @param array<string, mixed> $visitorContext
     */
    public function isCategoryIdAccessible(
        ?int $categoryId,
        array $allCategories,
        StorefrontViewAccessPolicy $policy,
        array $visitorContext
    ): bool {
        if ($categoryId === null || $categoryId <= 0) {
            return true;
        }
        $indexed = $this->indexCategoriesById($allCategories);
        $cursor = $indexed[$categoryId] ?? null;
        $accessible = $cursor !== null;
        $visited = [];
        while ($accessible && $cursor !== null) {
            $entityRow = ['owner' => $cursor->owner, 'co_owners' => $cursor->coOwners];
            $accessible = $cursor->isActive
                && $cursor->specialAccess === 1
                && $policy->canAccess($cursor->viewAccess, $visitorContext, $entityRow);
            if (!$accessible || $cursor->parentId === null || $cursor->parentId <= 0 || isset($visited[$cursor->id])) {
                break;
            }
            $visited[$cursor->id] = true;
            $cursor = $indexed[$cursor->parentId] ?? null;
            $accessible = $cursor !== null;
        }

        return $accessible;
    }

    /**
     * Resolves all accessible category IDs from the full taxonomy tree for pre-pagination SQL filtering.
     *
     * @param list<Category>       $allCategories
     * @param array<string, mixed> $visitorContext
     * @return list<int>
     */
    public function resolveAccessibleCategoryIds(
        array $allCategories,
        StorefrontViewAccessPolicy $policy,
        array $visitorContext
    ): array {
        $accessible = [];
        foreach (array_keys($this->indexCategoriesById($allCategories)) as $cid) {
            if ($cid > 0 && $this->isCategoryIdAccessible($cid, $allCategories, $policy, $visitorContext)) {
                $accessible[] = $cid;
            }
        }

        return $accessible;
    }

    /**
     * @param list<Product> $products
     * @param list<Category> $allCategories
     * @param array<string, mixed> $visitorContext
     * @return list<Product>
     */
    public function filterProductsByCategoryAccess(
        array $products,
        array $allCategories,
        StorefrontViewAccessPolicy $policy,
        array $visitorContext
    ): array {
        return array_values(array_filter(
            $products,
            fn(Product $p): bool => $this->isCategoryIdAccessible(
                $p->categoryId,
                $allCategories,
                $policy,
                $visitorContext
            )
        ));
    }

    /**
     * @param list<ShopService> $services
     * @param list<Category> $allCategories
     * @param array<string, mixed> $visitorContext
     * @return list<ShopService>
     */
    public function filterServicesByCategoryAccess(
        array $services,
        array $allCategories,
        StorefrontViewAccessPolicy $policy,
        array $visitorContext
    ): array {
        return array_values(array_filter(
            $services,
            fn(ShopService $s): bool => $this->isCategoryIdAccessible(
                $s->categoryId,
                $allCategories,
                $policy,
                $visitorContext
            )
        ));
    }

    /**
     * @param list<Category> $categories
     * @return array<int, Category>
     */
    private function indexCategoriesById(array $categories): array
    {
        return $this->flattenCategoryTree($categories);
    }

    /**
     * @param list<Category> $categories
     * @return array<int, Category>
     */
    private function flattenCategoryTree(array $categories): array
    {
        $map = [];
        foreach ($categories as $cat) {
            $map[$cat->id] = $cat;
            if ($cat->children !== []) {
                foreach ($this->flattenCategoryTree($cat->children) as $cid => $child) {
                    $map[$cid] = $child;
                }
            }
        }

        return $map;
    }
}

