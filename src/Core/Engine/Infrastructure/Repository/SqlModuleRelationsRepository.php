<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\ModuleRelationsRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use Exception;

/**
 * SQL persistence implementation of ModuleRelationsRepositoryInterface.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlModuleRelationsRepository implements ModuleRelationsRepositoryInterface
{
    private const string WHERE_ID_MODULE = 'WHERE `id` = :id AND `module_id` = :module_id';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * {@inheritdoc}
     */
    public function listFilters(int $moduleId): array
    {
        $sql = 'SELECT f.`id`, f.`module_id`, f.`name`, f.`label`, f.`visible_fields`, ' .
               'f.`default_sort`, f.`default_order`, f.`per_page`, f.`is_default`, f.`is_system`, ' .
               'f.`scope`, f.`created_at`, f.`updated_at` ' .
               "FROM `{$this->tablePrefix}core_filter_records` f " .
               'WHERE f.`module_id` = :module_id ' .
               'ORDER BY f.`is_default` DESC, f.`name` ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':module_id' => $moduleId]);
            /** @var array<int, array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlModuleRelationsRepository] listFilters error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function findFilter(int $moduleId, int $filterId): ?array
    {
        $sql = "SELECT `id`, `is_system` FROM `{$this->tablePrefix}core_filter_records` " .
               self::WHERE_ID_MODULE;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $filterId, ':module_id' => $moduleId]);
            /** @var array{id: int|string, is_system: int|bool}|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? $row : null;
        } catch (Exception $e) {
            error_log('[SqlModuleRelationsRepository] findFilter error: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function deleteFilter(int $moduleId, int $filterId): bool
    {
        $sql = "DELETE FROM `{$this->tablePrefix}core_filter_records` " .
               self::WHERE_ID_MODULE;

        try {
            $deleteStmt = $this->pdo->prepare($sql);

            return $deleteStmt->execute([':id' => $filterId, ':module_id' => $moduleId]);
        } catch (\PDOException $e) {
            error_log('[SqlModuleRelationsRepository] deleteFilter error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function availableFilters(int $moduleId): array
    {
        $sql = 'SELECT f.`id`, f.`name`, f.`label` ' .
               "FROM `{$this->tablePrefix}core_filter_records` f " .
               'WHERE f.`module_id` = :module_id ' .
               'ORDER BY f.`name` ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':module_id' => $moduleId]);
            /** @var array<int, array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlModuleRelationsRepository] availableFilters error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function availablePicklists(int $moduleId): array
    {
        $sql = 'SELECT p.`id`, p.`name`, p.`label` ' .
               "FROM `{$this->tablePrefix}core_picklist_records` p " .
               'WHERE p.`is_active` = 1 AND (p.`module_id` = :module_id OR p.`module_id` IS NULL) ' .
               'ORDER BY p.`label` ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':module_id' => $moduleId]);
            /** @var array<int, array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlModuleRelationsRepository] availablePicklists error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function listPicklists(int $moduleId): array
    {
        $sql = 'SELECT p.`id`, p.`module_id`, p.`name`, p.`label`, p.`description`, ' .
               'p.`is_active`, p.`is_system`, p.`created_at`, p.`updated_at`, ' .
               'COUNT(v.`id`) AS `values_count` ' .
               "FROM `{$this->tablePrefix}core_picklist_records` p " .
               "LEFT JOIN `{$this->tablePrefix}core_picklist_value_records` v ON v.`picklist_id` = p.`id` " .
               'WHERE p.`module_id` = :module_id ' .
               'GROUP BY p.`id` ' .
               'ORDER BY p.`name` ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':module_id' => $moduleId]);
            /** @var array<int, array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlModuleRelationsRepository] listPicklists error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function findPicklist(int $moduleId, int $picklistId): ?array
    {
        $sql = "SELECT `id`, `is_system` FROM `{$this->tablePrefix}core_picklist_records` " .
               self::WHERE_ID_MODULE;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $picklistId, ':module_id' => $moduleId]);
            /** @var array{id: int|string, is_system: int|bool}|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? $row : null;
        } catch (Exception $e) {
            error_log('[SqlModuleRelationsRepository] findPicklist error: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function deletePicklist(int $moduleId, int $picklistId): bool
    {
        $sql = "DELETE FROM `{$this->tablePrefix}core_picklist_records` " .
               self::WHERE_ID_MODULE;

        try {
            $deleteStmt = $this->pdo->prepare($sql);

            return $deleteStmt->execute([':id' => $picklistId, ':module_id' => $moduleId]);
        } catch (\PDOException $e) {
            error_log('[SqlModuleRelationsRepository] deletePicklist error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function listGridRelations(?int $moduleId = null, ?int $widgetId = null): array
    {
        $sql = 'SELECT rg.`id`, rg.`name`, rg.`label`, rg.`module_id`, ' .
               'rg.`widget_id`, rg.`pos_x`, rg.`pos_y`, rg.`width`, rg.`height`, ' .
               'rg.`is_locked`, rg.`widget_params`, rg.`is_active`, rg.`sort_order`, ' .
               'rg.`special_access`, ' .
               'm.`name` AS `module_name`, m.`label` AS `module_label`, m.`icon_class` AS `module_icon`, ' .
               'w.`name` AS `widget_name`, w.`label` AS `widget_label`, w.`category` AS `widget_category` ' .
               "FROM `{$this->tablePrefix}core_relation_grid_records` rg " .
               "LEFT JOIN `{$this->tablePrefix}core_module_records` m ON m.`id` = rg.`module_id` " .
               "LEFT JOIN `{$this->tablePrefix}core_widget_records` w ON w.`id` = rg.`widget_id` " .
               'WHERE 1 = 1 ';

        $params = [];
        if ($moduleId !== null && $moduleId > 0) {
            $sql .= 'AND rg.`module_id` = :module_id ';
            $params[':module_id'] = $moduleId;
        }

        if ($widgetId !== null && $widgetId > 0) {
            $sql .= 'AND rg.`widget_id` = :widget_id ';
            $params[':widget_id'] = $widgetId;
        }

        $sql .= 'ORDER BY rg.`sort_order` ASC, rg.`pos_y` ASC, rg.`pos_x` ASC, rg.`id` ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var array<int, array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlModuleRelationsRepository] listGridRelations error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function findGridRelation(int $relationId): ?array
    {
        $sql = "SELECT `id`, `module_id` FROM `{$this->tablePrefix}core_relation_grid_records` WHERE `id` = :id";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $relationId]);
            /** @var array{id: int|string, module_id: int|string}|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? $row : null;
        } catch (Exception $e) {
            error_log('[SqlModuleRelationsRepository] findGridRelation error: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function deleteGridRelation(int $relationId): bool
    {
        $sql = "DELETE FROM `{$this->tablePrefix}core_relation_grid_records` WHERE `id` = :id";

        try {
            $deleteStmt = $this->pdo->prepare($sql);

            return $deleteStmt->execute([':id' => $relationId]);
        } catch (\PDOException $e) {
            error_log('[SqlModuleRelationsRepository] deleteGridRelation error: ' . $e->getMessage());

            return false;
        }
    }
}
