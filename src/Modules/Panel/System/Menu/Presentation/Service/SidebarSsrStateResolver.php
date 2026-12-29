<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\System\Menu\Domain\Model\MenuItem;
use App\Shared\Http\ActiveHttpRequestContext;
use App\Shared\Http\SafeUriParser;
use App\Shared\Utils\JsonArrayHelper;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Deterministic SSR state resolver for `NavigationMenuBlock` (`#121`).
 *
 * Guarantees 1:1 parity between SSR sidebar HTML and client-side `sidebar-navigation.js` /
 * `sidebar-pinned-menu.js` across subdomain and folder routing modes so sidebar groups and
 * pinned shortcuts never collapse, jump, or reflow after `DOMContentLoaded`.
 */
final readonly class SidebarSsrStateResolver
{
    private const string PINNED_COOKIE_PREFIX = 'ammonly_pinned_';
    private const string DASHBOARD_PATH = '/dashboard';

    /** @param array<string, mixed> $context */
    public function resolveRequest(array $context, ?ServerRequestInterface $injected): ?ServerRequestInterface
    {
        $ctxRequest = $context['request'] ?? null;
        if ($ctxRequest instanceof ServerRequestInterface) {
            return $ctxRequest;
        }

        return $injected ?? ActiveHttpRequestContext::current();
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function resolveCookies(array $context, ?ServerRequestInterface $request): array
    {
        $merged = $_COOKIE;
        if (isset($context['cookies']) && is_array($context['cookies'])) {
            $merged = array_merge($merged, $context['cookies']);
        }
        if ($request !== null) {
            $merged = array_merge($merged, $request->getCookieParams());
        }

        return $merged;
    }

    /** @param array<string, mixed> $context */
    public function resolveNavSource(array $context, ?ServerRequestInterface $request): string
    {
        if (isset($context['nav_source']) && is_string($context['nav_source'])) {
            return $context['nav_source'] === 'pinned' ? 'pinned' : 'menu';
        }
        $cookies = $this->resolveCookies($context, $request);

        return ($cookies['ammonly_nav_source'] ?? null) === 'pinned' ? 'pinned' : 'menu';
    }

    /** @param array<string, mixed> $context */
    public function resolveCurrentPath(array $context, ?ServerRequestInterface $request): string
    {
        if (isset($context['currentPath']) && is_string($context['currentPath']) && $context['currentPath'] !== '') {
            return $this->normalizeWorkspaceRootPath($context['currentPath'], $context);
        }
        $tier = $this->resolveContextTier($context);
        $ctxPath = isset($context['current_path']) && is_string($context['current_path'])
            ? $context['current_path']
            : '';
        $isStaleShopDefault = $ctxPath === '/cms' && $tier !== null && !$tier->hasCapability('cms');
        if ($ctxPath !== '' && !$isStaleShopDefault) {
            return $this->normalizeWorkspaceRootPath($ctxPath, $context);
        }
        $fallbackUri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        $rawUri = $request !== null ? $request->getUri()->getPath() : $fallbackUri;
        $path = SafeUriParser::extractPath($rawUri, '/');

        return $this->normalizeWorkspaceRootPath($path, $context);
    }

    /**
     * Computes the exact `best_matched_url` matching `sidebar-navigation.js` (`isRouteMatch` +
     * `matchesNormalizedTierRoute`).
     *
     * @param array<int, MenuItem> $menuTree
     */
    public function resolveBestMatchedUrl(array $menuTree, string $currentPath, string $basePath = ''): string
    {
        $candidates = $this->flattenRouteUrls($menuTree);
        $bestUrl = '';
        $bestScore = 0;

        foreach ($candidates as $routeUrl) {
            $href = $this->buildTargetHref($routeUrl, $basePath);
            $score = $this->scoreCandidate($routeUrl, $href, $currentPath);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestUrl = $routeUrl;
            }
        }

        return $bestUrl;
    }

    /**
     * Resolves SSR pinned shortcut items from tier-scoped cookie (`ammonly_pinned_{tier}_{scope}`),
     * falling back to the default Dashboard shortcut when no preference cookie has been saved yet.
     *
     * @param array<string, mixed> $cookies
     * @return list<array{url: string, title: string, icon: string}>
     */
    public function resolvePinnedItems(
        array $cookies,
        string $tierSlug,
        string $currentScope,
        string $basePath,
    ): array {
        $safeTier = preg_replace('/[^a-z0-9_-]/i', '', strtolower($tierSlug)) ?: 'panel';
        $safeScope = preg_replace('/[^a-z0-9_-]/i', '', strtolower($currentScope)) ?: 'panel';
        $cookieKey = self::PINNED_COOKIE_PREFIX . $safeTier . '_' . $safeScope;
        $rawCookie = $cookies[$cookieKey] ?? null;
        if (is_string($rawCookie)) {
            $candidate = str_starts_with(trim($rawCookie), '[') ? trim($rawCookie) : trim(rawurldecode($rawCookie));
            if (str_starts_with($candidate, '[')) {
                return $this->sanitizePinnedEntries(JsonArrayHelper::decode($candidate), $basePath);
            }
        }

        $defaultUrl = ($basePath !== '' ? rtrim($basePath, '/') : '') . self::DASHBOARD_PATH;

        return [['url' => $defaultUrl, 'title' => 'Dashboard', 'icon' => 'bi bi-speedometer2']];
    }

    /** @param array<string, mixed> $context */
    private function resolveContextTier(array $context): ?AppTier
    {
        return (isset($context['active_tier']) && is_string($context['active_tier'])
            ? AppTier::tryFromProfile($context['active_tier'])
            : null)
            ?? (isset($context['app_profile']) && is_string($context['app_profile'])
                ? AppTier::tryFromProfile($context['app_profile'])
                : null)
            ?? (defined('AMMONLY_APP_PROFILE')
                ? AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'))
                : null);
    }

    /** @param array<string, mixed> $context */
    private function normalizeWorkspaceRootPath(string $path, array $context): string
    {
        if ($path !== '/') {
            return $path;
        }
        $tier = $this->resolveContextTier($context);

        return ($tier !== null && !$tier->hasCapability('cms')) ? self::DASHBOARD_PATH : '/';
    }

    /**
     * @param array<int, MenuItem> $items
     * @return list<string>
     */
    private function flattenRouteUrls(array $items): array
    {
        $urls = [];
        foreach ($items as $item) {
            $url = $item->getRouteUrl();
            if ($url !== null && $url !== '' && $url !== '#') {
                $urls[] = $url;
            }
            foreach ($this->flattenRouteUrls($item->getChildren()) as $childUrl) {
                $urls[] = $childUrl;
            }
        }

        return $urls;
    }

    private function buildTargetHref(string $routeUrl, string $basePath): string
    {
        if (str_starts_with($routeUrl, 'http') || $basePath === '') {
            return $routeUrl;
        }
        $cleanBase = rtrim($basePath, '/');
        if ($cleanBase === '' || $routeUrl === $cleanBase || str_starts_with($routeUrl, $cleanBase . '/')) {
            return $routeUrl;
        }

        return $cleanBase . (str_starts_with($routeUrl, '/') ? $routeUrl : '/' . $routeUrl);
    }

    private function scoreCandidate(string $routeUrl, string $href, string $currentPath): int
    {
        $baseLen = strlen($routeUrl);
        if ($href === $currentPath || $routeUrl === $currentPath) {
            return $baseLen + 2000;
        }
        if ($href !== '/' && $href !== self::DASHBOARD_PATH && str_starts_with($currentPath, $href . '/')) {
            return $baseLen + 1000;
        }
        [$normHref, $hrefTier] = $this->stripTierPrefix($href);
        [$normCurr, $currTier] = $this->stripTierPrefix($currentPath);
        $tierMismatch = $currTier !== '' && $hrefTier !== '' && $currTier !== $hrefTier;
        $score = 0;
        if (!$tierMismatch && $normHref === $normCurr) {
            $score = $baseLen + 1500;
        } elseif (
            !$tierMismatch && $normHref !== '/' && $normHref !== self::DASHBOARD_PATH
            && str_starts_with($normCurr, $normHref . '/')
        ) {
            $score = $baseLen + 500;
        }

        return $score;
    }

    /** @return array{0: string, 1: string} */
    private function stripTierPrefix(string $path): array
    {
        foreach (AppTier::cases() as $tier) {
            $slug = $tier->value;
            if ($path === '/' . $slug) {
                return ['/', $slug];
            }
            if (str_starts_with($path, '/' . $slug . '/')) {
                return [substr($path, strlen($slug) + 1), $slug];
            }
        }

        return [$path, ''];
    }

    /**
     * @param array<int|string, mixed> $entries
     * @return list<array{url: string, title: string, icon: string}>
     */
    private function sanitizePinnedEntries(array $entries, string $basePath): array
    {
        $clean = [];
        foreach (array_slice($entries, 0, 12) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $rawUrl = (string) ($entry['u'] ?? $entry['url'] ?? '');
            $safeUrl = $this->sanitizePinnedUrl($rawUrl);
            if ($safeUrl === '#') {
                continue;
            }
            $title = trim(strip_tags((string) ($entry['t'] ?? $entry['title'] ?? '')));
            if ($title === '') {
                continue;
            }
            $rawIcon = trim((string) ($entry['i'] ?? $entry['icon'] ?? ''));
            $safeIcon = preg_match('/^[a-z0-9 -]{1,64}$/i', $rawIcon) === 1 ? $rawIcon : 'bi bi-circle';
            $clean[] = [
                'url'   => $this->buildTargetHref($safeUrl, $basePath),
                'title' => mb_substr($title, 0, 80, 'UTF-8'),
                'icon'  => $safeIcon,
            ];
        }

        return $clean;
    }

    private function sanitizePinnedUrl(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);
        $lower = strtolower($trimmed);
        if (
            $trimmed === ''
            || !str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '//')
            || str_starts_with($trimmed, '/\\')
            || str_starts_with($lower, 'javascript:')
            || str_starts_with($lower, 'vbscript:')
            || str_starts_with($lower, 'data:')
        ) {
            return '#';
        }

        return SafeUriParser::extractPath($trimmed, '#');
    }
}
