<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\ContextualOrderingService;
use App\Core\Engine\Application\Service\NestedSetTreeService;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Menu\Domain\Repository\MenuManagementRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/** SQL implementation of MenuManagementRepositoryInterface preserving ownership and Nested-Set coordinates. */
final readonly class SqlMenuManagementRepository implements MenuManagementRepositoryInterface
{
    public const string TABLE_NAME = 'p_core_menu_records';
    private const string SQL_UPDATE_OPEN = 'UPDATE `';

    public function __construct(private PDO $pdo)
    {
    }

    public function findItemsByTier(int $targetTierId): array
    {
        $colsSql = SqlMenuTierSyncBuilder::buildSelectColumnsSql($this->pdo, self::TABLE_NAME);
        $activeSql = $this->buildActiveFilterSql();
        $sql = "SELECT {$colsSql} FROM `" . self::TABLE_NAME
            . "` WHERE `target_tier_id` = :tier_id{$activeSql} ORDER BY `sort_order` ASC, `id` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':tier_id' => $targetTierId]);
        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findItemById(int $id): ?array
    {
        $colsSql = SqlMenuTierSyncBuilder::buildSelectColumnsSql($this->pdo, self::TABLE_NAME);
        $activeSql = $this->buildActiveFilterSql();
        $stmt = $this->pdo->prepare(
            "SELECT {$colsSql} FROM `" . self::TABLE_NAME . "` WHERE `id` = :id{$activeSql} LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findTierIdsByItemIds(array $ids): array
    {
        $cleanIds = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }
        try {
            $placeholders = [];
            $params = [];
            foreach ($cleanIds as $idx => $id) {
                $ph = ':id_' . $idx;
                $placeholders[] = $ph;
                $params[$ph] = $id;
            }
            $inSql = implode(', ', $placeholders);
            $activeSql = $this->buildActiveFilterSql();
            $sql = 'SELECT DISTINCT `target_tier_id` FROM `' . self::TABLE_NAME
                . "` WHERE `id` IN ({$inSql}){$activeSql} ORDER BY `target_tier_id` ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<int|string> $raw */
            $raw = $stmt->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_filter(
                array_map(static fn(int|string $v): int => (int) $v, $raw),
                static fn(int $v): bool => $v > 0
            ));
        } catch (PDOException $e) {
            error_log('SqlMenuManagementRepository tier lookup error: ' . $e->getMessage());

            return [];
        }
    }

    public function resolveModuleRouteUrl(string $moduleName): ?string
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `route_url` FROM `p_core_module_records` WHERE `name` = :name AND `special_access` != 3 LIMIT 1'
            );
            $stmt->execute([':name' => $moduleName]);
            $col = $stmt->fetchColumn();

            return is_string($col) && trim($col) !== '' ? trim($col) : null;
        } catch (PDOException $e) {
            error_log('SqlMenuManagementRepository module route lookup error: ' . $e->getMessage());

            return null;
        }
    }

    public function nextSortOrder(int $tierId, ?int $parentId): int
    {
        $parentClause = $parentId !== null ? '`parent_id` = :parent_id' : '`parent_id` IS NULL';
        $activeSql = $this->buildActiveFilterSql();
        $sql = 'SELECT COALESCE(MAX(`sort_order`), 0) AS max_sort FROM `' . self::TABLE_NAME . '` '
            . "WHERE `target_tier_id` = :tier_id AND {$parentClause}{$activeSql}";
        $stmt = $this->pdo->prepare($sql);
        $params = [':tier_id' => $tierId] + ($parentId !== null ? [':parent_id' => $parentId] : []);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (int) (is_array($row) ? ($row['max_sort'] ?? 0) : 0) + 1;
    }

    public function insertItem(array $fields): int
    {
        $parentId = isset($fields[':parent_id']) && (int) $fields[':parent_id'] > 0
            ? (int) $fields[':parent_id'] : null;
        $this->assertParentBelongsToTier($parentId, (int) ($fields[':target_tier_id'] ?? 1));

        $hasSfTheme = isset(SqlTableSchemaHelper::getTableColumns($this->pdo, self::TABLE_NAME)['storefront_theme_id']);
        $sfCol = $hasSfTheme ? '`storefront_theme_id`, ' : '';
        $sfParam = $hasSfTheme ? ':storefront_theme_id, ' : '';
        if (!$hasSfTheme) {
            unset($fields[':storefront_theme_id']);
        } elseif (!array_key_exists(':storefront_theme_id', $fields)) {
            $fields[':storefront_theme_id'] = null;
        }

        $sql = 'INSERT INTO `' . self::TABLE_NAME . '` ('
            . '`parent_id`, `target_tier_id`, `menu_location`, `language_code`, `association_key`, `is_home`, '
            . '`view_access`, `sort_mode`, `module_name`, `name`, `type`, `target_type`, `target_entity_id`, '
            . "`template_id`, {$sfCol}`sidebar_position`, `page_heading`, `show_page_heading`, `page_heading_tag`, "
            . '`show_in_menu`, `open_in_new_tab`, `meta_title`, `meta_description`, `meta_robots`, '
            . '`label`, `route_url`, `icon_class`, `sort_order`, `is_active`, `special_access`, '
            . '`created_by`, `owner`) VALUES ('
            . ':parent_id, :target_tier_id, :menu_location, :language_code, :association_key, :is_home, '
            . ':view_access, :sort_mode, :module_name, :name, :type, :target_type, :target_entity_id, '
            . ":template_id, {$sfParam}:sidebar_position, :page_heading, :show_page_heading, :page_heading_tag, "
            . ':show_in_menu, :open_in_new_tab, :meta_title, :meta_description, :meta_robots, '
            . ':label, :route_url, :icon_class, :sort_order, :is_active, :special_access, :created_by, :owner)';
        $this->pdo->prepare($sql)->execute($fields);

        return (int) $this->pdo->lastInsertId();
    }

    public function updateItem(int $id, array $fields): void
    {
        $parentId = isset($fields[':parent_id']) && (int) $fields[':parent_id'] > 0
            ? (int) $fields[':parent_id'] : null;
        $this->assertParentBelongsToTier($parentId, (int) ($fields[':target_tier_id'] ?? 1), $id);

        $hasSfTheme = isset(SqlTableSchemaHelper::getTableColumns($this->pdo, self::TABLE_NAME)['storefront_theme_id']);
        $sfSet = $hasSfTheme ? '`storefront_theme_id` = :storefront_theme_id, ' : '';
        if (!$hasSfTheme) {
            unset($fields[':storefront_theme_id']);
        } elseif (!array_key_exists(':storefront_theme_id', $fields)) {
            $fields[':storefront_theme_id'] = null;
        }

        $sql = self::SQL_UPDATE_OPEN . self::TABLE_NAME . '` SET '
            . '`parent_id` = :parent_id, `target_tier_id` = :target_tier_id, `menu_location` = :menu_location, '
            . '`language_code` = :language_code, `association_key` = :association_key, `is_home` = :is_home, '
            . '`view_access` = :view_access, `sort_mode` = :sort_mode, `module_name` = :module_name, '
            . '`name` = :name, `type` = :type, `target_type` = :target_type, `target_entity_id` = :target_entity_id, '
            . "`template_id` = :template_id, {$sfSet}`sidebar_position` = :sidebar_position, "
            . '`page_heading` = :page_heading, `show_page_heading` = :show_page_heading, '
            . '`page_heading_tag` = :page_heading_tag, `show_in_menu` = :show_in_menu, '
            . '`open_in_new_tab` = :open_in_new_tab, `meta_title` = :meta_title, '
            . '`meta_description` = :meta_description, `meta_robots` = :meta_robots, '
            . '`label` = :label, `route_url` = :route_url, `icon_class` = :icon_class, '
            . '`sort_order` = :sort_order, `is_active` = :is_active, `special_access` = :special_access, '
            . '`updated_at` = CURRENT_TIMESTAMP WHERE `id` = :id';
        $this->pdo->prepare($sql)->execute(array_merge($fields, [':id' => $id]));
    }

    public function deleteItemAndReassignChildren(int $id, ?int $parentId): bool
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $reassignSql = self::SQL_UPDATE_OPEN . self::TABLE_NAME
                . '` SET `parent_id` = :parent_id WHERE `parent_id` = :id';
            $this->pdo->prepare($reassignSql)->execute([':parent_id' => $parentId, ':id' => $id]);
            $deleted = $this->pdo->prepare('DELETE FROM `' . self::TABLE_NAME . '` WHERE `id` = :id')
                ->execute([':id' => $id]);
            if ($ownTx) {
                $this->pdo->commit();
            }

            return $deleted;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function reorderItems(array $items): void
    {
        $hierarchy = SqlMenuHierarchyValidator::fetchActiveHierarchyMap(
            $this->pdo,
            self::TABLE_NAME,
            $this->buildActiveFilterSql()
        );
        SqlMenuHierarchyValidator::validateReorderBatch($items, $hierarchy);

        $this->pdo->beginTransaction();
        try {
            $sql = self::SQL_UPDATE_OPEN . self::TABLE_NAME
                . '` SET `parent_id` = :parent_id, `sort_order` = :sort_order, '
                . '`updated_at` = CURRENT_TIMESTAMP WHERE `id` = :id';
            $stmt = $this->pdo->prepare($sql);
            foreach ($items as $item) {
                $parentId = isset($item['parent_id']) && (int) $item['parent_id'] > 0
                    ? (int) $item['parent_id'] : null;
                $stmt->execute([
                    ':parent_id'  => $parentId,
                    ':sort_order' => (int) ($item['sort_order'] ?? 0),
                    ':id'         => (int) $item['id'],
                ]);
            }
            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function findNeighbor(int $tierId, ?int $parentId, int $currSort, string $direction): ?array
    {
        $isUp = $direction === 'up';
        $operator = $isUp ? '<' : '>';
        $order = $isUp ? 'DESC' : 'ASC';
        $parentClause = $parentId !== null ? '`parent_id` = :parent_id' : '`parent_id` IS NULL';
        $activeSql = $this->buildActiveFilterSql();
        $sql = 'SELECT `id`, `sort_order` FROM `' . self::TABLE_NAME . '` '
            . "WHERE `target_tier_id` = :tier_id AND {$parentClause} "
            . "AND `sort_order` {$operator} :curr_sort{$activeSql} "
            . "ORDER BY `sort_order` {$order}, `id` {$order} LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $params = [':tier_id' => $tierId, ':curr_sort' => $currSort]
            + ($parentId !== null ? [':parent_id' => $parentId] : []);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function swapSortOrders(int $firstId, int $firstSort, int $secondId, int $secondSort): void
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare(
                self::SQL_UPDATE_OPEN . self::TABLE_NAME . '` SET `sort_order` = :s WHERE `id` = :id'
            );
            $stmt->execute([':s' => $firstSort, ':id' => $firstId]);
            $stmt->execute([':s' => $secondSort, ':id' => $secondId]);
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function rebuildTierTree(int $targetTierId): int
    {
        try {
            return (new NestedSetTreeService($this->pdo))
                ->rebuildTree(self::TABLE_NAME, ['target_tier_id' => $targetTierId], 'route_url');
        } catch (PDOException $e) {
            error_log('SqlMenuManagementRepository tree rebuild error: ' . $e->getMessage());

            return 0;
        }
    }

    public function compactTierOrdering(int $targetTierId, ?int $parentId = null): array
    {
        return (new ContextualOrderingService($this->pdo))
            ->compactGroupOrder(self::TABLE_NAME, ['target_tier_id' => $targetTierId, 'parent_id' => $parentId]);
    }

    public function syncTierPhysicalTable(int $tierId, ?int $deletedId = null): void
    {
        SqlMenuRepository::resetCache();
        $tierTable = SqlMenuTierSyncBuilder::TIER_TABLES[$tierId] ?? null;
        if ($tierTable === null) {
            return;
        }
        $quotedTierTable = SqlIdentifierValidator::quote($tierTable);
        try {
            if ($deletedId !== null) {
                $this->pdo->prepare("DELETE FROM {$quotedTierTable} WHERE `id` = :id")->execute([':id' => $deletedId]);
            }
            $cols = SqlMenuTierSyncBuilder::resolveSyncColumns($this->pdo, self::TABLE_NAME, $tierTable);
            if ($cols !== []) {
                $upsertSql = SqlMenuTierSyncBuilder::buildUpsertSyncSql(
                    $this->pdo,
                    self::TABLE_NAME,
                    $tierTable,
                    $cols
                );
                $this->pdo->prepare($upsertSql)->execute([':tier_id' => $tierId]);
            }
        } catch (PDOException $e) {
            error_log('SqlMenuManagementRepository tier sync error: ' . $e->getMessage());
        }
    }

    public function fetchTemplatesCatalog(int $targetTierId = 1): array
    {
        $prefix = match ($targetTierId) { 2 => 'h_', 3 => 'c_', 4 => 's_', default => 'p_' };
        $rows = $this->queryCatalogRows(
            'SELECT `id`, `name`, `code` AS `template_key`, `view_type` AS `target_type`, `layout_mode` '
            . "FROM `{$prefix}core_view_template_records` WHERE `is_active` = 1 AND `special_access` = 1 "
            . 'ORDER BY `id` ASC'
        );

        return ($rows !== [] || $targetTierId === 1)
            ? $rows : SqlMenuTierSyncBuilder::fetchRemoteTemplatesCatalog($targetTierId);
    }

    public function fetchModulesCatalog(): array
    {
        return $this->queryCatalogRows(
            'SELECT `id`, `name`, `label`, `route_url`, `icon_class`, `type`, `tier_id` '
            . 'FROM `p_core_module_records` WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY `label` ASC'
        );
    }

    public function fetchPicklistCatalog(string $picklistName): array
    {
        return $this->queryCatalogRows(
            'SELECT v.`value`, v.`label`, v.`color`, v.`icon_class` AS `icon` FROM `p_core_picklist_value_records` v '
            . 'INNER JOIN `p_core_picklist_records` p ON p.`id` = v.`picklist_id` '
            . 'WHERE p.`name` = :name AND v.`is_active` = 1 ORDER BY v.`sort_order` ASC, v.`id` ASC',
            [':name' => $picklistName]
        );
    }

    public function fetchLanguagesCatalog(): array
    {
        return $this->queryCatalogRows(
            'SELECT `code`, `name`, `native_name`, `flag_icon` FROM `p_core_language_records` '
            . 'WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY `is_default` DESC, `sort_order` ASC'
        );
    }

    private function assertParentBelongsToTier(?int $parentId, int $targetTierId, ?int $selfId = null): void
    {
        if ($parentId === null || $parentId <= 0) {
            return;
        }
        $hierarchy = SqlMenuHierarchyValidator::fetchActiveHierarchyMap(
            $this->pdo,
            self::TABLE_NAME,
            $this->buildActiveFilterSql()
        );
        SqlMenuHierarchyValidator::assertParentBelongsToTier($hierarchy, $parentId, $targetTierId, $selfId);
    }

    private function buildActiveFilterSql(string $tableName = self::TABLE_NAME): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);

        return ($cols === [] || isset($cols['special_access'])) ? ' AND `special_access` != 3' : '';
    }

    /** @param array<string, mixed> $params @return list<array<string, mixed>> */
    private function queryCatalogRows(string $sql, array $params = []): array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('SqlMenuManagementRepository catalog query error: ' . $e->getMessage());

            return [];
        }
    }
}
