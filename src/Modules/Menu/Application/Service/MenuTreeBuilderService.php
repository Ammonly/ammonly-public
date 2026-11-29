<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Menu\Domain\Model\MenuItem;
use App\Modules\Menu\Domain\Repository\MenuRepositoryInterface;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Compiles and filters active navigation menu trees strictly from `*_core_menu_records`,
 * `*_core_module_records`, and centralized CBAC `PermissionGuard`.
 */
final readonly class MenuTreeBuilderService implements MenuTreeBuilderInterface
{
    /**
     * @param array<string, mixed> $resolvedUser
     */
    public function __construct(
        private MenuRepositoryInterface $menuRepository,
        private ?MetadataRepositoryInterface $metadataRepo = null,
        private ?ProfilePermissionRepositoryInterface $profileRepo = null,
        private ?AdminMenuTreePartitionerInterface $partitioner = null,
        private ?SessionInterface $session = null,
        private ?PermissionGuard $permissionGuard = null,
        private array $resolvedUser = [],
    ) {
    }

    /** {@inheritdoc} */
    public function buildMenuTree(string $effectiveProfile): array
    {
        $rawTree = $this->menuRepository->getActiveMenuTree($effectiveProfile);
        $tier = AppTier::fromProfile($effectiveProfile);
        $activeHostId = $tier->tierId();
        $filteredTree = $this->filterMenuTree($rawTree, $activeHostId, $tier);

        if ($tier->isPanel() && $this->partitioner !== null) {
            $filteredTree = $this->partitioner->partition($filteredTree);
        }

        return array_map(static fn(MenuItem $item): array => $item->toArray(), $filteredTree);
    }

    /**
     * @param list<MenuItem> $tree
     * @return list<MenuItem>
     */
    private function filterMenuTree(array $tree, int $activeHostId, AppTier $tier): array
    {
        if ($this->metadataRepo === null) {
            return [];
        }

        $allModules = $this->metadataRepo->findAllActiveModules();
        $modulesByRoute = TierModuleRouteIndex::build($allModules, $tier);

        $filtered = $this->filterMenuItemsRecursively($tree, $modulesByRoute, $activeHostId, $tier);

        return $this->appendUnassignedModules($filtered, $allModules, $activeHostId, $tier);
    }

    /**
     * @param list<MenuItem>                $tree
     * @param array<string, ModuleMetadata> $allModules
     * @return list<MenuItem>
     */
    private function appendUnassignedModules(
        array $tree,
        array $allModules,
        int $activeHostId,
        AppTier $tier
    ): array {
        $existingRoutes = [];
        $this->collectExistingRoutes($tree, $existingRoutes);

        $unassigned = [];
        foreach ($allModules as $mod) {
            if ($this->shouldSkipUnassignedModule($mod, $existingRoutes, $activeHostId, $tier)) {
                continue;
            }
            $existingRoutes['/' . trim($mod->routeUrl, '/')] = true;
            $unassigned[] = new MenuItem(
                null,
                null,
                'view',
                $mod->label,
                $mod->routeUrl,
                $mod->iconClass !== '' ? $mod->iconClass : 'bi bi-boxes',
                100
            );
        }

        return $unassigned === [] ? $tree : $this->attachUnassignedToOtherGroup($tree, $unassigned);
    }

    /** @param array<string, bool> $existingRoutes */
    private function shouldSkipUnassignedModule(
        ModuleMetadata $mod,
        array $existingRoutes,
        int $activeHostId,
        AppTier $tier
    ): bool {
        $norm = '/' . trim($mod->routeUrl, '/');
        if ($norm === '/' || isset($existingRoutes[$norm]) || $mod->getTier() !== $tier) {
            return true;
        }

        return !$this->isModulePermittedForTier($mod, $activeHostId, $tier) || !$this->canUserViewModule($mod->name);
    }

    /** @param list<MenuItem> $items @param array<string, bool> $routes */
    private function collectExistingRoutes(array $items, array &$routes): void
    {
        foreach ($items as $item) {
            $r = $item->getRouteUrl();
            if ($r !== null && $r !== '') {
                $routes['/' . trim($r, '/')] = true;
            }
            $this->collectExistingRoutes($item->getChildren(), $routes);
        }
    }

    /**
     * @param list<MenuItem> $tree
     * @param list<MenuItem> $unassigned
     * @return list<MenuItem>
     */
    private function attachUnassignedToOtherGroup(array $tree, array $unassigned): array
    {
        foreach ($tree as $topItem) {
            if ($topItem->getType() === 'header' || $topItem->getType() === 'category') {
                $updated = $this->updateTopHeaderChildren($topItem, $unassigned);

                return array_map(
                    static fn(MenuItem $i): MenuItem => $i === $topItem ? $updated : $i,
                    $tree
                );
            }
        }

        $other = new MenuItem(9900, null, 'group', 'Other', null, 'bi bi-three-dots', 9900);

        return [...$tree, $other->withChildren($unassigned)];
    }

    /** @param list<MenuItem> $unassigned */
    private function updateTopHeaderChildren(MenuItem $topItem, array $unassigned): MenuItem
    {
        $found = false;
        $newChildren = [];
        foreach ($topItem->getChildren() as $c) {
            if ($c->getType() === 'group' && ($c->getLabel() === 'Other' || $c->getId() === 9900)) {
                $found = true;
                $newChildren[] = $c->withChildren([...$c->getChildren(), ...$unassigned]);
            } else {
                $newChildren[] = $c;
            }
        }
        if (!$found) {
            $other = new MenuItem(9900, $topItem->getId(), 'group', 'Other', null, 'bi bi-three-dots', 9900);
            $newChildren[] = $other->withChildren($unassigned);
        }

        return $topItem->withChildren($newChildren);
    }

    /**
     * @param list<MenuItem>                $items
     * @param array<string, ModuleMetadata> $modulesByRoute
     * @return list<MenuItem>
     */
    private function filterMenuItemsRecursively(
        array $items,
        array $modulesByRoute,
        int $activeHostId,
        AppTier $tier
    ): array {
        $result = [];
        foreach ($items as $item) {
            $filtered = $this->filterSingleMenuItem($item, $modulesByRoute, $activeHostId, $tier);
            if ($filtered !== null) {
                $result[] = $filtered;
            }
        }

        return $result;
    }

    /** @param array<string, ModuleMetadata> $modulesByRoute */
    private function filterSingleMenuItem(
        MenuItem $item,
        array $modulesByRoute,
        int $activeHostId,
        AppTier $tier
    ): ?MenuItem {
        $type = $item->getType();
        $children = $item->getChildren();
        $filteredChildren = $children === []
            ? []
            : $this->filterMenuItemsRecursively($children, $modulesByRoute, $activeHostId, $tier);

        if ($type === 'group') {
            $hasNavigable = false;
            foreach ($filteredChildren as $child) {
                if (!in_array($child->getType(), ['separator', 'divider'], true)) {
                    $hasNavigable = true;
                    break;
                }
            }

            return $hasNavigable ? $item->withChildren($filteredChildren) : null;
        }

        $shouldExclude = !$this->shouldIncludeItem($item, $modulesByRoute, $activeHostId, $tier)
            || (($type === 'header' || $type === 'category') && $filteredChildren === []);

        return $shouldExclude ? null : $item->withChildren($filteredChildren);
    }

    /** @param array<string, ModuleMetadata> $modulesByRoute */
    private function shouldIncludeItem(
        MenuItem $item,
        array $modulesByRoute,
        int $activeHostId,
        AppTier $tier
    ): bool {
        return match ($item->getType()) {
            'header', 'category' => $this->isHeaderAccessibleForTier($item, $tier),
            'separator', 'divider' => true,
            'view', 'module' => $this->isModuleItemAccessible($item, $modulesByRoute, $activeHostId, $tier),
            default => false,
        };
    }

    private function isHeaderAccessibleForTier(MenuItem $item, AppTier $tier): bool
    {
        $label = strtolower(trim($item->getLabel()));
        $disallowed = [];
        foreach (AppTier::cases() as $candidateTier) {
            if ($candidateTier !== $tier) {
                $disallowed[] = $candidateTier->value;
            }
        }

        return !in_array($label, $disallowed, true);
    }

    /** @param array<string, ModuleMetadata> $modulesByRoute */
    private function isModuleItemAccessible(
        MenuItem $item,
        array $modulesByRoute,
        int $activeHostId,
        AppTier $tier
    ): bool {
        $routeUrl = $item->getRouteUrl();
        $normalized = $routeUrl !== null ? '/' . trim($routeUrl, '/') : '';
        if ($normalized === '' || $normalized === '/') {
            return false;
        }
        $module = $modulesByRoute[$normalized] ?? null;
        if ($module !== null) {
            return $this->isModulePermittedForTier($module, $activeHostId, $tier)
                && $this->canUserViewModule($module->name);
        }
        $slug = str_replace('-', '_', trim($normalized, '/'));
        $mappedSlug = $slug === 'mail' ? 'webmail' : $slug;
        $tierAllowed = $tier->isPanel()
            || (!SqlModuleCatalogReader::isConfigurationModule($mappedSlug)
                && SqlModuleCatalogReader::isCommonModule($mappedSlug));

        return $tierAllowed && $this->canUserViewModule($mappedSlug);
    }

    private function isModulePermittedForTier(ModuleMetadata $module, int $activeHostId, AppTier $tier): bool
    {
        $isPanelBound = $module->isControlPlaneOnly
            || $module->isConfiguration
            || SqlModuleCatalogReader::isConfigurationModule($module->name)
            || ($module->tableName !== '' && $module->getTier()->isPanel() && !$module->isPanelManaged());
        if (!$tier->isPanel() && $isPanelBound) {
            return false;
        }

        return $this->isHostAllowed($module, $activeHostId, $tier);
    }

    private function canUserViewModule(string $moduleName): bool
    {
        $user = $this->resolveCurrentUser();
        if ($user === []) {
            return false;
        }
        if ($this->permissionGuard === null && $this->profileRepo === null) {
            return false;
        }

        $guard = $this->permissionGuard ?? new PermissionGuard(profileRepo: $this->profileRepo);
        $context = PermissionContext::fromSession($user, '');

        return $guard->canView($context, 'module', $moduleName);
    }

    private function isHostAllowed(ModuleMetadata $module, int $activeHostId, AppTier $tier): bool
    {
        return $module->isAvailableForHost($activeHostId)
            || ($tier->isCrm() && $module->isAvailableForHost(2));
    }

    /** @return array<string, mixed> */
    private function resolveCurrentUser(): array
    {
        if ($this->resolvedUser !== []) {
            return $this->resolvedUser;
        }

        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        if ($session !== null && $session->has('user')) {
            $user = $session->get('user');

            return is_array($user) ? $user : [];
        }

        return [];
    }
}
