<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tier-agnostic read & access-filtering provider supplying categories and CMS pages/articles
 * to `CategoryHierarchyRouter` and `CategoryTreeMenuBuilder` on any tier.
 */
interface CmsContentCatalogProviderInterface
{
    /** @return list<CategoryNodeInterface> */
    public function getAllCategories(): array;

    /**
     * @param list<CategoryNodeInterface> $categories
     * @return list<CategoryNodeInterface>
     */
    public function buildLocalizedCategoryTree(array $categories, string $locale = '*'): array;

    /**
     * @param list<CategoryNodeInterface> $categories
     * @param array<string, mixed>        $visitorContext
     * @return list<CategoryNodeInterface>
     */
    public function filterAccessibleCategories(array $categories, array $visitorContext = []): array;

    /**
     * @param list<CategoryNodeInterface> $allCategories
     * @param array<string, mixed>        $visitorContext
     */
    public function isCategoryIdAccessible(
        ?int $categoryId,
        array $allCategories,
        array $visitorContext = []
    ): bool;

    public function findPageBySlug(string $slug, ?string $locale = null): ?PageNodeInterface;

    /** @return list<PageNodeInterface> */
    public function getNavigationPages(string $locale = '*'): array;

    /**
     * @param list<PageNodeInterface> $pages
     * @param array<string, mixed>    $visitorContext
     * @return list<PageNodeInterface>
     */
    public function filterAccessiblePages(array $pages, array $visitorContext = []): array;

    /**
     * @param array<string, mixed> $visitorContext
     * @param array<string, mixed> $row
     */
    public function canAccessRecord(string $viewAccess, array $visitorContext = [], array $row = []): bool;
}
