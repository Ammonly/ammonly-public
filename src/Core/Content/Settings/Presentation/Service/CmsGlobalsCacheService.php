<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Seo\Application\Service\SitemapAndRobotsBuilder;
use App\Core\Translation\Domain\Repository\LanguageRepositoryInterface;
use App\Core\Commerce\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Core\Portal\Account\Application\Service\CmsCustomerTicketsService;
use App\Core\Portal\Inquiries\Application\Service\CmsCustomerInquiriesService;
use App\Core\Commerce\Wishlist\Application\Service\CmsWishlistService;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Content\Settings\Infrastructure\Cache\CmsGlobalsDiskCache;
use Twig\Environment as TwigEnvironment;
use Twig\Markup;
use Yiisoft\Session\SessionInterface;

/**
 * Low-TTFB cache and multilingual SEO URL helper for Storefront global navigation trees,
 * pre-rendered layout widget positions, and mutual `hreflang` link tags.
 */
final class CmsGlobalsCacheService implements ResettableCacheInterface
{
    private const int DEFAULT_TTL_SECONDS = 60;
    private const string SESSION_BADGE_CACHE_KEY = 'cms_header_badge_counts';
    private const string SESSION_WISHLIST_CACHE_KEY = 'cms_header_wishlist_count';
    private const string SESSION_AUTH_MENU_CACHE_KEY = 'cms_auth_menus_cache';
    private const array ALLOWED_SWITCHER_QUERY_KEYS = [
        'q', 'sort', 'page', 'per_page', 'brand', 'in_stock', 'price_min', 'price_max',
        'min_price', 'max_price', 'attr', 'category', 'supplier', 'view',
    ];

    /**
     * @var array<string, array{
     *     expires_at: int,
     *     menus: array<string, array<int, array<string, mixed>>>,
     *     positions: array<string, string>
     * }>
     */
    private static array $memoryCache = [];
    private static int $knownDiskEpoch = 0;

    public static function resetMemoryState(): void
    {
        self::$memoryCache = [];
        self::$knownDiskEpoch = CmsGlobalsDiskCache::invalidationEpoch();
    }

    public static function invalidateCustomerHeaderBadges(?SessionInterface $session): void
    {
        if ($session !== null && $session->isActive()) {
            $session->remove(self::SESSION_BADGE_CACHE_KEY);
            $session->remove(self::SESSION_WISHLIST_CACHE_KEY);
            $session->remove(self::SESSION_AUTH_MENU_CACHE_KEY);
        }
    }

    /** @return array{0: int, 1: int} */
    public static function resolveCustomerHeaderBadges(
        ?int $customerId,
        ?SessionInterface $session,
        ?CmsCustomerInquiriesService $inquiriesService,
        ?CmsCustomerTicketsService $ticketsService,
    ): array {
        if ($customerId === null || $customerId <= 0) {
            return [0, 0];
        }
        $now = time();
        $activeSession = $session !== null && $session->isActive();
        $cached = $activeSession ? $session->get(self::SESSION_BADGE_CACHE_KEY) : null;
        if (is_array($cached) && ($cached['cid'] ?? 0) === $customerId && ($cached['exp'] ?? 0) >= $now) {
            return [(int) ($cached['inq'] ?? 0), (int) ($cached['tck'] ?? 0)];
        }
        $inq = $inquiriesService !== null ? $inquiriesService->countCustomerInquiries($customerId) : 0;
        $tck = $ticketsService !== null ? $ticketsService->countOpenTicketsForCustomer($customerId) : 0;
        if ($activeSession) {
            $session->set(
                self::SESSION_BADGE_CACHE_KEY,
                ['cid' => $customerId, 'inq' => $inq, 'tck' => $tck, 'exp' => $now + self::DEFAULT_TTL_SECONDS]
            );
        }

        return [$inq, $tck];
    }

