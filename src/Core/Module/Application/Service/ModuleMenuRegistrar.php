<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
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
        'crm' => ['CRM', 'bi bi-people', 10],
        'marketing' => ['Marketing', 'bi bi-megaphone', 300],
        'sales' => ['Sales', 'bi bi-briefcase', 400],
        'projects' => ['Execution', 'bi bi-kanban', 500],
        'helpdesk' => ['Support', 'bi bi-life-preserver', 600],
        'accounting' => ['Accounting', 'bi bi-calculator', 700],
        'catalog' => ['Products & Services', 'bi bi-box-seam', 800],
        'inventory' => ['Products & Services', 'bi bi-box-seam', 800],
        'tools' => ['Tools', 'bi bi-tools', 900],
        'organization' => ['Organization', 'bi bi-building-gear', 10],
    ];

    private readonly string $tablePrefix;

    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    /** @var array<string, bool> */
    private array $columnExistsCache = [];

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved, 'table_prefix');
    }

    /** Registers or updates navigation menu entries for a module in core_menu_records. */
    public function upsertMenuRecord(CrudModuleManifestInterface $manifest, int $userId = 1): void
    {
        $allowedProfiles = $manifest->getAllowedProfiles();
        $currentTier = AppTier::tryFromPrefix($this->tablePrefix);
        if ($currentTier !== null && !$currentTier->isControlPlane() && $manifest->isConfiguration()) {
            return;
        }
        if ($currentTier !== null && !empty($allowedProfiles)
            && !\App\Core\Tier\Application\Policy\TierAccessPolicy::allowsModule($currentTier, $manifest->getName())
            && !$this->isProfileAllowed($allowedProfiles, $currentTier)
        ) {
            return;
        }

        $appProfile = count($allowedProfiles) === 1 ? (string) array_first($allowedProfiles) : 'all';

        $dedicatedTable = $this->tablePrefix . 'core_menu_records';
        if ($this->tableExists($dedicatedTable)) {
            $this->upsertItemInTable($dedicatedTable, $manifest, $appProfile, $userId);
        }
    }

    private function isProfileAllowed(array $allowedProfiles, AppTier $currentTier): bool
    {
        return array_any($allowedProfiles, static function (mixed $profile) use ($currentTier): bool {
            $p = strtolower(trim((string) $profile));
            if ($p === '' || $p === 'all') {
                return true;
            }
            $tier = match ($p) {
                'admin', 'panel' => AppTier::from('panel'),
                'helpdesk', 'tenant' => AppTier::from('helpdesk'),
                'user', 'crm' => AppTier::from('crm'),
                default => AppTier::tryFromProfile($p),
            };

            return $tier === $currentTier;
        });
    }

    private function upsertItemInTable(
        string $table, CrudModuleManifestInterface $manifest, string $appProfile, int $userId
    ): void {
        $menu = (array) $manifest->getMenu();
        if (($menu['hidden'] ?? false) === true) {
            return;
        }
        $childRoute = (string) ($menu['route'] ?? $manifest->getRouteUrl());
        $existingId = $this->findExistingMenuItemId($table, $manifest->getName(), $childRoute);

        if ($existingId !== null) {
            $this->updateExistingMenuItem($table, $existingId, $manifest, $appProfile, $userId);
            return;
        }

        $this->insertNewMenuItem($table, $manifest, $appProfile, $userId);
    }

    private function findExistingMenuItemId(string $table, string $moduleName, string $routeUrl): ?int
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        if ($this->hasColumn($table, 'module_name')) {
            $mStmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE `module_name` = :mname LIMIT 1");
            $mStmt->execute([':mname' => $moduleName]);
            $id = $mStmt->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }

        $routeStmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE `route_url` = :route LIMIT 1");
        $routeStmt->execute([':route' => $routeUrl]);
        $id = $routeStmt->fetchColumn();
        return $id !== false ? (int) $id : null;
    }

    private function updateExistingMenuItem(
        string $table, int $existingId, CrudModuleManifestInterface $manifest, string $appProfile, int $userId
    ): void {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $menu = (array) $manifest->getMenu();
        $label = (string) ($menu['label'] ?? $menu['item_label'] ?? $manifest->getLabel());
        $iconClass = (string) ($menu['icon'] ?? $menu['item_icon'] ?? $manifest->getIconClass());
        $sortOrder = (int) ($menu['sort_order'] ?? 10);
        $hasModuleCol = $this->hasColumn($table, 'module_name');
        $hasProfileCol = $this->hasColumn($table, 'app_profile');

        $fetchStmt = $this->pdo->prepare(
            "SELECT `parent_id`, `label`, `sort_order` FROM {$quotedTable} WHERE `id` = :id"
        );
        $fetchStmt->execute([':id' => $existingId]);
        $existingRow = $fetchStmt->fetch(PDO::FETCH_ASSOC);

        $shouldPreserve = !empty($existingRow['parent_id']);
        $targetParentId = $shouldPreserve ? (int) $existingRow['parent_id'] : null;
        if (!$shouldPreserve && !empty($menu['parent'])) {
            $targetParentId = $this->resolveOrCreateParentMenu($table, $menu, $userId, $appProfile);
        }

        $profileClause = $hasProfileCol ? ', `app_profile` = :app_profile' : '';
        $modClause = $hasModuleCol ? ', `module_name` = :module_name' : '';
        $updateSql = "UPDATE {$quotedTable} SET `parent_id` = :parent_id, `label` = :label, " .
            "`icon_class` = :icon_class, `sort_order` = :sort_order{$profileClause}{$modClause}, `is_active` = 1 " .
            'WHERE `id` = :id';
        $params = [
            ':parent_id' => $targetParentId,
            ':label' => $shouldPreserve ? (string) ($existingRow['label'] ?? $label) : $label,
            ':icon_class' => $iconClass,
            ':sort_order' => $shouldPreserve ? (int) $existingRow['sort_order'] : $sortOrder,
            ':id' => $existingId,
        ];
        if ($hasProfileCol) {
            $params[':app_profile'] = $appProfile;
        }
        if ($hasModuleCol) {
            $params[':module_name'] = $manifest->getName();
        }
        $this->pdo->prepare($updateSql)->execute($params);
    }

    private function insertNewMenuItem(
        string $table, CrudModuleManifestInterface $manifest, string $appProfile, int $userId
    ): void {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $menu = (array) $manifest->getMenu();
        if (($menu['hidden'] ?? false) === true) {
            return;
        }
        $hasModuleCol = $this->hasColumn($table, 'module_name');
        $hasProfileCol = $this->hasColumn($table, 'app_profile');
        $hasTierCol = $this->hasColumn($table, 'target_tier_id');

        $parentId = !empty($menu['parent'])
            ? $this->resolveOrCreateParentMenu($table, $menu, $userId, $appProfile)
            : null;
        if ($parentId === null && isset($menu['parent']) && $menu['parent'] === 'other') {
            $parentId = $this->resolveOrCreateParentMenu($table, ['parent' => 'other'], $userId, $appProfile);
        }

        $pCol = $hasProfileCol ? ', `app_profile`' : '';
        $pVal = $hasProfileCol ? ', :app_profile' : '';
        $mCol = $hasModuleCol ? ', `module_name`' : '';
        $mVal = $hasModuleCol ? ', :module_name' : '';
        $tCol = $hasTierCol ? ', `target_tier_id`' : '';
        $tVal = $hasTierCol ? ', :target_tier_id' : '';
        $insertSql = "INSERT INTO {$quotedTable} ("
            . '`parent_id`, `type`, `label`, `route_url`, `icon_class`, `sort_order`, `is_active`'
            . "{$pCol}{$mCol}{$tCol}, `created_by`, `owner`) VALUES (:parent_id, 'view', :label, :route_url, "
            . ":icon_class, :sort_order, 1{$pVal}{$mVal}{$tVal}, :created_by, :owner)";
        $params = [
            ':parent_id' => $parentId,
            ':label' => (string) ($menu['label'] ?? $menu['item_label'] ?? $manifest->getLabel()),
            ':route_url' => (string) ($menu['route'] ?? $manifest->getRouteUrl()),
            ':icon_class' => (string) ($menu['icon'] ?? $menu['item_icon'] ?? $manifest->getIconClass()),
            ':sort_order' => (int) ($menu['sort_order'] ?? 10),
            ':created_by' => $userId,
            ':owner' => $userId,
        ];
        if ($hasProfileCol) {
            $params[':app_profile'] = $appProfile;
        }
        if ($hasModuleCol) {
            $params[':module_name'] = $manifest->getName();
        }
        if ($hasTierCol) {
            $params[':target_tier_id'] = AppTier::tryFromPrefix($this->tablePrefix)?->tierId() ?? 1;
        }
        $this->pdo->prepare($insertSql)->execute($params);
    }

    private function resolveOrCreateParentMenu(
        string $table, array $menu, int $userId, string $appProfile = 'all'
    ): int {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $parentKey = (string) ($menu['parent'] ?? $menu['section'] ?? '');
        $defaults = self::PARENT_MENU_DEFAULTS[$parentKey] ?? [ucfirst($parentKey), 'bi bi-folder', 50];
        $parentLabel = (string) (
            $menu['parent_label'] ?? $menu['section_name'] ?? $menu['section_label'] ?? $defaults[0]
        );
        $parentIcon = (string) ($menu['parent_icon'] ?? $menu['section_icon'] ?? $defaults[1]);
        $parentSort = (int) ($menu['parent_sort_order'] ?? $defaults[2]);

        $hasModuleCol = $this->hasColumn($table, 'module_name');
        $modClause = $hasModuleCol ? ' OR `module_name` = :mod_key' : '';
        $findSql = "SELECT `id` FROM {$quotedTable} WHERE (`parent_id` IS NULL OR `type` = 'group') "
            . "AND (LOWER(`label`) = LOWER(:label) OR LOWER(`label`) = LOWER(:key){$modClause}) LIMIT 1";
        $findStmt = $this->pdo->prepare($findSql);
        $findParams = [':label' => $parentLabel, ':key' => $parentKey];
        if ($hasModuleCol) {
            $findParams[':mod_key'] = 'group_' . $parentKey;
        }
        $findStmt->execute($findParams);
        $found = $findStmt->fetchColumn();
        if ($found !== false) {
            return (int) $found;
        }

        $rootIdStmt = $this->pdo->prepare(
            "SELECT `id` FROM {$quotedTable} WHERE `type` = 'header' ORDER BY `id` ASC LIMIT 1"
        );
        $rootIdStmt->execute();
        $rootId = $rootIdStmt->fetchColumn();

        $hasProfileCol = $this->hasColumn($table, 'app_profile');
        $hasTierCol = $this->hasColumn($table, 'target_tier_id');
        $pCol = $hasProfileCol ? ', `app_profile`' : '';
        $pVal = $hasProfileCol ? ', :app_profile' : '';
        $mCol = $hasModuleCol ? ', `module_name`' : '';
        $mVal = $hasModuleCol ? ', :module_name' : '';
        $tCol = $hasTierCol ? ', `target_tier_id`' : '';
        $tVal = $hasTierCol ? ', :target_tier_id' : '';
        $insertStmt = $this->pdo->prepare(
            "INSERT INTO {$quotedTable} (`parent_id`, `type`, `label`, `route_url`, `icon_class`, `sort_order`, "
            . "`is_active`{$pCol}{$mCol}{$tCol}, `created_by`, `owner`) VALUES (:parent_id, 'group', :label, NULL, "
            . ":icon_class, :sort_order, 1{$pVal}{$mVal}{$tVal}, :created_by, :owner)"
        );
        $params = [
            ':parent_id' => $rootId !== false ? (int) $rootId : null,
            ':label' => $parentLabel, ':icon_class' => $parentIcon,
            ':sort_order' => $parentSort, ':created_by' => $userId, ':owner' => $userId,
        ];
        if ($hasProfileCol) {
            $params[':app_profile'] = $appProfile;
        }
        if ($hasModuleCol) {
            $params[':module_name'] = 'group_' . $parentKey;
        }
        if ($hasTierCol) {
            $params[':target_tier_id'] = AppTier::tryFromPrefix($this->tablePrefix)?->tierId() ?? 1;
        }
        $insertStmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    private function tableExists(string $tableName): bool
    {
        if (array_key_exists($tableName, $this->tableExistsCache)) {
            return $this->tableExistsCache[$tableName];
        }
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'sqlite'
                ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :tbl"
                : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':tbl' => $tableName]);
            return $this->tableExistsCache[$tableName] = (bool) $stmt->fetchColumn();
        } catch (Exception $e) {
            error_log(sprintf('[ModuleMenuRegistrar] tableExists error: %s', $e->getMessage()));
            return false;
        }
    }

    private function hasColumn(string $tableName, string $columnName): bool
    {
        $key = $tableName . '.' . $columnName;
        if (array_key_exists($key, $this->columnExistsCache)) {
            return $this->columnExistsCache[$key];
        }
        $exists = false;
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $exists = $this->hasColumnSqlite($tableName, $columnName);
            } else {
                $stmt = $this->pdo->prepare(
                    'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() '
                    . 'AND TABLE_NAME = :tbl AND COLUMN_NAME = :col'
                );
                $stmt->execute([':tbl' => $tableName, ':col' => $columnName]);
                $exists = (bool) $stmt->fetchColumn();
            }
            $this->columnExistsCache[$key] = $exists;
        } catch (Exception $e) {
            error_log(sprintf('[ModuleMenuRegistrar] hasColumn error: %s', $e->getMessage()));
        }

        return $exists;
    }

    private function hasColumnSqlite(string $tableName, string $columnName): bool
    {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->query("PRAGMA table_info({$quotedTable})");
        if ($stmt === false) {
            return false;
        }
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (strcasecmp((string) ($row['name'] ?? ''), $columnName) === 0) {
                return true;
            }
        }
        return false;
    }
}
