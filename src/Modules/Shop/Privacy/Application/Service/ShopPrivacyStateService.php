<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Privacy\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Customer\Domain\Model\ShopCustomer;
use App\Modules\Shop\Domain\Model\StorefrontRetentionPolicy;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterCustomerPreferenceService;
use App\Modules\Shop\Privacy\Application\DTO\ShopPrivacyClearDto;
use App\Modules\Shop\Privacy\Application\DTO\ShopPrivacyConsentDto;
use App\Modules\Shop\Privacy\Application\DTO\ShopPrivacyPreferencesDto;
use App\Modules\Shop\Privacy\Infrastructure\Repository\SqlShopPrivacyRepository;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Coordinates session-bound UI preferences, GDPR cookie consent, and protected/clearable data inspection.
 *
 * @package App\Modules\Shop\Privacy\Application\Service
 */
final class ShopPrivacyStateService
{
    public const string SESSION_CONSENT = 'shop_cookie_consent';
    public const string SESSION_LOCALE_SHOP = 'shop_locale';
    public const string SESSION_LOCALE_CORE = 'app_locale';
    public const string SESSION_THEME_MODE = UiPreferencesContract::SESSION_THEME_MODE;
    public const string SESSION_UI_THEME = UiPreferencesContract::SESSION_THEME;

    private const array PROTECTED_KEYS = [
        'ip', 'ip_address', 'session', 'session_id', 'auth', 'auth_logs', 'security', 'csrf', 'orders', 'tax',
    ];
    private const array CLEARABLE_SCOPES = ['cart', 'preferences', 'consent', 'all_optional'];

    /** @var list<string> */
    private array $allowedLocales;

    /** @param list<string> $allowedLocales */
    public function __construct(
        private readonly ?SessionInterface $session = null,
        private readonly ?StorefrontConfigService $configService = null,
        private readonly ?ShopCartService $cartService = null,
        private readonly ?SqlShopPrivacyRepository $privacyRepo = null,
        array $allowedLocales = ['pl', 'en'],
        private readonly ?ShopNewsletterCustomerPreferenceService $newsletterPrefService = null
    ) {
        $cleaned = array_values(array_unique(array_filter(array_map(
            static fn(string $c): string => strtolower(trim($c)),
            $allowedLocales
        ))));
        $this->allowedLocales = $cleaned !== [] ? $cleaned : ['pl', 'en'];
    }

    /**
     * Resolves structured consent matrix from session first, then cookie, persisting valid cookie into session.
     *
     * @return array<string, mixed>
     */
    public function resolveConsent(ServerRequestInterface $request): array
    {
        $sessionConsent = $this->session?->get(self::SESSION_CONSENT);
        if (is_array($sessionConsent) && isset($sessionConsent['mode'])) {
            return [
                'essential'  => true,
                'functional' => (bool) ($sessionConsent['functional'] ?? false),
                'analytics'  => (bool) ($sessionConsent['analytics'] ?? false),
                'marketing'  => (bool) ($sessionConsent['marketing'] ?? false),
                'mode'       => (string) $sessionConsent['mode'],
                'decided'    => (bool) ($sessionConsent['decided'] ?? true),
                'updated_at' => is_string($sessionConsent['updated_at'] ?? null)
                    ? $sessionConsent['updated_at']
                    : null,
            ];
        }

        $cookieConsent = ShopPrivacyCookieHelper::parseConsentCookie($request);
        if ($cookieConsent !== null) {
            if ($this->session !== null && $this->session->isActive()) {
                $this->session->set(self::SESSION_CONSENT, $cookieConsent);
            }

            return $cookieConsent;
        }

        return [
            'essential'  => true,
            'functional' => false,
            'analytics'  => false,
            'marketing'  => false,
            'mode'       => 'essential',
            'decided'    => false,
            'updated_at' => null,
        ];
    }

