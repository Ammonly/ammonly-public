<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Seo\Application\Service\SitemapAndRobotsBuilder;
use App\Modules\Shop\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Domain\Model\ShopPage;
use App\Modules\Shop\Presentation\Service\StorefrontMultilingualRouteService;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Resolves Joomla-style multilingual article & CMS category associations (`association_key`), clean `302` canonical
 * SEF redirects on explicit `?lang=` switches, direct-link UI locale synchronization, and `hreflang` alternates.
 */
final readonly class ShopArticleLocalizationService
{
    private const array LANGUAGE_NAMES = ['pl' => 'Polski', 'en' => 'English'];

    public function __construct(
        private ShopPageService $pageService,
        private ?ShopCatalogService $catalogService,
        private StorefrontViewAccessPolicy $accessPolicy,
        private ResponseFactoryInterface $responseFactory,
        private TwigEnvironment $twig,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        private SchemaOrgAndHreflangBuilder $seoBuilder = new SchemaOrgAndHreflangBuilder(),
        private ?SessionInterface $session = null,
    ) {
    }

    public function resolveForSlugAction(
        ServerRequestInterface $request,
        string $slug,
        string $activeLocale,
        ?ShopPage $exactMatch = null
    ): ?ShopPage {
        $explicitLang = StorefrontMultilingualRouteService::extractExplicitQueryLang($request);
        if ($explicitLang !== null) {
            return ($exactMatch !== null && $exactMatch->languageCode === $explicitLang)
                ? $exactMatch
                : ($this->pageService->getPageBySlug($slug, $explicitLang) ?? $exactMatch);
        }
        if ($exactMatch !== null) {
            return $exactMatch;
        }

        return $activeLocale !== '*' ? $this->pageService->getPageBySlug($slug, $activeLocale) : null;
    }

    public function resolveForIdAction(
        ServerRequestInterface $request,
        int $pageId,
        string $activeLocale
    ): ?ShopPage {
        $page = $this->pageService->getPageById($pageId);
        if ($page === null) {
            return null;
        }
        $explicitLang = StorefrontMultilingualRouteService::extractExplicitQueryLang($request);
        if ($explicitLang !== null && $page->languageCode !== '*' && $page->languageCode !== $explicitLang) {
            return $this->pageService->getPageBySlug($page->slug, $explicitLang) ?? $page;
        }
        $directSlug = $request->getAttribute('direct_article_slug');
        $isDirectSlugMatch = is_string($directSlug) && strtolower($directSlug) === strtolower($page->slug);
        $shouldResolveSibling = !$isDirectSlugMatch
            && $activeLocale !== '*'
            && $page->languageCode !== '*'
            && $page->languageCode !== $activeLocale;

        return $shouldResolveSibling
            ? ($this->pageService->getPageBySlug($page->slug, $activeLocale) ?? $page)
            : $page;
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @param list<Category>       $visibleCategories
     */
    public function tryBuildExplicitLangRedirect(
        ServerRequestInterface $request,
        ShopPage $initialPage,
        array $visitorCtx,
        array $visibleCategories,
        string $shopPrefix
    ): ?ResponseInterface {
        $explicitLang = StorefrontMultilingualRouteService::extractExplicitQueryLang($request);
        $assocKey = trim((string) ($initialPage->associationKey ?? ''));
        if ($explicitLang === null || $assocKey === '') {
            return null;
        }
        $targetPage = $this->resolveRedirectTargetPage($initialPage, $explicitLang, $visitorCtx, $visibleCategories);
        $canonicalPath = $this->buildCanonicalArticlePath(
            $targetPage, $visibleCategories, $explicitLang, $shopPrefix, $visitorCtx
        );
        if ($canonicalPath === '' || !SafeRedirectPathNormalizer::isSafe($canonicalPath)) {
            return null;
        }

        $redirect = $this->responseFactory->createResponse(302)->withHeader('Location', $canonicalPath);

        return StorefrontMultilingualRouteService::attachLocaleCookie($request, $redirect, $explicitLang);
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return array{request: ServerRequestInterface, synced_locale: ?string, menu_overrides: array<string, mixed>}
     */
    public function synchronizeDirectArticleLocale(
        ServerRequestInterface $request,
        ShopPage $page,
        array $visitorCtx = []
    ): array {
        return StorefrontMultilingualRouteService::synchronizeDirectEntityLocale(
            $request, $page->languageCode, $this->twig, $this->hierarchyRouter, $this->session, $visitorCtx
        );
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @param list<Category>       $visibleCategories
     * @return array{
     *     hreflang_tags: list<array{hreflang: string, href: string}>,
     *     language_switcher_urls: array<string, array{url: string, native_name: string}>
     * }
     */
    public function buildArticleLocalizationMetadata(
        ShopPage $page, array $visibleCategories, string $shopPrefix, array $visitorCtx
    ): array {
        $assocKey = trim((string) ($page->associationKey ?? ''));
        if ($assocKey === '') {
            return ['hreflang_tags' => [], 'language_switcher_urls' => []];
        }
        $names = StorefrontMultilingualRouteService::resolveLanguageNativeNames(null, $this->twig)
            + self::LANGUAGE_NAMES;
        $switcherUrls = StorefrontMultilingualRouteService::extractBaselineSwitcherUrls($this->twig);
        $alternates = [];

        foreach ($this->pageService->getNavigationPages('*') as $candidate) {
            $url = $this->resolveCandidateAlternateUrl(
                $candidate, $assocKey, $visibleCategories, $shopPrefix, $visitorCtx
            );
            if ($url === null) {
                continue;
            }
            $langCode = strtolower(substr(trim($candidate->languageCode), 0, 2));
            $switcherUrls[$langCode] = [
                'url' => $url, 'native_name' => $names[$langCode] ?? strtoupper($langCode),
            ];
            if (!SitemapAndRobotsBuilder::isNoindexDirective($candidate->metaRobots)) {
                $alternates[$langCode] = $url;
            }
        }
        $defaultLoc = isset($alternates['en']) ? 'en' : ((string) (array_key_first($alternates) ?? 'en'));
        $hreflang = $alternates !== [] ? $this->seoBuilder->buildHreflangTags($alternates, $defaultLoc) : [];

        return ['hreflang_tags' => $hreflang, 'language_switcher_urls' => $switcherUrls];
    }

    public function attachSyncedCookieIfNeeded(
        ServerRequestInterface $request, ResponseInterface $response, ?string $syncedLocale
    ): ResponseInterface {
        return StorefrontMultilingualRouteService::attachLocaleCookie($request, $response, $syncedLocale);
    }

    /** @param list<Category> $allCats @param array<string, mixed> $vCtx */
    public function tryBuildCategoryLangRedirect(
        ServerRequestInterface $req, ?Category $cat, array $allCats, array $vCtx, string $prefix
    ): ?ResponseInterface {
        return $cat === null ? null : StorefrontMultilingualRouteService::tryBuildCategoryLangRedirect(
            $req, $cat, $allCats, $this->categoryDeps($prefix), $vCtx, 'blog'
        );
    }

    /**
     * @param array<string, mixed> $vCtx
     * @return array{request: ServerRequestInterface, synced_locale: ?string, menu_overrides: array<string, mixed>}
     */
    public function synchronizeDirectCategoryLocale(
        ServerRequestInterface $req, ?Category $cat, array $vCtx
    ): array {
        return $cat === null
            ? ['request' => $req, 'synced_locale' => null, 'menu_overrides' => []]
            : StorefrontMultilingualRouteService::synchronizeDirectCategoryLocale(
                $req, $cat, $this->twig, $this->hierarchyRouter, $this->session, $vCtx
            );
    }

    /** @param list<Category> $visCats @param array<string, mixed> $vCtx @return array<string, mixed> */
    public function buildCategoryLocalizationOverrides(?Category $cat, array $visCats, string $pfx, array $vCtx): array
    {
        if ($cat === null) {
            return [];
        }
        $meta = StorefrontMultilingualRouteService::buildCategoryLocalizationMetadata(
            $cat, $visCats, $this->categoryDeps($pfx), $this->twig, $vCtx, 'blog'
        );

        return array_filter($meta, static fn(array $v): bool => $v !== []);
    }

    /** @param list<Category> $visibleCategories @param array<string, mixed> $visitorCtx */
    public function buildCanonicalArticlePath(
        ShopPage $page, array $visibleCategories, string $locale, string $shopPrefix, array $visitorCtx
    ): string {
        if ($page->canonicalUrl !== null && trim($page->canonicalUrl) !== '') {
            return trim($page->canonicalUrl);
        }
        if ($this->hierarchyRouter !== null) {
            return $this->hierarchyRouter->buildArticleUrl(
                $page, $visibleCategories, $locale, $shopPrefix, $visitorCtx
            );
        }
        $prefix = rtrim($shopPrefix, '/');

        return ($prefix !== '' ? $prefix : '') . '/page/' . rawurlencode($page->slug);
    }

    /** @param array<string, mixed> $visitorCtx @return list<Category> */
    public function resolveVisibleCategories(array $visitorCtx): array
    {
        return $this->catalogService?->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->accessPolicy, $visitorCtx
        ) ?? [];
    }

    /** @param list<ShopPage> $pages @param array<string, mixed> $visitorCtx @return list<ShopPage> */
    public function filterPagesWithCategoryAccess(array $pages, array $visitorCtx): array
    {
        $filtered = $this->pageService->filterAccessiblePages($pages, $this->accessPolicy, $visitorCtx);
        if ($this->catalogService === null) {
            return $filtered;
        }
        $all = $this->catalogService->getAllCategories();

        return array_values(array_filter(
            $filtered,
            fn(ShopPage $p): bool => $this->catalogService->isCategoryIdAccessible(
                $p->categoryId, $all, $this->accessPolicy, $visitorCtx
            )
        ));
    }

    /** @param array<string, mixed> $visitorCtx @param list<Category> $visibleCategories */
    public function isArticleAccessible(ShopPage $page, array $visitorCtx, array $visibleCategories): bool
    {
        if (!$this->accessPolicy->canAccess($page->viewAccess, $visitorCtx, $page->toArray())) {
            return false;
        }

        return $page->categoryId === null || $this->catalogService === null
            || $this->catalogService->isCategoryIdAccessible(
                $page->categoryId, $visibleCategories, $this->accessPolicy, $visitorCtx
            );
    }

    /** @return array<string, mixed> */
    private function categoryDeps(string $prefix): array
    {
        return [
            'policy' => $this->accessPolicy, 'catalog' => $this->catalogService,
            'hierarchy_router' => $this->hierarchyRouter, 'response_factory' => $this->responseFactory,
            'path_prefix' => $prefix, 'seo' => $this->seoBuilder,
        ];
    }

    /** @param array<string, mixed> $visitorCtx @param list<Category> $visibleCategories */
    private function resolveRedirectTargetPage(
        ShopPage $initialPage, string $explicitLang, array $visitorCtx, array $visibleCategories
    ): ShopPage {
        if ($initialPage->languageCode === $explicitLang) {
            return $initialPage;
        }
        $candidate = $this->pageService->getPageBySlug($initialPage->slug, $explicitLang);

        return ($candidate !== null && $this->isArticleAccessible($candidate, $visitorCtx, $visibleCategories))
            ? $candidate : $initialPage;
    }

    /** @param list<Category> $visibleCategories @param array<string, mixed> $visitorCtx */
    private function resolveCandidateAlternateUrl(
        ShopPage $candidate, string $assocKey, array $visibleCategories, string $shopPrefix, array $visitorCtx
    ): ?string {
        $isEligible = trim((string) ($candidate->associationKey ?? '')) === $assocKey
            && $candidate->languageCode !== '*'
            && $this->isArticleAccessible($candidate, $visitorCtx, $visibleCategories);
        if (!$isEligible) {
            return null;
        }
        $langCode = strtolower(substr(trim($candidate->languageCode), 0, 2));
        if ($langCode === '') {
            return null;
        }
        $url = $this->buildCanonicalArticlePath($candidate, $visibleCategories, $langCode, $shopPrefix, $visitorCtx);

        return ($url !== '' && SafeRedirectPathNormalizer::isSafe($url)) ? $url : null;
    }
}