    public static function resolveCustomerWishlistCount(
        ?int $customerId,
        ?SessionInterface $session,
        ?CmsWishlistService $wishlistService,
    ): int {
        if ($customerId === null || $customerId <= 0 || $wishlistService === null) {
            return 0;
        }
        $now = time();
        $activeSession = $session !== null && $session->isActive();
        $cached = $activeSession ? $session->get(self::SESSION_WISHLIST_CACHE_KEY) : null;
        if (
            is_array($cached) && ($cached['cid'] ?? 0) === $customerId
            && ($cached['exp'] ?? 0) >= $now && is_int($cached['wl'] ?? null)
        ) {
            return $cached['wl'];
        }
        $wlCount = count($wishlistService->getProductIdsForCustomer($customerId));
        if ($activeSession) {
            $session->set(
                self::SESSION_WISHLIST_CACHE_KEY,
                ['cid' => $customerId, 'wl' => $wlCount, 'exp' => $now + self::DEFAULT_TTL_SECONDS]
            );
        }

        return $wlCount;
    }

    /**
     * @param array<string, mixed> $visitorContext
     * @param array{
     *     is_preview?: bool, disk_cache_dir?: ?string, ttl_seconds?: int, session?: ?SessionInterface
     * } $options
     * @return array{menus: array<string, array<int, array<string, mixed>>>, positions: array<string, Markup>}
     */
    public static function resolveMenusAndPositions(
        ?CmsMenuRouterService $menuRouter,
        ?CmsLayoutWidgetService $layoutWidgetService,
        string $locale,
        array $visitorContext,
        ?int $activeMenuId,
        array $options = [],
    ): array {
        $isPreview = (bool) ($options['is_preview'] ?? false);
        $diskCacheDir = isset($options['disk_cache_dir']) && is_string($options['disk_cache_dir'])
            ? $options['disk_cache_dir'] : null;
        $ttlSeconds = (int) ($options['ttl_seconds'] ?? self::DEFAULT_TTL_SECONDS);
        $isAnonymous = empty($visitorContext['is_authenticated']) && ($visitorContext['user_id'] ?? null) === null;
        $canCacheAnon = $isAnonymous && !$isPreview && $ttlSeconds > 0;
        $cacheKey = $canCacheAnon ? self::buildCacheKey($locale, $activeMenuId, $visitorContext) : '';

        if ($canCacheAnon) {
            $cached = self::readFromCache($cacheKey, $diskCacheDir);
            if ($cached !== null) {
                return ['menus' => $cached['menus'], 'positions' => self::wrapPositionsAsMarkup($cached['positions'])];
            }
        }

        $session = ($options['session'] ?? null) instanceof SessionInterface ? $options['session'] : null;
        $menus = (!$isAnonymous && !$isPreview && $ttlSeconds > 0)
            ? self::resolveAuthenticatedMenus($menuRouter, $locale, $visitorContext, $session, $ttlSeconds)
            : self::buildFreshNavigationMenus($menuRouter, $locale, $visitorContext);
        $rawPositions = $layoutWidgetService !== null
            ? $layoutWidgetService->renderAllPositions($locale, $activeMenuId, $visitorContext) : [];

        if ($canCacheAnon) {
            self::writeToCache($cacheKey, $menus, $rawPositions, $diskCacheDir, $ttlSeconds);
        }

        return ['menus' => $menus, 'positions' => self::wrapPositionsAsMarkup($rawPositions)];
    }

