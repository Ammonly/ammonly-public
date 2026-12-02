<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Cms\Application\Service\CategoryTreeWalker;
use App\Core\Cms\Application\Service\CmsRichMediaParser;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Seo\Application\Service\SitemapAndRobotsBuilder;
use App\Core\Seo\Domain\DTO\SitemapUrlEntryDto;
use App\Modules\Shop\Application\Service\StorefrontIntegrationAvailabilityService;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Domain\Model\ShopPage;

/**
 * Collects Storefront-specific `robots.txt` directives and `SitemapUrlEntryDto` catalog/CMS items
 * for the tier-agnostic `App\Core\Seo\Application\Service\SitemapAndRobotsBuilder`.
 */
final readonly class ShopSitemapEntriesCollector
{
    public function __construct(
        private ShopCatalogService $catalogService,
        private ShopPageService $pageService,
        private StorefrontViewAccessPolicy $viewAccessPolicy = new StorefrontViewAccessPolicy(),
        private StorefrontIntegrationAvailabilityService $integrations = new StorefrontIntegrationAvailabilityService(),
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        private ?CmsRichMediaParser $richMediaParser = null,
    ) {
    }

    /** @return list<string> */
    public function resolveAllowPaths(string $prefix): array
    {
        $allow = [
            "{$prefix}/products", "{$prefix}/services", "{$prefix}/categories", "{$prefix}/category/",
            "{$prefix}/blog/", "{$prefix}/blog/rss.xml", "{$prefix}/articles/", "{$prefix}/kb/",
            "{$prefix}/docs/", "{$prefix}/faq/", "{$prefix}/tags", "{$prefix}/tag/",
            "{$prefix}/archive", "{$prefix}/featured", "{$prefix}/contact", "{$prefix}/directory/",
            "{$prefix}/supplier/", "{$prefix}/p/", "{$prefix}/page/",
        ];
        if ($this->integrations->isActive('google_merchant_feed')) {
            $allow[] = "{$prefix}/feed.xml";
            $allow[] = "{$prefix}/google-shopping.xml";
        }
        if ($this->integrations->isActive('ceneo_feed')) {
            $allow[] = "{$prefix}/feeds/ceneo.xml";
        }
        if ($this->integrations->isActive('ai_commerce_feed')) {
            $allow[] = "{$prefix}/llms.txt";
        }

        return $allow;
    }

    /** @return list<string> */
    public function resolveDisallowPaths(string $prefix): array
    {
        return [
            "{$prefix}/cart", "{$prefix}/checkout", "{$prefix}/account",
            "{$prefix}/login", "{$prefix}/register", '/api/',
        ];
    }

    /** @return list<SitemapUrlEntryDto> */
    public function collectEntries(string $prefix): array
    {
        $guestCtx = ['is_authenticated' => false, 'user_id' => null];
        $entries = [
            new SitemapUrlEntryDto($prefix === '' ? '/' : $prefix, 'daily', '1.0'),
            new SitemapUrlEntryDto("{$prefix}/products", 'daily', '0.9'),
            new SitemapUrlEntryDto("{$prefix}/services", 'weekly', '0.8'),
            new SitemapUrlEntryDto("{$prefix}/categories", 'weekly', '0.8'),
        ];
        $allCategories = $this->catalogService->getAllCategories();
        $visibleCategories = $this->catalogService->filterAccessibleCategories(
            $allCategories, $this->viewAccessPolicy, $guestCtx
        );
        foreach (CategoryTreeWalker::flatten($visibleCategories) as $cat) {
            if (!$cat instanceof Category || SitemapAndRobotsBuilder::isNoindexDirective($cat->metaRobots)) {
                continue;
            }
            $entries[] = new SitemapUrlEntryDto(
                $this->resolveCategoryPath($cat, $allCategories, $prefix, $guestCtx),
                'weekly',
                '0.8',
                $cat->updatedAt
            );
        }
        $products = $this->catalogService->filterProductsByCategoryAccess(
            $this->catalogService->getActiveProducts(limit: 1000), $allCategories, $this->viewAccessPolicy, $guestCtx
        );
        foreach ($products as $prod) {
            $entries[] = new SitemapUrlEntryDto("{$prefix}/p/" . rawurlencode($prod->slug), 'daily', '0.7');
        }
        foreach ($this->catalogService->getSuppliers() as $supp) {
            $entries[] = new SitemapUrlEntryDto("{$prefix}/supplier/" . rawurlencode($supp->slug), 'weekly', '0.7');
        }
        $this->appendAccessiblePageEntries($entries, $allCategories, $prefix, $guestCtx);

        return $entries;
    }

    /**
     * Collects guest-accessible published CMS/Blog articles for RSS 2.0 syndication.
     *
     * @return list<array{
     *     title: string, url: string, summary: string, published_at: ?string, author: ?string, tags: list<string>
     * }>
     */
    public function collectBlogRssItems(string $prefix, int $limit = 30): array
    {
        $guestCtx = ['is_authenticated' => false, 'user_id' => null];
        $allCategories = $this->catalogService->getAllCategories();
        $pages = $this->pageService->filterAccessiblePages(
            $this->pageService->getNavigationPages(), $this->viewAccessPolicy, $guestCtx
        );
        $items = [];
        foreach ($pages as $page) {
            if (
                SitemapAndRobotsBuilder::isNoindexDirective($page->metaRobots)
                || !$this->catalogService->isCategoryIdAccessible(
                    $page->categoryId, $allCategories, $this->viewAccessPolicy, $guestCtx
                )
            ) {
                continue;
            }
            $rawSummary = trim((string) ($page->excerpt ?: ($page->metaDescription ?: strip_tags($page->content))));
            $items[] = [
                'title'        => $page->title,
                'url'          => $this->resolveArticlePath($page, $allCategories, $prefix, $guestCtx),
                'summary'      => mb_substr($rawSummary, 0, 320, 'UTF-8'),
                'published_at' => $page->publishUp ?? $page->createdAt,
                'author'       => $page->authorName,
                'tags'         => $page->pageTags(),
            ];
            if (count($items) >= max(1, $limit)) {
                break;
            }
        }

        return $items;
    }

    /**
     * @param list<SitemapUrlEntryDto> $entries
     * @param list<Category>           $allCategories
     * @param array<string, mixed>     $guestCtx
     */
    private function appendAccessiblePageEntries(
        array &$entries,
        array $allCategories,
        string $prefix,
        array $guestCtx
    ): void {
        $pages = $this->pageService->filterAccessiblePages(
            $this->pageService->getNavigationPages(), $this->viewAccessPolicy, $guestCtx
        );
        foreach ($pages as $page) {
            if (
                SitemapAndRobotsBuilder::isNoindexDirective($page->metaRobots)
                || !$this->catalogService->isCategoryIdAccessible(
                    $page->categoryId, $allCategories, $this->viewAccessPolicy, $guestCtx
                )
            ) {
                continue;
            }
            $entries[] = new SitemapUrlEntryDto(
                $this->resolveArticlePath($page, $allCategories, $prefix, $guestCtx),
                'monthly',
                '0.6',
                $page->updatedAt ?? $page->publishUp ?? $page->createdAt,
                $this->extractPageVideoEntries($page)
            );
        }
    }

    /** @param list<Category> $allCategories @param array<string, mixed> $guestCtx */
    private function resolveCategoryPath(Category $cat, array $allCategories, string $prefix, array $guestCtx): string
    {
        if ($cat->canonicalUrl !== null && trim($cat->canonicalUrl) !== '') {
            return trim($cat->canonicalUrl);
        }
        $fallbackMode = $cat->categoryScope === 'cms' ? 'blog' : 'shop';
        if ($this->hierarchyRouter !== null) {
            return $this->hierarchyRouter->buildCategoryUrl(
                $cat, $allCategories, '*', $prefix, $fallbackMode, $guestCtx
            );
        }

        return $prefix . ($fallbackMode === 'blog' ? '/blog/' : '/category/') . rawurlencode($cat->slug);
    }

    /** @param list<Category> $allCategories @param array<string, mixed> $guestCtx */
    private function resolveArticlePath(ShopPage $page, array $allCategories, string $prefix, array $guestCtx): string
    {
        if ($page->canonicalUrl !== null && trim($page->canonicalUrl) !== '') {
            return trim($page->canonicalUrl);
        }
        if ($this->hierarchyRouter !== null) {
            $lang = $page->languageCode !== '' ? $page->languageCode : '*';
            return $this->hierarchyRouter->buildArticleUrl($page, $allCategories, $lang, $prefix, $guestCtx);
        }

        return "{$prefix}/page/" . rawurlencode($page->slug);
    }

    /**
     * @return list<array{
     *     id?: string, title: string, embed_url: string, thumbnail_url: string,
     *     description?: string, publication_date?: ?string
     * }>
     */
    private function extractPageVideoEntries(ShopPage $page): array
    {
        if ($this->richMediaParser === null) {
            return [];
        }
        $pubDate = $page->publishUp ?? $page->createdAt;
        $desc = trim((string) ($page->metaDescription ?: ($page->excerpt ?: $page->title)));
        $raw = $this->richMediaParser->extractEmbeddedVideos($page->content, $page->title, $pubDate);

        return array_map(
            static fn(array $v): array => array_merge($v, ['description' => $desc, 'publication_date' => $pubDate]),
            $raw
        );
    }
}
