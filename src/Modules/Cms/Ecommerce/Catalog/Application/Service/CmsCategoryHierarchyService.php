<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;

/**
 * Assembles Nested-Set / parent-child category trees, rolls up subtree product/service counts,
 * resolves root-to-parent breadcrumbs, determines category display modes, splits SEO descriptions,
 * and builds multilingual `hreflang` alternates via `association_key`.
 */
final readonly class CmsCategoryHierarchyService
{
    /**
     * @param list<Category> $flatOrTreeCategories
     * @return list<Category>
     */
    public static function buildLocalizedTree(array $flatOrTreeCategories, string $locale = '*'): array
    {
        $normLocale = strtolower(trim($locale));
        $byId = [];
        foreach (self::flatten($flatOrTreeCategories) as $cat) {
            $matchesLocale = $normLocale === '' || $normLocale === '*'
                || $cat->languageCode === '*' || strtolower($cat->languageCode) === $normLocale;
            if ($matchesLocale) {
                $cloned = clone $cat;
                $cloned->children = [];
                $byId[$cloned->id] = $cloned;
            }
        }

        $roots = [];
        foreach ($byId as $cat) {
            if ($cat->parentId !== null && isset($byId[$cat->parentId]) && $cat->parentId !== $cat->id) {
                $byId[$cat->parentId]->children[] = $cat;
            } else {
                $roots[] = $cat;
            }
        }

        foreach ($roots as $root) {
            self::rollupSubtreeCounts($root);
        }

        return $roots;
    }

    /**
     * @param list<Category> $allCategories
     * @return list<Category>
     */
    public static function resolveAncestors(Category $target, array $allCategories): array
    {
        $flat = self::flatten($allCategories);
        if ($target->lft > 0 && $target->rgt > $target->lft) {
            $ancestors = array_values(array_filter(
                $flat,
                static fn(Category $c): bool => $c->id !== $target->id
                    && $c->lft > 0
                    && $c->lft < $target->lft
                    && $c->rgt > $target->rgt
            ));
            if ($ancestors !== []) {
                usort($ancestors, static fn(Category $a, Category $b): int => $a->lft <=> $b->lft);
                return $ancestors;
            }
        }

        $byId = [];
        foreach ($flat as $c) {
            $byId[$c->id] = $c;
        }
        $chain = [];
        $visited = [$target->id => true];
        $currId = $target->parentId;
        while ($currId !== null && isset($byId[$currId]) && !isset($visited[$currId])) {
            $visited[$currId] = true;
            array_unshift($chain, $byId[$currId]);
            $currId = $byId[$currId]->parentId;
        }

        return $chain;
    }

    public static function resolveDisplayMode(Category $category, int $directProductCount): string
    {
        $hasVisibleSubcats = $category->showSubcategories && $category->children !== [];
        if (!$hasVisibleSubcats) {
            return 'leaf_plp';
        }

        return ($directProductCount === 0 && $category->level <= 1)
            ? 'department_hub'
            : 'subcategories_and_products';
    }

    /**
     * @return array{top: ?string, bottom: ?string}
     */
    public static function splitSeoDescriptions(?string $description, string $position, int $currentPage = 1): array
    {
        $clean = trim((string) $description);
        if ($clean === '' || $position === 'hidden') {
            return ['top' => null, 'bottom' => null];
        }
        if ($position === 'below') {
            return ['top' => null, 'bottom' => $currentPage === 1 ? $clean : null];
        }
        $top = $clean;
        $bottom = null;
        if (str_contains($clean, '<!-- more -->')) {
            [$intro, $more] = explode('<!-- more -->', $clean, 2);
            $top = trim($intro) !== '' ? trim($intro) : null;
            $bottom = ($currentPage === 1 && trim($more) !== '') ? trim($more) : null;
        }

        return ['top' => $top, 'bottom' => $bottom];
    }

    /**
     * @param list<Category>        $allCategories
     * @param list<string>          $allowedLocales
     * @param array<string, mixed>  $visitorContext
     * @return list<array{hreflang: string, href: string}>
     */
    public static function buildHreflangAlternates(
        Category $target,
        array $allCategories,
        SchemaOrgAndHreflangBuilder $seoBuilder,
        array $allowedLocales = ['en', 'pl'],
        ?\App\Core\Cms\Application\Service\CategoryHierarchyRouter $hierarchyRouter = null,
        ?string $pathPrefix = null,
        array $visitorContext = [],
    ): array {
        $prefix = $pathPrefix
            ?? \App\Modules\Cms\Start\Settings\Presentation\Service\CmsBaseUrlResolver::resolveShopPathPrefix();
        $alternates = self::collectAssociatedCategoryLinks(
            $target, $allCategories, $hierarchyRouter, $prefix, $visitorContext
        );
        if ($alternates === []) {
            $base = self::resolveCategoryBasePath(
                $target, $allCategories, $hierarchyRouter, '*', $prefix, $visitorContext
            );
            foreach ($allowedLocales !== [] ? $allowedLocales : ['en', 'pl'] as $loc) {
                $cleanLoc = strtolower(trim($loc));
                if ($cleanLoc !== '') {
                    $alternates[$cleanLoc] = $base . '?lang=' . rawurlencode($cleanLoc);
                }
            }
        }

        return $seoBuilder->buildHreflangTags($alternates, $allowedLocales[0] ?? 'en');
    }

    /**
     * @param list<Category>       $allCategories
     * @param array<string, mixed> $visitorContext
     * @return array<string, string>
     */
    private static function collectAssociatedCategoryLinks(
        Category $target,
        array $allCategories,
        ?\App\Core\Cms\Application\Service\CategoryHierarchyRouter $hierarchyRouter = null,
        string $pathPrefix = '/cms',
        array $visitorContext = [],
    ): array {
        if ($target->associationKey === null || $target->associationKey === '') {
            return [];
        }
        $alternates = [];
        foreach (self::flatten($allCategories) as $cand) {
            if ($cand->associationKey === $target->associationKey && $cand->languageCode !== '*') {
                $lang = strtolower($cand->languageCode);
                $alternates[$lang] = self::resolveCategoryBasePath(
                    $cand, $allCategories, $hierarchyRouter, $lang, $pathPrefix, $visitorContext
                );
            }
        }

        return $alternates;
    }

    /**
     * @param list<Category>       $allCategories
     * @param array<string, mixed> $visitorContext
     */
    public static function resolveCategoryBasePath(
        Category $category,
        array $allCategories = [],
        ?\App\Core\Cms\Application\Service\CategoryHierarchyRouter $hierarchyRouter = null,
        string $locale = '*',
        ?string $pathPrefix = null,
        array $visitorContext = [],
    ): string {
        $prefix = $pathPrefix
            ?? \App\Modules\Cms\Start\Settings\Presentation\Service\CmsBaseUrlResolver::resolveShopPathPrefix();
        if ($hierarchyRouter !== null) {
            return $hierarchyRouter->buildCategoryUrl(
                $category,
                $allCategories,
                $locale,
                $prefix,
                $category->categoryScope === 'cms' ? 'blog' : 'shop',
                $visitorContext
            );
        }

        return ($prefix !== '' ? rtrim($prefix, '/') : '') . '/category/' . rawurlencode($category->slug);
    }

    /**
     * @param array<string, mixed> $catalogState
     * @param list<Category>       $allCategories
     * @param list<Category>       $visibleCategories
     * @param array<string, mixed> $routingOptions
     * @return array<string, mixed>
     */
    public static function enrichCategoryPageState(
        Category $currentCategory,
        array $catalogState,
        array $allCategories,
        array $visibleCategories,
        ?SchemaOrgAndHreflangBuilder $seoBuilder = null,
        array $routingOptions = [],
    ): array {
        $page = max(1, (int) ($catalogState['current_page'] ?? 1));
        $seoDesc = self::splitSeoDescriptions(
            $currentCategory->description,
            $currentCategory->descriptionPosition,
            $page
        );
        $seo = $seoBuilder ?? new SchemaOrgAndHreflangBuilder();
        $products = is_array($catalogState['products'] ?? null) ? $catalogState['products'] : [];
        $router = ($routingOptions['hierarchy_router'] ?? null)
            instanceof \App\Core\Cms\Application\Service\CategoryHierarchyRouter
            ? $routingOptions['hierarchy_router'] : null;
        $prefix = isset($routingOptions['path_prefix']) && is_string($routingOptions['path_prefix'])
            ? $routingOptions['path_prefix']
            : \App\Modules\Cms\Start\Settings\Presentation\Service\CmsBaseUrlResolver::resolveShopPathPrefix();
        $locale = isset($routingOptions['locale']) && is_string($routingOptions['locale'])
            ? $routingOptions['locale'] : '*';
        $visitorCtx = is_array($routingOptions['visitor_ctx'] ?? null) ? $routingOptions['visitor_ctx'] : [];
        $catUrl = self::resolveCategoryBasePath(
            $currentCategory, $allCategories, $router, $locale, $prefix, $visitorCtx
        );

        $ancestryPool = $visibleCategories !== [] ? $visibleCategories : $allCategories;

        return array_merge($catalogState, [
            'page_title'             => $currentCategory->metaTitle ?: $currentCategory->name,
            'meta_description'       => $currentCategory->metaDescription ?: $currentCategory->description,
            'meta_robots'            => $currentCategory->metaRobots,
            'canonical_url'          => $currentCategory->canonicalUrl ?: $catUrl,
            'current_category'       => $currentCategory,
            'categories'             => $visibleCategories,
            'category_ancestors'     => self::resolveAncestors($currentCategory, $ancestryPool),
            'subcategories'          => $currentCategory->showSubcategories ? $currentCategory->children : [],
            'category_display_mode'  => self::resolveDisplayMode($currentCategory, count($products)),
            'seo_top_description'    => $seoDesc['top'],
            'seo_bottom_description' => $seoDesc['bottom'],
            'hreflang_tags'          => self::buildHreflangAlternates(
                $currentCategory, $visibleCategories, $seo, ['en', 'pl'], $router, $prefix, $visitorCtx
            ),
            'pagination_base_url'    => $catUrl,
        ]);
    }

    /**
     * Pure Application-layer assembly of `/cms/category/{slug}` view context.
     *
     * @param array{
     *     catalog: CmsCatalogService,
     *     filter: CmsCatalogQueryFilterService,
     *     policy: CmsViewAccessPolicy,
     *     seo: ?SchemaOrgAndHreflangBuilder,
     *     hierarchy_router?: ?\App\Core\Cms\Application\Service\CategoryHierarchyRouter,
     *     path_prefix?: string
     * } $services
     * @param list<Category>                               $allCategories
     * @param array<string, mixed>                         $queryParams
     * @param array{is_authenticated: bool, user_id: ?int} $visitorCtx
     * @return array<string, mixed>
     */
    public static function resolveFullCategoryPageContext(
        Category $currentCategory,
        array $allCategories,
        array $services,
        array $queryParams,
        array $visitorCtx,
        string $locale = 'pl'
    ): array {
        $catalogService = $services['catalog'];
        $policy = $services['policy'];
        $visibleCategories = CmsCatalogCategoryFilter::filterTree(
            $catalogService->filterAccessibleCategories(
                self::buildLocalizedTree($allCategories, $locale),
                $policy,
                $visitorCtx
            )
        );
        $filteredCurrent = self::findById($visibleCategories, $currentCategory->id) ?? $currentCategory;
        $router = $services['hierarchy_router'] ?? null;
        $prefix = $services['path_prefix']
            ?? \App\Modules\Cms\Start\Settings\Presentation\Service\CmsBaseUrlResolver::resolveShopPathPrefix();
        $baseUrl = self::resolveCategoryBasePath(
            $filteredCurrent, $allCategories, $router, $locale, $prefix, $visitorCtx
        );
        $params = array_merge($queryParams, ['category' => $filteredCurrent->slug]);
        $perPage = isset($queryParams['_per_page']) && is_int($queryParams['_per_page'])
            ? max(1, min(100, $queryParams['_per_page']))
            : 12;
        $rawState = $services['filter']->resolveCatalogViewState($params, $perPage, $baseUrl, $locale);
        $rawState['products'] = $catalogService->filterProductsByCategoryAccess(
            is_array($rawState['products'] ?? null) ? $rawState['products'] : [],
            $allCategories,
            $policy,
            $visitorCtx
        );
        $enriched = self::enrichCategoryPageState(
            $filteredCurrent,
            $rawState,
            $allCategories,
            $visibleCategories,
            $services['seo'],
            [
                'hierarchy_router' => $router,
                'path_prefix'      => $prefix,
                'locale'           => $locale,
                'visitor_ctx'      => $visitorCtx,
            ]
        );
        $enriched['services'] = $catalogService->filterServicesByCategoryAccess(
            $catalogService->getCategoryServices($filteredCurrent->id, 48),
            $allCategories,
            $policy,
            $visitorCtx
        );
        $enriched['active_tab'] = (string) ($queryParams['tab'] ?? 'all');

        return $enriched;
    }

    /** @param list<Category> $categories */
    private static function findById(array $categories, int $id): ?Category
    {
        foreach (self::flatten($categories) as $cat) {
            if ($cat->id === $id) {
                return $cat;
            }
        }

        return null;
    }

    /**
     * @param list<Category> $categories
     * @return list<Category>
     */
    private static function flatten(array $categories): array
    {
        $flat = [];
        foreach ($categories as $cat) {
            $flat[$cat->id] = $cat;
            if ($cat->children !== []) {
                foreach (self::flatten($cat->children) as $child) {
                    $flat[$child->id] = $child;
                }
            }
        }

        return array_values($flat);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rollupSubtreeCounts(Category $node): array
    {
        $prodSum = $node->productsCount;
        $servSum = $node->servicesCount;
        $artSum = $node->articlesCount;
        foreach ($node->children as $child) {
            [$cp, $cs, $ca] = self::rollupSubtreeCounts($child);
            $prodSum += $cp;
            $servSum += $cs;
            $artSum += $ca;
        }
        $node->productsCount = $prodSum;
        $node->servicesCount = $servSum;
        $node->articlesCount = $artSum;

        return [$prodSum, $servSum, $artSum];
    }
}
