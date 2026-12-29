<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Security\{Http\SafeRedirectPathNormalizer, Tier\Policy\CmsViewAccessPolicy};
use App\Core\Seo\Application\Service\SiteIdentitySchemaBuilder;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogQueryFilterService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCategoryHierarchyService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsProductComparisonService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CatalogEntityTranslation;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CmsService;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsBaseUrlResolver;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsMultilingualRouteService;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Resolves localized `1:M` Product (`/p/{slug}`) and Service (`/service/{slug}`) Storefront routes,
 * clean `302` canonical SEF redirects on `?lang=`, direct-slug UI locale sync, and `1..N` `hreflang` tags.
 */
final readonly class CmsCatalogLocalizationPresenter
{
    public function __construct(
        private CmsCatalogService $catalogService,
        private CmsViewAccessPolicy $accessPolicy,
        private ResponseFactoryInterface $responseFactory,
        private TwigEnvironment $twig,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        private ?SchemaOrgAndHreflangBuilder $seoBuilder = null,
        private ?SessionInterface $session = null,
    ) {
    }

    /**
     * @param list<Category>       $cats
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function buildHomeCollections(array $cats, array $ctx, string $locale): array
    {
        $tr = $this->catalogService->translations();
        $newest = $this->catalogService->getActiveProducts(limit: 8);
        $feat = $this->catalogService->getFeaturedProducts(8);
        if ($tr !== null) {
            $newest = $tr->overlayProducts($newest, $locale);
            $feat = $tr->overlayProducts($feat, $locale);
        }
        $visFeat = $this->catalogService->filterProductsByCategoryAccess(
            $feat !== [] ? $feat : $newest, $cats, $this->accessPolicy, $ctx
        );
        $visNew = $this->catalogService->filterProductsByCategoryAccess($newest, $cats, $this->accessPolicy, $ctx);
        $srvs = $this->catalogService->filterServicesByCategoryAccess(
            $this->catalogService->getAllServices(4), $cats, $this->accessPolicy, $ctx
        );

        return [
            'featured_products'   => $visFeat,
            'newest_products'     => $visNew,
            'bestseller_products' => $visFeat,
            'promo_products'      => array_reverse($visNew),
            'featured_services'   => $tr !== null ? $tr->overlayServices($srvs, $locale) : $srvs,
            'schema_json_ld'      => $this->buildHomeIdentityJsonLd($locale),
        ];
    }

    private function buildHomeIdentityJsonLd(string $locale): string
    {
        $globals = $this->twig->getGlobals();
        $sfCfg = is_array($globals['storefront_config'] ?? null) ? $globals['storefront_config'] : [];
        $ctxUrl = trim((string) ($sfCfg['seo_schema_context_url'] ?? ($this->seoBuilder?->contextUrl() ?? '')));
        if ($ctxUrl === '') {
            return '';
        }
        $baseUrl = rtrim(trim((string) ($globals['app_base_url'] ?? '')), '/');
        $prefix = trim((string) ($globals['base_path'] ?? ($globals['shop_path_prefix'] ?? '/cms')));
        $siteUrl = $prefix !== '' ? $prefix : '/';

        return SiteIdentitySchemaBuilder::fromIdentityConfigMap(
            $sfCfg + ['app_name' => $sfCfg['app_name'] ?? ($globals['app_name'] ?? 'Ammonly Store')],
            $ctxUrl,
            $locale,
            'Ammonly Store'
        )->buildHomeIdentityGraphJsonLd([
            'site_url'            => $siteUrl,
            'base_url'            => $baseUrl,
            'language'            => $locale !== '' && $locale !== '*' ? $locale : 'en',
            'search_url_template' => rtrim($prefix, '/') . '/search?q={search_term_string}',
            'contact_email'       => trim((string) ($sfCfg['contact_email'] ?? '')),
            'contact_phone'       => trim((string) ($sfCfg['contact_phone'] ?? '')),
        ]);
    }

    /**
     * @param list<Category>       $allCategories
     * @param array<string, mixed> $visitorCtx
     * @return array<string, mixed>
     */
    public function resolveCategoryState(
        ServerRequestInterface $request, Category $currentCategory, array $allCategories,
        CmsCatalogQueryFilterService $filterService, array $visitorCtx
    ): array {
        $prefix = CmsBaseUrlResolver::resolveShopPathPrefix($request);
        $deps = [
            'catalog' => $this->catalogService, 'filter' => $filterService, 'policy' => $this->accessPolicy,
            'seo' => $this->seoBuilder, 'hierarchy_router' => $this->hierarchyRouter, 'path_prefix' => $prefix,
            'response_factory' => $this->responseFactory,
        ];
        $redir = CmsMultilingualRouteService::tryBuildCategoryLangRedirect(
            $request, $currentCategory, $allCategories, $deps, $visitorCtx, 'catalog'
        );
        if ($redir !== null) {
            return ['redirect' => $redir, 'request' => $request, 'synced_locale' => null, 'enriched' => [],
                'overrides' => []];
        }
        $synced = CmsMultilingualRouteService::synchronizeDirectCategoryLocale(
            $request, $currentCategory, $this->twig, $this->hierarchyRouter, $this->session, $visitorCtx
        );
        $req = $synced['request'];
        $qParams = ['preset' => (string) ($req->getAttribute('storefront_preset') ?? '')] + $req->getQueryParams();
        $enriched = CmsCategoryHierarchyService::resolveFullCategoryPageContext(
            $currentCategory, $allCategories, $deps, $qParams, $visitorCtx,
            CmsWebContextHelper::resolveShopLocale($req)
        );
        $locMeta = CmsMultilingualRouteService::buildCategoryLocalizationMetadata(
            $currentCategory, $allCategories, $deps, $this->twig, $visitorCtx, 'catalog'
        );
        $locOv = array_filter($locMeta, static fn(array $v): bool => $v !== []);

        return [
            'redirect'      => null,
            'request'       => $req,
            'synced_locale' => $synced['synced_locale'],
            'enriched'      => $enriched,
            'overrides'     => array_merge($synced['menu_overrides'], $locOv),
        ];
    }

    /**
     * @param list<Category>       $allCategories
     * @param array<string, mixed> $visitorCtx
     * @return array{
     *     product: ?Product, redirect: ?ResponseInterface, request: ServerRequestInterface,
     *     synced_locale: ?string, overrides: array<string, mixed>
     * }
     */
    public function resolveProductState(
        ServerRequestInterface $request, string $slug, ?int $entityId, array $allCategories, array $visitorCtx
    ): array {
        $explicitLang = CmsMultilingualRouteService::extractExplicitQueryLang($request);
        $activeLocale = $explicitLang ?? CmsWebContextHelper::resolveShopLocale($request);
        $idOrSlug = ($entityId !== null && $entityId > 0) ? $entityId : $slug;
        $resolved = $this->resolveProductBundle($idOrSlug, $activeLocale);
        $product = $resolved['product'];
        if ($product === null || !$this->catalogService->isCategoryIdAccessible(
            $product->categoryId, $allCategories, $this->accessPolicy, $visitorCtx
        )) {
            return ['product' => null, 'redirect' => null, 'request' => $request, 'synced_locale' => null,
                'overrides' => []];
        }
        $prefix = CmsBaseUrlResolver::resolveShopPathPrefix($request);
        $redir = $this->tryBuildItemRedirect(
            $request, $explicitLang, $resolved['base_slug'], $resolved['translations'], $prefix . '/p/'
        );
        if ($redir !== null) {
            return ['product' => $product, 'redirect' => $redir, 'request' => $request, 'synced_locale' => null,
                'overrides' => []];
        }
        $synced = CmsMultilingualRouteService::synchronizeDirectEntityLocale(
            $request, $resolved['matched_locale'], $this->twig, $this->hierarchyRouter, $this->session, $visitorCtx
        );
        $locMeta = $this->buildItemLocalizationMetadata($resolved['translations'], $prefix . '/p/');
        $locOv = array_filter($locMeta, static fn(array $v): bool => $v !== []);

        return [
            'product'       => $product,
            'redirect'      => null,
            'request'       => $synced['request'],
            'synced_locale' => $synced['synced_locale'],
            'overrides'     => array_merge($synced['menu_overrides'], $locOv),
        ];
    }

    /**
     * @param list<Category>       $allCategories
     * @param array<string, mixed> $visitorCtx
     * @return array{
     *     service: ?CmsService, redirect: ?ResponseInterface, request: ServerRequestInterface,
     *     synced_locale: ?string, overrides: array<string, mixed>
     * }
     */
    public function resolveServiceState(
        ServerRequestInterface $request, string $slug, ?int $entityId, array $allCategories, array $visitorCtx
    ): array {
        $explicitLang = CmsMultilingualRouteService::extractExplicitQueryLang($request);
        $activeLocale = $explicitLang ?? CmsWebContextHelper::resolveShopLocale($request);
        $idOrSlug = ($entityId !== null && $entityId > 0) ? $entityId : $slug;
        $resolved = $this->resolveServiceBundle($idOrSlug, $activeLocale);
        $service = $resolved['service'];
        if ($service === null || !$this->catalogService->isCategoryIdAccessible(
            $service->categoryId, $allCategories, $this->accessPolicy, $visitorCtx
        )) {
            return ['service' => null, 'redirect' => null, 'request' => $request, 'synced_locale' => null,
                'overrides' => []];
        }
        $prefix = CmsBaseUrlResolver::resolveShopPathPrefix($request);
        $redir = $this->tryBuildItemRedirect(
            $request, $explicitLang, $resolved['base_slug'], $resolved['translations'], $prefix . '/service/'
        );
        if ($redir !== null) {
            return ['service' => $service, 'redirect' => $redir, 'request' => $request, 'synced_locale' => null,
                'overrides' => []];
        }
        $synced = CmsMultilingualRouteService::synchronizeDirectEntityLocale(
            $request, $resolved['matched_locale'], $this->twig, $this->hierarchyRouter, $this->session, $visitorCtx
        );
        $locMeta = $this->buildItemLocalizationMetadata($resolved['translations'], $prefix . '/service/');
        $locOv = array_filter($locMeta, static fn(array $v): bool => $v !== []);

        return [
            'service'       => $service,
            'redirect'      => null,
            'request'       => $synced['request'],
            'synced_locale' => $synced['synced_locale'],
            'overrides'     => array_merge($synced['menu_overrides'], $locOv),
        ];
    }

    /**
     * @return array{
     *     product: ?Product, base_slug: string, matched_locale: ?string,
     *     translations: array<string, CatalogEntityTranslation>
     * }
     */
    private function resolveProductBundle(string|int $idOrSlug, string $activeLocale): array
    {
        $trSvc = $this->catalogService->translations();
        if ($trSvc !== null) {
            $bundle = $trSvc->resolveProductByIdentifier($this->catalogService, $idOrSlug, $activeLocale);
            return $bundle ?? ['product' => null, 'base_slug' => '', 'matched_locale' => null, 'translations' => []];
        }
        $prod = is_int($idOrSlug)
            ? $this->catalogService->getProduct($idOrSlug) : $this->catalogService->getProductBySlug($idOrSlug);
        return ['product' => $prod, 'base_slug' => $prod !== null ? $prod->slug : '', 'matched_locale' => null,
            'translations' => []];
    }

    /**
     * @return array{
     *     service: ?CmsService, base_slug: string, matched_locale: ?string,
     *     translations: array<string, CatalogEntityTranslation>
     * }
     */
    private function resolveServiceBundle(string|int $idOrSlug, string $activeLocale): array
    {
        $trSvc = $this->catalogService->translations();
        if ($trSvc !== null) {
            $bundle = $trSvc->resolveServiceByIdentifier($this->catalogService, $idOrSlug, $activeLocale);
            return $bundle ?? ['service' => null, 'base_slug' => '', 'matched_locale' => null, 'translations' => []];
        }
        $srv = is_int($idOrSlug)
            ? $this->catalogService->getService($idOrSlug) : $this->catalogService->getServiceBySlug($idOrSlug);
        return ['service' => $srv, 'base_slug' => $srv !== null ? $srv->slug : '', 'matched_locale' => null,
            'translations' => []];
    }

    /** @param array<string, CatalogEntityTranslation> $translations */
    private function tryBuildItemRedirect(
        ServerRequestInterface $request, ?string $explicitLang, string $baseSlug,
        array $translations, string $routePrefix
    ): ?ResponseInterface {
        if ($explicitLang === null || $translations === []) {
            return null;
        }
        $key = $this->catalogService->translations()?->pickTranslationKey($translations, $explicitLang);
        $targetSlug = ($key !== null && isset($translations[$key])) ? $translations[$key]->slug : $baseSlug;
        $targetPath = $routePrefix . rawurlencode($targetSlug);
        if (!SafeRedirectPathNormalizer::isSafe($targetPath)) {
            return null;
        }
        $redir = $this->responseFactory->createResponse(302)->withHeader('Location', $targetPath);

        return CmsMultilingualRouteService::attachLocaleCookie($request, $redir, $explicitLang);
    }

    /**
     * @param array<string, CatalogEntityTranslation> $translations
     * @return array{
     *     hreflang_tags: list<array{hreflang: string, href: string}>,
     *     language_switcher_urls: array<string, array{url: string, native_name: string}>
     * }
     */
    private function buildItemLocalizationMetadata(array $translations, string $routePrefix): array
    {
        if ($translations === []) {
            return ['hreflang_tags' => [], 'language_switcher_urls' => []];
        }
        $names = CmsMultilingualRouteService::resolveLanguageNativeNames(null, $this->twig);
        $switcherUrls = CmsMultilingualRouteService::extractBaselineSwitcherUrls($this->twig);
        $alternates = [];
        foreach ($translations as $tr) {
            $short = strtolower(substr(trim($tr->languageCode), 0, 2));
            $url = $routePrefix . rawurlencode($tr->slug);
            if ($short === '' || !SafeRedirectPathNormalizer::isSafe($url)) {
                continue;
            }
            $switcherUrls[$short] = ['url' => $url, 'native_name' => $names[$short] ?? strtoupper($short)];
            $alternates[$short] = $url;
        }
        $builder = $this->seoBuilder ?? new SchemaOrgAndHreflangBuilder();
        $defaultLoc = isset($alternates['en']) ? 'en' : ((string) (array_key_first($alternates) ?? 'en'));

        return [
            'hreflang_tags'          => $alternates !== [] ? $builder->buildHreflangTags($alternates, $defaultLoc) : [],
            'language_switcher_urls' => $switcherUrls,
        ];
    }

    /**
     * Returns lightweight `#catalog-workspace` partial context when HTMX requests only the workspace fragment,
     * skipping full layout, navigation tree, customer/cart lookups, and JSON-LD rendering.
     *
     * @return array{template: string, context: array<string, mixed>}|null
     */
    public function tryResolveWorkspacePartialContext(
        ServerRequestInterface $request,
        ?ViewTemplateResolverService $templateResolver,
        string $tplType = 'cms_catalog',
        ?int $tplId = null
    ): ?array {
        $partialTpl = 'cms/partials/_catalog_workspace_partial.twig';
        $hxTarget = ltrim(trim($request->getHeaderLine('HX-Target')), '#');
        $isPartial = strtolower($request->getHeaderLine('HX-Request')) === 'true'
            && strtolower($request->getHeaderLine('HX-History-Restore-Request')) !== 'true'
            && in_array($hxTarget, ['catalog-workspace', 'catalog-grid-items'], true)
            && $this->twig->getLoader()->exists($partialTpl);
        if (!$isPartial) {
            return null;
        }
        $resolved = $templateResolver?->resolveViewTemplate($tplType, $tplId);
        $prefix = CmsBaseUrlResolver::resolveShopPathPrefix($request);

        return [
            'template' => $partialTpl,
            'context'  => [
                'base_path'     => $prefix !== '' ? $prefix : '/cms',
                'view_template' => $resolved,
                'compare_ids'   => CmsProductComparisonService::parseIds(
                    (string) ($request->getCookieParams()['shop_compare_ids'] ?? '')
                ),
                'style_config'  => CmsThemeModeResolver::enrichStyleConfig(
                    $request,
                    $resolved['style_config'] ?? []
                ),
            ],
        ];
    }
}
