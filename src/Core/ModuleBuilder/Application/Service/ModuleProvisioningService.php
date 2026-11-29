<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use Exception;
use PDO;
use ReflectionFunction;

/**
 * Handles module administrative permissions, navigation menu registration, DDL privilege routing, and cleanup.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final readonly class ModuleProvisioningService
{
    private const string DEFAULT_MODULE_ICON = 'bi bi-box-seam';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?MultiDbRouter $router = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Grants initial administrative permissions for newly created module.
     */
    public function grantInitialPermissions(int $moduleId, string $moduleName = '', int $tierId = 1): void
    {
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $sql = "INSERT IGNORE INTO {$this->tablePrefix}core_profile_modules " .
                    '(profile_id, module_id, module_name, tier_id, can_view, can_create, ' .
                    'can_edit, can_delete, can_export, can_import) ' .
                    'VALUES (1, :mid, :mname, :tid, 1, 1, 1, 1, 1, 1)';
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([
                    ':mid' => $moduleId,
                    ':mname' => $moduleName !== '' ? $moduleName : ('module_' . $moduleId),
                    ':tid' => $tierId,
                ]);
                return;
            }
            $sql = "INSERT INTO {$this->tablePrefix}core_profile_modules " .
                '(profile_id, module_id, can_read, can_create, can_edit, can_delete, can_export, can_import) ' .
                'VALUES (1, :mid, 1, 1, 1, 1, 1, 1)';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':mid' => $moduleId]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * Executes a DDL callback with a resolved schema-admin connection (`usr_schema_admin`) when available.
     *
     * @param callable $callback
     */
    public function runWithDdlRole(callable $callback): mixed
    {
        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        $closure = Closure::fromCallable($callback);
        $ref = new ReflectionFunction($closure);

        return $ref->getNumberOfParameters() > 0 ? $closure($ddlPdo) : $closure();
    }

    /**
     * Grants DML privileges on newly created module tables to the owning tier database user via `usr_schema_admin`.
     */
    public function grantTableDmlToTierUser(string $tableName): void
    {
        if (
            $tableName === ''
            || !SqlIdentifierValidator::isValid($tableName)
            || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
        ) {
            return;
        }
        $prefix = \App\Core\Tier\Domain\Service\TierRegistry::extractTablePrefix(strtolower($tableName));
        $tier = $prefix !== null ? \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($prefix) : null;
        $tierUser = $tier !== null ? ('usr_' . $tier->value) : null;
        if ($tierUser === null) {
            return;
        }
        $escapedTable = str_replace('`', '``', $tableName);
        $coTable = $escapedTable . '_co_owners';
        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        try {
            $ddlPdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `{$escapedTable}` TO '{$tierUser}'@'%'");
            $ddlPdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `{$coTable}` TO '{$tierUser}'@'%'");
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * Registers a new navigation menu item in menu records table for the module.
     */
    public function registerNavigationMenuItem(ModuleBasicInfoDto $basic, int $userId): void
    {
        $isMysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        try {
            [$targetPdo, $menuTable, $profileName] = $this->resolveMenuTarget($basic);
            $chk = $targetPdo->prepare("SELECT id FROM `{$menuTable}` WHERE route_url = :route LIMIT 1");
            $chk->execute([':route' => $basic->routeUrl]);
            if ($chk->fetch() !== false) {
                return;
            }

            $maxSortStmt = $targetPdo->query(
                "SELECT COALESCE(MAX(sort_order), 90) + 10 AS next_sort FROM `{$menuTable}` WHERE parent_id IS NULL"
            );
            $nextSort = 100;
            if ($maxSortStmt !== false && ($row = $maxSortStmt->fetch(PDO::FETCH_ASSOC))) {
                $nextSort = (int) $row['next_sort'];
            }

            $icon = $basic->iconClass !== '' ? $basic->iconClass : self::DEFAULT_MODULE_ICON;
            if ($isMysql) {
                $tierId = match ($basic->tier) {
                    'panel' => 1,
                    'helpdesk' => 2,
                    'shop' => 4,
                    default => 3,
                };
                $sql = "INSERT INTO `{$menuTable}` " .
                    '(parent_id, target_tier_id, module_name, name, type, target_type, template_id, ' .
                    'label, route_url, icon_class, sort_order, is_active, special_access, created_by, owner) ' .
                    'VALUES (NULL, :tid, :mname, :mkey, :type, :ttype, 1, :label, :route, :icon, ' .
                    ':sort, 1, 1, :menu_cby, :menu_owner)';
                $stmt = $targetPdo->prepare($sql);
                $stmt->execute([
                    ':tid' => $tierId,
                    ':mname' => $basic->name,
                    ':mkey' => $basic->name,
                    ':type' => 'view',
                    ':ttype' => 'module_view',
                    ':label' => $basic->label,
                    ':route' => $basic->routeUrl,
                    ':icon' => $icon,
                    ':sort' => $nextSort,
                    ':menu_cby' => $userId,
                    ':menu_owner' => $userId,
                ]);
                return;
            }

            $sql = "INSERT INTO `{$menuTable}` " .
                '(parent_id, type, label, route_url, icon_class, sort_order, is_active, app_profile, ' .
                'created_by, owner) VALUES ' .
                '(NULL, :type, :label, :route, :icon, :sort, 1, :profile, :menu_cby, :menu_owner)';
            $stmt = $targetPdo->prepare($sql);
            $stmt->execute([
                ':type' => 'view',
                ':label' => $basic->label,
                ':route' => $basic->routeUrl,
                ':icon' => $icon,
                ':sort' => $nextSort,
                ':profile' => $profileName,
                ':menu_cby' => $userId,
                ':menu_owner' => $userId,
            ]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * Removes all related metadata records for a deleted module.
     */
    public function deleteModuleMetadata(int $moduleId, string $routeUrl, ?string $tableName = null): void
    {
        try {
            $menuTable = $this->tablePrefix . 'core_menu_records';
            $delMenu = $this->pdo->prepare("DELETE FROM `{$menuTable}` WHERE route_url = :route");
            $delMenu->execute([':route' => $routeUrl]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        $tblPrefix = $tableName !== null ? TierRegistry::extractTablePrefix(strtolower($tableName)) : null;
        if ($tblPrefix !== null) {
            try {
                $tier = AppTier::tryFromPrefix($tblPrefix);
                if ($tier !== null) {
                    $tierPdo = $this->resolveTierPdo($tier);
                    $tierMenuTable = $tier->prefix() . 'core_menu_records';
                    if ($tierMenuTable !== $this->tablePrefix . 'core_menu_records' || $tierPdo !== $this->pdo) {
                        $stmt = $tierPdo->prepare("DELETE FROM `{$tierMenuTable}` WHERE route_url = :route");
                        $stmt->execute([':route' => $routeUrl]);
                    }
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        $this->pdo->prepare(
            "DELETE FROM {$this->tablePrefix}core_profile_modules WHERE module_id = :id"
        )->execute([':id' => $moduleId]);
        $this->pdo->prepare(
            "DELETE FROM {$this->tablePrefix}core_relation_1m_records " .
            'WHERE source_module_id = :src_id OR target_module_id = :tgt_id'
        )->execute([':src_id' => $moduleId, ':tgt_id' => $moduleId]);
        $this->pdo->prepare(
            "DELETE FROM {$this->tablePrefix}core_filter_records WHERE module_id = :id"
        )->execute([':id' => $moduleId]);
        $this->pdo->prepare(
            "DELETE FROM {$this->tablePrefix}core_field_records WHERE module_id = :id"
        )->execute([':id' => $moduleId]);
        $this->pdo->prepare(
            "DELETE FROM {$this->tablePrefix}core_section_records WHERE module_id = :id"
        )->execute([':id' => $moduleId]);
        $this->pdo->prepare(
            "DELETE FROM {$this->tablePrefix}core_module_records WHERE id = :id"
        )->execute([':id' => $moduleId]);
    }

    /**
     * @return array{0: PDO, 1: string, 2: string}
     */
    private function resolveMenuTarget(ModuleBasicInfoDto $basic): array
    {
        $targetTier = null;
        $tblPrefix = TierRegistry::extractTablePrefix(strtolower($basic->tableName));
        if ($tblPrefix !== null) {
            $targetTier = AppTier::tryFromPrefix($tblPrefix);
        }
        if ($targetTier === null && $basic->tier !== '') {
            $targetTier = AppTier::tryFromProfile($basic->tier);
        }

        if ($targetTier !== null) {
            $tierPdo = $this->resolveTierPdo($targetTier);
            $tierMenuTable = $targetTier->prefix() . 'core_menu_records';
            try {
                if ($tierPdo->query("SELECT 1 FROM `{$tierMenuTable}` LIMIT 1") !== false) {
                    return [$tierPdo, $tierMenuTable, $targetTier->profileName()];
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        $fallbackTier = AppTier::tryFromPrefix($this->tablePrefix);
        return [
            $this->pdo,
            $this->tablePrefix . 'core_menu_records',
            $fallbackTier !== null ? $fallbackTier->profileName() : 'admin',
        ];
    }

    private function resolveTierPdo(AppTier $tier): PDO
    {
        if ($this->router !== null) {
            return $this->router->getConnectionForTier($tier);
        }

        return FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo)
            ?? FallbackPdoResolver::resolveTierConnection($tier, $this->pdo);
    }
}
