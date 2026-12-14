<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Seo\Application\Service\SitemapAndRobotsBuilder;
use App\Core\Translation\Domain\Repository\LanguageRepositoryInterface;
use App\Modules\Shop\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Modules\Shop\Infrastructure\Cache\StorefrontGlobalsDiskCache;
use Twig\Environment as TwigEnvironment;
use Twig\Markup;

/**
 * Low-TTFB cache and multilingual SEO URL helper for Storefront global navigation trees,
 * pre-rendered layout widget positions, and mutual `hreflang` link tags.
 */
final class StorefrontGlobalsCacheService implements ResettableCacheInterface
{
    private const int DEFAULT_TTL_SECONDS = 60;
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

    public static function resetMemoryState(): void
    {
        self::$memoryCache = [];
    }

    /**
     * Resolves (and caches for anonymous non-preview GET requests) the 3 storefront menu trees
     * and pre-rendered layout widget positions to eliminate per-request SQL/Twig overhead.
     *
     * @param array<string, mixed> $visitorContext
     * @param array{is_preview?: bool, disk_cache_dir?: ?string, ttl_seconds?: int} $options
     * @return array{
     *     menus: array<string, array<int, array<string, mixed>>>,
     *     positions: array<string, Markup>
     * }
     */
    public static function resolveMenusAndPositions(
        ?StorefrontMenuRouterService $menuRouter,
        ?StorefrontLayoutWidgetService $layoutWidgetService,
        string $locale,
        array $visitorContext,
        ?int $activeMenuId,
        array $options = [],
    ): array {
        $isPreview = (bool) ($options['is_preview'] ?? false);
        $diskCacheDir = isset($options['disk_cache_dir']) && is_string($options['disk_cache_dir'])
            ? $options['disk_cache_dir']
            : null;
        $ttlSeconds = (int) ($options['ttl_seconds'] ?? self::DEFAULT_TTL_SECONDS);
        $isAnonymous = empty($visitorContext['is_authenticated']) && ($visitorContext['user_id'] ?? null) === null;
        $canCache = $isAnonymous && !$isPreview && $ttlSeconds > 0;
        $cacheKey = $canCache ? self::buildCacheKey($locale, $activeMenuId, $visitorContext) : '';

        if ($canCache) {
            $cached = self::readFromCache($cacheKey, $diskCacheDir);
            if ($cached !== null) {
                return [
                    'menus'     => $cached['menus'],
                    'positions' => self::wrapPositionsAsMarkup($cached['positions']),
                ];
            }
        }

        $menus = [];
        if ($menuRouter !== null) {
            foreach (['storefront_header', 'storefront_footer', 'storefront_user', 'mobile_bottom'] as $group) {
                $menus[$group] = $menuRouter->getNavigationTree($group, $locale, $visitorContext);
            }
        }
        $rawPositions = $layoutWidgetService !== null
            ? $layoutWidgetService->renderAllPositions($locale, $activeMenuId, $visitorContext)
            : [];

        if ($canCache) {
            self::writeToCache($cacheKey, $menus, $rawPositions, $diskCacheDir, $ttlSeconds);
        }

        return [
            'menus'     => $menus,
            'positions' => self::wrapPositionsAsMarkup($rawPositions),
        ];
    }

    /**
     * Builds mutual `hreflang` + `x-default` link definitions from associated menu URLs when indexable.
     *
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
        string $fallbackPrefix = '/shop',
    ): array {
        $names = StorefrontMultilingualRouteService::resolveLanguageNativeNames($languageRepository, $twig)
            + ['pl' => 'Polski', 'en' => 'English'];
        $safePath = $path !== '' ? $path : $fallbackPrefix;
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

    /**
     * @param array<string, string> $positions
     * @return array<string, Markup>
     */
    private static function wrapPositionsAsMarkup(array $positions): array
    {
        return array_map(static fn(string $html): Markup => new Markup($html, 'UTF-8'), $positions);
    }

    /** @param array<string, mixed> $visitorContext */
    private static function buildCacheKey(string $locale, ?int $activeMenuId, array $visitorContext): string
    {
        $lineage = is_array($visitorContext['menu_lineage_ids'] ?? null)
            ? implode(',', array_map('intval', $visitorContext['menu_lineage_ids']))
            : '';
        $raw = implode('|', [
            $locale,
            (string) ($activeMenuId ?? 0),
            (string) ($visitorContext['theme_code'] ?? ''),
            (string) ($visitorContext['preset'] ?? ''),
            (string) ($visitorContext['hero_variant'] ?? ''),
            (string) ((int) ($visitorContext['active_menu_category_id'] ?? 0)),
            $lineage,
        ]);

        return 'shop_glob_' . substr(hash('sha256', $raw), 0, 24);
    }

    /**
     * @return array{
     *     menus: array<string, array<int, array<string, mixed>>>,
     *     positions: array<string, string>
     * }|null
     */
    private static function readFromCache(string $key, ?string $diskCacheDir): ?array
    {
        $now = time();
        if (isset(self::$memoryCache[$key]) && self::$memoryCache[$key]['expires_at'] >= $now) {
            return [
                'menus'     => self::$memoryCache[$key]['menus'],
                'positions' => self::$memoryCache[$key]['positions'],
            ];
        }
        $snapshot = StorefrontGlobalsDiskCache::read($key, $diskCacheDir, $now);
        if ($snapshot === null) {
            return null;
        }
        self::$memoryCache[$key] = $snapshot;

        return [
            'menus'     => $snapshot['menus'],
            'positions' => $snapshot['positions'],
        ];
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $menus
     * @param array<string, string>                           $positions
     */
    private static function writeToCache(
        string $key,
        array $menus,
        array $positions,
        ?string $diskCacheDir,
        int $ttlSeconds,
    ): void {
        $expiresAt = time() + $ttlSeconds;
        self::$memoryCache[$key] = [
            'expires_at' => $expiresAt,
            'menus'      => $menus,
            'positions'  => $positions,
        ];
        StorefrontGlobalsDiskCache::write($key, $expiresAt, $menus, $positions, $diskCacheDir);
    }
}
