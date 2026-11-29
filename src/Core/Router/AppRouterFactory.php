<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Router;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\SimpleCache\CacheInterface as SimpleCacheInterface;
use Yiisoft\Router\FastRoute\UrlMatcher;
use Yiisoft\Router\Group;
use Yiisoft\Router\Route;
use Yiisoft\Router\RouteCollection;
use Yiisoft\Router\RouteCollector;
use Yiisoft\Router\UrlMatcherInterface;

/**
 * Constructs and caches tier-isolated Yii3 FastRoute URL matchers and route collections.
 */
final class AppRouterFactory implements ResettableCacheInterface
{
    private const int MAX_MATCHER_INSTANCES = 8;

    /** @var array<string, list<Route|Group>> */
    private static array $cachedRoutesByTier = [];

    private static ?int $routesMaxMtime = null;

    /** @var array<string, UrlMatcherInterface> */
    private static array $cachedMatchers = [];

    public static function resetMemoryState(): void
    {
        self::$cachedRoutesByTier = [];
        self::$routesMaxMtime = null;
        self::$cachedMatchers = [];
    }

    /**
     * Resolves the tier-namespaced FastRoute cache filename (`route-cache-{tier}.php`).
     */
    public static function resolveRouteCacheFilename(?string $tier = null): string
    {
        return 'route-cache-' . self::resolveTierSlug($tier) . '.php';
    }

    /**
     * Builds or reuses the tier-scoped Yii3 FastRoute UrlMatcher backed by optional PSR-16 dispatch cache.
     */
    public static function createMatcher(?SimpleCacheInterface $cache = null, ?string $tier = null): UrlMatcherInterface
    {
        $tierSlug = self::resolveTierSlug($tier);
        $instanceKey = ($cache !== null ? 'psr16:' . spl_object_id($cache) : 'memory') . ':' . $tierSlug;
        $existing = BoundedLruMap::get(self::$cachedMatchers, $instanceKey);
        if ($existing instanceof UrlMatcherInterface) {
            return $existing;
        }

        $routesDir = dirname(__DIR__, 3) . '/config/routes';
        $routesFile = $routesDir . '/routes.php';
        if (!isset(self::$cachedRoutesByTier[$tierSlug]) && is_file($routesFile)) {
            /** @var list<Route|Group> $loaded */
            $loaded = include $routesFile;
            self::$cachedRoutesByTier[$tierSlug] = is_array($loaded) ? $loaded : [];
            RuntimeMemoryRegistry::register(self::class);
        }

        $collector = new RouteCollector();
        self::populateRouteCollector($collector, self::$cachedRoutesByTier[$tierSlug] ?? []);

        $matcherConfig = $cache !== null
            ? [UrlMatcher::CONFIG_CACHE_KEY => self::resolveDispatchCacheKey($routesDir, $tierSlug)]
            : null;
        $matcher = new UrlMatcher(new RouteCollection($collector), $cache, $matcherConfig);
        BoundedLruMap::put(
            self::$cachedMatchers,
            $instanceKey,
            $matcher,
            self::MAX_MATCHER_INSTANCES,
            self::class
        );

        return $matcher;
    }

    private static function resolveTierSlug(?string $tier): string
    {
        if ($tier !== null && trim($tier) !== '') {
            $resolved = AppTier::tryFromProfile($tier);
            if ($resolved !== null) {
                return $resolved->value;
            }
        }

        return (new TierPrefixResolver())->resolveTier()->value;
    }

    private static function resolveDispatchCacheKey(string $routesDir, string $tierSlug): string
    {
        if (self::$routesMaxMtime === null) {
            $maxMtime = 0;
            foreach (glob($routesDir . '/routes*.php') ?: [] as $file) {
                $mtime = is_file($file) ? filemtime($file) : false;
                if (is_int($mtime) && $mtime > $maxMtime) {
                    $maxMtime = $mtime;
                }
            }
            self::$routesMaxMtime = $maxMtime;
        }

        return self::resolveRouteCacheFilename($tierSlug) . '.' . self::$routesMaxMtime;
    }

    /**
     * @param list<mixed> $routes
     */
    private static function populateRouteCollector(RouteCollector $collector, array $routes): void
    {
        foreach ($routes as $idx => $route) {
            if ($route instanceof Route || $route instanceof Group) {
                $collector->addRoute($route);
            } elseif (is_array($route) && isset($route['path']) && is_string($route['path'])) {
                $collector->addRoute(self::buildRouteFromDescriptor($route, (int) $idx));
            }
        }
    }

    /**
     * @param array<string, mixed> $route
     */
    private static function buildRouteFromDescriptor(array $route, int $idx): Route
    {
        $methods = isset($route['methods']) && is_array($route['methods'])
            ? array_values(array_map('strval', $route['methods']))
            : [strtoupper((string) ($route['method'] ?? 'GET'))];
        $name = is_string($route['name'] ?? null) ? $route['name'] : ('ext_route_' . $idx);
        $built = Route::methods($methods, (string) $route['path'])->name($name);
        $action = $route['action'] ?? $route['handler'] ?? null;
        if (is_array($action) || $action instanceof \Closure) {
            /** @var array{0: class-string, 1: string}|\Closure $action */
            $built = $built->action($action);
        }

        return $built;
    }
}