    /**
     * Resolves active storefront preferences from session (and optional cookies when `functional` is allowed).
     *
     * @param array<string, mixed>|null $consent
     * @return array{locale: string, theme_mode: string, ui_theme: string, persisted_in_cookies: bool}
     */
    public function resolvePreferences(ServerRequestInterface $request, ?array $consent = null): array
    {
        $resolvedConsent = $consent ?? $this->resolveConsent($request);
        $allowPrefCookies = (bool) ($resolvedConsent['functional'] ?? false);
        $query = $request->getQueryParams();
        $cookies = $request->getCookieParams();

        $defaultLocale = $this->configService?->defaultLocale() ?? $this->allowedLocales[0];
        $locale = $this->pickAllowed(
            [
                $query['lang'] ?? null,
                $this->session?->get(self::SESSION_LOCALE_SHOP),
                $this->session?->get(self::SESSION_LOCALE_CORE),
                $allowPrefCookies ? ($cookies[ShopPrivacyCookieHelper::COOKIE_LOCALE] ?? null) : null,
                $allowPrefCookies ? ($cookies[ShopPrivacyCookieHelper::COOKIE_LOCALE_TIER] ?? null) : null,
            ],
            $this->allowedLocales,
            $defaultLocale
        );

        $themeMode = $this->pickAllowed(
            [
                $query['theme_mode'] ?? null,
                $this->session?->get(self::SESSION_THEME_MODE),
                $allowPrefCookies ? ($cookies[ShopPrivacyCookieHelper::COOKIE_THEME_MODE] ?? null) : null,
                $allowPrefCookies ? ($cookies[ShopPrivacyCookieHelper::COOKIE_THEME_MODE_TIER] ?? null) : null,
                $allowPrefCookies ? ($cookies['theme_mode'] ?? null) : null,
                $request->getAttribute('storefront_theme_mode'),
            ],
            UiPreferencesContract::ALLOWED_THEME_MODES,
            'dark'
        );

        $uiTheme = $this->pickAllowed(
            [
                $query['ui_theme'] ?? null,
                $this->session?->get(self::SESSION_UI_THEME),
                $allowPrefCookies ? ($cookies[ShopPrivacyCookieHelper::COOKIE_UI_THEME_TIER] ?? null) : null,
                $allowPrefCookies ? ($cookies['ui_theme'] ?? null) : null,
            ],
            UiPreferencesContract::ALLOWED_THEMES,
            UiPreferencesContract::DEFAULT_THEME
        );

        return [
            'locale'               => $locale,
            'theme_mode'           => $themeMode,
            'ui_theme'             => $uiTheme,
            'persisted_in_cookies' => $allowPrefCookies,
        ];
    }

    /**
     * Builds lightweight privacy context for global Twig injection (`cookie_consent` banner & footer routing).
     *
     * @return array<string, mixed>
     */
    public function buildLightweightContext(ServerRequestInterface $request, ?int $customerId = null): array
    {
        $isCustomer = $customerId !== null && $customerId > 0;
        $consent = $this->resolveConsent($request);
        $preferences = $this->resolvePreferences($request, $consent);

        return [
            'actor_type'                => $isCustomer ? 'customer' : 'guest',
            'is_customer_authenticated' => $isCustomer,
            'consent'                   => $consent,
            'preferences'               => $preferences,
            'endpoints'                 => ShopPrivacySnapshotBuilder::buildEndpoints($isCustomer),
            'retention'                 => $this->resolveRetention()->toArray(),
        ];
    }

    /**
     * Builds detailed privacy & security inspection state for Guest or Customer dashboards/modals.
     *
     * @return array<string, mixed>
     */
    public function buildDetailedSnapshot(
        ServerRequestInterface $request,
        ?int $customerId = null,
        ?ShopCustomer $customer = null
    ): array {
        $base = $this->buildLightweightContext($request, $customerId);
        $builder = new ShopPrivacySnapshotBuilder(
            $this->session,
            $this->configService,
            $this->cartService,
            $this->privacyRepo,
            $this->newsletterPrefService
        );

        return $builder->enrichDetailedSnapshot($base, $request, $customerId, $customer);
    }

    /**
     * Persists updated cookie consent choice to session & response cookies, expiring preference cookies if denied.
     *
     * @return array{consent: array<string, mixed>, cookies: list<string>}
     */
    public function saveConsent(ServerRequestInterface $request, ShopPrivacyConsentDto $dto): array
    {
        $matrix = $dto->resolveCategories();
        $matrix['decided'] = true;
        $matrix['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');

        $this->ensureSessionOpen();
        $this->session?->set(self::SESSION_CONSENT, $matrix);

        $ttlDays = $this->resolveRetention()->cookieConsentRetentionDays;
        $ttlSeconds = max(86400, $ttlDays * 86400);
        $cookies = ShopPrivacyCookieHelper::buildConsentCookies($request, $matrix, $ttlSeconds);

        if ($matrix['functional']) {
            $prefs = $this->resolvePreferences($request, $matrix);
            $cookies = array_merge($cookies, ShopPrivacyCookieHelper::buildPreferenceCookies(
                $request,
                $prefs['locale'],
                $prefs['theme_mode'],
                $prefs['ui_theme'],
                $ttlSeconds
            ));
        } else {
            $cookies = array_merge($cookies, ShopPrivacyCookieHelper::buildExpiredPreferenceCookies($request));
        }

        return ['consent' => $matrix, 'cookies' => $cookies];
    }

