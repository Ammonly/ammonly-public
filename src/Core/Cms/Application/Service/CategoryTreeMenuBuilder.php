<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cms\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\CategoryNodeInterface;
use App\Core\Cms\Domain\Contract\CmsContentCatalogProviderInterface;
use App\Core\Cms\Domain\Contract\PageNodeInterface;

/**
 * Tier-agnostic Categories & Documentation Sidebar Tree Builder.
 *
 * Builds an arbitrarily nested category & subcategory tree starting from any selected
 * parent category (`root_category_id` / slug / `active_menu`), with rolled-up item or article
 * counts, optional child articles in tree, and active-branch auto-expansion on any tier.
 */
final readonly class CategoryTreeMenuBuilder
{
    private const string DEFAULT_FALLBACK_IMAGE = '/assets/images/shop/category-fallback.webp';

    public function __construct(
        private ?CmsContentCatalogProviderInterface $catalogProvider = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array<string, mixed>>
     */
    public function buildTree(array $options = []): array
    {
        if ($this->catalogProvider === null) {
            return [];
        }
        $visitorCtx = is_array($options['visitor_context'] ?? null) ? $options['visitor_context'] : [];
        $locale = (string) ($options['language_code'] ?? '*');
        $mode = strtolower(trim((string) ($options['mode'] ?? 'catalog')));
        $isCmsMode = in_array($mode, ['blog', 'knowledge_base', 'kb', 'cms'], true);
        $scope = $isCmsMode ? 'cms' : 'shop';

        $allCategories = $this->catalogProvider->getAllCategories();
        $localizedTree = $this->catalogProvider->buildLocalizedCategoryTree($allCategories, $locale);
        $accessibleTree = $this->catalogProvider->filterAccessibleCategories($localizedTree, $visitorCtx);
        $branchRoots = $this->resolveStartingNodes($accessibleTree, $scope, $options);
        if ($branchRoots === []) {
            return [];
        }

        $showCounts = !isset($options['show_counts']) || filter_var($options['show_counts'], FILTER_VALIDATE_BOOL);
        $showEmpty = !isset($options['show_empty_categories'])
            || filter_var($options['show_empty_categories'], FILTER_VALIDATE_BOOL);
        $showArticles = !empty($options['show_articles_in_tree']);
        $needsArticleMap = $isCmsMode && ($showArticles || $showCounts || !$showEmpty);
        $articlesByCat = $needsArticleMap
            ? $this->groupAccessibleArticlesByCategory($locale, $allCategories, $visitorCtx)
            : [];
        $unfilteredByCat = ($needsArticleMap && $locale !== '*')
            ? $this->groupAccessibleArticlesByCategory('*', $allCategories, $visitorCtx)
            : $articlesByCat;
        $ctx = $this->buildTraversalContext(
            $options, $allCategories, $articlesByCat, $unfilteredByCat, $isCmsMode, $locale, $visitorCtx
        );

        return $this->normalizeLevel($branchRoots, 1, $ctx, $scope);
    }

    /**
     * @param list<CategoryNodeInterface> $roots
     * @param array<string, mixed>        $options
     * @return list<CategoryNodeInterface>
     */
    private function resolveStartingNodes(array $roots, string $scope, array $options): array
    {
        $scopedRoots = array_values(array_filter(
            $roots,
            static fn(CategoryNodeInterface $cat): bool => $cat->matchesScope($scope)
        ));
        $rawRoot = trim((string) ($options['root_category'] ?? $options['root_category_id'] ?? ''));
        if ($rawRoot === '' || $rawRoot === '0' || strtolower($rawRoot) === 'all') {
            return $scopedRoots;
        }
        if (in_array(strtolower($rawRoot), ['active_menu', 'dynamic', 'menu'], true)) {
            return $this->resolveDynamicMenuStartingNodes($scopedRoots, $scope, $options);
        }
        $target = $this->findNodeInTree($scopedRoots, $rawRoot);

        return $target !== null ? $this->filterScopedChildren($target, $scope) : [];
    }

    /**
     * @param list<CategoryNodeInterface> $scopedRoots
     * @param array<string, mixed>        $options
     * @return list<CategoryNodeInterface>
     */
    private function resolveDynamicMenuStartingNodes(array $scopedRoots, string $scope, array $options): array
    {
        $menuCatId = (int) ($options['active_menu_category_id'] ?? 0);
        $anchor = $menuCatId > 0 ? $this->findNodeInTree($scopedRoots, (string) $menuCatId) : null;
        if ($anchor === null) {
            return $scopedRoots;
        }
        $children = $this->filterScopedChildren($anchor, $scope);

        return ($children === [] && !empty($options['show_articles_in_tree'])) ? [$anchor] : $children;
    }

    /** @return list<CategoryNodeInterface> */
    private function filterScopedChildren(CategoryNodeInterface $node, string $scope): array
    {
        return array_values(array_filter(
            $node->childCategories(),
            static fn(CategoryNodeInterface $c): bool => $c->matchesScope($scope)
        ));
    }

    /** @param list<CategoryNodeInterface> $nodes */
    private function findNodeInTree(array $nodes, string $idOrSlug): ?CategoryNodeInterface
    {
        $isNumeric = ctype_digit($idOrSlug);
        $targetId = $isNumeric ? (int) $idOrSlug : 0;
        $targetSlug = strtolower($idOrSlug);
        $found = null;
        foreach ($nodes as $node) {
            $matches = ($isNumeric && $node->categoryId() === $targetId)
                || strtolower($node->categorySlug()) === $targetSlug;
            if ($matches) {
                $found = $node;
                break;
            }
            $nested = $this->findNodeInTree($node->childCategories(), $idOrSlug);
            if ($nested !== null) {
                $found = $nested;
                break;
            }
        }

        return $found;
    }

    /**
     * @param list<CategoryNodeInterface>    $allCategories
     * @param array<string, mixed>           $visitorCtx
     * @return array<int, list<PageNodeInterface>>
     */
    private function groupAccessibleArticlesByCategory(string $locale, array $allCategories, array $visitorCtx): array
    {
        if ($this->catalogProvider === null) {
            return [];
        }
        $pages = $this->catalogProvider->filterAccessiblePages(
            $this->catalogProvider->getNavigationPages($locale),
            $visitorCtx
        );
        $grouped = [];
        foreach ($pages as $page) {
            $catId = $page->pageCategoryId();
            if ($catId !== null && $catId > 0 && $this->catalogProvider->isCategoryIdAccessible(
                $catId, $allCategories, $visitorCtx
            )) {
                $grouped[$catId][] = $page;
            }
        }

        return $grouped;
    }

    /**
     * @param array<string, mixed>               $options
     * @param list<CategoryNodeInterface>        $allCategories
     * @param array<int, list<PageNodeInterface>> $articlesByCat
     * @param array<int, list<PageNodeInterface>> $unfilteredByCat
     * @param array<string, mixed>               $visitorCtx
     * @return array<string, mixed>
     */
    private function buildTraversalContext(
        array $options, array $allCategories, array $articlesByCat, array $unfilteredByCat,
        bool $isCmsMode, string $locale, array $visitorCtx
    ): array {
        $rawBase = $options['base_prefix'] ?? $options['base_path'] ?? $options['shop_base'] ?? '';

        return [
            'max_depth'        => max(0, (int) ($options['max_depth'] ?? 0)),
            'expand_mode'      => strtolower(trim((string) ($options['expand_mode'] ?? 'active_branch'))),
            'show_counts'      => !isset($options['show_counts'])
                || filter_var($options['show_counts'], FILTER_VALIDATE_BOOL),
            'show_empty'       => !isset($options['show_empty_categories'])
                || filter_var($options['show_empty_categories'], FILTER_VALIDATE_BOOL),
            'show_articles'    => !empty($options['show_articles_in_tree']),
            'is_cms'           => $isCmsMode,
            'base_prefix'      => rtrim(trim((string) $rawBase), '/'),
            'fallback_image'   => (string) ($options['fallback_image'] ?? self::DEFAULT_FALLBACK_IMAGE),
            'current_path'     => rtrim((string) ($options['current_path'] ?? ''), '/') ?: '/',
            'current_slug'     => strtolower(trim((string) ($options['current_slug'] ?? ''))),
            'active_cat_id'    => (int) ($options['active_category_id'] ?? 0),
            'all_cats'         => $allCategories,
            'articles_map'     => $articlesByCat,
            'unfiltered_map'   => $unfilteredByCat,
            'locale'           => $locale,
            'visitor_ctx'      => $visitorCtx,
        ];
    }

    /**
     * @param list<CategoryNodeInterface> $nodes
     * @param array<string, mixed>        $ctx
     * @return list<array<string, mixed>>
     */
    private function normalizeLevel(array $nodes, int $depth, array $ctx, string $scope): array
    {
        $maxDepth = (int) $ctx['max_depth'];
        $canRecurse = $maxDepth === 0 || $depth < $maxDepth;
        $out = [];
        foreach ($nodes as $cat) {
            if (!$cat->matchesScope($scope)) {
                continue;
            }
            $url = $this->resolveCategoryHref($cat, $ctx);
            $children = ($canRecurse && $cat->childCategories() !== [])
                ? $this->normalizeLevel($cat->childCategories(), $depth + 1, $ctx, $scope)
                : [];
            $articles = !empty($ctx['show_articles'])
                ? $this->normalizeCategoryArticles($cat->categoryId(), $ctx)
                : [];
            $count = $this->resolveNodeItemCount($cat, $ctx);
            if (!$ctx['show_empty'] && $count === 0 && $children === [] && $articles === []) {
                continue;
            }
            [$isSelfActive, $isOpen] = $this->resolveNodeActiveState($cat, $url, $children, $articles, $ctx);
            $teaser = self::resolveCategoryTileTeaser($cat);
            $out[] = [
                'id' => $cat->categoryId(), 'slug' => $cat->categorySlug(),
                'name' => $cat->categoryTitle(), 'title' => $cat->categoryTitle(),
                'intro' => $cat->categoryIntro() ?? '',
                'description' => $teaser,
                'icon_class' => self::sanitizeIconClass($cat->categoryIconClass()),
                'url' => $url, 'count' => $count, 'articles_count' => $count,
                'show_count' => (bool) $ctx['show_counts'],
                'image_url' => $this->sanitizeLocalMediaUrl(
                    (string) ($cat->categoryImageUrl() ?? ''), (string) $ctx['fallback_image']
                ),
                'is_active' => $isSelfActive, 'is_open' => $isOpen, 'depth' => $depth,
                'children' => $children, 'articles' => $articles,
            ];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $children
     * @param list<array<string, mixed>> $articles
     * @param array<string, mixed>       $ctx
     * @return array{0: bool, 1: bool}
     */
    private function resolveNodeActiveState(
        CategoryNodeInterface $cat, string $url, array $children, array $articles, array $ctx
    ): array {
        $isSelfActive = ((int) $ctx['active_cat_id'] === $cat->categoryId())
            || ($ctx['current_slug'] !== '' && strtolower($cat->categorySlug()) === $ctx['current_slug'])
            || (rtrim($url, '/') === $ctx['current_path']);
        $hasActiveDescendant = $this->containsActiveItem($children) || $this->containsActiveItem($articles);
        $isOpen = match ((string) $ctx['expand_mode']) {
            'all' => true,
            'collapsed' => false,
            default => $isSelfActive || $hasActiveDescendant,
        };

        return [$isSelfActive, $isOpen];
    }

    /** @param array<string, mixed> $ctx */
    private function resolveNodeItemCount(CategoryNodeInterface $cat, array $ctx): int
    {
        if (!$ctx['is_cms']) {
            return $cat->totalItemsCount();
        }
        /** @var list<CategoryNodeInterface> $allCats */
        $allCats = $ctx['all_cats'];
        $subtreeIds = CategoryTreeWalker::collectSubtreeIds($cat, $allCats);
        /** @var array<int, list<PageNodeInterface>> $locMap */
        $locMap = $ctx['articles_map'];
        /** @var array<int, list<PageNodeInterface>> $allMap */
        $allMap = $ctx['unfiltered_map'];
        $localizedTotal = 0;
        $unfilteredTotal = 0;
        foreach ($subtreeIds as $cid) {
            $localizedTotal += count($locMap[$cid] ?? []);
            $unfilteredTotal += count($allMap[$cid] ?? []);
        }
        if ($localizedTotal < $unfilteredTotal || $cat->totalArticlesCount() === 0) {
            return $localizedTotal;
        }

        return max($cat->totalArticlesCount(), $localizedTotal);
    }

    /** @param array<string, mixed> $ctx */
    private function resolveCategoryHref(CategoryNodeInterface $cat, array $ctx): string
    {
        $base = (string) $ctx['base_prefix'];
        $mode = $ctx['is_cms'] ? 'blog' : 'catalog';
        if ($this->hierarchyRouter !== null) {
            /** @var list<CategoryNodeInterface> $allCats */
            $allCats = $ctx['all_cats'];
            /** @var array<string, mixed> $vCtx */
            $vCtx = $ctx['visitor_ctx'];
            return $this->hierarchyRouter->buildCategoryUrl(
                $cat, $allCats, (string) $ctx['locale'], $base, $mode, $vCtx
            );
        }

        return $base . ($ctx['is_cms'] ? '/blog/' : '/category/') . rawurlencode($cat->categorySlug());
    }

    /** @param array<string, mixed> $ctx @return list<array<string, mixed>> */
    private function normalizeCategoryArticles(int $categoryId, array $ctx): array
    {
        /** @var array<int, list<PageNodeInterface>> $map */
        $map = $ctx['articles_map'];
        $pages = $map[$categoryId] ?? [];
        if ($pages === []) {
            return [];
        }
        /** @var list<CategoryNodeInterface> $allCats */
        $allCats = $ctx['all_cats'];
        /** @var array<string, mixed> $vCtx */
        $vCtx = $ctx['visitor_ctx'];
        $base = (string) $ctx['base_prefix'];
        $items = [];
        foreach ($pages as $page) {
            $url = $this->hierarchyRouter !== null
                ? $this->hierarchyRouter->buildArticleUrl($page, $allCats, (string) $ctx['locale'], $base, $vCtx)
                : $base . '/page/' . rawurlencode($page->pageSlug());
            $isActive = ($ctx['current_slug'] !== '' && strtolower($page->pageSlug()) === $ctx['current_slug'])
                || (rtrim($url, '/') === $ctx['current_path']);
            $items[] = [
                'title'      => $page->pageTitle(),
                'slug'       => $page->pageSlug(),
                'url'        => $url,
                'is_active'  => $isActive,
                'icon_class' => self::sanitizeIconClass($page->pageIconClass()),
                'publish_up' => $page->pagePublishUp() ?? $page->pageCreatedAt(),
            ];
        }

        return $items;
    }

    private static function resolveCategoryTileTeaser(CategoryNodeInterface $cat): string
    {
        $intro = trim((string) ($cat->categoryIntro() ?? ''));
        if ($intro !== '') {
            return $intro;
        }
        $plain = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($cat->categoryDescription() ?? ''))));

        return mb_strlen($plain, 'UTF-8') > 220 ? mb_substr($plain, 0, 217, 'UTF-8') . '...' : $plain;
    }

    private function sanitizeLocalMediaUrl(string $rawUrl, string $fallback): string
    {
        $clean = trim($rawUrl);
        if (
            $clean !== ''
            && str_starts_with($clean, '/')
            && !str_starts_with($clean, '//')
            && !str_contains($clean, '..')
            && preg_match('#^/[A-Za-z0-9._/-]+$#', $clean) === 1
        ) {
            return $clean;
        }

        return $fallback;
    }

    public static function sanitizeIconClass(?string $rawIcon): string
    {
        return \App\Core\Cms\Domain\Model\MenuPresentationParamsDto::sanitizeIconClass($rawIcon);
    }

    /** @param list<array<string, mixed>> $items */
    private function containsActiveItem(array $items): bool
    {
        return array_any(
            $items,
            fn(array $item): bool => !empty($item['is_active'])
                || (!empty($item['children']) && $this->containsActiveItem((array) $item['children']))
                || (!empty($item['articles']) && $this->containsActiveItem((array) $item['articles']))
        );
    }
}
