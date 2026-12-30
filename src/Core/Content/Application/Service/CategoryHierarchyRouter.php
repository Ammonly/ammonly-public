<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\CategoryNodeInterface;
use App\Core\Content\Domain\Contract\CmsContentCatalogProviderInterface;
use App\Core\Content\Domain\Contract\MenuRouteLookupInterface;
use App\Core\Content\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Content\Domain\Contract\PageNodeInterface;

/**
 * Tier-agnostic Category Hierarchy & Ancestor Menu Router.
 *
 * Resolves inherited `MenuItem` context (`active_menu_id`, `menu_lineage_ids`, `template_id`,
 * `sidebar_position`), builds hierarchical SEF URLs (`/{tier}/baza-wiedzy/dzial/poddzial/artykul`),
 * matches multi-segment category/article paths, and constructs full breadcrumb trails on any tier.
 */
final readonly class CategoryHierarchyRouter
{
    public const array CATEGORY_TARGET_TYPES = [
        'category_blog', 'category_list', 'category_tree_hub', 'category_faq', 'directory_cards',
        'cms_category', 'category_view',
    ];

    public function __construct(
        private ?MenuRouteLookupInterface $menuRouter = null,
        private ?CmsContentCatalogProviderInterface $catalogProvider = null,
        private string $tierFolderPrefix = '',
    ) {
    }

    public function menuRouter(): ?MenuRouteLookupInterface
    {
        return $this->menuRouter;
    }

    /**
     * @param list<CategoryNodeInterface> $allCategories
     * @param array<string, mixed>        $visitorContext
     * @return array{route: MenuRouteNodeInterface, anchor_category: CategoryNodeInterface}|null
     */
    public function resolveMenuAnchorForCategory(
        CategoryNodeInterface $category, array $allCategories, string $languageCode = '*', array $visitorContext = []
    ): ?array {
        $menuByCatId = $this->menuRouter !== null ? $this->indexCategoryMenuRoutes($languageCode, $visitorContext) : [];
        if ($menuByCatId === []) {
            return null;
        }
        $ancestors = CategoryTreeWalker::resolveAncestors($category, $allCategories);
        $matched = null;
        foreach (array_reverse([...$ancestors, $category]) as $candidate) {
            $cid = $candidate->categoryId();
            if (isset($menuByCatId[$cid])) {
                $route = $menuByCatId[$cid];
                $isSubNode = $cid !== $category->categoryId();
                $matched = [
                    'route' => $isSubNode ? $route->withLineageIds($route->effectiveLineageIds(), true) : $route,
                    'anchor_category' => $candidate,
                ];
                break;
            }
        }

        return $matched;
    }

    /** @param list<CategoryNodeInterface> $allCategories @param array<string, mixed> $visitorContext */
    public function resolveMenuRouteForArticle(
        PageNodeInterface $page, array $allCategories, string $languageCode = '*', array $visitorContext = []
    ): ?MenuRouteNodeInterface {
        $direct = $this->findDirectArticleMenuRoute($page->pageId(), $languageCode, $visitorContext);
        if ($direct !== null) {
            return $direct;
        }
        $catId = $page->pageCategoryId();
        $cat = $catId !== null ? CategoryTreeWalker::findById($allCategories, $catId) : null;
        $anchor = $cat !== null
            ? $this->resolveMenuAnchorForCategory($cat, $allCategories, $languageCode, $visitorContext) : null;

        return $anchor !== null
            ? $anchor['route']->withLineageIds($anchor['route']->effectiveLineageIds(), true) : null;
    }

    /** @param list<CategoryNodeInterface> $allCategories @param array<string, mixed> $visitorContext */
    public function buildCategoryUrl(
        CategoryNodeInterface $category, array $allCategories, string $languageCode = '*',
        string $basePrefix = '', string $fallbackMode = 'blog', array $visitorContext = []
    ): string {
        $prefix = rtrim($basePrefix, '/');
        $anchor = $this->resolveMenuAnchorForCategory($category, $allCategories, $languageCode, $visitorContext);
        if ($anchor === null) {
            $segment = ($fallbackMode === 'catalog' || $fallbackMode === 'shop') ? '/category/' : '/blog/';
            return $prefix . $segment . rawurlencode($category->categorySlug());
        }
        $menuBase = $this->resolveMenuBasePath($anchor['route'], $prefix);
        $relSlugs = CategoryTreeWalker::collectRelativeSlugs($anchor['anchor_category'], $category, $allCategories);

        return $relSlugs === []
            ? $menuBase : rtrim($menuBase, '/') . '/' . implode('/', array_map('rawurlencode', $relSlugs));
    }

    /** @param list<CategoryNodeInterface> $allCategories @param array<string, mixed> $visitorContext */
    public function buildArticleUrl(
        PageNodeInterface $page, array $allCategories, string $languageCode = '*',
        string $basePrefix = '', array $visitorContext = []
    ): string {
        $prefix = rtrim($basePrefix, '/');
        $direct = $this->findDirectArticleMenuRoute($page->pageId(), $languageCode, $visitorContext);
        if ($direct !== null) {
            return $this->resolveMenuBasePath($direct, $prefix);
        }
        $catId = $page->pageCategoryId();
        $cat = $catId !== null ? CategoryTreeWalker::findById($allCategories, $catId) : null;
        $anchor = $cat !== null
            ? $this->resolveMenuAnchorForCategory($cat, $allCategories, $languageCode, $visitorContext) : null;
        if ($anchor !== null && $cat !== null) {
            $catUrl = $this->buildCategoryUrl($cat, $allCategories, $languageCode, $prefix, 'blog', $visitorContext);
            return rtrim($catUrl, '/') . '/' . rawurlencode($page->pageSlug());
        }

        return $prefix . '/page/' . rawurlencode($page->pageSlug());
    }

    /**
     * @param array<string, mixed> $visitorContext
     * @return array{
     *     kind: 'category'|'article', menu_route: MenuRouteNodeInterface, category: CategoryNodeInterface,
     *     page: ?PageNodeInterface, breadcrumbs: list<array{label: string, url: string}>
     * }|null
     */
    public function matchHierarchicalPath(
        string $rawPath,
        string $languageCode = '*',
        string $basePrefix = '',
        array $visitorContext = [],
        string $homeLabel = 'Home'
    ): ?array {
        if ($this->menuRouter === null || $this->catalogProvider === null) {
            return null;
        }
        $allCategories = $this->catalogProvider->filterAccessibleCategories(
            $this->catalogProvider->getAllCategories(),
            $visitorContext
        );
        $prefix = rtrim($basePrefix, '/');
        $cleanPath = '/' . trim($rawPath, '/');
        $match = $this->findLongestMenuPrefixMatch($cleanPath, $prefix, $languageCode, $visitorContext);
        $anchorId = $match !== null ? ($match['route']->targetEntityId() ?? 0) : 0;
        $anchorCat = ($match !== null && $match['segments'] !== [] && $anchorId > 0)
            ? CategoryTreeWalker::findById($allCategories, $anchorId)
            : null;
        if ($match === null || $anchorCat === null) {
            return null;
        }

        return $this->walkSubtreeSegments($anchorCat, $match['route'], $match['segments'], [
            'all_cats' => $allCategories, 'lang' => $languageCode, 'prefix' => $prefix,
            'home_label' => $homeLabel, 'visitor_ctx' => $visitorContext,
        ]);
    }

    /**
     * @param list<CategoryNodeInterface> $allCategories
     * @param array<string, mixed>        $visitorContext
     * @return list<array{label: string, url: string}>
     */
    public function buildBreadcrumbs(
        ?CategoryNodeInterface $category,
        ?PageNodeInterface $page,
        array $allCategories,
        string $languageCode = '*',
        string $basePrefix = '',
        string $homeLabel = 'Home',
        array $visitorContext = []
    ): array {
        $prefix = rtrim($basePrefix, '/');
        $crumbs = [['label' => $homeLabel, 'url' => $prefix !== '' ? $prefix : '/']];
        if ($category !== null) {
            foreach ([...CategoryTreeWalker::resolveAncestors($category, $allCategories), $category] as $node) {
                $crumbs[] = [
                    'label' => $node->categoryTitle(),
                    'url'   => $this->buildCategoryUrl(
                        $node, $allCategories, $languageCode, $prefix, 'blog', $visitorContext
                    ),
                ];
            }
        }
        if ($page !== null) {
            $crumbs[] = [
                'label' => $page->pageTitle(),
                'url'   => $this->buildArticleUrl($page, $allCategories, $languageCode, $prefix, $visitorContext),
            ];
        }

        return $crumbs;
    }

    /** @param list<CategoryNodeInterface> $allCategories @return list<CategoryNodeInterface> */
    public static function resolveAncestors(CategoryNodeInterface $target, array $allCategories): array
    {
        return CategoryTreeWalker::resolveAncestors($target, $allCategories);
    }

    /** @param array<string, mixed> $visitorContext @return array<int, MenuRouteNodeInterface> */
    private function indexCategoryMenuRoutes(string $languageCode, array $visitorContext): array
    {
        $routes = $this->menuRouter?->listRoutesByTargetTypes(
            self::CATEGORY_TARGET_TYPES, $languageCode, $visitorContext
        ) ?? [];
        $map = [];
        foreach ($routes as $dto) {
            $eid = $dto->targetEntityId();
            if ($eid !== null && $eid > 0 && !isset($map[$eid])) {
                $map[$eid] = $dto;
            }
        }

        return $map;
    }

    /** @param array<string, mixed> $visitorContext */
    private function findDirectArticleMenuRoute(
        int $pageId, string $lang, array $visitorContext
    ): ?MenuRouteNodeInterface {
        if ($this->menuRouter === null || $pageId <= 0) {
            return null;
        }
        $routes = $this->menuRouter->listRoutesByTargetTypes(['single_article', 'cms_article'], $lang, $visitorContext);
        foreach ($routes as $dto) {
            if ($dto->targetEntityId() === $pageId) {
                return $dto;
            }
        }

        return null;
    }

    private function resolveMenuBasePath(MenuRouteNodeInterface $route, string $basePrefix): string
    {
        $raw = trim((string) ($route->routeUrl() ?? $route->routePath() ?? ''));
        if ($raw === '' || $raw === '#') {
            return $basePrefix !== '' ? $basePrefix : '/';
        }
        $resolved = '/' . ltrim($raw, '/');
        $folderPfx = rtrim($this->tierFolderPrefix, '/');
        if ($basePrefix !== '' && !str_starts_with($resolved, $basePrefix . '/') && $resolved !== $basePrefix) {
            $resolved = $basePrefix . $resolved;
        } elseif ($basePrefix === '' && $folderPfx !== '' && str_starts_with($resolved, $folderPfx . '/')) {
            $resolved = substr($resolved, strlen($folderPfx));
        }

        return rtrim($resolved, '/') ?: '/';
    }

    /**
     * @param array<string, mixed> $visitorContext
     * @return array{route: MenuRouteNodeInterface, segments: list<string>}|null
     */
    private function findLongestMenuPrefixMatch(
        string $cleanPath,
        string $basePrefix,
        string $languageCode,
        array $visitorContext
    ): ?array {
        $best = $this->matchPrefixInRoutes(
            $this->menuRouter?->listRoutesByTargetTypes(
                self::CATEGORY_TARGET_TYPES, $languageCode, $visitorContext
            ) ?? [],
            $cleanPath,
            $basePrefix
        );
        if ($best === null && $languageCode !== '*' && $languageCode !== '') {
            $best = $this->matchPrefixInRoutes(
                $this->menuRouter?->listRoutesByTargetTypes(
                    self::CATEGORY_TARGET_TYPES, '*', $visitorContext
                ) ?? [],
                $cleanPath,
                $basePrefix
            );
        }

        return $best;
    }

    /**
     * @param list<MenuRouteNodeInterface> $routes
     * @return array{route: MenuRouteNodeInterface, segments: list<string>}|null
     */
    private function matchPrefixInRoutes(array $routes, string $cleanPath, string $basePrefix): ?array
    {
        $best = null;
        $bestLen = -1;
        foreach ($routes as $dto) {
            if (($dto->targetEntityId() ?? 0) <= 0) {
                continue;
            }
            $base = $this->resolveMenuBasePath($dto, $basePrefix);
            if ($base !== '/' && str_starts_with($cleanPath, $base . '/') && strlen($base) > $bestLen) {
                $rest = trim(substr($cleanPath, strlen($base)), '/');
                $segments = $rest !== '' ? array_map('rawurldecode', explode('/', $rest)) : [];
                $best = ['route' => $dto, 'segments' => $segments];
                $bestLen = strlen($base);
            }
        }

        return $best;
    }

    /**
     * @param list<string>         $segments
     * @param array<string, mixed> $ctx
     * @return array{
     *     kind: 'category'|'article', menu_route: MenuRouteNodeInterface, category: CategoryNodeInterface,
     *     page: ?PageNodeInterface, breadcrumbs: list<array{label: string, url: string}>
     * }|null
     */
    private function walkSubtreeSegments(
        CategoryNodeInterface $anchorCat,
        MenuRouteNodeInterface $anchorRoute,
        array $segments,
        array $ctx
    ): ?array {
        /** @var list<CategoryNodeInterface> $allCategories */
        $allCategories = $ctx['all_cats'];
        /** @var array<string, mixed> $visitorContext */
        $visitorContext = $ctx['visitor_ctx'];
        [$lang, $prefix, $homeLabel] = [(string) $ctx['lang'], (string) $ctx['prefix'], (string) $ctx['home_label']];
        $inheritedRoute = $anchorRoute->withLineageIds($anchorRoute->effectiveLineageIds(), true);
        $currentCat = $anchorCat;
        $lastIdx = count($segments) - 1;
        foreach ($segments as $idx => $slug) {
            $childCat = CategoryTreeWalker::findDirectChildBySlug($currentCat->categoryId(), $slug, $allCategories);
            if ($childCat !== null) {
                $currentCat = $childCat;
                continue;
            }
            $page = $idx === $lastIdx
                ? $this->resolveAccessibleArticleInCategory($slug, $currentCat->categoryId(), $lang, $visitorContext)
                : null;
            return $page !== null ? [
                'kind' => 'article', 'menu_route' => $inheritedRoute, 'category' => $currentCat, 'page' => $page,
                'breadcrumbs' => $this->buildBreadcrumbs(
                    $currentCat, $page, $allCategories, $lang, $prefix, $homeLabel, $visitorContext
                ),
            ] : null;
        }

        return [
            'kind' => 'category', 'menu_route' => $inheritedRoute, 'category' => $currentCat, 'page' => null,
            'breadcrumbs' => $this->buildBreadcrumbs(
                $currentCat, null, $allCategories, $lang, $prefix, $homeLabel, $visitorContext
            ),
        ];
    }

    /** @param array<string, mixed> $visitorContext */
    private function resolveAccessibleArticleInCategory(
        string $slug,
        int $categoryId,
        string $languageCode,
        array $visitorContext
    ): ?PageNodeInterface {
        if ($this->catalogProvider === null) {
            return null;
        }
        $langFilter = $languageCode !== '*' && $languageCode !== '' ? $languageCode : null;
        $exact = $this->catalogProvider->findPageBySlug($slug);
        $page = ($exact !== null && $exact->pageCategoryId() === $categoryId)
            ? $exact
            : $this->catalogProvider->findPageBySlug($slug, $langFilter);
        if ($page === null || $page->pageCategoryId() !== $categoryId) {
            return null;
        }

        return $this->catalogProvider->canAccessRecord($page->pageViewAccess(), $visitorContext, $page->toAccessRow())
            ? $page : null;
    }
}
