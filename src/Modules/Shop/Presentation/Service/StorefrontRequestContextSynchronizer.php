<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Translation\Application\Service\JsTranslationCatalogBuilder;
use App\Core\Translation\Domain\Repository\LanguageRepositoryInterface;
use App\Core\Translation\Presentation\Twig\TwigTranslationExtension;
use App\Modules\Shop\Application\Service\{
    StorefrontConfigService,
    StorefrontCurrencyService,
    StorefrontVisitorPreferenceResolver
};
use App\Modules\Shop\Chat\Application\Service\ShopCustomerInquiriesService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\DTO\ResolvedMenuRouteDto;
use App\Modules\Shop\Privacy\Application\Service\{ShopPrivacyCookieHelper, ShopPrivacyStateService};
use LogicException;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Twig\{Environment as TwigEnvironment, Markup};
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\TranslatorInterface;

/** Per-request storefront context synchronizer for locale, currency, country, theme, and Twig globals. */
final readonly class StorefrontRequestContextSynchronizer
{
    private const string SHOP_PREFIX = '/shop';
    private StorefrontPreviewOverrideSanitizer $previewSanitizer;

    public function __construct(
        private ?TwigEnvironment $twig = null, private ?StorefrontMenuRouterService $menuRouter = null,
        private ?StorefrontLayoutWidgetService $layoutWidgetService = null,
        private ?ShopCustomerSessionManager $sessionManager = null, private ?SessionInterface $session = null,
        private ?StorefrontConfigService $configService = null, private ?TranslatorInterface $translator = null,
        private ?LanguageRepositoryInterface $languageRepository = null,
        private ?ShopPrivacyStateService $privacyStateService = null,
        private ?ShopCustomerInquiriesService $inquiriesService = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        private ?string $publicRoot = null, ?StorefrontPreviewOverrideSanitizer $previewSanitizer = null,
        private ?\App\Modules\Shop\Customer\Application\Service\ShopCustomerTicketsService $ticketsService = null,
        private ?StorefrontCurrencyService $currencyService = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        private ?\App\Core\Tier\Application\Service\TierSearchIndexingPolicy $indexingPolicy = null
    ) {
        $this->previewSanitizer = $previewSanitizer ?? new StorefrontPreviewOverrideSanitizer();
    }

    public function synchronize(string $path, string $normPath, ServerRequestInterface $request): ServerRequestInterface
    {
        $this->templateResolver?->clearCache();
        $allowed = $this->resolveAllowedLocales();
        $privacy = $this->privacyStateService
            ?? new ShopPrivacyStateService($this->session, $this->configService, null, null, $allowed);
        $consent = $privacy->resolveConsent($request);
        $denyPrefCookies = (bool) $consent['decided'] && !(bool) $consent['functional'];

        $cfg = $this->configService ?? new StorefrontConfigService();
        $currSvc = $this->currencyService ?? new StorefrontCurrencyService(null, $cfg);
        $prefs = (new StorefrontVisitorPreferenceResolver($cfg, $currSvc, $this->session))
            ->resolve($request, $denyPrefCookies, $allowed);
        $locale = $prefs['locale'];
        if ($prefs['requested_locale'] !== null) {
            $this->persistSessionLocale($prefs['requested_locale']);
        }
        if ($prefs['requested_currency'] !== null) {
            $this->persistSessionPreference('shop_currency', $prefs['requested_currency']);
        }
        if ($prefs['requested_country'] !== null) {
            $this->persistSessionPreference('shop_country', $prefs['requested_country']);
        }
        $requestedThemeMode = $this->extractAllowedQuery(
            $request, 'theme_mode', UiPreferencesContract::ALLOWED_THEME_MODES
        );
        if ($requestedThemeMode !== null) {
            $this->persistSessionPreference(UiPreferencesContract::SESSION_THEME_MODE, $requestedThemeMode);
        }
        $requestedUiTheme = $this->extractAllowedQuery($request, 'ui_theme', UiPreferencesContract::ALLOWED_THEMES);
        if ($requestedUiTheme !== null) {
            $this->persistSessionPreference(UiPreferencesContract::SESSION_THEME, $requestedUiTheme);
        }

        $this->syncActiveTranslatorLocale($locale);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $visitorContext = ['is_authenticated' => $customerId !== null, 'user_id' => $customerId];
        $seoGlobals = StorefrontBaseUrlResolver::buildSeoViewGlobals($request);
        $menuLangState = StorefrontMultilingualRouteService::resolveMenuLocaleState(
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
        $ts = $this->resolveThemeAndPresetState($request, $requestForTheme, $menuRoute?->storefrontThemeId);
        $requestForPrivacy = $requestForTheme->withAttribute('storefront_theme_mode', $ts['theme_mode']);
        $uiTheme = $this->resolveUiTheme($requestForPrivacy, $denyPrefCookies);
        $widgetVisitorContext = array_merge($visitorContext, [
            'preset' => $ts['preset'], 'hero_variant' => (string) ($ts['base_style']['hero_variant'] ?? 'orbital_3d'),
            'menu_lineage_ids' => $menuRoute?->effectiveLineageIds() ?? [],
            'active_menu_category_id' => $menuRoute !== null ? ($menuRoute->targetEntityId ?? 0) : 0,
            'current_path' => $path,
        ]);

        $tierIndexable = $this->indexingPolicy !== null ? $this->indexingPolicy->isRequestIndexable($request) : true;
        $this->publishTwigGlobals($path, $locale, $allowed, $widgetVisitorContext, $menuRoute?->menuItemId, [
            'query' => $request->getQueryParams(), 'theme_mode' => $ts['theme_mode'], 'ui_theme' => $uiTheme,
            'preset' => $ts['preset'], 'privacy' => $privacy->buildLightweightContext($requestForPrivacy, $customerId),
            'storefront_theme' => $ts['active_theme'], 'base_style' => $ts['base_style'],
            'is_preview' => $ts['is_preview'], 'pv_token' => $ts['pv_token'], 'tokens_query' => $ts['tokens_query'],
            'available_themes' => $this->templateResolver?->listStorefrontThemes() ?? [],
            'menu_route' => $menuRoute, 'active_currency' => $prefs['currency'],
            'base_currency' => $currSvc->resolveBaseCurrencyCode(), 'default_country' => $prefs['country'],
            'tier_search_indexable' => $tierIndexable, 'seo_globals' => $seoGlobals,
            'assoc_urls' => $menuLangState['associated_urls'],
        ]);

        $enriched = $request
            ->withAttribute('active_locale', $locale)
            ->withAttribute('visitor_context', $visitorContext)
            ->withAttribute('storefront_locale', $locale)
            ->withAttribute('storefront_currency', $prefs['currency'])
            ->withAttribute('storefront_country', $prefs['country'])
            ->withAttribute('storefront_theme_mode', $ts['theme_mode'])
            ->withAttribute('storefront_ui_theme', $uiTheme)
            ->withAttribute('storefront_preset', $ts['preset'])
            ->withAttribute('storefront_base_style', $ts['base_style'])
            ->withAttribute('storefront_theme_preview', $ts['is_preview'])
            ->withAttribute('storefront_theme_override', $ts['is_override'])
            ->withAttribute('storefront_deny_pref_cookies', $denyPrefCookies)
            ->withAttribute('storefront_visitor_context', $visitorContext);
        foreach ([
            'storefront_set_locale_cookie'   => $prefs['requested_locale'] ?? $menuLangState['implicit_cookie_locale'],
            'storefront_set_currency_cookie' => $prefs['requested_currency'],
            'storefront_set_country_cookie'  => $prefs['requested_country'],
            'storefront_set_theme_cookie'    => $requestedThemeMode,
            'storefront_set_ui_theme_cookie' => $requestedUiTheme,
            'storefront_lang_redirect_target' => $menuLangState['redirect_target'],
        ] as $attr => $val) {
            if ($val !== null) {
                $enriched = $enriched->withAttribute($attr, $val);
            }
        }
        return $menuRoute !== null ? $enriched->withAttribute('resolved_menu_route', $menuRoute) : $enriched;
    }

    public function applyLocaleCookie(ServerRequestInterface $req, ?ResponseInterface $res): ?ResponseInterface
    {
        return $res === null ? null : ShopPrivacyCookieHelper::applySynchronizedPreferenceCookies($req, $res);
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

    /**
     * @param list<string>         $allowedLocales
     * @param array<string, mixed> $visitorContext
     * @param array<string, mixed> $ui
     */
    private function publishTwigGlobals(
        string $path, string $locale, array $allowedLocales, array $visitorContext, ?int $activeMenuId, array $ui
    ): void {
        if ($this->twig === null) {
            return;
        }
        try {
            $customerId = isset($visitorContext['user_id']) && is_int($visitorContext['user_id'])
                ? $visitorContext['user_id'] : null;
            $inqCount = ($customerId !== null && $customerId > 0 && $this->inquiriesService !== null)
                ? $this->inquiriesService->countCustomerInquiries($customerId) : 0;
            $tckCount = ($customerId !== null && $customerId > 0 && $this->ticketsService !== null)
                ? $this->ticketsService->countOpenTicketsForCustomer($customerId) : 0;
            $cfg = $this->configService ?? new StorefrontConfigService();
            foreach ([
                'current_locale' => $locale, 'current_path' => $path, 'shop_theme_mode' => $ui['theme_mode'],
                'active_menu_id' => $activeMenuId ?? 0, 'menu_route' => $ui['menu_route'] ?? null,
                'shop_ui_theme' => $ui['ui_theme'], 'shop_preset' => $ui['preset'] ?? 'clean-retail',
                'active_storefront_theme' => $ui['storefront_theme'] ?? null,
                'available_storefront_themes' => $ui['available_themes'] ?? [],
                'storefront_theme_preview' => (bool) ($ui['is_preview'] ?? false),
                'storefront_preview_pv_token' => $ui['pv_token'] ?? null,
                'storefront_tokens_query' => (string) ($ui['tokens_query'] ?? 'v=1'),
                'storefront_base_style' => $ui['base_style'] ?? [], 'shop_privacy' => $ui['privacy'],
                'language_switcher_urls' => $this->buildQueryPreservingLanguageUrls(
                    $path, $allowedLocales, $ui['query'], is_array($ui['assoc_urls'] ?? null) ? $ui['assoc_urls'] : []
                ),
                'customer_inquiries_count' => $inqCount, 'customer_tickets_count' => $tckCount,
                'storefront_config' => $cfg->toTwigArray($locale),
                'active_currency' => $ui['active_currency'] ?? $cfg->defaultCurrency(),
                'default_country' => $ui['default_country'] ?? $cfg->defaultCountry(),
                'tier_search_indexable' => (bool) ($ui['tier_search_indexable'] ?? true),
                ...(is_array($ui['seo_globals'] ?? null) ? $ui['seo_globals'] : []),
            ] as $key => $val) {
                $this->twig->addGlobal($key, $val);
            }
            $jsBundle = JsTranslationCatalogBuilder::ensureStaticBundle($locale, null, $this->publicRoot);
            if ($jsBundle !== null) {
                $this->twig->addGlobal('i18n_js_asset_path', $jsBundle);
            }
            if (!array_key_exists('base_currency', $this->twig->getGlobals())) {
                $this->twig->addGlobal('base_currency', $ui['base_currency'] ?? $cfg->defaultCurrency());
            }
            $this->publishMenuAndPositionGlobals($locale, $visitorContext, $activeMenuId);
        } catch (LogicException $e) {
            error_log('[StorefrontRequestContextSynchronizer] Twig globals locked: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $visitorContext */
    private function publishMenuAndPositionGlobals(string $locale, array $visitorContext, ?int $activeMenuId): void
    {
        if ($this->menuRouter !== null && $this->twig !== null) {
            foreach (['storefront_header', 'storefront_footer', 'storefront_user'] as $group) {
                $this->twig->addGlobal(
                    $group . '_menu',
                    $this->menuRouter->getNavigationTree($group, $locale, $visitorContext)
                );
            }
        }
        if ($this->layoutWidgetService !== null && $this->twig !== null) {
            $positions = $this->layoutWidgetService->renderAllPositions($locale, $activeMenuId, $visitorContext);
            $this->twig->addGlobal('storefront_positions', array_map(
                static fn(string $html): Markup => new Markup($html, 'UTF-8'), $positions
            ));
        }
    }

    /** @param array<string, mixed> $visitorContext */
    private function resolveMenuRoute(
        string $path, string $normPath, string $locale, array $visitorContext
    ): ?ResolvedMenuRouteDto {
        if ($this->menuRouter === null) {
            return null;
        }
        $direct = ($normPath === '/' || $normPath === '')
            ? $this->menuRouter->resolveHomeMenuItem($locale, $visitorContext)
            : $this->menuRouter->resolveByPathOrUrl($path, $locale, $visitorContext);
        if ($direct !== null || $this->hierarchyRouter === null) {
            return $direct;
        }
        $shopPrefix = str_starts_with($path, self::SHOP_PREFIX) ? self::SHOP_PREFIX : '';
        $hier = $this->hierarchyRouter->matchHierarchicalPath($path, $locale, $shopPrefix, $visitorContext, 'Store');
        $matched = $hier['menu_route'] ?? null;

        return $matched instanceof ResolvedMenuRouteDto ? $matched : null;
    }

    /** @return array<string, mixed> */
    private function resolveThemeAndPresetState(
        ServerRequestInterface $request, ServerRequestInterface $requestForTheme, ?int $menuThemeId = null
    ): array {
        [$activeTheme, $isPreview, $allowDraft, $pvToken] = $this->resolveStorefrontTheme($request, $menuThemeId);
        $rawStyle = is_array($activeTheme['style_config'] ?? null) ? $activeTheme['style_config'] : [];
        $themeStyle = $this->previewSanitizer->applyAuthorizedLiveOverrides($request, $rawStyle, $allowDraft);
        $hasDbTheme = ($activeTheme['template_id'] ?? null) !== null;
        $fallbackPreset = $this->configService?->themePreset() ?? 'clean-retail';
        if ($hasDbTheme && is_string($themeStyle['preset'] ?? null)) {
            $fallbackPreset = (string) $themeStyle['preset'];
        }
        $preset = StorefrontThemeModeResolver::resolvePreset($requestForTheme, [], $fallbackPreset);
        $defaultTheme = $preset === 'tech-dark' ? 'dark' : 'light';
        if ($hasDbTheme && $preset !== 'tech-dark'
            && UiPreferencesContract::isValidThemeMode($themeStyle['theme_mode'] ?? null)
        ) {
            $defaultTheme = (string) $themeStyle['theme_mode'];
        }
        $hasQueryMode = UiPreferencesContract::isValidThemeMode($request->getQueryParams()['theme_mode'] ?? null);
        $themeMode = (($isPreview || $menuThemeId !== null) && !$hasQueryMode)
            ? $defaultTheme
            : StorefrontThemeModeResolver::resolveThemeMode($requestForTheme, $defaultTheme, $this->session);
        $baseStyle = $hasDbTheme ? array_merge($themeStyle, ['preset' => $preset, 'theme_mode' => $themeMode]) : [];
        if ($hasDbTheme) {
            $activeTheme['style_config'] = $baseStyle;
            $this->templateResolver?->setActiveStorefrontTheme($activeTheme);
        }
        $verHash = (string) ($activeTheme['version_hash'] ?? '1');
        $themeCode = (string) ($activeTheme['code'] ?? '');
        $tokensQuery = $this->previewSanitizer->buildTokensCssQuery(
            $request, $verHash, $preset, $allowDraft, $pvToken, $themeCode
        );

        return [
            'preset' => $preset, 'theme_mode' => $themeMode, 'active_theme' => $activeTheme,
            'base_style' => $baseStyle, 'is_preview' => $isPreview, 'pv_token' => $pvToken,
            'is_override' => $isPreview || $menuThemeId !== null || $allowDraft, 'tokens_query' => $tokensQuery,
        ];
    }

    /** @return array{0: array<string, mixed>, 1: bool, 2: bool, 3: string|null} */
    private function resolveStorefrontTheme(ServerRequestInterface $request, ?int $menuThemeId): array
    {
        if ($this->templateResolver === null) {
            return [['template_id' => null, 'style_config' => []], false, false, null];
        }
        $target = $this->previewSanitizer->extractPreviewTarget($request, $menuThemeId);
        $resolved = $this->templateResolver->resolveStorefrontTheme(
            $target['preview_id'], $target['preview_code'], $target['allow_draft']
        );
        return [$resolved, $target['is_preview'], $target['allow_draft'], $target['pv_token']];
    }

    /** @param list<string> $allowed */
    private function extractAllowedQuery(ServerRequestInterface $request, string $param, array $allowed): ?string
    {
        $raw = $request->getQueryParams()[$param] ?? null;
        $clean = is_string($raw) ? strtolower(trim($raw)) : '';
        return ($clean !== '' && in_array($clean, $allowed, true)) ? $clean : null;
    }

    private function resolveUiTheme(ServerRequestInterface $request, bool $denyPrefCookies): string
    {
        $queryTheme = $this->extractAllowedQuery($request, 'ui_theme', UiPreferencesContract::ALLOWED_THEMES);
        $sessionTheme = $this->session?->get(UiPreferencesContract::SESSION_THEME);
        $cookieTheme = !$denyPrefCookies
            ? ($request->getCookieParams()[ShopPrivacyCookieHelper::COOKIE_UI_THEME_TIER] ?? null) : null;
        $candidate = $queryTheme ?? $sessionTheme ?? $cookieTheme ?? UiPreferencesContract::DEFAULT_THEME;
        $norm = is_string($candidate) ? strtolower(trim($candidate)) : UiPreferencesContract::DEFAULT_THEME;
        return in_array($norm, UiPreferencesContract::ALLOWED_THEMES, true)
            ? $norm : UiPreferencesContract::DEFAULT_THEME;
    }

    private function persistSessionPreference(string $key, string $value): void
    {
        if ($this->session?->isActive()) {
            $this->session->set($key, $value);
        }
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
        $codes = [];
        foreach ($twigLangs as $k => $item) {
            $code = strtolower(trim(is_array($item) ? (string) ($item['code'] ?? $k) : (string) $k));
            if ($code !== '') {
                $codes[] = $code;
            }
        }
        return $codes !== [] ? array_values(array_unique($codes)) : UiPreferencesContract::ALLOWED_LOCALES;
    }

    /** @param list<string> $locales @param array<string, mixed> $queryParams @param array<string, string> $assocUrls
     *  @return array<string, array{url: string, native_name: string}> */
    private function buildQueryPreservingLanguageUrls(
        string $path, array $locales, array $queryParams, array $assocUrls = []
    ): array {
        $names = StorefrontMultilingualRouteService::resolveLanguageNativeNames($this->languageRepository, $this->twig)
            + ['pl' => 'Polski', 'en' => 'English'];
        $safePath = $path !== '' ? $path : self::SHOP_PREFIX;
        $allowed = array_flip([
            'q', 'sort', 'page', 'per_page', 'brand', 'in_stock', 'price_min', 'price_max',
            'min_price', 'max_price', 'attr', 'category', 'supplier', 'view',
        ]);
        $safeQuery = array_intersect_key($queryParams, $allowed);
        $urls = [];
        foreach ($locales as $code) {
            $fallbackUrl = $safePath . '?' . http_build_query($safeQuery + ['lang' => $code]);
            $urls[$code] = [
                'url'         => $assocUrls[$code] ?? $fallbackUrl,
                'native_name' => $names[$code] ?? strtoupper($code),
            ];
        }
        return $urls;
    }
}