    /**
     * Persists UI preferences into server session and sets cookies only when `functional` consent is granted.
     *
     * @return array{preferences: array<string, mixed>, cookies: list<string>}
     */
    public function savePreferences(
        ServerRequestInterface $request,
        ShopPrivacyPreferencesDto $dto,
        ?int $customerId = null
    ): array {
        $consent = $this->resolveConsent($request);
        $current = $this->resolvePreferences($request, $consent);

        $locale = $dto->locale !== ''
            ? $this->pickAllowed([$dto->locale], $this->allowedLocales, $current['locale'])
            : $current['locale'];
        $themeMode = $dto->themeMode !== ''
            ? $this->pickAllowed([$dto->themeMode], UiPreferencesContract::ALLOWED_THEME_MODES, $current['theme_mode'])
            : $current['theme_mode'];
        $uiTheme = $dto->uiTheme !== ''
            ? $this->pickAllowed([$dto->uiTheme], UiPreferencesContract::ALLOWED_THEMES, $current['ui_theme'])
            : $current['ui_theme'];

        $this->ensureSessionOpen();
        $this->session?->set(self::SESSION_LOCALE_SHOP, $locale);
        $this->session?->set(self::SESSION_LOCALE_CORE, $locale);
        $this->session?->set(self::SESSION_THEME_MODE, $themeMode);
        $this->session?->set(self::SESSION_UI_THEME, $uiTheme);

        if ($customerId !== null && $customerId > 0) {
            $this->privacyRepo?->updateCustomerLocale($customerId, $locale);
        }

        $ttlSeconds = max(86400, $this->resolveRetention()->cookieConsentRetentionDays * 86400);
        $cookies = $consent['functional']
            ? ShopPrivacyCookieHelper::buildPreferenceCookies($request, $locale, $themeMode, $uiTheme, $ttlSeconds)
            : ShopPrivacyCookieHelper::buildExpiredPreferenceCookies($request);

        return [
            'preferences' => [
                'locale'               => $locale,
                'theme_mode'           => $themeMode,
                'ui_theme'             => $uiTheme,
                'persisted_in_cookies' => (bool) $consent['functional'],
            ],
            'cookies' => $cookies,
        ];
    }

    /**
     * Clears strictly non-security user-controllable data and rejects protected scopes with HTTP 403/422.
     *
     * @return array{status: int, scope: string, cleared: list<string>, cookies: list<string>, error?: string}
     */
    public function clearOptionalData(
        ServerRequestInterface $request,
        ShopPrivacyClearDto $dto,
        ?int $customerId = null
    ): array {
        $scope = strtolower(trim($dto->scope));
        if (in_array($scope, self::PROTECTED_KEYS, true)) {
            return [
                'status'  => 403,
                'scope'   => $scope,
                'cleared' => [],
                'cookies' => [],
                'error'   => 'Protected security, session, IP, and billing data cannot be deleted.',
            ];
        }
        if (!in_array($scope, self::CLEARABLE_SCOPES, true)) {
            return [
                'status'  => 422,
                'scope'   => $scope,
                'cleared' => [],
                'cookies' => [],
                'error'   => 'Unsupported data clear scope requested.',
            ];
        }

        $cleared = [];
        $cookies = [];

        if ($scope === 'cart' || $scope === 'all_optional') {
            $cartToken = (string) ($request->getCookieParams()[ShopPrivacyCookieHelper::COOKIE_CART] ?? '');
            if ($this->cartService !== null) {
                $existing = $this->cartService->findExistingCart($cartToken, $customerId);
                if ($existing !== null) {
                    $this->cartService->clearCart($existing->sessionToken, $customerId);
                }
            }
            $cookies[] = ShopPrivacyCookieHelper::buildExpiredCookie($request, ShopPrivacyCookieHelper::COOKIE_CART);
            $cleared[] = 'cart';
        }

        if ($scope === 'preferences' || $scope === 'all_optional') {
            $this->session?->remove(self::SESSION_LOCALE_SHOP);
            $this->session?->remove(self::SESSION_LOCALE_CORE);
            $this->session?->remove(self::SESSION_THEME_MODE);
            $this->session?->remove(self::SESSION_UI_THEME);
            $cookies = array_merge($cookies, ShopPrivacyCookieHelper::buildExpiredPreferenceCookies($request));
            $cleared[] = 'preferences';
        }

        if ($scope === 'consent' || $scope === 'all_optional') {
            $this->session?->remove(self::SESSION_CONSENT);
            $cookies = array_merge($cookies, ShopPrivacyCookieHelper::buildExpiredConsentCookies($request));
            $cleared[] = 'consent';
        }

        return ['status' => 200, 'scope' => $scope, 'cleared' => $cleared, 'cookies' => $cookies];
    }

    private function resolveRetention(): StorefrontRetentionPolicy
    {
        return $this->configService?->retentionPolicy() ?? new StorefrontRetentionPolicy();
    }

    private function ensureSessionOpen(): void
    {
        if ($this->session !== null && !$this->session->isActive()) {
            $this->session->open();
        }
    }

    /**
     * @param list<mixed>  $candidates
     * @param list<string> $allowed
     */
    private function pickAllowed(array $candidates, array $allowed, string $default): string
    {
        foreach ($candidates as $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $norm = strtolower(trim($raw));
            $base = preg_split('/[-_]/', $norm)[0] ?? $norm;
            if (in_array($norm, $allowed, true)) {
                return $norm;
            }
            if (in_array($base, $allowed, true)) {
                return $base;
            }
        }

        return $default;
    }
}
