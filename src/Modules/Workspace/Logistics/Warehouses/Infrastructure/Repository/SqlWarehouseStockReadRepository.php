<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Repository\WarehouseStockReadRepositoryInterface;
use App\Modules\Workspace\Logistics\Warehouses\Domain\ValueObject\StockItemDelta;
use PDO;

/**
 * Read-side SQL query repository for item-level warehouse tree rollups and warehouse 360° stock listings.
 */
final readonly class SqlWarehouseStockReadRepository implements WarehouseStockReadRepositoryInterface
{
    private const array ALLOWED_SORT_COLS = [
        'item_name'      => 'cat.`item_name`',
        'stock_quantity' => 'agg.`stock_quantity`',
        'accepted_net'   => 'agg.`accepted_net`',
        'reserved_net'   => 'agg.`reserved_net`',
    ];

    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $raw = $tablePrefix ?? AppTier::workspace()->prefix();
        $this->prefix = TierRegistry::isValidPrefix($raw) ? $raw : AppTier::workspace()->prefix();
    }

    public function resolveStorefrontWarehouseStockQuantity(CatalogStockItemType $itemType, int $itemId): ?int
    {
        $stockRaw = $this->prefix . 'mod_warehouse_stock_records';
        $whRaw = $this->prefix . 'mod_warehouses_records';
        if ($itemId <= 0 || !$this->tablesExist([$stockRaw, $whRaw])) {
            return null;
        }
        $stockTbl = SqlIdentifierValidator::quote($stockRaw);
        $whTbl = SqlIdentifierValidator::quote($whRaw);
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(s.`id`) AS `cnt`, "
            . "COALESCE(SUM(CASE WHEN w.`special_access` = 1 AND w.`warehouse_status` = 'active' "
            . "AND w.`feeds_cms_storefront` = 1 THEN s.`stock_quantity` ELSE 0 END), 0) AS `cms_qty` "
            . "FROM {$stockTbl} s JOIN {$whTbl} w ON w.`id` = s.`warehouse_id` "
            . "WHERE s.`item_type` = :type AND s.`item_id` = :id"
        );
        $stmt->execute([':type' => $itemType->value, ':id' => $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) ($row['cnt'] ?? 0) === 0) {
            return null;
        }

        return max(0, (int) floor((float) ($row['cms_qty'] ?? 0.0)));
    }

    public function fetchActiveWarehouseSecurityRows(): array
    {
        $whRaw = $this->prefix . 'mod_warehouses_records';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $whRaw)) {
            return [];
        }
        $whTbl = SqlIdentifierValidator::quote($whRaw);
        /** @var list<array<string, mixed>> $rows */
        $rows = array_values($this->pdo->query(
            "SELECT `id`, `warehouse_code`, `name`, `warehouse_status`, `owner`, `created_by`, "
            . "`is_shared`, `shared_with`, `special_access` "
            . "FROM {$whTbl} WHERE `special_access` = 1 ORDER BY `sort_order` ASC, `id` ASC"
        )->fetchAll(PDO::FETCH_ASSOC));
        $coRaw = $this->prefix . 'mod_warehouses_records_co_owners';
        if ($rows === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $coRaw)) {
            return $rows;
        }
        $coTbl = SqlIdentifierValidator::quote($coRaw);
        $coMap = [];
        foreach ($this->pdo->query(
            "SELECT `record_id`, `owner_type`, `user_id`, `structure_id` FROM {$coTbl}"
        )->fetchAll(PDO::FETCH_ASSOC) as $co) {
            $rid = (int) ($co['record_id'] ?? 0);
            $token = ($co['owner_type'] ?? 'user') === 'structure'
                ? 'structure:' . (int) ($co['structure_id'] ?? 0)
                : 'user:' . (int) ($co['user_id'] ?? 0);
            $coMap[$rid][] = $token;
        }
        foreach ($rows as &$row) {
            $row['co_owners'] = $coMap[(int) $row['id']] ?? [];
        }
        unset($row);

        return $rows;
    }

    public function fetchItemStockOverview(CatalogStockItemType $itemType, int $itemId, int $ledgerLimit = 25): array
    {
        $item = $this->fetchCatalogItemSummary($itemType, $itemId);
        if ($item === null) {
            return ['item' => null, 'warehouses' => [], 'ledger' => []];
        }

        return [
            'item'       => $item,
            'warehouses' => $this->fetchWarehouseHierarchyBalances($itemType, $itemId),
            'ledger'     => $this->fetchRecentItemLedger($itemType, $itemId, min(100, max(1, $ledgerLimit))),
        ];
    }

    public function fetchWarehouseCatalogItems(int $warehouseId, array $query = []): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? 25)));
        $whIds = $this->resolveScopedWarehouseIds($warehouseId, !empty($query['include_subwarehouses']));
        if ($whIds === [] || !$this->tablesExist([$this->prefix . 'mod_warehouse_stock_records'])) {
            return ['items' => [], 'total_count' => 0, 'page' => $page, 'per_page' => $perPage, 'total_pages' => 1];
        }

        [$unionSql, $params] = $this->buildCatalogUnionAndBindings($whIds, $query);
        if ($unionSql === '') {
            return ['items' => [], 'total_count' => 0, 'page' => $page, 'per_page' => $perPage, 'total_pages' => 1];
        }

        $cntStmt = $this->pdo->prepare("SELECT COUNT(*) FROM ({$unionSql}) AS `counted`");
        $cntStmt->execute($params);
        $total = (int) ($cntStmt->fetchColumn() ?: 0);

        $sortKey = (string) ($query['sort_by'] ?? 'stock_quantity');
        $sortCol = self::ALLOWED_SORT_COLS[$sortKey] ?? 'agg.`stock_quantity`';
        $sortDir = strtoupper((string) ($query['sort_dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
        $offset = ($page - 1) * $perPage;
        $listSql = "{$unionSql} ORDER BY {$sortCol} {$sortDir}, cat.`item_name` ASC LIMIT {$perPage} OFFSET {$offset}";

        $stmt = $this->pdo->prepare($listSql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));

        return [
            'items'       => $rows,
            'total_count' => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /** @return array<string, mixed>|null */
    private function fetchCatalogItemSummary(CatalogStockItemType $type, int $itemId): ?array
    {
        $rawTable = $this->prefix . $type->tableSuffix();
        if ($itemId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return null;
        }
        $table = SqlIdentifierValidator::quote($rawTable);
        $nameCol = SqlIdentifierValidator::quote($type->nameColumn());
        $noCol = SqlIdentifierValidator::quote($type->numberColumn());
        $stmt = $this->pdo->prepare(
            "SELECT `id`, {$noCol} AS `item_no`, {$nameCol} AS `item_name`, `sku`, `unit`, "
            . "`allow_negative_stock`, `stock_quantity`, `stock_reserved_net`, `min_stock_level` "
            . "FROM {$table} WHERE `id` = :id AND `special_access` = 1"
        );
        $stmt->execute([':id' => $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row + ['item_type' => $type->value] : null;
    }

    /** @return list<array<string, mixed>> */
    private function fetchWarehouseHierarchyBalances(CatalogStockItemType $type, int $itemId): array
    {
        $whRaw = $this->prefix . 'mod_warehouses_records';
        $stRaw = $this->prefix . 'mod_warehouse_stock_records';
        if (!$this->tablesExist([$whRaw, $stRaw])) {
            return [];
        }
        $whTbl = SqlIdentifierValidator::quote($whRaw);
        $stTbl = SqlIdentifierValidator::quote($stRaw);
        $stmt = $this->pdo->prepare(
            "SELECT w.`id`, w.`warehouse_code`, w.`name`, w.`parent_id`, w.`warehouse_type`, "
            . "w.`warehouse_status`, w.`feeds_cms_storefront`, w.`sort_order`, "
            . "COALESCE(s.`stock_quantity`, 0) AS `own_stock_quantity`, "
            . "COALESCE(s.`accepted_net`, 0) AS `own_accepted_net`, "
            . "COALESCE(s.`reserved_net`, 0) AS `own_reserved_net`, "
            . "COALESCE(s.`min_stock_level`, 0) AS `min_stock_level` "
            . "FROM {$whTbl} w LEFT JOIN {$stTbl} s "
            . "ON s.`warehouse_id` = w.`id` AND s.`item_type` = :type AND s.`item_id` = :id "
            . "WHERE w.`special_access` = 1 ORDER BY w.`sort_order` ASC, w.`id` ASC"
        );
        $stmt->execute([':type' => $type->value, ':id' => $itemId]);

        return $this->computeTreeRollups(array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Orders warehouses in parent-first tree order and computes subtree stock rollups without double-counting.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function computeTreeRollups(array $rows): array
    {
        $byId = [];
        $children = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $pid = isset($row['parent_id']) ? (int) $row['parent_id'] : 0;
            $byId[$id] = $row;
            $children[$pid][] = $id;
        }
        foreach ($rows as $row) {
            $pid = isset($row['parent_id']) ? (int) $row['parent_id'] : 0;
            if ($pid > 0 && !isset($byId[$pid])) {
                $children[0][] = (int) $row['id'];
            }
        }

        $ordered = [];
        $walk = function (int $parentId, int $depth) use (&$walk, &$ordered, $byId, $children): array {
            $sumQty = 0;
            $sumAcc = 0;
            $sumRes = 0;
            foreach ($children[$parentId] ?? [] as $cid) {
                $node = $byId[$cid];
                $ownQty = StockItemDelta::toScaledUnits((string) $node['own_stock_quantity']);
                $ownAcc = StockItemDelta::toScaledUnits((string) $node['own_accepted_net']);
                $ownRes = StockItemDelta::toScaledUnits((string) $node['own_reserved_net']);
                $idx = count($ordered);
                $ordered[$idx] = $node + ['tree_depth' => $depth, 'has_children' => !empty($children[$cid])];
                [$childQty, $childAcc, $childRes] = $walk($cid, $depth + 1);
                $totQty = $ownQty + $childQty;
                $totAcc = $ownAcc + $childAcc;
                $totRes = $ownRes + $childRes;
                $ordered[$idx]['subtree_stock_quantity'] = StockItemDelta::formatScaledUnits($totQty);
                $ordered[$idx]['subtree_accepted_net'] = StockItemDelta::formatScaledUnits($totAcc);
                $ordered[$idx]['subtree_reserved_net'] = StockItemDelta::formatScaledUnits($totRes);
                $sumQty += $totQty;
                $sumAcc += $totAcc;
                $sumRes += $totRes;
            }

            return [$sumQty, $sumAcc, $sumRes];
        };
        $walk(0, 0);

        return $ordered;
    }

    /** @return list<array<string, mixed>> */
    private function fetchRecentItemLedger(CatalogStockItemType $type, int $itemId, int $limit): array
    {
        $ledRaw = $this->prefix . 'logs_stock_ledger_records';
        $whRaw = $this->prefix . 'mod_warehouses_records';
        if (!$this->tablesExist([$ledRaw, $whRaw])) {
            return [];
        }
        $ledTbl = SqlIdentifierValidator::quote($ledRaw);
        $whTbl = SqlIdentifierValidator::quote($whRaw);
        $stmt = $this->pdo->prepare(
            "SELECT l.`id`, l.`warehouse_id`, w.`warehouse_code`, w.`name` AS `warehouse_name`, "
            . "l.`document_module`, l.`document_id`, l.`document_number`, l.`direction`, "
            . "l.`from_status`, l.`to_status`, l.`qty_delta`, l.`warehouse_balance_after`, "
            . "l.`global_balance_after`, l.`occurred_at` "
            . "FROM {$ledTbl} l LEFT JOIN {$whTbl} w ON w.`id` = l.`warehouse_id` "
            . "WHERE l.`item_type` = :type AND l.`item_id` = :id "
            . "ORDER BY l.`id` DESC LIMIT {$limit}"
        );
        $stmt->execute([':type' => $type->value, ':id' => $itemId]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<int> */
    private function resolveScopedWarehouseIds(int $warehouseId, bool $includeSubwarehouses): array
    {
        $whRaw = $this->prefix . 'mod_warehouses_records';
        if ($warehouseId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $whRaw)) {
            return [];
        }
        if (!$includeSubwarehouses) {
            return [$warehouseId];
        }
        $whTbl = SqlIdentifierValidator::quote($whRaw);
        $rows = $this->pdo->query("SELECT `id`, `parent_id` FROM {$whTbl} WHERE `special_access` = 1")
            ->fetchAll(PDO::FETCH_ASSOC);
        $children = [];
        foreach ($rows as $r) {
            $children[(int) ($r['parent_id'] ?? 0)][] = (int) $r['id'];
        }
        $ids = [$warehouseId];
        $queue = [$warehouseId];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($children[$cur] ?? [] as $cid) {
                $ids[] = $cid;
                $queue[] = $cid;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<int>            $whIds
     * @param array<string, mixed> $query
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildCatalogUnionAndBindings(array $whIds, array $query): array
    {
        $filterType = CatalogStockItemType::tryFromNormalized((string) ($query['item_type'] ?? ''));
        $types = $filterType !== null ? [$filterType] : CatalogStockItemType::cases();
        $params = [];
        $whPlaceholders = [];
        foreach ($whIds as $idx => $wid) {
            $pKey = ':wh_' . $idx;
            $whPlaceholders[] = $pKey;
            $params[$pKey] = $wid;
        }
        $inClause = implode(', ', $whPlaceholders);
        $stTbl = SqlIdentifierValidator::quote($this->prefix . 'mod_warehouse_stock_records');

        $search = trim((string) ($query['search'] ?? ''));
        $likeSql = '';
        if ($search !== '') {
            $likeVal = SqlParameterSanitizer::likeContains($search);
            $params[':q_like_name'] = $likeVal;
            $params[':q_like_sku'] = $likeVal;
            $params[':q_like_no'] = $likeVal;
            $esc = SqlParameterSanitizer::likeEscapeClause($this->pdo);
            $likeSql = " AND (cat.`item_name` LIKE :q_like_name{$esc} "
                . "OR COALESCE(cat.`sku`, '') LIKE :q_like_sku{$esc} "
                . "OR COALESCE(cat.`item_no`, '') LIKE :q_like_no{$esc})";
        }

        $branches = [];
        foreach ($types as $t) {
            $catRaw = $this->prefix . $t->tableSuffix();
            if (!SqlTableSchemaHelper::tableExists($this->pdo, $catRaw)) {
                continue;
            }
            $catTbl = SqlIdentifierValidator::quote($catRaw);
            $nameCol = SqlIdentifierValidator::quote($t->nameColumn());
            $noCol = SqlIdentifierValidator::quote($t->numberColumn());
            $typeLit = $this->pdo->quote($t->value);
            $routeLit = $this->pdo->quote($t->routeBase());
            $branches[] = "SELECT {$typeLit} AS `item_type`, c.`id` AS `item_id`, "
                . "c.{$noCol} AS `item_no`, c.{$nameCol} AS `item_name`, c.`sku`, c.`unit`, "
                . "{$routeLit} AS `route_base` FROM {$catTbl} c WHERE c.`special_access` = 1";
        }
        if ($branches === []) {
            return ['', []];
        }

        $catUnion = implode(' UNION ALL ', $branches);
        $sql = "SELECT agg.`item_type`, agg.`item_id`, cat.`item_no`, cat.`item_name`, cat.`sku`, cat.`unit`, "
            . "cat.`route_base`, agg.`stock_quantity`, agg.`accepted_net`, agg.`reserved_net` "
            . "FROM (SELECT `item_type`, `item_id`, SUM(`stock_quantity`) AS `stock_quantity`, "
            . "SUM(`accepted_net`) AS `accepted_net`, SUM(`reserved_net`) AS `reserved_net` "
            . "FROM {$stTbl} WHERE `warehouse_id` IN ({$inClause}) GROUP BY `item_type`, `item_id`) agg "
            . "JOIN ({$catUnion}) cat ON cat.`item_type` = agg.`item_type` AND cat.`item_id` = agg.`item_id` "
            . "WHERE 1=1{$likeSql}";

        return [$sql, $params];
    }

    /** @param list<string> $rawTables */
    private function tablesExist(array $rawTables): bool
    {
        foreach ($rawTables as $t) {
            if (!SqlTableSchemaHelper::tableExists($this->pdo, $t)) {
                return false;
            }
        }

        return true;
    }
}
