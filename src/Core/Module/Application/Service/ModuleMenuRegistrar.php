<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Module\Domain\Repository\ModuleMenuRegistrationRepositoryInterface;
use App\Core\Module\Infrastructure\Repository\SqlModuleMenuRegistrationRepository;
use App\Core\Tier\Application\Policy\ProfileAllowListMatcher;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Service responsible for provisioning navigation menu records across tiers.
 */
final class ModuleMenuRegistrar
{
    private const string ICON_SHIELD_CHECK = 'bi bi-shield-check';

    /** @var array<string, array{0: string, 1: string, 2: int}> */
    private const array PARENT_MENU_DEFAULTS = [
        'virtual_desk' => ['Virtual Desk', 'bi bi-grid-1x2', 100],
        'desktop' => ['Virtual Desk', 'bi bi-grid-1x2', 100],
        'monitoring' => ['Monitoring', 'bi bi-speedometer2', 100],
        'permissions' => ['Permissions', 'bi bi-shield-lock', 200],
        'security' => ['Security', self::ICON_SHIELD_CHECK, 250],
        'server' => ['Server', 'bi bi-server', 300],
        'system' => ['System', 'bi bi-boxes', 400],
        'relations' => ['Relations', 'bi bi-intersect', 500],
        'navigation' => ['Navigation & Appearance', 'bi bi-layout-sidebar-inset', 600],
        'widgets' => ['Widgets', 'bi bi-window-stack', 650],
        'mail' => ['Mail', 'bi bi-envelope', 700],
        'settings' => ['Settings', 'bi bi-gear', 800],
        'templates' => ['Templates & Builders', 'bi bi-magic', 900],
        'automation' => ['Automation', 'bi bi-robot', 1000],
        'logs' => ['Audit & Logs', self::ICON_SHIELD_CHECK, 1100],
        'audit_logs' => ['Audit & Logs', self::ICON_SHIELD_CHECK, 1100],
        'about' => ['About', 'bi bi-info-circle', 1200],
        'other' => ['Other', 'bi bi-three-dots', 9900],
        'workspace' => ['Workspace', 'bi bi-people', 10],
        'directory' => ['Directory', 'bi bi-people', 200],
        'marketing' => ['Marketing', 'bi bi-megaphone', 300],
        'sales' => ['Sales', 'bi bi-briefcase', 400],
        'projects' => ['Execution', 'bi bi-kanban', 500],
        'support' => ['Support', 'bi bi-life-preserver', 600],
        'accounting' => ['Accounting', 'bi bi-calculator', 700],
        'catalog' => ['Products & Services', 'bi bi-box-seam', 800],
        'desk' => ['Desk', 'bi bi-inbox', 850],
        'tools' => ['Tools', 'bi bi-tools', 900],
        'organization' => ['Organization', 'bi bi-building-gear', 10],
    ];

    private readonly string $tablePrefix;
    private readonly ModuleMenuRegistrationRepositoryInterface $repository;

