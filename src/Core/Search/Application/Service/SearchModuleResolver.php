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
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Menu\Domain\Model\MenuItem;
use App\Modules\Menu\Domain\Repository\MenuRepositoryInterface;
use App\Modules\Menu\Infrastructure\Repository\SqlMenuRepository;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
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
     */
    public function __construct(
        ?ProfilePermissionRepositoryInterface $profileRepo = null,
        private ?AccessRepositoryInterface $accessRepo = null,
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        private ?MenuRepositoryInterface $menuRepo = null,
        ?string $appProfile = null,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PermissionGuard $guard = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->appProfile = $appProfile ?? (new TierPrefixResolver())->resolveTier()->profileName();
        $this->guard = $guard ?? (($accessRepo !== null || $profileRepo !== null)
            ? new PermissionGuard($accessRepo, $profileRepo)
            : null);
    }

    /**
     * Resolves accessible CRUD modules to search.
     *
     * @param SearchQuery $query Search query.
     * @param SearchSettings $settings User settings.
     * @param array<string, ModuleMetadata> $activeModules Active modules.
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
        $menuRoutes = $this->resolveAllowedMenuRoutes();

        foreach ($activeModules as $name => $module) {
            if (!$this->isModuleEligibleForSearch($module, $context, $menuRoutes)) {
                continue;
            }

            if (!empty($query->modules) && !in_array($name, $query->modules, true)) {
                continue;
            }

            if (empty($query->modules)
                && !empty($settings->enabledModules)
                && !in_array($name, $settings->enabledModules, true)) {
                continue;
            }

            $allowed[] = $module;
        }

        return $allowed;
    }

    public function resolveActiveHostId(): int
    {
        $effectiveProfile = ($this->instanceContextManager !== null && $this->instanceContextManager->isRemote())
            ? AppTier::from('crm')->profileName()
            : $this->appProfile;

        return AppTier::fromProfile($effectiveProfile)->tierId();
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
        $activeHostId = $this->resolveActiveHostId();

        if ($module->type !== 'crud' || !$module->isAvailableForHost($activeHostId)) {
            return false;
        }

        if (!empty($menuRoutes)) {
            $normalizedRoute = '/' . trim($module->routeUrl, '/');
            $moduleSlugRoute = '/' . trim($module->name, '/');
            $modulePathRoute = '/modules/' . trim($module->name, '/');
            if (!isset($menuRoutes[$normalizedRoute])
                && !isset($menuRoutes[$moduleSlugRoute])
                && !isset($menuRoutes[$modulePathRoute])) {
                return false;
            }
        }

        return $this->canUserAccessModule($module, $context);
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
            ? 'user'
            : $this->appProfile;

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
            || $this->accessRepo->getModuleLevel($module->name)->isPublic()
            || $module->hasOwnerScope();
    }

    /**
     * Resolves configured default search limit from p_core_settings_records table.
     *
     * @return int|null Configured limit or null.
     */
    public function resolveConfiguredLimit(): ?int
    {
        if ($this->pdo === null) {
            return null;
        }

        try {
            $table = $this->tablePrefix . 'core_settings_records';
            $sql = sprintf('SELECT `setting_value` FROM `%s` WHERE `setting_key` = :k LIMIT 1', $table);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':k' => 'global_search_limit']);
            $val = $stmt->fetchColumn();

            return ($val !== false && is_numeric($val) && (int) $val > 0) ? (int) $val : null;
        } catch (\PDOException $e) {
            error_log('Failed to resolve configured search limit: ' . $e->getMessage());
            return null;
        }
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
