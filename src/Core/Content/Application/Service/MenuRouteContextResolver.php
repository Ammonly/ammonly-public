<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Bootstrap\Dispatcher\ActiveTierRequestResolver;
use App\Core\Content\Domain\Model\CmsMenuRouteNode;
use App\Core\Content\Infrastructure\Repository\SqlMenuRouteContextRepository;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Security\Tier\Policy\VisibilityAccessEvaluator;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/** Universal 1..N Tier Menu Route Context & Lineage Resolver (`ADR-0040`). */
final class MenuRouteContextResolver implements ResettableCacheInterface
{
    public const string REQUEST_ATTRIBUTE = 'resolved_menu_route';
    private const string DEFAULT_HOME_PATH = '/dashboard';
    private const string APCU_EPOCH_KEY = 'ammonly_menu_route_ctx_epoch';
    private const int MAX_CACHE_ENTRIES = 128;

    /** @var array<string, list<array<string, mixed>>> */
    private static array $rowsCache = [];
    private readonly VisibilityAccessEvaluator $visibilityEvaluator;

    public function __construct(
        private readonly ?PDO $pdo,
        private readonly AppTier $tier,
        ?VisibilityAccessEvaluator $visibilityEvaluator = null,
    ) {
        $this->visibilityEvaluator = $visibilityEvaluator ?? new VisibilityAccessEvaluator();
    }

    public static function resetMemoryState(): void
    {
        self::$rowsCache = [];
        if (self::isApcuAvailable() && function_exists('apcu_store')) {
            $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
            $current = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
            apcu_store(self::APCU_EPOCH_KEY, $current + 1, 86400);
        }
    }

    private static function isApcuAvailable(): bool
    {
        return PHP_SAPI !== 'cli' && function_exists('apcu_enabled') && apcu_enabled();
    }

    /** @return array{0: string, 1: ServerRequestInterface} */
    public static function prepareWebDispatch(
        string $path, ServerRequestInterface $request, ?PDO $pdo, ?string $appProfile = null,
    ): array {
        $isBypass = str_starts_with($path, '/api/') || str_starts_with($path, '/htmx/')
            || str_starts_with($path, '/assets/') || str_starts_with($path, '/docs');
        $tier = $isBypass ? null : ActiveTierRequestResolver::resolve($request, $appProfile);
        if ($tier === null || $tier->hasCapability('cms')) {
            return [$path, $request];
        }
        $resolver = new self($pdo, $tier);
        $permCtx = self::extractRequestPermissionContext($request);
        $existing = $request->getAttribute(self::REQUEST_ATTRIBUTE);
        $node = $existing instanceof CmsMenuRouteNode ? $existing : $resolver->resolveForPath($path, $permCtx);
        $nextReq = ($node !== null && !$existing instanceof CmsMenuRouteNode)
            ? $request->withAttribute(self::REQUEST_ATTRIBUTE, $node) : $request;

        if ($path === '/' || $path === '') {
            $resolvedHome = $node !== null ? $resolver->resolveInternalDispatchPath($node) : null;

            return [$resolvedHome ?? self::DEFAULT_HOME_PATH, $nextReq];
        }
        $mapped = ($node !== null && $resolver->isCustomModuleMenuAlias($node, $path))
            ? $resolver->resolveInternalDispatchPath($node) : null;

        return [$mapped ?? $path, $nextReq];
    }

