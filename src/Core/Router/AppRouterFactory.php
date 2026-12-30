<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Router;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionConfigFileLocator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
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

    /** @var array<string, list<Route|Group|array<string, mixed>>> */
    private static array $cachedRoutesByTier = [];

    /** @var array<string, string> */
    private static array $routeSignatureByTier = [];

    /** @var array<string, UrlMatcherInterface> */
    private static array $cachedMatchers = [];

    private static ?string $loadingTierSlug = null;

    public static function resetMemoryState(): void
    {
        self::$cachedRoutesByTier = [];
        self::$routeSignatureByTier = [];
        self::$cachedMatchers = [];
        self::$loadingTierSlug = null;
    }

    /**
     * Returns the tier slug currently being compiled by `createMatcher()`, or `null` outside compilation.
     */
    public static function currentLoadingTier(): ?string
    {
        return self::$loadingTierSlug;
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
            $loaded = self::includeRoutesForTier($routesFile, $tierSlug);
            self::$cachedRoutesByTier[$tierSlug] = $loaded;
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

    /**
     * Evaluates `routes.php` with `currentLoadingTier()` bound to `$tierSlug` for deterministic tier route filtering.
     *
     * @return list<Route|Group|array<string, mixed>>
     */
    private static function includeRoutesForTier(string $routesFile, string $tierSlug): array
    {
        $previous = self::$loadingTierSlug;
        self::$loadingTierSlug = $tierSlug;
        try {
            $loaded = (static fn(string $file): mixed => include $file)($routesFile);

            return is_array($loaded) ? array_values($loaded) : [];
        } finally {
            self::$loadingTierSlug = $previous;
        }
    }

    private static function resolveDispatchCacheKey(string $routesDir, string $tierSlug): string
    {
        if (!isset(self::$routeSignatureByTier[$tierSlug])) {
            $coreRoot = dirname($routesDir, 2);
            $trackedFiles = [
                ...(glob($routesDir . '/routes*.php') ?: []),
                ...ExtensionConfigFileLocator::collectCoreConfigFiles($coreRoot, 'routes.php'),
                ...ExtensionConfigFileLocator::collectExtensionFiles(
                    TierRegistry::getRootDir(),
                    $tierSlug,
                    'routes.php'
                ),
            ];
            $parts = [];
            foreach ($trackedFiles as $file) {
                $mtime = is_file($file) ? filemtime($file) : false;
                $parts[] = str_replace('\\', '/', $file) . ':' . (is_int($mtime) ? $mtime : 0);
            }
            self::$routeSignatureByTier[$tierSlug] = substr(hash('sha256', implode("\n", $parts)), 0, 16);
        }

        return self::resolveRouteCacheFilename($tierSlug) . '.' . self::$routeSignatureByTier[$tierSlug];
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
