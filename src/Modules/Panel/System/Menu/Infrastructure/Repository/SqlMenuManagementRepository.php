<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\ContextualOrderingService;
use App\Core\Engine\Application\Service\NestedSetTreeService;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuManagementRepositoryInterface;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;

/** SQL implementation of MenuManagementRepositoryInterface preserving ownership and Nested-Set coordinates. */
final readonly class SqlMenuManagementRepository implements MenuManagementRepositoryInterface
{
    public const string TABLE_NAME = AppTier::PREFIX_PANEL . 'core_menu_records';
    private const string SQL_UPDATE_OPEN = 'UPDATE ';

    private AppTier $activeTier;
    private string $menuTable;
    private string $quotedMenuTable;

    public function __construct(private PDO $pdo, ?AppTier $activeTier = null)
    {
        $this->activeTier = $activeTier ?? (new TierPrefixResolver(pdo: $pdo))->resolveTier();
        $this->menuTable = $this->activeTier->menuTable();
        $this->quotedMenuTable = SqlIdentifierValidator::quote($this->menuTable);
    }

    public function getActiveTier(): AppTier
    {
        return $this->activeTier;
    }
    public function getMenuTable(): string
    {
        return $this->menuTable;
    }

    public function findItemsByTier(int $targetTierId): array
    {
        $colsSql = SqlMenuTierSyncBuilder::buildSelectColumnsSql($this->pdo, $this->menuTable);
        $activeSql = $this->buildActiveFilterSql();
        $sql = "SELECT {$colsSql} FROM {$this->quotedMenuTable}"
            . " WHERE `target_tier_id` = :tier_id{$activeSql} ORDER BY `sort_order` ASC, `id` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':tier_id' => $targetTierId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findItemById(int $id): ?array
    {
        $colsSql = SqlMenuTierSyncBuilder::buildSelectColumnsSql($this->pdo, $this->menuTable);
        $activeSql = $this->buildActiveFilterSql();
        $stmt = $this->pdo->prepare(
            "SELECT {$colsSql} FROM {$this->quotedMenuTable} WHERE `id` = :id{$activeSql} LIMIT 1"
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
            [$placeholders, $params] = [[], []];
            foreach ($cleanIds as $idx => $id) {
                $placeholders[] = ':id_' . $idx;
                $params[':id_' . $idx] = $id;
            }
            $inSql = implode(', ', $placeholders);
            $sql = "SELECT DISTINCT `target_tier_id` FROM {$this->quotedMenuTable}"
                . " WHERE `id` IN ({$inSql})" . $this->buildActiveFilterSql() . ' ORDER BY `target_tier_id` ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<int|string> $raw */
            $raw = $stmt->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_filter(
                array_map(static fn(int|string $v): int => (int) $v, $raw), static fn(int $v): bool => $v > 0
            ));
        } catch (PDOException $e) {
            error_log('SqlMenuManagementRepository tier lookup error: ' . $e->getMessage());

            return [];
        }
    }

    public function resolveModuleRouteUrl(string $moduleName): ?string
    {
        $modTable = SqlIdentifierValidator::quote($this->activeTier->coreTable('module_records'));
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `route_url` FROM {$modTable} WHERE `name` = :name AND `special_access` != 3 LIMIT 1"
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
        $sql = "SELECT COALESCE(MAX(`sort_order`), 0) AS max_sort FROM {$this->quotedMenuTable} "
            . "WHERE `target_tier_id` = :tier_id AND {$parentClause}{$activeSql}";
        $stmt = $this->pdo->prepare($sql);
        $params = [':tier_id' => $tierId] + ($parentId !== null ? [':parent_id' => $parentId] : []);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (int) (is_array($row) ? ($row['max_sort'] ?? 0) : 0) + 1;
    }

    public function insertItem(array $fields): int
    {
        $targetTierId = (int) ($fields[':target_tier_id'] ?? $this->activeTier->tierId());
        $this->assertTargetTierMatchesActiveNode($targetTierId);
        $parentId = isset($fields[':parent_id']) && (int) $fields[':parent_id'] > 0
            ? (int) $fields[':parent_id'] : null;
        $this->assertParentBelongsToTier($parentId, $targetTierId);
        $mut = SqlMenuTierSyncBuilder::prepareMutationSql($this->pdo, $this->menuTable, $fields);
        $this->pdo->prepare($mut['sql'])->execute($mut['params']);
        SqlMenuRepository::bumpCacheEpoch();

        return (int) $this->pdo->lastInsertId();
    }

    public function updateItem(int $id, array $fields): void
    {
        $targetTierId = (int) ($fields[':target_tier_id'] ?? $this->activeTier->tierId());
        $this->assertTargetTierMatchesActiveNode($targetTierId);
        $parentId = isset($fields[':parent_id']) && (int) $fields[':parent_id'] > 0
            ? (int) $fields[':parent_id'] : null;
        $this->assertParentBelongsToTier($parentId, $targetTierId, $id);
        $mut = SqlMenuTierSyncBuilder::prepareMutationSql($this->pdo, $this->menuTable, $fields, $id);
        $this->pdo->prepare($mut['sql'])->execute($mut['params']);
        SqlMenuRepository::bumpCacheEpoch();
    }

    public function deleteItemAndReassignChildren(int $id, ?int $parentId): bool
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $reassignSql = self::SQL_UPDATE_OPEN . $this->quotedMenuTable
                . ' SET `parent_id` = :parent_id WHERE `parent_id` = :id';
            $this->pdo->prepare($reassignSql)->execute([':parent_id' => $parentId, ':id' => $id]);
            $deleted = $this->pdo->prepare("DELETE FROM {$this->quotedMenuTable} WHERE `id` = :id")
                ->execute([':id' => $id]);
            if ($ownTx) {
                $this->pdo->commit();
            }
            SqlMenuRepository::bumpCacheEpoch();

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
            $this->pdo, $this->menuTable, $this->buildActiveFilterSql()
        );
        SqlMenuHierarchyValidator::validateReorderBatch($items, $hierarchy);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                self::SQL_UPDATE_OPEN . $this->quotedMenuTable
                . ' SET `parent_id` = :parent_id, `sort_order` = :sort_order, '
                . '`updated_at` = CURRENT_TIMESTAMP WHERE `id` = :id'
            );
            foreach ($items as $item) {
                $parentId = isset($item['parent_id']) && (int) $item['parent_id'] > 0 ? (int) $item['parent_id'] : null;
                $stmt->execute([
                    ':parent_id' => $parentId, ':sort_order' => (int) ($item['sort_order'] ?? 0),
                    ':id' => (int) $item['id'],
                ]);
            }
            $this->pdo->commit();
            SqlMenuRepository::bumpCacheEpoch();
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
        $sql = "SELECT `id`, `sort_order` FROM {$this->quotedMenuTable} "
            . "WHERE `target_tier_id` = :tier_id AND {$parentClause} "
            . "AND `sort_order` {$operator} :curr_sort" . $this->buildActiveFilterSql() . ' '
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
                self::SQL_UPDATE_OPEN . $this->quotedMenuTable . ' SET `sort_order` = :s WHERE `id` = :id'
            );
            $stmt->execute([':s' => $firstSort, ':id' => $firstId]);
            $stmt->execute([':s' => $secondSort, ':id' => $secondId]);
            if ($ownTx) {
                $this->pdo->commit();
            }
            SqlMenuRepository::bumpCacheEpoch();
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
                ->rebuildTree($this->menuTable, ['target_tier_id' => $targetTierId], 'route_url');
        } catch (PDOException $e) {
            error_log('SqlMenuManagementRepository tree rebuild error: ' . $e->getMessage());
            return 0;
        }
    }
    public function compactTierOrdering(int $targetTierId, ?int $parentId = null): array
    {
        return (new ContextualOrderingService($this->pdo))
            ->compactGroupOrder($this->menuTable, ['target_tier_id' => $targetTierId, 'parent_id' => $parentId]);
    }

    public function syncTierPhysicalTable(int $tierId, ?int $deletedId = null): void
    {
        SqlMenuRepository::resetCache();
        if (!$this->activeTier->supportsMultiTierManagement()) {
            return;
        }
        $tierTable = SqlMenuTierSyncBuilder::resolveTierMenuTable($tierId);
        if ($tierTable === null) {
            return;
        }
        $quotedTierTable = SqlIdentifierValidator::quote($tierTable);
        try {
            if ($deletedId !== null) {
                $this->pdo->prepare("DELETE FROM {$quotedTierTable} WHERE `id` = :id")->execute([':id' => $deletedId]);
            }
            $cols = SqlMenuTierSyncBuilder::resolveSyncColumns($this->pdo, $this->menuTable, $tierTable);
            if ($cols !== []) {
                $upsertSql = SqlMenuTierSyncBuilder::buildUpsertSyncSql(
                    $this->pdo, $this->menuTable, $tierTable, $cols
                );
                $this->pdo->prepare($upsertSql)->execute([':tier_id' => $tierId]);
            }
        } catch (PDOException $e) {
            error_log('SqlMenuManagementRepository tier sync error: ' . $e->getMessage());
        }
    }

    public function fetchTemplatesCatalog(int $targetTierId = 1): array
    {
        $targetTier = AppTier::tryFromTierId($targetTierId) ?? $this->activeTier;
        $tplTable = SqlIdentifierValidator::quote($targetTier->coreTable('view_template_records'));
        $rows = $this->queryCatalogRows(
            'SELECT `id`, `name`, `code` AS `template_key`, `view_type` AS `target_type`, `layout_mode` '
            . "FROM {$tplTable} WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY `id` ASC"
        );
        $isLocal = $targetTierId === $this->activeTier->tierId() || !$this->activeTier->supportsMultiTierManagement();

        return ($rows !== [] || $isLocal) ? $rows : SqlMenuTierSyncBuilder::fetchRemoteTemplatesCatalog($targetTierId);
    }

    public function fetchModulesCatalog(): array
    {
        $modTable = SqlIdentifierValidator::quote($this->activeTier->coreTable('module_records'));
        return $this->queryCatalogRows(
            'SELECT `id`, `name`, `label`, `route_url`, `icon_class`, `type`, `tier_id` '
            . "FROM {$modTable} WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY `label` ASC"
        );
    }
    public function fetchPicklistCatalog(string $picklistName): array
    {
        $pkTable = SqlIdentifierValidator::quote($this->activeTier->coreTable('picklist_records'));
        $pkvTable = SqlIdentifierValidator::quote($this->activeTier->coreTable('picklist_value_records'));
        return $this->queryCatalogRows(
            'SELECT v.`value`, v.`label`, v.`color`, v.`icon_class` AS `icon` '
            . "FROM {$pkvTable} v INNER JOIN {$pkTable} p ON p.`id` = v.`picklist_id` "
            . 'WHERE p.`name` = :name AND v.`is_active` = 1 ORDER BY v.`sort_order` ASC, v.`id` ASC',
            [':name' => $picklistName]
        );
    }
    public function fetchLanguagesCatalog(): array
    {
        $langTable = SqlIdentifierValidator::quote($this->activeTier->coreTable('language_records'));
        return $this->queryCatalogRows(
            "SELECT `code`, `name`, `native_name`, `flag_icon` FROM {$langTable} "
            . 'WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY `is_default` DESC, `sort_order` ASC'
        );
    }

    private function assertTargetTierMatchesActiveNode(int $targetTierId): void
    {
        if (!$this->activeTier->supportsMultiTierManagement() && $targetTierId !== $this->activeTier->tierId()) {
            throw new InvalidArgumentException('Cannot persist cross-tier menu record on a standalone workload node.');
        }
    }

    private function assertParentBelongsToTier(?int $parentId, int $targetTierId, ?int $selfId = null): void
    {
        if ($parentId === null || $parentId <= 0) {
            return;
        }
        $hierarchy = SqlMenuHierarchyValidator::fetchActiveHierarchyMap(
            $this->pdo, $this->menuTable, $this->buildActiveFilterSql()
        );
        SqlMenuHierarchyValidator::assertParentBelongsToTier($hierarchy, $parentId, $targetTierId, $selfId);
    }

    private function buildActiveFilterSql(?string $tableName = null): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName ?? $this->menuTable);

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
