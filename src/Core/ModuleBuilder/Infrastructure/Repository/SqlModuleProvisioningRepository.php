<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Repository\ModuleProvisioningRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;

/**
 * SQL implementation of ModuleProvisioningRepositoryInterface handling grants, menu provisioning, and cleanup.
 */
final readonly class SqlModuleProvisioningRepository implements ModuleProvisioningRepositoryInterface
{
    private const string DEFAULT_MODULE_ICON = 'bi bi-box-seam';

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
        private ?MultiDbRouter $router = null,
    ) {
    }

    public function grantInitialPermissions(int $moduleId, string $moduleName, int $tierId): void
    {
        try {
            $adminProfileId = SqlModuleCatalogIdAllocator::resolveDefaultAdminProfileId($this->pdo, $this->tablePrefix);
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $sql = "INSERT IGNORE INTO {$this->tablePrefix}core_profile_modules "
                    . '(profile_id, module_id, module_name, tier_id, can_view, can_create, '
                    . 'can_edit, can_delete, can_export, can_import) '
                    . 'VALUES (:pid, :mid, :mname, :tid, 1, 1, 1, 1, 1, 1)';
                $this->pdo->prepare($sql)->execute([
                    ':pid' => $adminProfileId,
                    ':mid' => $moduleId,
                    ':mname' => $moduleName !== '' ? $moduleName : ('module_' . $moduleId),
                    ':tid' => $tierId,
                ]);

                return;
            }
            $sql = "INSERT INTO {$this->tablePrefix}core_profile_modules "
                . '(profile_id, module_id, can_read, can_create, can_edit, can_delete, can_export, can_import) '
                . 'VALUES (:pid, :mid, 1, 1, 1, 1, 1, 1)';
            $this->pdo->prepare($sql)->execute([':pid' => $adminProfileId, ':mid' => $moduleId]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    public function grantTableDmlToTierUser(string $tableName, string $tierUser): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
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
            $hasOrigin = SqlTableSchemaHelper::hasColumn($targetPdo, $menuTable, 'origin');
            $oCol = $hasOrigin ? 'origin, ' : '';
            $oVal = $hasOrigin ? "'custom', " : '';
            if ($isMysql) {
                $tierId = AppTier::tryFromProfile($basic->tier)?->tierId()
                    ?? AppTier::tryFromPrefix($this->tablePrefix)?->tierId()
                    ?? AppTier::controlPlane()->tierId();
                $sql = "INSERT INTO `{$menuTable}` "
                    . "({$oCol}parent_id, target_tier_id, module_name, name, type, target_type, template_id, "
                    . 'label, route_url, icon_class, sort_order, is_active, special_access, created_by, owner) '
                    . "VALUES ({$oVal}NULL, :tid, :mname, :mkey, :type, :ttype, 1, :label, :route, :icon, "
                    . ':sort, 1, 1, :menu_cby, :menu_owner)';
                $targetPdo->prepare($sql)->execute([
                    ':tid' => $tierId, ':mname' => $basic->name, ':mkey' => $basic->name,
                    ':type' => 'view', ':ttype' => 'module_view', ':label' => $basic->label,
                    ':route' => $basic->routeUrl, ':icon' => $icon, ':sort' => $nextSort,
                    ':menu_cby' => $userId, ':menu_owner' => $userId,
                ]);

                return;
            }

            $sql = "INSERT INTO `{$menuTable}` "
                . '(parent_id, type, label, route_url, icon_class, sort_order, is_active, app_profile, '
                . 'created_by, owner) VALUES '
                . '(NULL, :type, :label, :route, :icon, :sort, 1, :profile, :menu_cby, :menu_owner)';
            $targetPdo->prepare($sql)->execute([
                ':type' => 'view', ':label' => $basic->label, ':route' => $basic->routeUrl,
                ':icon' => $icon, ':sort' => $nextSort, ':profile' => $profileName,
                ':menu_cby' => $userId, ':menu_owner' => $userId,
            ]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    public function deleteModuleMetadata(int $moduleId, string $routeUrl, ?string $tableName = null): void
    {
        try {
            $menuTable = $this->tablePrefix . 'core_menu_records';
            $this->pdo->prepare("DELETE FROM `{$menuTable}` WHERE route_url = :route")
                ->execute([':route' => $routeUrl]);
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
                        $tierPdo->prepare("DELETE FROM `{$tierMenuTable}` WHERE route_url = :route")
                            ->execute([':route' => $routeUrl]);
                    }
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        $this->pdo->prepare("DELETE FROM {$this->tablePrefix}core_profile_modules WHERE module_id = :id")
            ->execute([':id' => $moduleId]);
        $this->pdo->prepare(
            "DELETE FROM {$this->tablePrefix}core_relation_1m_records "
            . 'WHERE source_module_id = :src_id OR target_module_id = :tgt_id'
        )->execute([':src_id' => $moduleId, ':tgt_id' => $moduleId]);
        $this->pdo->prepare("DELETE FROM {$this->tablePrefix}core_filter_records WHERE module_id = :id")
            ->execute([':id' => $moduleId]);
        $this->pdo->prepare("DELETE FROM {$this->tablePrefix}core_field_records WHERE module_id = :id")
            ->execute([':id' => $moduleId]);
        $this->pdo->prepare("DELETE FROM {$this->tablePrefix}core_section_records WHERE module_id = :id")
            ->execute([':id' => $moduleId]);
        $this->pdo->prepare("DELETE FROM {$this->tablePrefix}core_module_records WHERE id = :id")
            ->execute([':id' => $moduleId]);
    }

    /**
     * @return array{0: PDO, 1: string, 2: string}
     */
    private function resolveMenuTarget(ModuleBasicInfoDto $basic): array
    {
        $tblPrefix = TierRegistry::extractTablePrefix(strtolower($basic->tableName));
        $targetTier = $tblPrefix !== null ? AppTier::tryFromPrefix($tblPrefix) : null;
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

        return FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
    }
}
