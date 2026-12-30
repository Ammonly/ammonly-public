<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Infrastructure\Adapter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\CategoryNodeInterface;
use App\Core\Content\Domain\Contract\CmsContentCatalogProviderInterface;
use App\Core\Content\Domain\Contract\PageNodeInterface;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Application\Service\CmsCategoryHierarchyService;
use App\Core\Commerce\Catalog\Domain\Model\Category;
use App\Core\Content\Pages\Application\Service\CmsPageService;
use App\Core\Content\Pages\Domain\Model\CmsPage;
use PDOException;

/**
 * Adapter bridging Tier 4 (`shop`) catalog & pages services into the tier-agnostic `Core\Cms` contracts.
 */
final readonly class CmsCatalogAdapter implements CmsContentCatalogProviderInterface
{
    public function __construct(
        private ?CmsCatalogService $catalogService = null,
        private ?CmsPageService $pageService = null,
        private TierVisibilityAccessPolicy $accessPolicy = new TierVisibilityAccessPolicy(),
    ) {
    }

    /** @return list<CategoryNodeInterface> */
    public function getAllCategories(): array
    {
        try {
            return $this->catalogService?->getAllCategories() ?? [];
        } catch (PDOException $e) {
            error_log('[CmsCatalogAdapter] getAllCategories fallback: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param list<CategoryNodeInterface> $categories
     * @return list<CategoryNodeInterface>
     */
    public function buildLocalizedCategoryTree(array $categories, string $locale = '*'): array
    {
        /** @var list<Category> $typed */
        $typed = array_values(array_filter($categories, static fn(object $c): bool => $c instanceof Category));

        return CmsCategoryHierarchyService::buildLocalizedTree($typed, $locale);
    }

    /**
     * @param list<CategoryNodeInterface> $categories
     * @param array<string, mixed>        $visitorContext
     * @return list<CategoryNodeInterface>
     */
    public function filterAccessibleCategories(array $categories, array $visitorContext = []): array
    {
        if ($this->catalogService === null) {
            return [];
        }
        /** @var list<Category> $typed */
        $typed = array_values(array_filter($categories, static fn(object $c): bool => $c instanceof Category));

        return $this->catalogService->filterAccessibleCategories($typed, $this->accessPolicy, $visitorContext);
    }

    /**
     * @param list<CategoryNodeInterface> $allCategories
     * @param array<string, mixed>        $visitorContext
     */
    public function isCategoryIdAccessible(
        ?int $categoryId,
        array $allCategories,
        array $visitorContext = []
    ): bool {
        if ($categoryId === null || $this->catalogService === null) {
            return true;
        }
        /** @var list<Category> $typed */
        $typed = array_values(array_filter($allCategories, static fn(object $c): bool => $c instanceof Category));

        return $this->catalogService->isCategoryIdAccessible($categoryId, $typed, $this->accessPolicy, $visitorContext);
    }

    public function findPageBySlug(string $slug, ?string $locale = null): ?PageNodeInterface
    {
        try {
            return $this->pageService?->getPageBySlug($slug, $locale);
        } catch (PDOException $e) {
            error_log('[CmsCatalogAdapter] findPageBySlug fallback: ' . $e->getMessage());
            return null;
        }
    }

    /** @return list<PageNodeInterface> */
    public function getNavigationPages(string $locale = '*'): array
    {
        try {
            return $this->pageService?->getNavigationPages($locale) ?? [];
        } catch (PDOException $e) {
            error_log('[CmsCatalogAdapter] getNavigationPages fallback: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param list<PageNodeInterface> $pages
     * @param array<string, mixed>    $visitorContext
     * @return list<PageNodeInterface>
     */
    public function filterAccessiblePages(array $pages, array $visitorContext = []): array
    {
        if ($this->pageService === null) {
            return [];
        }
        /** @var list<CmsPage> $typed */
        $typed = array_values(array_filter($pages, static fn(object $p): bool => $p instanceof CmsPage));

        return $this->pageService->filterAccessiblePages($typed, $this->accessPolicy, $visitorContext);
    }

    /**
     * @param array<string, mixed> $visitorContext
     * @param array<string, mixed> $row
     */
    public function canAccessRecord(string $viewAccess, array $visitorContext = [], array $row = []): bool
    {
        return $this->accessPolicy->canAccess($viewAccess, $visitorContext, $row);
    }
}
