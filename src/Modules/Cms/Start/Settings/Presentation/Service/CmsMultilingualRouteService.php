<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Security\{Http\SafeRedirectPathNormalizer, Tier\Policy\CmsViewAccessPolicy};
use App\Core\Seo\Application\Service\SitemapAndRobotsBuilder;
use App\Core\Translation\{
    Domain\Repository\LanguageRepositoryInterface, Presentation\Twig\TwigTranslationExtension
};
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCategoryHierarchyService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Start\Settings\Presentation\DTO\ResolvedMenuRouteDto;
use App\Modules\Cms\Start\Settings\Application\Service\CmsPrivacyCookieHelper;
use LogicException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Universal `1..N`-language `association_key` resolver for Storefront Menus, Categories, Pages, and Catalog items. */
final readonly class CmsMultilingualRouteService
{
    private const string VALID_LOCALE_REGEX = '/^[a-z]{2,5}(?:-[a-z]{2,4})?$/';

    /** @return array<string, string> */
    public static function resolveLanguageNativeNames(
        ?LanguageRepositoryInterface $languageRepository = null, ?TwigEnvironment $twig = null
    ): array {
        $names = [];
        $twigAvail = $twig?->getGlobals()['available_languages'] ?? null;
        foreach ([$languageRepository?->getActiveLanguages() ?? [], is_array($twigAvail) ? $twigAvail : []] as $src) {
            foreach ($src as $key => $entry) {
                [$code, $label] = self::extractLangCodeAndLabel($key, $entry);
                if ($code !== '' && !isset($names[$code])) {
                    $names[$code] = $label !== '' ? $label : strtoupper($code);
                }
            }
        }
        return $names;
    }

    /**
     * @param array{locale: string, requested_locale: ?string, allowed: list<string>} $localeState
     * @param array<string, mixed>                                                    $visitorContext
     * @return array{
     *     locale: string, implicit_cookie_locale: ?string,
     *     redirect_target: ?string, associated_urls: array<string, string>
     * }
     */
    public static function resolveMenuLocaleState(
        ?CmsMenuRouterService $menuRouter, string $path, string $normPath,
        array $localeState, array $visitorContext, string $shopPrefix = ''
    ): array {
        $resolved = $localeState['locale'];
        $requested = $localeState['requested_locale'];
        $empty = ['locale' => $resolved, 'implicit_cookie_locale' => null, 'redirect_target' => null,
            'associated_urls' => []];
        if ($menuRouter === null) {
            return $empty;
        }
        $lookup = $requested !== null ? '*' : $resolved;
        $direct = ($normPath === '/' || $normPath === '')
            ? $menuRouter->resolveHomeMenuItem($lookup, $visitorContext)
            : $menuRouter->resolveByPathOrUrl($path, $lookup, $visitorContext);
        [$locale, $implicitCookie] = self::resolveImplicitMenuLocale($direct, $normPath, $localeState);
        $assocKey = $direct !== null ? trim((string) $direct->associationKey) : '';
        if ($assocKey === '') {
            return ['locale' => $locale, 'implicit_cookie_locale' => $implicitCookie] + $empty;
        }
        $assocUrls = self::collectAssociatedMenuUrls($menuRouter, $assocKey, $visitorContext, $shopPrefix);
        $cand = ($requested !== null && isset($assocUrls[$locale])) ? $assocUrls[$locale] : '';
        return [
            'locale' => $locale, 'implicit_cookie_locale' => $implicitCookie,
            'redirect_target' => ($cand !== '' && SafeRedirectPathNormalizer::isSafe($cand)) ? $cand : null,
            'associated_urls' => $assocUrls,
        ];
    }

    /** @param list<Category> $allCategories @return list<int> */
    public static function resolveAssociatedCategoryIds(Category $category, array $allCategories): array
    {
        $assoc = trim((string) ($category->associationKey ?? ''));
        if ($assoc === '') {
            return [$category->id];
        }
        $ids = [$category->id];
        foreach (self::flattenCategories($allCategories) as $cand) {
            if (trim((string) ($cand->associationKey ?? '')) === $assoc) {
                $ids[] = $cand->id;
            }
        }
        return array_values(array_unique($ids));
    }

    /** @param list<Category> $allCats @param array<string, mixed> $deps @param array<string, mixed> $vCtx */
    public static function tryBuildCategoryLangRedirect(
        ServerRequestInterface $request, Category $initialCategory, array $allCats,
        array $deps, array $vCtx, string $fallbackMode = 'blog'
    ): ?ResponseInterface {
        $explicitLang = self::extractExplicitQueryLang($request);
        $assoc = trim((string) ($initialCategory->associationKey ?? ''));
        $factory = $deps['response_factory'] ?? null;
        if ($explicitLang === null || $assoc === '' || !$factory instanceof ResponseFactoryInterface) {
            return null;
        }
        $targetCat = self::findAccessibleCategorySibling(
            $initialCategory, $assoc, $explicitLang, $allCats, $deps, $vCtx
        );
        $targetPath = self::buildCanonicalCategoryPath(
            $targetCat, $allCats, $deps, $explicitLang, $vCtx, $fallbackMode
        );
        if ($targetPath === '' || !SafeRedirectPathNormalizer::isSafe($targetPath)) {
            return null;
        }
        return self::attachLocaleCookie(
            $request, $factory->createResponse(302)->withHeader('Location', $targetPath), $explicitLang
        );
    }

    /** @param array<string, mixed> $visitorCtx @return array<string, mixed> */
    public static function synchronizeDirectCategoryLocale(
        ServerRequestInterface $request, Category $category, TwigEnvironment $twig,
        ?CategoryHierarchyRouter $hierarchyRouter = null, ?SessionInterface $session = null, array $visitorCtx = []
    ): array {
        return self::synchronizeDirectEntityLocale(
            $request, $category->languageCode, $twig, $hierarchyRouter, $session, $visitorCtx
        );
    }

    /** @param array<string, mixed> $visitorCtx @return array<string, mixed> */
    public static function synchronizeDirectEntityLocale(
        ServerRequestInterface $request, ?string $entityLocale, TwigEnvironment $twig,
        ?CategoryHierarchyRouter $hierarchyRouter = null, ?SessionInterface $session = null, array $visitorCtx = []
    ): array {
        $shortLang = self::resolveSyncTarget($request, (string) $entityLocale);
        if ($shortLang === null) {
            return ['request' => $request, 'synced_locale' => null, 'menu_overrides' => []];
        }
        $updated = $request->withAttribute('storefront_locale', $shortLang)
            ->withAttribute('active_locale', $shortLang)->withAttribute('storefront_set_locale_cookie', $shortLang);
        if ($session?->isActive()) {
            $session->set('shop_locale', $shortLang);
            $session->set('app_locale', $shortLang);
        }
        if ($twig->hasExtension(TwigTranslationExtension::class)) {
            $twig->getExtension(TwigTranslationExtension::class)->syncLocale($shortLang);
        }
        $menuOverrides = self::buildMenuOverrides($hierarchyRouter, $shortLang, $visitorCtx);
        self::publishTwigOverrides($twig, $shortLang, $menuOverrides);
        return ['request' => $updated, 'synced_locale' => $shortLang, 'menu_overrides' => $menuOverrides];
    }

    /** @param list<Category> $allCats @param array<string, mixed> $deps @param array<string, mixed> $vCtx
     *  @return array<string, mixed> */
    public static function buildCategoryLocalizationMetadata(
        Category $category, array $allCats, array $deps,
        TwigEnvironment $twig, array $vCtx, string $fallbackMode = 'blog'
    ): array {
        $assoc = trim((string) ($category->associationKey ?? ''));
        if ($assoc === '') {
            return ['hreflang_tags' => [], 'language_switcher_urls' => []];
        }
        $names = self::resolveLanguageNativeNames(null, $twig);
        $switcherUrls = self::extractBaselineSwitcherUrls($twig);
        $alternates = [];
        foreach (self::flattenCategories($allCats) as $cand) {
            $url = self::resolveCandidateCategoryUrl($cand, $assoc, $allCats, $deps, $vCtx, $fallbackMode);
            if ($url === null) {
                continue;
            }
            $langCode = strtolower(substr(trim($cand->languageCode), 0, 2));
            $switcherUrls[$langCode] = ['url' => $url, 'native_name' => $names[$langCode] ?? strtoupper($langCode)];
            if (!SitemapAndRobotsBuilder::isNoindexDirective($cand->metaRobots)) {
                $alternates[$langCode] = $url;
            }
        }
        $seo = ($deps['seo'] ?? null) instanceof SchemaOrgAndHreflangBuilder
            ? $deps['seo'] : new SchemaOrgAndHreflangBuilder();
        $defaultLoc = isset($alternates['en']) ? 'en' : ((string) (array_key_first($alternates) ?? 'en'));
        return [
            'hreflang_tags' => $alternates !== [] ? $seo->buildHreflangTags($alternates, $defaultLoc) : [],
            'language_switcher_urls' => $switcherUrls,
        ];
    }

    /** @return array<string, array{url: string, native_name: string}> */
    public static function extractBaselineSwitcherUrls(TwigEnvironment $twig): array
    {
        $raw = $twig->getGlobals()['language_switcher_urls'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $code => $entry) {
            $norm = strtolower(trim((string) $code));
            if ($norm !== '' && is_array($entry) && is_string($entry['url'] ?? null)) {
                $out[$norm] = [
                    'url' => $entry['url'], 'native_name' => (string) ($entry['native_name'] ?? strtoupper($norm)),
                ];
            }
        }
        return $out;
    }

    public static function extractExplicitQueryLang(ServerRequestInterface $request): ?string
    {
        $raw = $request->getQueryParams()['lang'] ?? null;
        $clean = is_string($raw) ? strtolower(substr(trim($raw), 0, 2)) : '';
        return preg_match('/^[a-z]{2}$/', $clean) === 1 ? $clean : null;
    }

    public static function attachLocaleCookie(
        ServerRequestInterface $request, ResponseInterface $response, ?string $locale
    ): ResponseInterface {
        if ($locale === null || $locale === '') {
            return $response;
        }
        $reqWithCookie = $request->getAttribute('storefront_set_locale_cookie') !== null
            ? $request : $request->withAttribute('storefront_set_locale_cookie', $locale);
        return CmsPrivacyCookieHelper::applySynchronizedPreferenceCookies($reqWithCookie, $response);
    }

    /** @return array{0: string, 1: string} */
    private static function extractLangCodeAndLabel(int|string $key, mixed $entry): array
    {
        if (is_array($entry)) {
            return [strtolower(trim((string) ($entry['code'] ?? $key))),
                trim((string) ($entry['native_name'] ?? $entry['name'] ?? ''))];
        }
        return [strtolower(trim((string) $key)), is_scalar($entry) ? trim((string) $entry) : ''];
    }

    /** @param array{locale: string, requested_locale: ?string, allowed: list<string>} $state
     *  @return array{0: string, 1: ?string} */
    private static function resolveImplicitMenuLocale(
        ?ResolvedMenuRouteDto $route, string $normPath, array $state
    ): array {
        $res = $state['locale'];
        if ($state['requested_locale'] !== null || $route === null || $normPath === '/'
            || $normPath === '' || $route->languageCode === '*') {
            return [$res, null];
        }
        $short = strtolower(substr(trim($route->languageCode), 0, 2));
        return ($short !== '' && $short !== $res && in_array($short, $state['allowed'], true))
            ? [$short, $short] : [$res, null];
    }

    /** @param array<string, mixed> $vCtx @return array<string, string> */
    private static function collectAssociatedMenuUrls(
        CmsMenuRouterService $router, string $assoc, array $vCtx, string $prefix
    ): array {
        $urls = [];
        foreach ($router->findAssociatedMenuRoutes($assoc, $vCtx) as $lang => $dto) {
            $norm = self::normalizeMenuRoutePath($dto, $prefix);
            if ($norm !== '' && SafeRedirectPathNormalizer::isSafe($norm)) {
                $urls[$lang] = $norm;
            }
        }
        return $urls;
    }

    private static function normalizeMenuRoutePath(ResolvedMenuRouteDto $dto, string $prefix): string
    {
        $raw = trim((string) ($dto->routeUrl ?? ($dto->path !== null ? '/' . ltrim($dto->path, '/') : '')));
        if ($raw === '' || $raw === '#') {
            return $prefix !== '' ? $prefix : '/';
        }
        $res = '/' . ltrim($raw, '/');
        if ($prefix === '' && ($res === '/cms' || str_starts_with($res, '/cms/'))) {
            $stripped = substr($res, 4);
            return $stripped !== '' ? $stripped : '/';
        }
        return ($prefix !== '' && $res !== $prefix && !str_starts_with($res, $prefix . '/'))
            ? rtrim($prefix, '/') . $res : $res;
    }

    private static function resolveSyncTarget(ServerRequestInterface $req, string $rawLang): ?string
    {
        $norm = strtolower(trim($rawLang));
        if (self::extractExplicitQueryLang($req) !== null || $norm === ''
            || $norm === '*' || preg_match(self::VALID_LOCALE_REGEX, $norm) !== 1) {
            return null;
        }
        $short = substr($norm, 0, 2);
        return strtolower(trim((string) ($req->getAttribute('storefront_locale') ?? ''))) !== $short ? $short : null;
    }

    /** @param array<string, mixed> $overrides */
    private static function publishTwigOverrides(TwigEnvironment $twig, string $locale, array $overrides): void
    {
        try {
            $twig->addGlobal('current_locale', $locale);
            foreach ($overrides as $k => $v) {
                $twig->addGlobal($k, $v);
            }
        } catch (LogicException $e) {
            error_log('[CmsMultilingualRouteService] Twig globals locked: ' . $e->getMessage());
        }
    }

    /** @param list<Category> $allCats @param array<string, mixed> $deps @param array<string, mixed> $vCtx */
    private static function resolveCandidateCategoryUrl(
        Category $cand, string $assoc, array $allCats, array $deps, array $vCtx, string $mode
    ): ?string {
        if (trim((string) ($cand->associationKey ?? '')) !== $assoc || $cand->languageCode === '*'
            || !self::isCategoryAccessible($cand, $allCats, $deps, $vCtx)) {
            return null;
        }
        $lang = strtolower(substr(trim($cand->languageCode), 0, 2));
        $url = $lang !== '' ? self::buildCanonicalCategoryPath($cand, $allCats, $deps, $lang, $vCtx, $mode) : '';
        return ($url !== '' && SafeRedirectPathNormalizer::isSafe($url)) ? $url : null;
    }

    /** @param list<Category> $allCats @param array<string, mixed> $deps @param array<string, mixed> $vCtx */
    private static function findAccessibleCategorySibling(
        Category $init, string $assoc, string $targetLang, array $allCats, array $deps, array $vCtx
    ): Category {
        if (strtolower(substr(trim($init->languageCode), 0, 2)) === $targetLang) {
            return $init;
        }
        foreach (self::flattenCategories($allCats) as $cand) {
            if (trim((string) ($cand->associationKey ?? '')) === $assoc
                && strtolower(substr(trim($cand->languageCode), 0, 2)) === $targetLang
                && self::isCategoryAccessible($cand, $allCats, $deps, $vCtx)) {
                return $cand;
            }
        }
        return $init;
    }

    /** @param list<Category> $allCats @param array<string, mixed> $deps @param array<string, mixed> $vCtx */
    private static function isCategoryAccessible(Category $cat, array $allCats, array $deps, array $vCtx): bool
    {
        $policy = ($deps['policy'] ?? null) instanceof CmsViewAccessPolicy
            ? $deps['policy'] : new CmsViewAccessPolicy();
        $catSvc = ($deps['catalog'] ?? null) instanceof CmsCatalogService ? $deps['catalog'] : null;
        return $policy->canAccess($cat->viewAccess, $vCtx)
            && ($catSvc === null || $catSvc->isCategoryIdAccessible($cat->id, $allCats, $policy, $vCtx));
    }

    /** @param list<Category> $allCats @param array<string, mixed> $deps @param array<string, mixed> $vCtx */
    private static function buildCanonicalCategoryPath(
        Category $cat, array $allCats, array $deps, string $locale, array $vCtx, string $mode
    ): string {
        if ($cat->canonicalUrl !== null && trim($cat->canonicalUrl) !== '') {
            return trim($cat->canonicalUrl);
        }
        $pfx = (string) ($deps['path_prefix'] ?? '');
        $router = ($deps['hierarchy_router'] ?? null) instanceof CategoryHierarchyRouter
            ? $deps['hierarchy_router'] : null;
        return $router !== null
            ? $router->buildCategoryUrl($cat, $allCats, $locale, $pfx, $mode, $vCtx)
            : CmsCategoryHierarchyService::resolveCategoryBasePath($cat, $allCats, null, $locale, $pfx, $vCtx);
    }

    /** @param array<string, mixed> $vCtx @return array<string, mixed> */
    private static function buildMenuOverrides(?CategoryHierarchyRouter $router, string $locale, array $vCtx): array
    {
        $menuRouter = $router?->menuRouter();
        if (!$menuRouter instanceof CmsMenuRouterService) {
            return [];
        }
        $out = [];
        foreach (['cms_header', 'cms_footer', 'cms_user'] as $g) {
            $tree = $menuRouter->getNavigationTree($g, $locale, $vCtx);
            $out[$g . '_menu'] = $tree;
            $out['storefront_' . substr($g, 4) . '_menu'] = $tree;
        }
        return $out;
    }

    /** @param list<Category> $cats @return list<Category> */
    private static function flattenCategories(array $cats): array
    {
        $flat = [];
        foreach ($cats as $cat) {
            $flat[$cat->id] = $cat;
            foreach (self::flattenCategories($cat->children) as $child) {
                $flat[$child->id] = $child;
            }
        }
        return array_values($flat);
    }
}
