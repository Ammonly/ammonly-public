<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Security\Tier\Policy\VisibilityAccessEvaluator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\System\Menu\Domain\Model\MenuItem;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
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

        if ($tier->isControlPlane() && $this->partitioner !== null) {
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

        return $this->filterMenuItemsRecursively($tree, $modulesByRoute, $activeHostId, $tier);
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
        if (!$item->showInMenu() || !$this->passesVisibilityScope($item)) {
            return false;
        }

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
        $module = $this->findModuleByExplicitName($item->getModuleName(), $modulesByRoute)
            ?? (($normalized !== '' && $normalized !== '/') ? ($modulesByRoute[$normalized] ?? null) : null);
        if ($module !== null) {
            return $this->isModulePermittedForTier($module, $activeHostId, $tier)
                && $this->canUserViewModule($module->name);
        }
        if ($normalized === '' || $normalized === '/') {
            return false;
        }
        $slug = str_replace('-', '_', trim($normalized, '/'));
        $mappedSlug = $slug === 'mail' ? 'webmail' : $slug;

        return \App\Core\Tier\Application\Policy\TierAccessPolicy::isModuleOperationalOnTier($tier, $mappedSlug)
            && $this->canUserViewModule($mappedSlug);
    }

    /** @param array<string, ModuleMetadata> $modulesByRoute */
    private function findModuleByExplicitName(?string $explicitMod, array $modulesByRoute): ?ModuleMetadata
    {
        if (
            $explicitMod === null
            || $explicitMod === ''
            || str_starts_with($explicitMod, 'group_')
            || str_starts_with($explicitMod, 'root_')
        ) {
            return null;
        }

        return array_find($modulesByRoute, static fn(ModuleMetadata $m): bool => $m->name === $explicitMod);
    }

    private function isModulePermittedForTier(ModuleMetadata $module, int $activeHostId, AppTier $tier): bool
    {
        $isControlPlaneBound = $module->isControlPlaneOnly
            || $module->isConfiguration
            || SqlModuleCatalogReader::isConfigurationModule($module->name)
            || ($module->tableName !== '' && $module->getTier()->isControlPlane() && !$module->isPanelManaged());
        if (!$tier->isControlPlane() && $isControlPlaneBound) {
            return false;
        }

        return $this->isHostAllowed($module, $activeHostId, $tier);
    }

    private function passesVisibilityScope(MenuItem $item): bool
    {
        if ($item->getAllowedProfileIds() === null && $item->getAllowedAccessIds() === null) {
            return true;
        }
        $user = $this->resolveCurrentUser();
        $ctx = $user !== [] ? PermissionContext::fromSession($user, '') : null;

        return (new VisibilityAccessEvaluator())->canViewEntity($item->toVisibilityEntity(), [], $ctx);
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
            || ($tier->hasCapability('workspace') && $module->isAvailableForHost(2))
            || $tier->allowsOperationalModule($module->name);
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
