<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Module\Domain\Repository\ModuleMenuRegistrationRepositoryInterface;
use PDO;

/**
 * SQL implementation of ModuleMenuRegistrationRepositoryInterface managing `*_core_menu_records`.
 */
final readonly class SqlModuleMenuRegistrationRepository implements ModuleMenuRegistrationRepositoryInterface
{
    private const string COL_MODULE_NAME = 'module_name';
    private const string COL_APP_PROFILE = 'app_profile';
    private const string COL_TARGET_TIER_ID = 'target_tier_id';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function menuTableExists(string $table): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $table);
    }

    public function findExistingMenuItemId(string $table, string $moduleName, string $routeUrl): ?int
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_MODULE_NAME)) {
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

    public function findMenuItemById(string $table, int $existingId): ?array
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $fetchStmt = $this->pdo->prepare(
            "SELECT `parent_id`, `label`, `sort_order` FROM {$quotedTable} WHERE `id` = :id"
        );
        $fetchStmt->execute([':id' => $existingId]);
        $row = $fetchStmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function updateMenuItem(string $table, int $existingId, array $data): void
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasModuleCol = SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_MODULE_NAME);
        $hasProfileCol = SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_APP_PROFILE);
        $profileClause = $hasProfileCol ? ', `app_profile` = :app_profile' : '';
        $modClause = $hasModuleCol ? ', `module_name` = :module_name' : '';
        $updateSql = "UPDATE {$quotedTable} SET `parent_id` = :parent_id, `label` = :label, "
            . "`icon_class` = :icon_class, `sort_order` = :sort_order{$profileClause}{$modClause}, `is_active` = 1 "
            . 'WHERE `id` = :id';
        $params = [
            ':parent_id' => $data['parent_id'],
            ':label' => $data['label'],
            ':icon_class' => $data['icon_class'],
            ':sort_order' => $data['sort_order'],
            ':id' => $existingId,
        ];
        if ($hasProfileCol) {
            $params[':app_profile'] = $data['app_profile'];
        }
        if ($hasModuleCol) {
            $params[':module_name'] = $data['module_name'];
        }
        $this->pdo->prepare($updateSql)->execute($params);
    }

    public function insertMenuItem(string $table, array $data): void
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        [$extraCols, $extraVals, $extraParams] = $this->buildOptionalMenuColumns(
            $table,
            $data['app_profile'],
            $data['module_name'],
            $data['target_tier_id']
        );
        $insertSql = "INSERT INTO {$quotedTable} ("
            . '`parent_id`, `type`, `label`, `route_url`, `icon_class`, `sort_order`, `is_active`'
            . "{$extraCols}, `created_by`, `owner`) VALUES (:parent_id, 'view', :label, :route_url, "
            . ":icon_class, :sort_order, 1{$extraVals}, :created_by, :owner)";
        $params = [
            ':parent_id' => $data['parent_id'],
            ':label' => $data['label'],
            ':route_url' => $data['route_url'],
            ':icon_class' => $data['icon_class'],
            ':sort_order' => $data['sort_order'],
            ':created_by' => $data['user_id'],
            ':owner' => $data['user_id'],
        ] + $extraParams;
        $this->pdo->prepare($insertSql)->execute($params);
    }

    public function findOrInsertParentMenuGroup(string $table, array $groupSpec): int
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasModuleCol = SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_MODULE_NAME);
        $modClause = $hasModuleCol ? ' OR `module_name` = :mod_key' : '';
        $findSql = "SELECT `id` FROM {$quotedTable} WHERE (`parent_id` IS NULL OR `type` = 'group') "
            . "AND (LOWER(`label`) = LOWER(:label) OR LOWER(`label`) = LOWER(:key){$modClause}) LIMIT 1";
        $findStmt = $this->pdo->prepare($findSql);
        $findParams = [':label' => $groupSpec['parent_label'], ':key' => $groupSpec['parent_key']];
        if ($hasModuleCol) {
            $findParams[':mod_key'] = 'group_' . $groupSpec['parent_key'];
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

        [$extraCols, $extraVals, $extraParams] = $this->buildOptionalMenuColumns(
            $table,
            $groupSpec['app_profile'],
            'group_' . $groupSpec['parent_key'],
            $groupSpec['target_tier_id']
        );
        $insertStmt = $this->pdo->prepare(
            "INSERT INTO {$quotedTable} (`parent_id`, `type`, `label`, `route_url`, `icon_class`, `sort_order`, "
            . "`is_active`{$extraCols}, `created_by`, `owner`) VALUES (:parent_id, 'group', :label, NULL, "
            . ":icon_class, :sort_order, 1{$extraVals}, :created_by, :owner)"
        );
        $params = [
            ':parent_id' => $rootId !== false ? (int) $rootId : null,
            ':label' => $groupSpec['parent_label'],
            ':icon_class' => $groupSpec['parent_icon'],
            ':sort_order' => $groupSpec['parent_sort'],
            ':created_by' => $groupSpec['user_id'],
            ':owner' => $groupSpec['user_id'],
        ] + $extraParams;
        $insertStmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, int|string>}
     */
    private function buildOptionalMenuColumns(
        string $table,
        string $appProfile,
        string $moduleName,
        int $targetTierId,
    ): array {
        $cols = '';
        $vals = '';
        $params = [];
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_APP_PROFILE)) {
            $cols .= ', `app_profile`';
            $vals .= ', :app_profile';
            $params[':app_profile'] = $appProfile;
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_MODULE_NAME)) {
            $cols .= ', `module_name`';
            $vals .= ', :module_name';
            $params[':module_name'] = $moduleName;
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_TARGET_TIER_ID)) {
            $cols .= ', `target_tier_id`';
            $vals .= ', :target_tier_id';
            $params[':target_tier_id'] = $targetTierId;
        }

        return [$cols, $vals, $params];
    }
}