    /**
     * Resolves cached default anonymous navigation trees (`cms_header`, `cms_footer`, `cms_user`, `mobile_bottom`)
     * for bootstrap Twig global seeding without overwriting cached position markup or querying SQL on every request.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function resolveDefaultAnonymousMenus(
        ?CmsMenuRouterService $menuRouter,
        string $locale,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): array {
        if ($menuRouter === null) {
            return [];
        }
        $epoch = CmsGlobalsDiskCache::invalidationEpoch();
        $key = 'shop_def_menus_' . substr(
            hash('sha256', ActiveTierContext::prefix() . '|' . $epoch . '|' . $locale),
            0,
            24
        );
        $cached = self::readFromCache($key, null);
        if ($cached !== null) {
            return $cached['menus'];
        }
        $menus = self::buildFreshNavigationMenus($menuRouter, $locale, []);
        if ($ttlSeconds > 0) {
            self::writeToCache($key, $menus, [], null, $ttlSeconds);
        }

        return $menus;
    }

    /**
     * @param array<string, mixed> $visitorContext
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function buildFreshNavigationMenus(
        ?CmsMenuRouterService $menuRouter, string $locale, array $visitorContext,
    ): array {
        if ($menuRouter === null) {
            return [];
        }
        $menus = [];
        foreach (['cms_header', 'cms_footer', 'cms_user', 'mobile_bottom'] as $group) {
            $menus[$group] = $menuRouter->getNavigationTree($group, $locale, $visitorContext);
        }

        return $menus;
    }

    /**
     * @param array<string, mixed> $visitorContext
     * @return array<string, array<int, array<string, mixed>>>
     */
    private static function resolveAuthenticatedMenus(
        ?CmsMenuRouterService $menuRouter, string $locale, array $visitorContext,
        ?SessionInterface $session, int $ttlSeconds,
    ): array {
        $userId = (int) ($visitorContext['user_id'] ?? 0);
        if ($session === null || !$session->isActive() || $userId <= 0) {
            return self::buildFreshNavigationMenus($menuRouter, $locale, $visitorContext);
        }
        $now = time();
        $fingerprint = hash('sha256', implode('|', [
            ActiveTierContext::prefix(),
            (string) CmsGlobalsDiskCache::invalidationEpoch(),
            $locale,
            (string) $userId,
            (string) ((int) ($visitorContext['company_id'] ?? 0)),
            !empty($visitorContext['email_verified']) ? '1' : '0',
            !empty($visitorContext['is_verified_b2b']) ? '1' : '0',
            !empty($visitorContext['is_b2b']) ? '1' : '0',
            (string) ((int) ($visitorContext['profile_id'] ?? 0)),
            (string) ((int) ($visitorContext['access_id'] ?? 0)),
        ]));
        $cached = $session->get(self::SESSION_AUTH_MENU_CACHE_KEY);
        if (
            is_array($cached) && ($cached['fp'] ?? '') === $fingerprint
            && is_int($cached['exp'] ?? null) && $cached['exp'] >= $now && is_array($cached['menus'] ?? null)
        ) {
            /** @var array<string, array<int, array<string, mixed>>> */
            return $cached['menus'];
        }
        $menus = self::buildFreshNavigationMenus($menuRouter, $locale, $visitorContext);
        $session->set(self::SESSION_AUTH_MENU_CACHE_KEY, [
            'fp' => $fingerprint, 'exp' => $now + $ttlSeconds, 'menus' => $menus,
        ]);

        return $menus;
    }

    /**
     * @param array<string, string> $assocUrls
     * @return list<array{hreflang: string, href: string}>
     */
    public static function resolveMenuHreflangTags(
        array $assocUrls,
        string $defaultLocale = 'en',
        ?string $metaRobots = null,
        ?SchemaOrgAndHreflangBuilder $seoBuilder = null,
    ): array {
        if (count($assocUrls) < 2 || SitemapAndRobotsBuilder::isNoindexDirective($metaRobots)) {
            return [];
        }
        $builder = $seoBuilder ?? new SchemaOrgAndHreflangBuilder();
        $fallbackKey = isset($assocUrls['en']) ? 'en' : (string) array_key_first($assocUrls);
        $effDefault = isset($assocUrls[$defaultLocale]) ? $defaultLocale : $fallbackKey;

        return $builder->buildHreflangTags($assocUrls, $effDefault);
    }

