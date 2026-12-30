<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Application\Service\CategoryHierarchyRouter;
use App\Core\Content\Domain\Contract\CmsContentCatalogProviderInterface;
use App\Core\Content\Domain\Contract\MenuRouteLookupInterface;
use App\Core\Content\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Content\Domain\Contract\PageNodeInterface;
use App\Core\Content\Presentation\Contract\CmsRouteActionHandlerInterface;
use App\Core\Content\Presentation\Contract\ExtendedCmsRouteActionHandlerInterface;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Tier-agnostic Menu & Hierarchical Category/Article Route Dispatcher.
 *
 * Dispatches menu item routes (`single_article`, `category_blog`, `category_list`, `category_tree_hub`,
 * `featured_articles`), resolves deep category/article subtree paths (`/{tier}/baza-wiedzy/dzial/artykul`),
 * issues `301` canonical redirects from flat `/page/{slug}` URLs, and delegates tier-specific target types
 * via an optional `$moduleTargetDispatcher` callback.
 */
final readonly class CmsMenuRouteDispatcher
{
    /**
     * @param ?Closure(
     *     MenuRouteNodeInterface, string, ServerRequestInterface
     * ): ?ResponseInterface $moduleTargetDispatcher
     */
    public function __construct(
        private CmsRouteActionHandlerInterface $cmsController,
        private ResponseFactoryInterface $responseFactory,
        private ?MenuRouteLookupInterface $menuRouter = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        private ?CmsContentCatalogProviderInterface $catalogProvider = null,
        private ?Closure $moduleTargetDispatcher = null,
        private string $tierFolderPrefix = '',
    ) {
    }

    public function dispatchDynamicRoute(
        string $norm,
        string $rawPath,
        string $basePrefix,
        ServerRequestInterface $req,
        string $fallbackLocale = 'en',
        string $homeLabel = 'Home'
    ): ?ResponseInterface {
        $attrLocale = $req->getAttribute('active_locale');
        $locale = is_string($attrLocale) && trim($attrLocale) !== '' ? trim($attrLocale) : $fallbackLocale;
        $rawVisitor = $req->getAttribute('visitor_context');
        /** @var array<string, mixed> $visitorCtx */
        $visitorCtx = is_array($rawVisitor) ? $rawVisitor : [];

        $hierResponse = $this->tryDispatchHierarchicalRoute(
            $norm, $rawPath, $locale, $basePrefix, $homeLabel, $visitorCtx, $req
        );
        if ($hierResponse !== null) {
            return $hierResponse;
        }

        $taxResponse = $this->tryDispatchTaxonomyOrVcardRoute($norm, $locale, $visitorCtx, $req);
        if ($taxResponse !== null) {
            return $taxResponse;
        }

        $preResolved = $req->getAttribute('resolved_menu_route');
        $route = $preResolved instanceof MenuRouteNodeInterface
            ? $preResolved
            : $this->resolveDirectMenuRoute($norm, $rawPath, $locale, $visitorCtx);

        return $route !== null ? $this->dispatchMenuRoute($route, $req) : null;
    }

    public function resolveAnchoredArticleRedirect(
        string $slug,
        string $currentPath,
        string $basePrefix,
        ServerRequestInterface $req
    ): ?ResponseInterface {
        $page = ($this->hierarchyRouter !== null && $this->catalogProvider !== null && $slug !== '')
            ? $this->catalogProvider->findPageBySlug($slug)
            : null;
        if (
            !$page instanceof PageNodeInterface
            || $page->pageCategoryId() === null
            || $this->hierarchyRouter === null
            || $this->catalogProvider === null
        ) {
            return null;
        }
        $attrLocale = $req->getAttribute('active_locale');
        $locale = is_string($attrLocale) && trim($attrLocale) !== '' ? trim($attrLocale) : '*';
        $rawVisitor = $req->getAttribute('visitor_context');
        /** @var array<string, mixed> $visitorCtx */
        $visitorCtx = is_array($rawVisitor) ? $rawVisitor : [];
        $pageViewAccess = method_exists($page, 'viewAccess') ? (string) $page->viewAccess() : 'guest';
        $accessPolicy = new TierVisibilityAccessPolicy();
        if (!$accessPolicy->canAccess($pageViewAccess, $visitorCtx)) {
            return null;
        }
        $prefix = rtrim($basePrefix, '/');
        $canonical = $this->hierarchyRouter->buildArticleUrl(
            $page,
            $this->catalogProvider->getAllCategories(),
            $locale,
            $prefix,
            $visitorCtx
        );
        $shouldRedirect = $canonical !== $currentPath
            && !str_starts_with($canonical, $prefix . '/page/')
            && SafeRedirectPathNormalizer::isSafe($canonical);

        return $shouldRedirect
            ? $this->responseFactory->createResponse(301)->withHeader('Location', $canonical)
            : null;
    }

    public function dispatchMenuRoute(MenuRouteNodeInterface $route, ServerRequestInterface $req): ?ResponseInterface
    {
        $req = $req->withAttribute('resolved_menu_route', $route);
        $slug = $this->extractEntitySlugFromRoute($route);
        [$eid, $tid] = [$route->targetEntityId(), $route->templateId()];

        return match ($route->targetType()) {
            'single_article', 'cms_article' => $eid !== null && $eid > 0
                ? $this->cmsController->showById($req, $eid, $tid)
                : $this->cmsController->show($req, $slug, $tid),
            'category_blog', 'category_list', 'category_tree_hub', 'category_faq', 'directory_cards' =>
                $this->dispatchCategoryNode($route, $slug, $eid, $req),
            'featured_articles' => $this->cmsController->featuredArticles($req, $tid),
            'landing_page', 'contact_card', 'cms_form', 'tagged_items', 'archived_articles', 'smart_search' =>
                $this->dispatchExtendedMenuTarget($route, $req),
            default => $this->moduleTargetDispatcher !== null
                ? ($this->moduleTargetDispatcher)($route, $slug, $req)
                : null,
        };
    }

    private function dispatchExtendedMenuTarget(
        MenuRouteNodeInterface $route,
        ServerRequestInterface $req
    ): ?ResponseInterface {
        if (!$this->cmsController instanceof ExtendedCmsRouteActionHandlerInterface) {
            return $this->moduleTargetDispatcher !== null
                ? ($this->moduleTargetDispatcher)($route, $this->extractEntitySlugFromRoute($route), $req)
                : null;
        }
        $tid = $route->templateId();
        $params = $route->routeParams();
        $tagFilter = isset($params['tag_filter']) && is_string($params['tag_filter']) ? $params['tag_filter'] : null;

        return match ($route->targetType()) {
            'landing_page'      => $this->cmsController->landingPage($req, $route, $tid),
            'contact_card'      => $this->cmsController->contactCard($req, $route, $tid),
            'cms_form'          => $this->cmsController->cmsForm($req, $route, $tid),
            'tagged_items'      => $this->cmsController->taggedItems($req, $tagFilter, $tid),
            'archived_articles' => $this->cmsController->archivedArticles($req, null, null, $tid),
            'smart_search'      => $this->cmsController->smartSearch($req, $route, $tid),
            default             => null,
        };
    }

    /** @param array<string, mixed> $visitorCtx */
    private function tryDispatchTaxonomyOrVcardRoute(
        string $norm,
        string $locale,
        array $visitorCtx,
        ServerRequestInterface $req,
    ): ?ResponseInterface {
        $direct = $this->tryDispatchDirectCmsEndpoint($norm, $req);
        if ($direct !== null || !$this->cmsController instanceof ExtendedCmsRouteActionHandlerInterface) {
            return $direct;
        }
        $taxonomy = $this->tryDispatchTagOrArchiveEndpoint($norm, $req);
        if ($taxonomy !== null) {
            return $taxonomy;
        }

        return preg_match('#^/(?:cms/)?contact/(\d+)/vcard$#', $norm, $m) === 1
            ? $this->dispatchVcardEndpoint((int) $m[1], $locale, $visitorCtx, $req)
            : null;
    }

    private function tryDispatchDirectCmsEndpoint(string $norm, ServerRequestInterface $req): ?ResponseInterface
    {
        if ($norm === '/cms/featured') {
            return $this->cmsController->featuredArticles($req);
        }
        if (preg_match('#^/cms/page/([a-zA-Z0-9_-]{1,128})$#', $norm, $m) === 1) {
            return $this->cmsController->show($req, rawurldecode($m[1]));
        }

        return ($norm === '/cms/search' && $this->cmsController instanceof ExtendedCmsRouteActionHandlerInterface)
            ? $this->cmsController->smartSearch($req)
            : null;
    }

    private function tryDispatchTagOrArchiveEndpoint(string $norm, ServerRequestInterface $req): ?ResponseInterface
    {
        if (!$this->cmsController instanceof ExtendedCmsRouteActionHandlerInterface) {
            return null;
        }
        $res = null;
        if ($norm === '/tags' || $norm === '/cms/tags') {
            $res = $this->cmsController->taggedItems($req, null);
        } elseif (preg_match('#^/(?:cms/)?tag/([a-zA-Z0-9_-]{1,64})$#', $norm, $m) === 1) {
            $res = $this->cmsController->taggedItems($req, rawurldecode($m[1]));
        } elseif (preg_match('#^/(?:cms/)?archive(?:/(\d{4})(?:/(\d{1,2}))?)?$#', $norm, $m) === 1) {
            $year = isset($m[1]) ? (int) $m[1] : null;
            $month = isset($m[2]) ? (int) $m[2] : null;
            $res = $this->cmsController->archivedArticles($req, $year, $month);
        }

        return $res;
    }

    /** @param array<string, mixed> $visitorCtx */
    private function dispatchVcardEndpoint(
        int $targetId,
        string $locale,
        array $visitorCtx,
        ServerRequestInterface $req,
    ): ?ResponseInterface {
        if (!$this->cmsController instanceof ExtendedCmsRouteActionHandlerInterface) {
            return null;
        }
        if ($req->getAttribute('resolved_menu_route') === null && $this->menuRouter !== null) {
            foreach ($this->menuRouter->listRoutesByTargetTypes(['contact_card'], $locale, $visitorCtx) as $rt) {
                if ($rt->menuItemId() === $targetId) {
                    $req = $req->withAttribute('resolved_menu_route', $rt);
                    break;
                }
            }
        }

        return $this->cmsController->downloadContactVcard($req, $targetId);
    }

    /** @param array<string, mixed> $visitorCtx */
    private function tryDispatchHierarchicalRoute(
        string $norm,
        string $rawPath,
        string $locale,
        string $basePrefix,
        string $homeLabel,
        array $visitorCtx,
        ServerRequestInterface $req
    ): ?ResponseInterface {
        if ($this->hierarchyRouter === null || $norm === '/' || $norm === '') {
            return null;
        }
        $hier = $this->hierarchyRouter->matchHierarchicalPath($rawPath, $locale, $basePrefix, $visitorCtx, $homeLabel);
        if ($hier === null) {
            return null;
        }
        $enriched = $req->withAttribute('resolved_menu_route', $hier['menu_route'])
            ->withAttribute('resolved_breadcrumbs', $hier['breadcrumbs']);
        $cat = $hier['category'];

        return $hier['kind'] === 'article' && $hier['page'] !== null
            ? $this->cmsController->showById(
                $enriched->withAttribute('direct_article_slug', $hier['page']->pageSlug()),
                $hier['page']->pageId(),
                $hier['menu_route']->templateId()
            )
            : $this->dispatchCategoryNode($hier['menu_route'], $cat->categorySlug(), $cat->categoryId(), $enriched);
    }

    /** @param array<string, mixed> $visitorCtx */
    private function resolveDirectMenuRoute(
        string $norm,
        string $rawPath,
        string $locale,
        array $visitorCtx
    ): ?MenuRouteNodeInterface {
        if ($this->menuRouter === null) {
            return null;
        }

        return ($norm === '/' || $norm === '')
            ? $this->menuRouter->resolveHomeMenuItem($locale, $visitorCtx)
            : $this->menuRouter->resolveByPathOrUrl($rawPath, $locale, $visitorCtx);
    }

    private function dispatchCategoryNode(
        MenuRouteNodeInterface $route,
        string $slug,
        ?int $catId,
        ServerRequestInterface $req
    ): ResponseInterface {
        [$tid, $sort] = [$route->templateId(), $route->sortMode()];

        return match ($route->targetType()) {
            'cms_category', 'category_view' => $this->moduleTargetDispatcher !== null
                ? ($this->moduleTargetDispatcher)(
                    $route->withLineageIds($route->effectiveLineageIds(), true),
                    $slug,
                    $req
                ) ?? $this->cmsController->categoryBlog($req, $slug, $tid, $sort, $catId)
                : $this->cmsController->categoryBlog($req, $slug, $tid, $sort, $catId),
            'category_list'     => $this->cmsController->categoryList($req, $slug, $tid, $sort, $catId),
            'category_tree_hub' => $this->cmsController->categoryTreeHub($req, $slug, $tid, $sort, $catId),
            'category_faq'      => $this->cmsController instanceof ExtendedCmsRouteActionHandlerInterface
                ? $this->cmsController->categoryFaq($req, $slug, $tid, $sort, $catId)
                : $this->cmsController->categoryList($req, $slug, $tid, $sort, $catId),
            'directory_cards'   => $this->cmsController instanceof ExtendedCmsRouteActionHandlerInterface
                ? $this->cmsController->directoryCards($req, $slug, $tid, $sort, $catId)
                : $this->cmsController->categoryBlog($req, $slug, $tid, $sort, $catId),
            default             => $this->cmsController->categoryBlog($req, $slug, $tid, $sort, $catId),
        };
    }

    private function extractEntitySlugFromRoute(MenuRouteNodeInterface $route): string
    {
        $rawPath = (string) ($route->routeUrl() ?? $route->routePath() ?? '');
        $folderPfx = rtrim($this->tierFolderPrefix, '/');
        if ($folderPfx !== '' && ($rawPath === $folderPfx || $rawPath === $folderPfx . '/')) {
            $rawPath = '/';
        } elseif ($folderPfx !== '' && str_starts_with($rawPath, $folderPfx . '/')) {
            $rawPath = substr($rawPath, strlen($folderPfx));
        }
        $raw = ltrim($rawPath, '/');
        if (str_starts_with($raw, 'cms/')) {
            $raw = substr($raw, 4);
        }
        foreach (['page/', 'blog/', 'kb/', 'docs/', 'faq/', 'directory/', 'articles/', 'category/', 'p/'] as $prefix) {
            if (str_starts_with($raw, $prefix)) {
                return substr($raw, strlen($prefix));
            }
        }

        return $raw === 'pages' ? '' : $raw;
    }
}
