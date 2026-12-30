<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use LogicException;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\{Session\SessionInterface, Translator\TranslatorInterface};
use App\Core\Content\Settings\Application\Service\{
    CmsConfigService, CmsCurrencyService, CmsPrivacyCookieHelper, CmsPrivacyStateService,
    CmsVisitorPreferenceResolver
};
use App\Core\Portal\Account\Application\Service\{
    CmsCustomerAccountService, CmsCustomerSessionManager, CmsCustomerTicketsService
};
use App\Core\Commerce\Wishlist\Application\Service\CmsWishlistService;
use App\Core\Content\Application\Service\CategoryHierarchyRouter;
use App\Core\Content\Settings\Presentation\DTO\ResolvedMenuRouteDto;
use App\Core\Portal\Inquiries\Application\Service\CmsCustomerInquiriesService;
use App\Core\Settings\Domain\Service\TierPriceDisplayModeResolver;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Application\Service\TierSearchIndexingPolicy;
use App\Core\Translation\Application\Service\JsTranslationCatalogBuilder;
use App\Core\Translation\Domain\Repository\LanguageRepositoryInterface;
use App\Core\Translation\Presentation\Twig\TwigTranslationExtension;

/** Per-request multi-tier context synchronizer for locale, currency, country, theme, and Twig globals. */
final readonly class CmsRequestContextSynchronizer
{
    private CmsPreviewOverrideSanitizer $previewSanitizer;

    public function __construct(
        private ?TwigEnvironment $twig = null, private ?CmsMenuRouterService $menuRouter = null,
        private ?CmsLayoutWidgetService $layoutWidgetService = null,
        private ?CmsCustomerSessionManager $sessionManager = null, private ?SessionInterface $session = null,
        private ?CmsConfigService $configService = null, private ?TranslatorInterface $translator = null,
        private ?LanguageRepositoryInterface $languageRepository = null,
        private ?CmsPrivacyStateService $privacyStateService = null,
        private ?CmsCustomerInquiriesService $inquiriesService = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        private ?string $publicRoot = null, ?CmsPreviewOverrideSanitizer $previewSanitizer = null,
        private ?CmsCustomerTicketsService $ticketsService = null,
        private ?CmsCurrencyService $currencyService = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        private ?TierSearchIndexingPolicy $indexingPolicy = null,
        private ?CmsWishlistService $wishlistService = null,
        private ?CmsCustomerAccountService $accountService = null,
    ) {
        $this->previewSanitizer = $previewSanitizer ?? new CmsPreviewOverrideSanitizer();
    }

    public function withCustomerPortalServices(
        ?CmsWishlistService $wishlist, ?CmsCustomerAccountService $account = null
    ): self {
        return clone($this, ['wishlistService' => $wishlist, 'accountService' => $account]);
    }

    public function synchronize(string $path, string $normPath, ServerRequestInterface $request): ServerRequestInterface
    {
        $this->templateResolver?->clearCache();
        $allowed = $this->resolveAllowedLocales();
        $privacy = $this->privacyStateService
            ?? new CmsPrivacyStateService($this->session, $this->configService, null, null, $allowed);
        $consent = $privacy->resolveConsent($request);
        $denyPrefCookies = (bool) $consent['decided'] && !(bool) $consent['functional'];

        $cfg = $this->configService ?? new CmsConfigService();
        $currSvc = $this->currencyService ?? new CmsCurrencyService(null, $cfg);
        $prefs = (new CmsVisitorPreferenceResolver($cfg, $currSvc, $this->session))
            ->resolve($request, $denyPrefCookies, $allowed);
        $locale = $prefs['locale'];
        $prefs['requested_locale'] !== null && $this->persistSessionLocale($prefs['requested_locale']);
        $requestedThemeMode = $this->extractAllowedQuery(
            $request, 'theme_mode', UiPreferencesContract::ALLOWED_THEME_MODES
        );
        $requestedUiTheme = $this->extractAllowedQuery($request, 'ui_theme', UiPreferencesContract::ALLOWED_THEMES);
        foreach ([
            'shop_currency' => $prefs['requested_currency'],
            'shop_country'  => $prefs['requested_country'],
            UiPreferencesContract::SESSION_THEME_MODE => $requestedThemeMode,
            UiPreferencesContract::SESSION_THEME      => $requestedUiTheme,
        ] as $sKey => $sVal) {
            $sVal !== null && $this->persistSessionPreference($sKey, $sVal);
        }
        $this->syncActiveTranslatorLocale($locale);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $freshCustomer = $this->sessionManager?->resolveFreshVisitorCustomer(
            $request, $this->session, $this->accountService
        );
        $visitorContext = CmsWebContextHelper::buildVisitorContext(
            $request, $this->sessionManager, $this->session, $freshCustomer
        );
        $seoGlobals = CmsBaseUrlResolver::buildSeoViewGlobals($request);
        $menuLangState = CmsMultilingualRouteService::resolveMenuLocaleState(
            $this->menuRouter, $path, $normPath,
            ['locale' => $locale, 'requested_locale' => $prefs['requested_locale'], 'allowed' => $allowed],
            $visitorContext, $seoGlobals['shop_path_prefix']
        );
        if ($menuLangState['locale'] !== $locale) {
            $locale = $menuLangState['locale'];
            $this->persistSessionLocale($locale);
            $this->syncActiveTranslatorLocale($locale);
        }
        $menuRoute = $this->resolveMenuRoute($path, $normPath, $locale, $visitorContext);

        $requestForTheme = $request->withAttribute('storefront_deny_pref_cookies', $denyPrefCookies);
        $ts = $this->resolveThemeAndPresetState(
            $request, $requestForTheme, $menuRoute?->storefrontThemeId, $denyPrefCookies, $customerId
        );
        $requestForPrivacy = $requestForTheme->withAttribute('storefront_theme_mode', $ts['theme_mode']);
        $uiTheme = CmsThemeModeResolver::resolveUiTheme($requestForPrivacy, $this->session, $denyPrefCookies);
        $widgetVisitorContext = array_merge($visitorContext, [
            'theme_code' => (string) ($ts['active_theme']['code'] ?? ''),
            'preset' => $ts['preset'], 'hero_variant' => (string) ($ts['base_style']['hero_variant'] ?? 'orbital_3d'),
            'menu_lineage_ids' => $menuRoute?->effectiveLineageIds() ?? [],
            'active_menu_category_id' => $menuRoute !== null ? ($menuRoute->targetEntityId ?? 0) : 0,
            'current_path' => $path,
        ]);

        $tierIndexable = $this->indexingPolicy !== null ? $this->indexingPolicy->isRequestIndexable($request) : true;
        $priceCtx = TierPriceDisplayModeResolver::fromCookies(
            $cfg->priceDisplayMode(), $request->getCookieParams(), $denyPrefCookies
        );
        $this->publishTwigGlobals($path, $locale, $allowed, $widgetVisitorContext, $menuRoute?->menuItemId, [
            'query' => $request->getQueryParams(), 'theme_mode' => $ts['theme_mode'], 'ui_theme' => $uiTheme,
            'preset' => $ts['preset'], 'privacy' => $privacy->buildLightweightContext($requestForPrivacy, $customerId),
            'cms_theme' => $ts['active_theme'], 'base_style' => $ts['base_style'],
            'is_preview' => $ts['is_preview'], 'pv_token' => $ts['pv_token'], 'tokens_query' => $ts['tokens_query'],
            'available_themes' => $this->templateResolver?->listStorefrontThemes() ?? [],
            'menu_route' => $menuRoute, 'active_currency' => $prefs['currency'],
            'base_currency' => $currSvc->resolveBaseCurrencyCode(), 'default_country' => $prefs['country'],
            'price_ctx' => $priceCtx, 'tier_search_indexable' => $tierIndexable, 'seo_globals' => $seoGlobals,
            'assoc_urls' => $menuLangState['associated_urls'],
        ]);

        $enriched = $request
            ->withAttribute('active_locale', $locale)->withAttribute('visitor_context', $visitorContext)
            ->withAttribute('storefront_locale', $locale)->withAttribute('storefront_currency', $prefs['currency'])
            ->withAttribute('storefront_country', $prefs['country'])
            ->withAttribute('storefront_theme_mode', $ts['theme_mode'])
            ->withAttribute('storefront_ui_theme', $uiTheme)->withAttribute('storefront_preset', $ts['preset'])
            ->withAttribute('storefront_base_style', $ts['base_style'])
            ->withAttribute('storefront_theme_preview', $ts['is_preview'])
            ->withAttribute('storefront_theme_override', $ts['is_override'])
            ->withAttribute('storefront_deny_pref_cookies', $denyPrefCookies)
            ->withAttribute('storefront_visitor_context', $visitorContext);
        $optAttrs = [
            'storefront_set_locale_cookie' => $prefs['requested_locale'] ?? $menuLangState['implicit_cookie_locale'],
            'storefront_set_currency_cookie' => $prefs['requested_currency'],
            'storefront_set_country_cookie' => $prefs['requested_country'],
            'storefront_set_theme_cookie' => $requestedThemeMode, 'storefront_set_ui_theme_cookie' => $requestedUiTheme,
            'storefront_lang_redirect_target' => $menuLangState['redirect_target'], 'resolved_menu_route' => $menuRoute,
        ];
        foreach ($optAttrs as $attr => $val) {
            $enriched = $val !== null ? $enriched->withAttribute($attr, $val) : $enriched;
        }
        return $enriched;
    }

    public function applyLocaleCookie(ServerRequestInterface $req, ?ResponseInterface $res): ?ResponseInterface
    {
        return $res === null ? null : CmsPrivacyCookieHelper::applySynchronizedPreferenceCookies($req, $res);
    }

    private function syncActiveTranslatorLocale(string $locale): void
    {
        $this->translator?->setLocale($locale);
        if ($this->twig !== null && $this->twig->hasExtension(TwigTranslationExtension::class)) {
            /** @var TwigTranslationExtension $ext */
            $ext = $this->twig->getExtension(TwigTranslationExtension::class);
            $ext->syncLocale($locale);
        }
    }

    /** @param list<string> $allowedLocales @param array<string, mixed> $visitorCtx @param array<string, mixed> $ui */
    private function publishTwigGlobals(
        string $path, string $locale, array $allowedLocales, array $visitorCtx, ?int $activeMenuId, array $ui
    ): void {
        if ($this->twig === null) { return; }
        $customerId = isset($visitorCtx['user_id']) && is_int($visitorCtx['user_id']) ? $visitorCtx['user_id'] : null;
        [$inqCount, $tckCount] = CmsGlobalsCacheService::resolveCustomerHeaderBadges(
            $customerId, $this->session, $this->inquiriesService, $this->ticketsService
        );
        $wlCount = CmsGlobalsCacheService::resolveCustomerWishlistCount(
            $customerId, $this->session, $this->wishlistService
        );
        $cfg = $this->configService ?? new CmsConfigService();
        $tier = \App\Core\Tier\Application\Service\ActiveTierContext::tier();
        $tierSlug = $tier->value;
        $assocUrls = is_array($ui['assoc_urls'] ?? null) ? $ui['assoc_urls'] : [];
        $menuRouteObj = $ui['menu_route'] ?? null;
        $routeRobots = $menuRouteObj instanceof ResolvedMenuRouteDto ? $menuRouteObj->metaRobots : null;
        foreach ([
            'active_tier' => $tierSlug, 'active_tier_id' => $tier->tierId(),
            'active_tier_prefix' => $tier->prefix(), 'active_tier_capabilities' => $tier->descriptor()->capabilities,
            'current_locale' => $locale, 'current_path' => $path, 'shop_theme_mode' => $ui['theme_mode'],
            'active_menu_id' => $activeMenuId ?? 0, 'menu_route' => $menuRouteObj,
            'shop_ui_theme' => $ui['ui_theme'], 'shop_preset' => $ui['preset'] ?? 'clean-retail',
            'active_storefront_theme' => $ui['cms_theme'] ?? null, 'active_shell_template' => $ui['cms_theme'] ?? null,
            'available_storefront_themes' => $ui['available_themes'] ?? [],
            'available_shell_templates' => $ui['available_themes'] ?? [],
            'storefront_theme_preview' => (bool) ($ui['is_preview'] ?? false),
            'storefront_preview_pv_token' => $ui['pv_token'] ?? null,
            'storefront_tokens_query' => (string) ($ui['tokens_query'] ?? 'v=1'),
            'storefront_base_style' => $ui['base_style'] ?? [], 'cms_privacy' => $ui['privacy'],
            'language_switcher_urls' => CmsGlobalsCacheService::buildQueryPreservingLanguageUrls(
                $path, $allowedLocales, $ui['query'], $assocUrls,
                $this->languageRepository, $this->twig,
                (string) ($ui['seo_globals']['shop_path_prefix'] ?? '')
            ),
            'hreflang_tags' => CmsGlobalsCacheService::resolveMenuHreflangTags(
                $assocUrls, $cfg->defaultLocale(), $routeRobots
            ),
            'customer_inquiries_count' => $inqCount, 'customer_tickets_count' => $tckCount,
            'wishlist_count' => $wlCount, 'storefront_config' => $cfg->toTwigArray($locale),
            'price_display_mode' => $ui['price_ctx']['setting'] ?? $cfg->priceDisplayMode(),
            'price_display_default' => $ui['price_ctx']['default_mode'] ?? 'gross',
            'effective_price_mode' => $ui['price_ctx']['effective_mode'] ?? 'gross',
            'price_display_locked' => (bool) ($ui['price_ctx']['is_locked'] ?? false),
            'active_currency' => $ui['active_currency'] ?? $cfg->defaultCurrency(),
            'default_country' => $ui['default_country'] ?? $cfg->defaultCountry(),
            'tier_search_indexable' => (bool) ($ui['tier_search_indexable'] ?? true),
            ...(is_array($ui['seo_globals'] ?? null) ? $ui['seo_globals'] : []),
        ] as $key => $val) {
            $this->safeAddTwigGlobal((string) $key, $val);
        }
        $jsBundle = ($this->publicRoot === null
            ? JsTranslationCatalogBuilder::ensureStaticBundle($locale, false, $tierSlug)
            : JsTranslationCatalogBuilder::ensureStaticBundle($locale, null, $this->publicRoot, $tierSlug, false)
        ) ?? JsTranslationCatalogBuilder::ensureStaticBundle($locale, null, $this->publicRoot);
        $jsBundle !== null && $this->safeAddTwigGlobal('i18n_js_asset_path', $jsBundle);
        if (!array_key_exists('base_currency', $this->twig->getGlobals())) {
            $this->safeAddTwigGlobal('base_currency', $ui['base_currency'] ?? $cfg->defaultCurrency());
        }
        $this->publishMenuAndPositionGlobals($locale, $visitorCtx, $activeMenuId, (bool) ($ui['is_preview'] ?? false));
    }

    private function safeAddTwigGlobal(string $key, mixed $val): void
    {
        try {
            $this->twig?->addGlobal($key, $val);
        } catch (LogicException $e) {
            error_log('[CmsRequestContextSynchronizer] Twig global locked (' . $key . '): ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $visitorCtx */
    private function publishMenuAndPositionGlobals(
        string $locale, array $visitorCtx, ?int $menuId, bool $preview = false
    ): void {
        if ($this->twig === null || ($this->menuRouter === null && $this->layoutWidgetService === null)) { return; }
        $cacheDir = dirname(__DIR__, 6) . '/storage/cache/storefront_globals';
        $res = CmsGlobalsCacheService::resolveMenusAndPositions(
            $this->menuRouter, $this->layoutWidgetService, $locale, $visitorCtx, $menuId,
            ['is_preview' => $preview, 'disk_cache_dir' => $cacheDir, 'session' => $this->session]
        );
        foreach ($res['menus'] as $grp => $tree) {
            $this->safeAddTwigGlobal($grp . '_menu', $tree);
            str_starts_with($grp, 'cms_') && $this->safeAddTwigGlobal('storefront_' . substr($grp, 4) . '_menu', $tree);
        }
        $this->layoutWidgetService !== null && $this->safeAddTwigGlobal('storefront_positions', $res['positions']);
    }

    /** @param array<string, mixed> $visitorContext */
    private function resolveMenuRoute(
        string $path, string $normPath, string $locale, array $visitorContext
    ): ?ResolvedMenuRouteDto {
        if ($this->menuRouter === null) { return null; }
        $direct = ($normPath === '/' || $normPath === '')
            ? $this->menuRouter->resolveHomeMenuItem($locale, $visitorContext)
            : $this->menuRouter->resolveByPathOrUrl($path, $locale, $visitorContext);
        if ($direct !== null || $this->hierarchyRouter === null) { return $direct; }
        $tierRoute = \App\Core\Tier\Application\Service\ActiveTierContext::tier()->route();
        $shopPrefix = str_starts_with($path, $tierRoute) ? $tierRoute : '';
        $hier = $this->hierarchyRouter->matchHierarchicalPath($path, $locale, $shopPrefix, $visitorContext, 'Store');
        return ($hier['menu_route'] ?? null) instanceof ResolvedMenuRouteDto ? $hier['menu_route'] : null;
    }

    /** @return array<string, mixed> */
    private function resolveThemeAndPresetState(
        ServerRequestInterface $request, ServerRequestInterface $requestForTheme, ?int $menuThemeId = null,
        bool $denyPrefCookies = false, ?int $customerId = null
    ): array {
        [$activeTheme, $isPreview, $allowDraft, $pvToken, $hasExplicitOverride] = $this->resolveStorefrontTheme(
            $request, $menuThemeId, $denyPrefCookies, $customerId
        );
        $rawStyle = is_array($activeTheme['style_config'] ?? null) ? $activeTheme['style_config'] : [];
        $themeStyle = $this->previewSanitizer->applyAuthorizedLiveOverrides($request, $rawStyle, $allowDraft);
        $hasDbTheme = ($activeTheme['template_id'] ?? null) !== null;
        $fallbackPreset = $this->configService?->themePreset() ?? 'clean-retail';
        if ($hasDbTheme && is_string($themeStyle['preset'] ?? null)) {
            $fallbackPreset = (string) $themeStyle['preset'];
        }
        $preset = CmsThemeModeResolver::resolvePreset($requestForTheme, [], $fallbackPreset);
        $defaultTheme = $preset === 'tech-dark' ? 'dark' : 'light';
        if ($hasDbTheme && $preset !== 'tech-dark'
            && UiPreferencesContract::isValidThemeMode($themeStyle['theme_mode'] ?? null)
        ) {
            $defaultTheme = (string) $themeStyle['theme_mode'];
        }
        $hasQueryMode = UiPreferencesContract::isValidThemeMode($request->getQueryParams()['theme_mode'] ?? null);
        $themeMode = (($hasExplicitOverride || $menuThemeId !== null) && !$hasQueryMode)
            ? $defaultTheme
            : CmsThemeModeResolver::resolveThemeMode($requestForTheme, $defaultTheme, $this->session);
        $baseStyle = $hasDbTheme ? array_merge($themeStyle, ['preset' => $preset, 'theme_mode' => $themeMode]) : [];
        if ($hasDbTheme) {
            $activeTheme['style_config'] = $baseStyle;
            $this->templateResolver?->setActiveStorefrontTheme($activeTheme);
        }
        CmsThemeModeResolver::syncShopShellLoader($this->twig, $activeTheme);
        $verHash = (string) ($activeTheme['version_hash'] ?? '1');
        $themeCode = (string) ($activeTheme['code'] ?? '');
        $tokensQuery = $this->previewSanitizer->buildTokensCssQuery(
            $request, $verHash, $preset, $allowDraft, $pvToken, $themeCode
        );

        return [
            'preset' => $preset, 'theme_mode' => $themeMode, 'active_theme' => $activeTheme,
            'base_style' => $baseStyle, 'is_preview' => $isPreview, 'pv_token' => $pvToken,
            'is_override' => $hasExplicitOverride || $menuThemeId !== null || $allowDraft,
            'tokens_query' => $tokensQuery,
        ];
    }

    /** @return array{0: array<string, mixed>, 1: bool, 2: bool, 3: string|null, 4: bool} */
    private function resolveStorefrontTheme(
        ServerRequestInterface $request, ?int $menuThemeId, bool $denyPrefCookies, ?int $customerId
    ): array {
        if ($this->templateResolver === null) {
            return [['template_id' => null, 'style_config' => []], false, false, null, false];
        }
        $target = $this->previewSanitizer->extractPreviewTarget($request, $menuThemeId);
        $hasQuerySelection = $target['preview_id'] !== null && $target['preview_id'] !== $menuThemeId
            || $target['preview_code'] !== null;
        $prefCode = ($target['preview_id'] === null && $target['preview_code'] === null)
            ? CmsThemeModeResolver::resolvePreferredThemeCode(
                $request, $this->session, $denyPrefCookies, $customerId,
                $this->templateResolver->getRepository()->getPdo()
            )
            : $target['preview_code'];
        $resolved = $this->templateResolver->resolveStorefrontTheme(
            $target['preview_id'], $prefCode, $target['allow_draft']
        );
        if (!$target['allow_draft'] && $hasQuerySelection && ($resolved['template_id'] ?? null) !== null) {
            $this->persistSessionPreference(UiPreferencesContract::SESSION_THEME, (string) $resolved['code']);
        }

        return [
            $resolved, $target['is_preview'], $target['allow_draft'], $target['pv_token'],
            $hasQuerySelection || $prefCode !== null,
        ];
    }

    /** @param list<string> $allowed */
    private function extractAllowedQuery(ServerRequestInterface $request, string $param, array $allowed): ?string
    {
        $raw = $request->getQueryParams()[$param] ?? null;
        $clean = is_string($raw) ? strtolower(trim($raw)) : '';
        return ($clean !== '' && in_array($clean, $allowed, true)) ? $clean : null;
    }

    private function persistSessionPreference(string $key, string $value): void
    {
        $this->session?->isActive() && $this->session->set($key, $value);
    }

    private function persistSessionLocale(string $locale): void
    {
        $this->persistSessionPreference('shop_locale', $locale);
        $this->persistSessionPreference('app_locale', $locale);
    }

    /** @return list<string> */
    private function resolveAllowedLocales(): array
    {
        $db = $this->languageRepository?->getActiveLanguages() ?? [];
        if ($db !== []) {
            return array_values(array_map('strtolower', array_map('strval', array_keys($db))));
        }
        $twigLangs = $this->twig?->getGlobals()['available_languages'] ?? null;
        if (!is_array($twigLangs)) {
            return UiPreferencesContract::ALLOWED_LOCALES;
        }
        $codes = array_filter(array_map(static fn(mixed $item, int|string $k): string => strtolower(
            trim(is_array($item) ? (string) ($item['code'] ?? $k) : (string) $k)
        ), $twigLangs, array_keys($twigLangs)));
        return $codes !== [] ? array_values(array_unique($codes)) : UiPreferencesContract::ALLOWED_LOCALES;
    }
}