    private static function extractRequestPermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }
        $user = SecurityAndTemplateConfigurator::getActiveSession()?->get('user');

        return (is_array($user) && !empty($user['id'])) ? PermissionContext::fromSession($user, '127.0.0.1') : null;
    }

    private function isCustomModuleMenuAlias(CmsMenuRouteNode $node, string $requestPath): bool
    {
        $tt = strtolower($node->targetType());
        if (!in_array($tt, ['module_workspace', 'module_view', 'module_record', 'module_create'], true)) {
            return false;
        }
        $normReq = $this->normalizeTierRelativePath($requestPath);
        $normMenu = $node->routeUrl() !== null ? $this->normalizeTierRelativePath($node->routeUrl()) : '';
        if ($normMenu === '' || $normReq !== $normMenu) {
            return false;
        }

        return $node->moduleName() === 'dashboard' || in_array($tt, ['module_record', 'module_create'], true);
    }

    public function resolveHomeNode(?PermissionContext $context = null, string $locale = '*'): ?CmsMenuRouteNode
    {
        $rows = $this->loadTierMenuRows();
        $parentMap = $this->buildParentMap($rows);
        foreach ($rows as $row) {
            if (!empty($row['is_home']) && $this->matchesLocale($row, $locale) && $this->isRowVisible($row, $context)) {
                return $this->hydrateWithLineage($row, $parentMap, false);
            }
        }

        return null;
    }

    public function resolveHomeDispatchPath(
        ?PermissionContext $context = null, string $locale = '*', string $fallbackPath = self::DEFAULT_HOME_PATH,
    ): string {
        $home = $this->resolveHomeNode($context, $locale);

        return ($home !== null ? $this->resolveInternalDispatchPath($home) : null) ?? $fallbackPath;
    }

    public function resolveForPath(
        string $requestPath, ?PermissionContext $context = null, ?string $moduleNameHint = null, string $locale = '*',
    ): ?CmsMenuRouteNode {
        $cleanPath = $this->normalizeTierRelativePath($requestPath);
        if ($cleanPath === '/') {
            return $this->resolveHomeNode($context, $locale);
        }
        $rows = $this->loadTierMenuRows();
        $parentMap = $this->buildParentMap($rows);

        return $this->hasExactRouteDefinition($rows, $cleanPath, $locale)
            ? $this->findExactRouteMatch($rows, $cleanPath, $context, $locale, $parentMap)
            : $this->findInheritedModuleMatch($rows, $cleanPath, $moduleNameHint, $context, $locale, $parentMap);
    }

    public function resolveInternalDispatchPath(CmsMenuRouteNode $node): ?string
    {
        $targetType = strtolower($node->targetType());
        $mod = $node->moduleName();
        $modSlug = ($mod !== null && $mod !== '') ? ('/' . str_replace('_', '-', $mod)) : null;
        $routeUrl = $node->routeUrl();
        $cleanUrl = ($routeUrl !== null && $routeUrl !== '' && $routeUrl !== '#')
            ? $this->normalizeTierRelativePath($routeUrl) : null;

        if (in_array($targetType, ['module_workspace', 'module_view'], true)) {
            return $mod === 'dashboard' ? self::DEFAULT_HOME_PATH : ($cleanUrl ?? $modSlug);
        }
        if ($targetType === 'module_record' && $modSlug !== null && ($node->targetEntityId() ?? 0) > 0) {
            $base = $cleanUrl !== null ? rtrim($cleanUrl, '/') : $modSlug;

            return preg_match('#/\d+$#', $base) === 1 ? $base : ($base . '/' . $node->targetEntityId());
        }

        return ($targetType === 'module_create' && $modSlug !== null) ? ($modSlug . '/create') : $cleanUrl;
    }

    /** @return array<string, mixed> */
    public static function buildTemplateContext(
        ?CmsMenuRouteNode $node, ?PermissionContext $permissionContext = null,
    ): array {
        $ctx = [
            self::REQUEST_ATTRIBUTE => $node,
            'menu_item_id'          => $node?->menuItemId() ?? 0,
            'menu_lineage_ids'      => $node !== null ? $node->effectiveLineageIds() : [],
        ];
        if ($node !== null) {
            if ($node->pageHeading !== null && $node->pageHeading !== '') {
                $ctx['page_heading'] = $node->pageHeading;
            }
            $ctx['show_page_heading'] = $node->showPageHeading;
            $ctx['page_heading_tag'] = $node->pageHeadingTag;
            if ($node->sidebarPosition() !== 'default') {
                $ctx['sidebar_position'] = $node->sidebarPosition();
            }
        }
        if ($permissionContext !== null) {
            $ctx['is_authenticated'] = $permissionContext->isAuthenticated();
            $ctx['user_id'] = $permissionContext->actorUserId;
            $ctx['profile_id'] = $permissionContext->actorProfileId;
            $ctx['access_id'] = $permissionContext->actorAccessId;
        }

        return $ctx;
    }

    /** @param list<array<string, mixed>> $rows */
    private function hasExactRouteDefinition(array $rows, string $cleanPath, string $locale): bool
    {
        return array_any($rows, fn(array $r): bool => $this->matchesExactRowRoute($r, $cleanPath, $locale));
    }

    /** @param array<string, mixed> $row */
    private function matchesExactRowRoute(array $row, string $cleanPath, string $locale): bool
    {
        $rawUrl = isset($row['route_url']) && is_string($row['route_url']) ? trim($row['route_url']) : '';

        return $rawUrl !== '' && $this->matchesLocale($row, $locale)
            && $this->normalizeTierRelativePath($rawUrl) === $cleanPath;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, int>            $parentMap
     */
    private function findExactRouteMatch(
        array $rows, string $cleanPath, ?PermissionContext $context, string $locale, array $parentMap,
    ): ?CmsMenuRouteNode {
        foreach ($rows as $row) {
            if ($this->matchesExactRowRoute($row, $cleanPath, $locale) && $this->isRowVisible($row, $context)) {
                return $this->hydrateWithLineage($row, $parentMap, false);
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, int>            $parentMap
     */
    private function findInheritedModuleMatch(
        array $rows, string $cleanPath, ?string $moduleNameHint,
        ?PermissionContext $context, string $locale, array $parentMap,
    ): ?CmsMenuRouteNode {
        $visibleRows = array_filter(
            $rows, fn(array $r): bool => $this->matchesLocale($r, $locale) && $this->isRowVisible($r, $context)
        );
        $hint = $moduleNameHint !== null ? trim($moduleNameHint) : '';
        if ($hint !== '') {
            foreach ($visibleRows as $row) {
                if (trim((string) ($row['module_name'] ?? '')) === $hint) {
                    return $this->hydrateWithLineage($row, $parentMap, true);
                }
            }
        }
        $bestRow = null;
        $bestLen = -1;
        foreach ($visibleRows as $row) {
            $normUrl = $this->extractNormalizedPrefixUrl($row);
            if ($normUrl !== '' && str_starts_with($cleanPath, $normUrl . '/') && strlen($normUrl) > $bestLen) {
                $bestRow = $row;
                $bestLen = strlen($normUrl);
            }
        }

        return $bestRow !== null ? $this->hydrateWithLineage($bestRow, $parentMap, true) : null;
    }

    /** @param array<string, mixed> $row */
    private function extractNormalizedPrefixUrl(array $row): string
    {
        $rawUrl = isset($row['route_url']) && is_string($row['route_url']) ? trim($row['route_url']) : '';

        return $rawUrl !== '' ? rtrim($this->normalizeTierRelativePath($rawUrl), '/') : '';
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, int>      $parentMap
     */
    private function hydrateWithLineage(array $row, array $parentMap, bool $isChildSubRoute): CmsMenuRouteNode
    {
        $node = CmsMenuRouteNode::fromRow($row);
        $lineage = [];
        $cursor = $node->menuItemId();
        while ($cursor > 0 && count($lineage) < 16 && !in_array($cursor, $lineage, true)) {
            $lineage[] = $cursor;
            $cursor = $parentMap[$cursor] ?? 0;
        }

        return $node->withLineageIds($lineage, $isChildSubRoute);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, int>
     */
    private function buildParentMap(array $rows): array
    {
        $map = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $pid = (int) ($row['parent_id'] ?? 0);
            if ($id > 0 && $pid > 0 && $pid !== $id) {
                $map[$id] = $pid;
            }
        }

        return $map;
    }

    /** @param array<string, mixed> $row */
    private function matchesLocale(array $row, string $locale): bool
    {
        $rowLang = strtolower(trim((string) ($row['language_code'] ?? '*')));
        $reqLang = strtolower(trim($locale));

        return $reqLang === '' || $reqLang === '*' || $rowLang === '' || $rowLang === '*' || $rowLang === $reqLang;
    }

    /** @param array<string, mixed> $row */
    private function isRowVisible(array $row, ?PermissionContext $context): bool
    {
        $rawAccess = $row['view_access'] ?? 'guest';
        $hasExplicitProfileScope = !empty($row['allowed_profile_ids']) || !empty($row['allowed_access_ids']);
        if ($context === null && !$hasExplicitProfileScope && $rawAccess === 'authenticated') {
            return true;
        }

        return $this->visibilityEvaluator->canViewEntity($row, [], $context);
    }

    private function normalizeTierRelativePath(string $rawPath): string
    {
        $clean = '/' . ltrim((string) explode('?', trim($rawPath), 2)[0], '/');
        $tierPrefix = '/' . $this->tier->folderName();
        if ($clean === $tierPrefix) {
            return '/';
        }
        if (str_starts_with($clean, $tierPrefix . '/')) {
            return substr($clean, strlen($tierPrefix));
        }

        return $clean !== '/' ? rtrim($clean, '/') : '/';
    }

    /** @return list<array<string, mixed>> */
    private function loadTierMenuRows(): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->tier->prefix() . ':' . $this->tier->tierId();
        $apcuKey = $this->resolveApcuCacheKey();
        $cached = BoundedLruMap::get(self::$rowsCache, $cacheKey) ?? $this->readApcuMenuRows($apcuKey, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $rows = (new SqlMenuRouteContextRepository($this->pdo, $this->tier))->fetchActiveTierMenuRows();
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $rows, 300);
        }
        BoundedLruMap::put(self::$rowsCache, $cacheKey, $rows, self::MAX_CACHE_ENTRIES, self::class);

        return $rows;
    }

    /** @return list<array<string, mixed>>|null */
    private function readApcuMenuRows(?string $apcuKey, string $cacheKey): ?array
    {
        $hit = false;
        $apcuRows = ($apcuKey !== null && function_exists('apcu_fetch')) ? apcu_fetch($apcuKey, $hit) : null;
        if (!$hit || !is_array($apcuRows)) {
            return null;
        }
        /** @var list<array<string, mixed>> $validRows */
        $validRows = array_values($apcuRows);
        BoundedLruMap::put(self::$rowsCache, $cacheKey, $validRows, self::MAX_CACHE_ENTRIES, self::class);

        return $validRows;
    }

    private function resolveApcuCacheKey(): ?string
    {
        if (!self::isApcuAvailable()) {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return sprintf('ammonly_menu_route_ctx_v1:%d:%s:%d', $epoch, $this->tier->prefix(), $this->tier->tierId());
    }
}