    public function __construct(
        PDO|ModuleMenuRegistrationRepositoryInterface $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved, 'table_prefix');
        $this->repository = $pdo instanceof ModuleMenuRegistrationRepositoryInterface
            ? $pdo
            : new SqlModuleMenuRegistrationRepository($pdo);
    }

    /** Registers or updates navigation menu entries for a module in core_menu_records. */
    public function upsertMenuRecord(CrudModuleManifestInterface $manifest, int $userId = 1): void
    {
        $allowedProfiles = $manifest->getAllowedProfiles();
        $currentTier = AppTier::tryFromPrefix($this->tablePrefix);
        if ($currentTier !== null && !$currentTier->isControlPlane() && $manifest->isConfiguration()) {
            return;
        }
        if (
            $currentTier !== null
            && !empty($allowedProfiles)
            && !TierAccessPolicy::allowsModule($currentTier, $manifest->getName())
            && !ProfileAllowListMatcher::isAllowed($allowedProfiles, $currentTier->value, true)
        ) {
            return;
        }

        $appProfile = count($allowedProfiles) === 1 ? (string) array_first($allowedProfiles) : 'all';
        $dedicatedTable = $this->tablePrefix . 'core_menu_records';
        if ($this->repository->menuTableExists($dedicatedTable)) {
            $this->upsertItemInTable($dedicatedTable, $manifest, $appProfile, $userId);
        }
    }

    private function upsertItemInTable(
        string $table,
        CrudModuleManifestInterface $manifest,
        string $appProfile,
        int $userId,
    ): void {
        $menu = (array) $manifest->getMenu();
        if (($menu['hidden'] ?? false) === true) {
            return;
        }
        $childRoute = (string) ($menu['route'] ?? $manifest->getRouteUrl());
        $existingId = $this->repository->findExistingMenuItemId($table, $manifest->getName(), $childRoute);
        if ($existingId !== null) {
            $this->updateExistingMenuItem($table, $existingId, $manifest, $appProfile, $userId);

            return;
        }

        $this->insertNewMenuItem($table, $manifest, $appProfile, $userId);
    }

    private function updateExistingMenuItem(
        string $table,
        int $existingId,
        CrudModuleManifestInterface $manifest,
        string $appProfile,
        int $userId,
    ): void {
        $menu = (array) $manifest->getMenu();
        $label = (string) ($menu['label'] ?? $menu['item_label'] ?? $manifest->getLabel());
        $iconClass = (string) ($menu['icon'] ?? $menu['item_icon'] ?? $manifest->getIconClass());
        $sortOrder = (int) ($menu['sort_order'] ?? 10);
        $existingRow = $this->repository->findMenuItemById($table, $existingId) ?? [];

        $shouldPreserve = !empty($existingRow['parent_id']);
        $targetParentId = $shouldPreserve ? (int) $existingRow['parent_id'] : null;
        if (!$shouldPreserve && !empty($menu['parent'])) {
            $targetParentId = $this->resolveOrCreateParentMenu($table, $menu, $userId, $appProfile);
        }

        $this->repository->updateMenuItem($table, $existingId, [
            'parent_id' => $targetParentId,
            'label' => $shouldPreserve ? (string) ($existingRow['label'] ?? $label) : $label,
            'icon_class' => $iconClass,
            'sort_order' => $shouldPreserve ? (int) $existingRow['sort_order'] : $sortOrder,
            'app_profile' => $appProfile,
            'module_name' => $manifest->getName(),
        ]);
    }

    private function insertNewMenuItem(
        string $table,
        CrudModuleManifestInterface $manifest,
        string $appProfile,
        int $userId,
    ): void {
        $menu = (array) $manifest->getMenu();
        if (($menu['hidden'] ?? false) === true) {
            return;
        }
        $parentId = !empty($menu['parent'])
            ? $this->resolveOrCreateParentMenu($table, $menu, $userId, $appProfile)
            : null;
        if ($parentId === null && isset($menu['parent']) && $menu['parent'] === 'other') {
            $parentId = $this->resolveOrCreateParentMenu($table, ['parent' => 'other'], $userId, $appProfile);
        }

        $this->repository->insertMenuItem($table, [
            'parent_id' => $parentId,
            'label' => (string) ($menu['label'] ?? $menu['item_label'] ?? $manifest->getLabel()),
            'route_url' => (string) ($menu['route'] ?? $manifest->getRouteUrl()),
            'icon_class' => (string) ($menu['icon'] ?? $menu['item_icon'] ?? $manifest->getIconClass()),
            'sort_order' => (int) ($menu['sort_order'] ?? 10),
            'app_profile' => $appProfile,
            'module_name' => $manifest->getName(),
            'target_tier_id' => AppTier::tryFromPrefix($this->tablePrefix)?->tierId() ?? 1,
            'user_id' => $userId,
        ]);
    }

    /**
     * @param array<string, mixed> $menu
     */
    private function resolveOrCreateParentMenu(
        string $table,
        array $menu,
        int $userId,
        string $appProfile = 'all',
    ): int {
        $parentKey = (string) ($menu['parent'] ?? $menu['section'] ?? '');
        $defaults = self::PARENT_MENU_DEFAULTS[$parentKey] ?? [ucfirst($parentKey), 'bi bi-folder', 50];
        $parentLabel = (string) (
            $menu['parent_label'] ?? $menu['section_name'] ?? $menu['section_label'] ?? $defaults[0]
        );
        $parentIcon = (string) ($menu['parent_icon'] ?? $menu['section_icon'] ?? $defaults[1]);
        $parentSort = (int) ($menu['parent_sort_order'] ?? $defaults[2]);

        return $this->repository->findOrInsertParentMenuGroup($table, [
            'parent_key' => $parentKey,
            'parent_label' => $parentLabel,
            'parent_icon' => $parentIcon,
            'parent_sort' => $parentSort,
            'app_profile' => $appProfile,
            'target_tier_id' => AppTier::tryFromPrefix($this->tablePrefix)?->tierId() ?? 1,
            'user_id' => $userId,
        ]);
    }
}