    /**
     * @param list<string>          $locales
     * @param array<string, mixed>  $queryParams
     * @param array<string, string> $assocUrls
     * @return array<string, array{url: string, native_name: string}>
     */
    public static function buildQueryPreservingLanguageUrls(
        string $path,
        array $locales,
        array $queryParams,
        array $assocUrls = [],
        ?LanguageRepositoryInterface $languageRepository = null,
        ?TwigEnvironment $twig = null,
        string $fallbackPrefix = '',
    ): array {
        $effPrefix = $fallbackPrefix !== '' ? $fallbackPrefix : ActiveTierContext::tier()->route();
        $names = CmsMultilingualRouteService::resolveLanguageNativeNames($languageRepository, $twig)
            + ['pl' => 'Polski', 'en' => 'English'];
        $safePath = self::normalizeStorefrontSwitcherPath($path, $effPrefix);
        $safeQuery = array_intersect_key($queryParams, array_flip(self::ALLOWED_SWITCHER_QUERY_KEYS));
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

    private static function normalizeStorefrontSwitcherPath(string $path, string $fallbackPrefix): string
    {
        $prefix = '/' . trim($fallbackPrefix, '/');
        if ($prefix === '/') {
            return $path !== '' ? $path : '/';
        }
        $trimmed = trim($path);
        if ($trimmed === '' || $trimmed === '/') {
            return $prefix;
        }
        $normalized = '/' . ltrim($trimmed, '/');

        return ($normalized === $prefix || str_starts_with($normalized, $prefix . '/'))
            ? $normalized : ($prefix . $normalized);
    }

    /** @param array<string, string> $positions @return array<string, Markup> */
    private static function wrapPositionsAsMarkup(array $positions): array
    {
        return array_map(static fn(string $html): Markup => new Markup($html, 'UTF-8'), $positions);
    }

    /** @param array<string, mixed> $visitorContext */
    private static function buildCacheKey(string $locale, ?int $activeMenuId, array $visitorContext): string
    {
        $lineage = is_array($visitorContext['menu_lineage_ids'] ?? null)
            ? implode(',', array_map('intval', $visitorContext['menu_lineage_ids'])) : '';
        $raw = implode('|', [
            ActiveTierContext::prefix(),
            $locale, (string) ($activeMenuId ?? 0), (string) ($visitorContext['theme_code'] ?? ''),
            (string) ($visitorContext['preset'] ?? ''), (string) ($visitorContext['hero_variant'] ?? ''),
            (string) ((int) ($visitorContext['active_menu_category_id'] ?? 0)), $lineage,
        ]);

        return 'shop_glob_' . substr(hash('sha256', $raw), 0, 24);
    }

    /**
     * @return array{menus: array<string, array<int, array<string, mixed>>>, positions: array<string, string>}|null
     */
    private static function readFromCache(string $key, ?string $diskCacheDir): ?array
    {
        $diskEpoch = CmsGlobalsDiskCache::invalidationEpoch();
        if (self::$knownDiskEpoch !== $diskEpoch) {
            self::$memoryCache = [];
            self::$knownDiskEpoch = $diskEpoch;
        }
        $now = time();
        if (isset(self::$memoryCache[$key]) && self::$memoryCache[$key]['expires_at'] >= $now) {
            return [
                'menus'     => self::$memoryCache[$key]['menus'],
                'positions' => self::$memoryCache[$key]['positions'],
            ];
        }
        $snapshot = CmsGlobalsDiskCache::read($key, $diskCacheDir, $now);
        if ($snapshot === null) {
            return null;
        }
        self::$memoryCache[$key] = $snapshot;

        return ['menus' => $snapshot['menus'], 'positions' => $snapshot['positions']];
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $menus
     * @param array<string, string>                           $positions
     */
    private static function writeToCache(
        string $key, array $menus, array $positions, ?string $diskCacheDir, int $ttlSeconds,
    ): void {
        $expiresAt = time() + $ttlSeconds;
        self::$memoryCache[$key] = ['expires_at' => $expiresAt, 'menus' => $menus, 'positions' => $positions];
        CmsGlobalsDiskCache::write($key, $expiresAt, $menus, $positions, $diskCacheDir);
    }
}
