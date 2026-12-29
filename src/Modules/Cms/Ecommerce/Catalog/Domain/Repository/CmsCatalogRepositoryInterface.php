<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CmsService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CmsSupplier;

/**
 * Contract for storefront catalog queries, filtering, and entity hydration.
 *
 * @package App\Modules\Cms\Ecommerce\Catalog\Domain\Repository
 */
interface CmsCatalogRepositoryInterface
{
    /**
     * Retrieves paginated list of purchasable products with optional faceted filters.
     *
     * @param array<string, mixed> $filters (e.g. category_id, min_price, max_price, query, sort)
     * @param int                  $limit
     * @param int                  $offset
     * @return list<Product>
     */
    public function findProducts(array $filters = [], int $limit = 24, int $offset = 0): array;

    /**
     * Counts total purchasable products matching filter criteria.
     *
     * @param array<string, mixed> $filters
     * @return int
     */
    public function countProducts(array $filters = []): int;

    /**
     * Resolves product by primary key ID with loaded variants.
     */
    public function findProductById(int $id): ?Product;

    /**
     * Resolves product by URL slug with loaded variants.
     */
    public function findProductBySlug(string $slug): ?Product;

    /**
     * Retrieves all active categories organized in hierarchy.
     *
     * @return list<Category>
     */
    public function findCategories(): array;

    /**
     * Resolves single category by URL slug.
     */
    public function findCategoryBySlug(string $slug): ?Category;

    /**
     * Retrieves featured/bestseller products for storefront home showcase.
     *
     * @param int $limit
     * @return list<Product>
     */
    public function findFeaturedProducts(int $limit = 8): array;

    /**
     * Retrieves services matching filter criteria.
     *
     * @param array<string, mixed> $filters
     * @param int                  $limit
     * @param int                  $offset
     * @return list<CmsService>
     */
    public function findServices(array $filters = [], int $limit = 24, int $offset = 0): array;

    /**
     * Retrieves purchasable services assigned to a specific category.
     *
     * @param int $categoryId
     * @param int $limit
     * @param int $offset
     * @return list<CmsService>
     */
    public function findServicesByCategoryId(int $categoryId, int $limit = 24, int $offset = 0): array;

    /**
     * Resolves single purchasable service by primary key ID.
     */
    public function findServiceById(int $id): ?CmsService;

    /**
     * Resolves single purchasable service by URL slug.
     */
    public function findServiceBySlug(string $slug): ?CmsService;

    /**
     * Retrieves public hardware vendors and manufacturers for storefront.
     *
     * @return list<CmsSupplier>
     */
    public function findSuppliers(): array;

    /**
     * Resolves single vendor/manufacturer by URL slug.
     */
    public function findSupplierBySlug(string $slug): ?CmsSupplier;
}
