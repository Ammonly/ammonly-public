<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Search\Domain\Model\SearchQuery;
use App\Core\Search\Domain\Model\SearchSettings;
use App\Core\Search\Domain\Repository\SearchIndexRepositoryInterface;
use App\Core\Search\Infrastructure\Repository\SqlSearchIndexRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\System\Menu\Domain\Model\MenuItem;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuRepositoryInterface;
use App\Modules\Panel\System\Menu\Infrastructure\Repository\SqlMenuRepository;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use PDO;

/**
 * Resolves searchable modules, labels, routes, and permissions for Global Search.
 *
 * @package App\Core\Search\Application\Service
 */
final readonly class SearchModuleResolver
{
    private string $tablePrefix;
    private string $appProfile;
    private ?PermissionGuard $guard;
    private ?SearchIndexRepositoryInterface $searchIndexRepo;

    /**
     * SearchModuleResolver constructor.
     *
     * @param ProfilePermissionRepositoryInterface|null $profileRepo Profile permission repository.
     * @param AccessRepositoryInterface|null $accessRepo Module access repository.
     * @param PDO|null $pdo Database PDO connection.
     * @param string|null $tablePrefix Database table prefix.
     * @param MenuRepositoryInterface|null $menuRepo Menu repository.
     * @param string|null $appProfile Application profile.
     * @param InstanceContextManagerInterface|null $instanceContextManager Context manager.
     * @param PermissionGuard|null $guard Permission guard for authorization.
     * @param SearchIndexRepositoryInterface|null $searchIndexRepo Optional search index/settings repository.
     */
    public function __construct(
        ?ProfilePermissionRepositoryInterface $profileRepo = null,
        private ?AccessRepositoryInterface $accessRepo = null,
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        private ?MenuRepositoryInterface $menuRepo = null,
        ?string $appProfile = null,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PermissionGuard $guard = null,
        ?SearchIndexRepositoryInterface $searchIndexRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->appProfile = $appProfile ?? (new TierPrefixResolver())->resolveTier()->profileName();
        $this->guard = $guard ?? (($accessRepo !== null || $profileRepo !== null)
            ? new PermissionGuard($accessRepo, $profileRepo)
            : null);
        $this->searchIndexRepo = $searchIndexRepo ?? ($pdo !== null ? new SqlSearchIndexRepository($pdo) : null);
    }

    /**
     * Deduplicates active modules map (which may index each module by both `name` and `system_key`) by module ID.
     *
     * @param array<int|string, ModuleMetadata> $activeModules
     * @return list<ModuleMetadata>
     */
    public function deduplicateModules(array $activeModules): array
    {
        $seen = [];
        $unique = [];
        foreach ($activeModules as $module) {
            $dedupeKey = $module->id > 0 ? 'id:' . $module->id : 'name:' . $module->name;
            if (!isset($seen[$dedupeKey])) {
                $seen[$dedupeKey] = true;
                $unique[] = $module;
            }
        }

        return $unique;
    }

    /**
     * Resolves accessible CRUD modules to search.
     *
     * @param SearchQuery $query Search query.
     * @param SearchSettings $settings User settings.
     * @param array<int|string, ModuleMetadata> $activeModules Active modules.
     * @param PermissionContext $context Actor context.
     * @return list<ModuleMetadata> Filtered modules list.
     */
    public function resolveTargetModules(
        SearchQuery $query,
        SearchSettings $settings,
        array $activeModules,
        PermissionContext $context
    ): array {
        $allowed = [];
        $seen = [];
        $menuRoutes = $this->resolveAllowedMenuRoutes();

        foreach ($activeModules as $key => $module) {
            $dedupeKey = $module->id > 0 ? 'id:' . $module->id : 'name:' . $module->name;
            if (isset($seen[$dedupeKey]) || !$this->isModuleEligibleForSearch($module, $context, $menuRoutes)) {
                continue;
            }
            if (!$this->matchesModuleSelection($module, (string) $key, $query, $settings)) {
                continue;
            }
            $seen[$dedupeKey] = true;
            $allowed[] = $module;
        }

        return $allowed;
    }

    private function matchesModuleSelection(
        ModuleMetadata $module,
        string $mapKey,
        SearchQuery $query,
        SearchSettings $settings
    ): bool {
        if ($query->modules !== []) {
            return in_array($module->name, $query->modules, true) || in_array($mapKey, $query->modules, true);
        }

        return $settings->enabledModules === []
            || in_array($module->name, $settings->enabledModules, true)
            || in_array($mapKey, $settings->enabledModules, true);
    }

    public function resolveActiveHostId(?PermissionContext $context = null): int
    {
        if ($this->instanceContextManager !== null && $this->instanceContextManager->isRemote()) {
            return AppTier::workspace()->tierId();
        }
        $explicitTier = AppTier::tryFromProfile($this->appProfile);
        if ($explicitTier !== null) {
            return $explicitTier->tierId();
        }

        return ($context !== null && $context->actorTierId > 0)
            ? AppTier::requireFromTierId($context->actorTierId)->tierId()
            : AppTier::requireFromProfile($this->appProfile)->tierId();
    }

    /**
     * Validates whether a module qualifies for global search filtering.
     *
     * @param ModuleMetadata $module Target module metadata.
     * @param PermissionContext $context Current actor permission context.
     * @param array<string, string> $menuRoutes Pre-resolved menu routes map.
     * @return bool True if eligible for global search.
     */
    public function isModuleEligibleForSearch(
        ModuleMetadata $module,
        PermissionContext $context,
        array $menuRoutes = []
    ): bool {
        $activeHostId = $this->resolveActiveHostId($context);

        if ($module->type !== 'crud' || !$this->isModuleOwnedByActiveTier($module, $activeHostId)) {
            return false;
        }

        if ($menuRoutes !== [] && !$this->isModuleInMenuRoutes($module, $menuRoutes)) {
            return false;
        }

        return $this->canUserAccessModule($module, $context);
    }

    private function isModuleOwnedByActiveTier(ModuleMetadata $module, int $activeHostId): bool
    {
        if (!$module->isAvailableForHost($activeHostId)) {
            return false;
        }
        if ($module->isPanelManaged()) {
            return true;
        }
        $tablePrefix = TierRegistry::extractTablePrefix($module->tableName);
        $hasForeignTierHint = $tablePrefix !== null
            || ($module->allowedHosts === [] && $module->tier !== '' && $module->tier !== 'panel');

        return !$hasForeignTierHint || $module->getTier()->tierId() === $activeHostId;
    }

    /**
     * @param array<string, string> $menuRoutes
     */
    private function isModuleInMenuRoutes(ModuleMetadata $module, array $menuRoutes): bool
    {
        $normalizedRoute = '/' . trim($module->routeUrl, '/');
        $moduleSlugRoute = '/' . trim($module->name, '/');
        $modulePathRoute = '/modules/' . trim($module->name, '/');

        return isset($menuRoutes[$normalizedRoute])
            || isset($menuRoutes[$moduleSlugRoute])
            || isset($menuRoutes[$modulePathRoute]);
    }

    /**
     * Resolves accessible module route URLs from active menu for the effective application profile.
     *
     * @return array<string, string> Map of normalized routes to labels.
     */
    public function resolveAllowedMenuRoutes(): array
    {
        $repo = $this->menuRepo;
        if ($repo === null && $this->pdo !== null) {
            $repo = new SqlMenuRepository($this->pdo, $this->tablePrefix, $this->appProfile);
        }

        if ($repo === null) {
            return [];
        }

        $effectiveProfile = ($this->instanceContextManager !== null && $this->instanceContextManager->isRemote())
            ? AppTier::workspace()->profileName()
            : (AppTier::tryFromProfile($this->appProfile)?->profileName() ?? $this->appProfile);

        $menuTree = $repo->getActiveMenuTree($effectiveProfile);
        $routes = [];
        $this->extractMenuRoutesRecursively($menuTree, $routes);

        return $routes;
    }

    /**
     * Resolves human-readable Polish label for a searchable module.
     *
     * @param ModuleMetadata $module Module metadata entity.
     * @param array<string, string> $menuRoutes Menu routes map with labels.
     * @return string Localized module label.
     */
    public function resolveModuleLabel(ModuleMetadata $module, array $menuRoutes = []): string
    {
        $fromMenu = $this->resolveLabelFromMenuRoutes($module, $menuRoutes);
        if ($fromMenu !== null) {
            return $fromMenu;
        }

        return $this->resolveLabelFromFallbacks($module);
    }

    /**
     * Attempts to resolve module label from matching active menu routes.
     *
     * @param ModuleMetadata $module
     * @param array<string, string> $menuRoutes
     * @return string|null
     */
    private function resolveLabelFromMenuRoutes(ModuleMetadata $module, array $menuRoutes): ?string
    {
        $normalizedRoute = '/' . trim($module->routeUrl, '/');
        $moduleSlugRoute = '/' . trim($module->name, '/');
        $modulePathRoute = '/modules/' . trim($module->name, '/');

        foreach ([$normalizedRoute, $moduleSlugRoute, $modulePathRoute] as $routeCandidate) {
            if (isset($menuRoutes[$routeCandidate]) && $menuRoutes[$routeCandidate] !== '') {
                $menuLabel = $menuRoutes[$routeCandidate];
                $cleanMenuLabel = strtolower(str_replace([' ', '-'], '_', $menuLabel));

                $fallback = SearchModuleLabelDictionary::find($cleanMenuLabel);

                return $fallback ?? $menuLabel;
            }
        }

        return null;
    }

    /**
     * Resolves fallback label from standard module synonyms dictionary.
     *
     * @param ModuleMetadata $module
     * @return string
     */
    private function resolveLabelFromFallbacks(ModuleMetadata $module): string
    {
        $cleanName = strtolower(str_replace([' ', '-'], '_', $module->name));
        $cleanLabel = strtolower(str_replace([' ', '-'], '_', $module->label));
        $stripped = (string) preg_replace('/^(system_|user_|mod_)/', '', $cleanName);

        foreach ([$cleanName, $cleanLabel, $stripped] as $candidate) {
            $fallback = $candidate !== '' ? SearchModuleLabelDictionary::find($candidate) : null;
            if ($fallback !== null) {
                return $fallback;
            }
        }

        return $module->label ?: $module->name;
    }

    /**
     * Checks whether the actor has read permission on the module.
     *
     * @param ModuleMetadata $module Target module.
     * @param PermissionContext $context Security context.
     * @return bool True if permitted.
     */
    public function canUserAccessModule(ModuleMetadata $module, PermissionContext $context): bool
    {
        if ($this->guard === null || !$context->isAuthenticated()) {
            return false;
        }
        if (!$this->guard->canView($context, 'module', $module->name)) {
            return false;
        }

        return $this->accessRepo === null
            || ($context->actorAccessId !== null
                ? $this->accessRepo->getModuleLevel($module->name, $context->actorAccessId)
                : $this->accessRepo->getModuleLevel($module->name))->isPublic()
            || $module->hasOwnerScope();
    }

    /**
     * Resolves configured default search limit from `{prefix}core_settings_records`.
     *
     * @return int|null Configured limit or null.
     */
    public function resolveConfiguredLimit(): ?int
    {
        if ($this->searchIndexRepo === null) {
            return null;
        }

        return $this->searchIndexRepo->findConfiguredSearchLimit($this->tablePrefix);
    }

    /**
     * Recursively extracts route URLs from menu hierarchy.
     *
     * @param array<int, MenuItem> $items Menu items.
     * @param array<string, string> $routes Accumulated routes map with labels.
     * @param-out array<string, string> $routes
     */
    private function extractMenuRoutesRecursively(array $items, array &$routes): void
    {
        foreach ($items as $item) {
            $url = $item->getRouteUrl();
            if ($url !== null && $url !== '') {
                $path = \App\Shared\Http\SafeUriParser::extractPath($url, $url);
                $routes['/' . trim($path, '/')] = (string) $item->getLabel();
            }
            $children = $item->getChildren();
            if (!empty($children)) {
                $this->extractMenuRoutesRecursively($children, $routes);
            }
        }
    }
}
