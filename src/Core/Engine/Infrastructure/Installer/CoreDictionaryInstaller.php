<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Installer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Declarative installer for global core baseline picklists and picklist values.
 *
 * Replaces monolithic 09_picklists.sql and 10_picklist_values.sql with versioned PHP definitions.
 *
 * @package App\Core\Engine\Infrastructure\Installer
 */
final readonly class CoreDictionaryInstaller
{
    private string $tablePrefix;

    /**
     * CoreDictionaryInstaller constructor.
     *
     * @param string|null $tablePrefix Database table prefix.
     */
    public function __construct(
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Returns declarative list of baseline core picklists and their initial values.
     *
     * @return list<array{id: int, module_id: int, name: string, label: string, desc: string, values: list<mixed>}>
     */
    public function getCorePicklists(): array
    {
        return [
            [
                'id' => 1, 'module_id' => 1, 'name' => 'module_type', 'label' => 'Module Type',
                'desc' => 'System module types',
                'values' => [
                    ['id' => 101, 'value' => 'crud', 'label' => 'Standard CRUD', 'sort' => 10, 'is_default' => 1],
                    ['id' => 102, 'value' => 'dynamic', 'label' => 'Dynamic Engine', 'sort' => 20],
                    ['id' => 103, 'value' => 'log', 'label' => 'Audit & Log', 'sort' => 30],
                ],
            ],
            [
                'id' => 2, 'module_id' => 16, 'name' => 'user_status', 'label' => 'User Status',
                'desc' => 'User account statuses',
                'values' => [
                    ['id' => 201, 'value' => 'active', 'label' => 'Active', 'sort' => 10, 'is_default' => 1],
                    ['id' => 202, 'value' => 'inactive', 'label' => 'Inactive', 'sort' => 20],
                    ['id' => 203, 'value' => 'blocked', 'label' => 'Blocked', 'sort' => 30],
                ],
            ],
            [
                'id' => 3, 'module_id' => 11, 'name' => 'filter_scope', 'label' => 'Filter Scope',
                'desc' => 'Filter visibility scope',
                'values' => [
                    ['id' => 301, 'value' => 'public', 'label' => 'Public', 'sort' => 10, 'is_default' => 1],
                    ['id' => 302, 'value' => 'private', 'label' => 'Private', 'sort' => 20],
                    ['id' => 303, 'value' => 'shared', 'label' => 'Shared', 'sort' => 30],
                ],
            ],
            [
                'id' => 4, 'module_id' => 2, 'name' => 'menu_type', 'label' => 'Menu Item Type',
                'desc' => 'Navigation tree item types',
                'values' => [
                    ['id' => 401, 'value' => 'module', 'label' => 'Module Route', 'sort' => 10, 'is_default' => 1],
                    ['id' => 402, 'value' => 'link', 'label' => 'External Link', 'sort' => 20],
                    ['id' => 403, 'value' => 'separator', 'label' => 'Separator', 'sort' => 30],
                ],
            ],
            [
                'id' => 7, 'module_id' => 11, 'name' => 'sort_order_direction', 'label' => 'Sort Direction',
                'desc' => 'Default record sort direction',
                'values' => [
                    ['id' => 701, 'value' => 'ASC', 'label' => 'Ascending (A-Z)', 'sort' => 10],
                    ['id' => 702, 'value' => 'DESC', 'label' => 'Descending (Z-A)', 'sort' => 20, 'is_default' => 1],
                ],
            ],
            [
                'id' => 8, 'module_id' => 16, 'name' => 'user_locale', 'label' => 'User Language',
                'desc' => 'Default user interface language',
                'values' => [
                    ['id' => 801, 'value' => 'en', 'label' => 'English', 'sort' => 10, 'is_default' => 1],
                    ['id' => 802, 'value' => 'pl', 'label' => 'Polish', 'sort' => 20],
                ],
            ],
            [
                'id' => 50, 'module_id' => 38, 'name' => 'gender', 'label' => 'Gender',
                'desc' => 'Contact gender selection dictionary',
                'values' => [
                    ['id' => 5001, 'value' => 'male', 'label' => 'Male', 'sort' => 10],
                    ['id' => 5002, 'value' => 'female', 'label' => 'Female', 'sort' => 20],
                    ['id' => 5003, 'value' => 'other', 'label' => 'Other / Not specified', 'sort' => 30],
                ],
            ],
            [
                'id' => 51, 'module_id' => 39, 'name' => 'company_status', 'label' => 'Company Status',
                'desc' => 'Business relationship status with company',
                'values' => [
                    ['id' => 5101, 'value' => 'prospect', 'label' => 'Prospect', 'sort' => 10],
                    ['id' => 5102, 'value' => 'active', 'label' => 'Active Customer', 'sort' => 20, 'is_default' => 1],
                    ['id' => 5103, 'value' => 'inactive', 'label' => 'Inactive', 'sort' => 30],
                ],
            ],
            [
                'id' => 80, 'module_id' => 1, 'name' => 'record_status', 'label' => 'Special Access',
                'desc' => 'Public access level for records in the system',
                'values' => [
                    ['id' => 8001, 'value' => 'active', 'label' => 'Active', 'sort' => 10, 'is_default' => 1],
                    ['id' => 8002, 'value' => 'archived', 'label' => 'Archived', 'sort' => 20],
                    ['id' => 8003, 'value' => 'deleted', 'label' => 'Deleted', 'sort' => 30],
                ],
            ],
            [
                'id' => 161, 'module_id' => 82, 'name' => 'record_active_status', 'label' => 'Record Active Status',
                'desc' => 'Standard active/inactive status dictionary',
                'values' => [
                    ['id' => 16101, 'value' => '1', 'label' => 'Active', 'sort' => 10, 'is_default' => 1],
                    ['id' => 16102, 'value' => '0', 'label' => 'Inactive', 'sort' => 20],
                ],
            ],
        ];
    }

    /**
     * Installs or updates baseline core picklists and their values into database.
     *
     * @param PDO $pdo Active PDO database connection.
     * @return int Number of successfully processed picklists.
     */
    public function install(PDO $pdo): int
    {
        $picklistTable = "{$this->tablePrefix}core_picklist_records";
        $valueTable = "{$this->tablePrefix}core_picklist_value_records";

        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        $upsertPicklistSql = $isSqlite
            ? "INSERT INTO `{$picklistTable}` (`id`, `module_id`, `name`, `label`, `description`, "
                . "`is_active`, `is_system`, `created_by`, `owner`) "
                . "VALUES (:id, :mid, :name, :label, :desc, 1, 1, 1, 1) "
                . "ON CONFLICT(`id`) DO UPDATE SET `label` = excluded.`label`, `description` = excluded.`description`"
            : "INSERT INTO `{$picklistTable}` (`id`, `module_id`, `name`, `label`, `description`, "
                . "`is_active`, `is_system`, `created_by`, `owner`) "
                . "VALUES (:id, :mid, :name, :label, :desc, 1, 1, 1, 1) "
                . "ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`)";

        $upsertValueSql = $isSqlite
            ? "INSERT INTO `{$valueTable}` (`id`, `picklist_id`, `value`, `label`, `sort_order`, "
                . "`is_default`, `is_active`, `is_system`, `created_by`, `owner`) "
                . "VALUES (:id, :pid, :val, :label, :sort, :def, 1, 1, 1, 1) "
                . "ON CONFLICT(`id`) DO UPDATE SET `label` = excluded.`label`, `sort_order` = excluded.`sort_order`"
            : "INSERT INTO `{$valueTable}` (`id`, `picklist_id`, `value`, `label`, `sort_order`, "
                . "`is_default`, `is_active`, `is_system`, `created_by`, `owner`) "
                . "VALUES (:id, :pid, :val, :label, :sort, :def, 1, 1, 1, 1) "
                . "ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`)";

        $pStmt = $pdo->prepare($upsertPicklistSql);
        $vStmt = $pdo->prepare($upsertValueSql);

        $count = 0;
        foreach ($this->getCorePicklists() as $picklist) {
            $pStmt->execute([
                ':id' => $picklist['id'],
                ':mid' => $picklist['module_id'],
                ':name' => $picklist['name'],
                ':label' => $picklist['label'],
                ':desc' => $picklist['desc'],
            ]);

            foreach ($picklist['values'] as $val) {
                $vStmt->execute([
                    ':id' => $val['id'],
                    ':pid' => $picklist['id'],
                    ':val' => $val['value'],
                    ':label' => $val['label'],
                    ':sort' => $val['sort'],
                    ':def' => $val['is_default'] ?? 0,
                ]);
            }
            $count++;
        }

        return $count;
    }
}
