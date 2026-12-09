<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Pages\Domain\Model\ShopPage;
use App\Modules\Shop\Pages\Domain\Repository\ShopPageRepositoryInterface;

/**
 * Application service orchestrating storefront CMS page, blog category, and featured article retrieval.
 *
 * @package App\Modules\Shop\Pages\Application\Service
 */
final readonly class ShopPageService
{
    public function __construct(
        private ShopPageRepositoryInterface $pageRepo
    ) {
    }

    /**
     * Resolves an active page by slug with optional language preference.
     *
     * @param string      $slug         Page URL slug.
     * @param string|null $languageCode Optional ISO language code.
     * @return ShopPage|null
     */
    public function getPageBySlug(string $slug, ?string $languageCode = null): ?ShopPage
    {
        $normalized = trim(strtolower($slug));
        if ($normalized === '') {
            return null;
        }

        return $this->pageRepo->findBySlug($normalized, $languageCode);
    }

    /**
     * Resolves a page by primary key ID.
     *
     * @param int $id
     * @return ShopPage|null
     */
    public function getPageById(int $id): ?ShopPage
    {
        if ($id <= 0) {
            return null;
        }

        return $this->pageRepo->findById($id);
    }

    /**
     * Retrieves all active pages for storefront footer and sidebar navigation.
     *
     * @param string|null $languageCode
     * @return list<ShopPage>
     */
    public function getNavigationPages(?string $languageCode = null): array
    {
        return $this->pageRepo->findAllActive($languageCode);
    }

    /**
     * Retrieves published articles for a category or subtree of categories.
     *
     * @param list<int> $categoryIds
     * @param string    $languageCode
     * @param string    $sortMode
     * @param int       $limit
     * @param int       $offset
     * @return list<ShopPage>
     */
    public function getCategoryArticles(
        array $categoryIds,
        string $languageCode = '*',
        string $sortMode = 'publish_desc',
        int $limit = 24,
        int $offset = 0
    ): array {
        return $this->pageRepo->findByCategoryIds($categoryIds, $languageCode, $sortMode, $limit, $offset);
    }

    /**
     * Retrieves currently active featured articles.
     *
     * @param string $languageCode
     * @param int    $limit
     * @return list<ShopPage>
     */
    public function getFeaturedArticles(string $languageCode = '*', int $limit = 6): array
    {
        return $this->pageRepo->findFeaturedArticles($languageCode, $limit);
    }

    /**
     * Increments article hit counter.
     *
     * @param int $pageId
     * @return void
     */
    public function recordPageView(int $pageId): void
    {
        $this->pageRepo->incrementHits($pageId);
    }

    /**
     * Evaluates combined page + parent-category `view_access` for `$visitorContext`.
     *
     * @param array<string, mixed> $visitorContext
     */
    public function isPageAccessible(
        ShopPage $page,
        StorefrontViewAccessPolicy $policy,
        array $visitorContext,
        ?ShopCatalogService $catalogService = null
    ): bool {
        if (!$policy->canAccess($page->viewAccess, $visitorContext, $page->toArray())) {
            return false;
        }
        if ($catalogService === null || $page->categoryId === null || $page->categoryId <= 0) {
            return true;
        }

        return $catalogService->isCategoryIdAccessible(
            $page->categoryId,
            $catalogService->getAllCategories(),
            $policy,
            $visitorContext
        );
    }

    /**
     * Filters pages by StorefrontViewAccessPolicy (and parent category access when `$catalogService` is provided).
     *
     * @param list<ShopPage>       $pages
     * @param array<string, mixed> $visitorContext
     * @return list<ShopPage>
     */
    public function filterAccessiblePages(
        array $pages,
        StorefrontViewAccessPolicy $policy,
        array $visitorContext,
        ?ShopCatalogService $catalogService = null
    ): array {
        return array_values(array_filter(
            $pages,
            fn(ShopPage $p): bool => $this->isPageAccessible($p, $policy, $visitorContext, $catalogService)
        ));
    }
}
