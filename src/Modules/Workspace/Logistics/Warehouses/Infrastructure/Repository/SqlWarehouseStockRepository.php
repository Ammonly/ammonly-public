<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\Engine\Application\Service\LineItemsSchemaEngine;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Repository\WarehouseStockRepositoryInterface;
use App\Modules\Workspace\Logistics\Warehouses\Domain\ValueObject\StockItemDelta;
use PDO;

/**
 * Transactional SQL persistence for warehouse stock balances, global catalog rollups, and append-only ledger.
 */
final class SqlWarehouseStockRepository implements WarehouseStockRepositoryInterface
{
    private readonly string $prefix;

    /** @var list<array{module: string, item_id: int, diff: array<string, array{old: string, new: string}>}> */
    private array $lastCatalogTransitions = [];

    public function __construct(private readonly PDO $pdo, ?string $tablePrefix = null)
    {
        $raw = $tablePrefix ?? AppTier::workspace()->prefix();
        $this->prefix = TierRegistry::isValidPrefix($raw) ? $raw : AppTier::workspace()->prefix();
    }

    /** @return list<array{module: string, item_id: int, diff: array<string, array{old: string, new: string}>}> */
    public function drainLastCatalogTransitions(): array
    {
        [$transitions, $this->lastCatalogTransitions] = [$this->lastCatalogTransitions, []];
        return $transitions;
    }

    public function findWarehouseRow(int $warehouseId): ?array
    {
        if ($warehouseId <= 0) {
            return null;
        }
        $rawTable = $this->prefix . 'mod_warehouses_records';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return null;
        }
        $table = SqlIdentifierValidator::quote($rawTable);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `warehouse_code`, `name`, `warehouse_status`, `feeds_cms_storefront`, `special_access` "
            . "FROM {$table} WHERE `id` = :id"
        );
        $stmt->execute([':id' => $warehouseId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findDocumentLines(string $moduleTableName, int $documentId): array
    {
        if ($documentId <= 0 || $moduleTableName === '') {
            return [];
        }
        $lineTableRaw = LineItemsSchemaEngine::deriveLineItemsTableName($moduleTableName);
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $lineTableRaw)) {
            return [];
        }
        $lineTable = SqlIdentifierValidator::quote($lineTableRaw);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `item_type`, `item_id`, `item_name`, `unit`, `quantity` "
            . "FROM {$lineTable} WHERE `record_id` = :rid ORDER BY `sort_order` ASC, `id` ASC"
        );
        $stmt->execute([':rid' => $documentId]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function applySortedDeltas(array $postingMeta, array $sortedDeltas): array
    {
        if ($sortedDeltas === []) {
            return [];
        }
        if ($this->pdo->inTransaction()) {
            return $this->executeLockedDeltaBatch($postingMeta, $sortedDeltas);
        }

        return SqlTransactionManager::forPdo($this->pdo)->transactional(
            fn(): array => $this->executeLockedDeltaBatch($postingMeta, $sortedDeltas)
        );
    }

    /**
     * @param array{
     *     warehouse_id: int,
     *     document_module: string,
     *     document_id: int,
     *     document_number: string,
     *     direction: int,
     *     from_status: string,
     *     to_status: string,
     *     actor_user_id: int
     * } $meta
     * @param list<StockItemDelta> $sortedDeltas
     * @return list<string>
     */
    private function executeLockedDeltaBatch(array $meta, array $sortedDeltas): array
    {
        $lockSuffix = $this->lockClause();
        $warehouseId = $meta['warehouse_id'];
        $prepared = [];
        $errors = [];

        foreach ($sortedDeltas as $delta) {
            $catRow = $this->lockCatalogItem($delta->itemType, $delta->itemId, $lockSuffix);
            if ($catRow === null) {
                $errors[] = sprintf(
                    'Catalog %s #%d does not exist or is archived.',
                    $delta->itemType->value,
                    $delta->itemId
                );
                continue;
            }
            $whRow = $this->lockWarehouseStockRow($warehouseId, $delta->itemType, $delta->itemId, $lockSuffix);
            $curWhQty = StockItemDelta::toScaledUnits((string) ($whRow['stock_quantity'] ?? '0'));
            $newWhQty = $curWhQty + $delta->scaledQtyDelta;
            $allowNegative = (int) ($catRow['allow_negative_stock'] ?? 0) === 1;
            if ($delta->scaledQtyDelta < 0 && !$allowNegative && $newWhQty < 0) {
                $errors[] = sprintf(
                    'Insufficient stock for "%s" in selected warehouse (available: %s, required delta: %s).',
                    (string) ($catRow['item_name'] ?? ('#' . $delta->itemId)),
                    StockItemDelta::formatScaledUnits($curWhQty),
                    StockItemDelta::formatScaledUnits($delta->scaledQtyDelta)
                );
                continue;
            }
            $prepared[] = ['delta' => $delta, 'cat' => $catRow, 'wh' => $whRow, 'newWhQty' => $newWhQty];
        }

        if ($errors !== []) {
            return $errors;
        }

        foreach ($prepared as $entry) {
            $this->persistSingleItemMutation($meta, $entry['delta'], $entry['cat'], $entry['wh'], $entry['newWhQty']);
        }

        return [];
    }

    /**
     * @param array{
     *     warehouse_id: int,
     *     document_module: string,
     *     document_id: int,
     *     document_number: string,
     *     direction: int,
     *     from_status: string,
     *     to_status: string,
     *     actor_user_id: int
     * } $meta
     * @param array<string, mixed>      $catRow
     * @param array<string, mixed>|null $whRow
     */
    private function persistSingleItemMutation(
        array $meta,
        StockItemDelta $delta,
        array $catRow,
        ?array $whRow,
        int $newWhQtyUnits,
    ): void {
        $newWhAcc = StockItemDelta::toScaledUnits((string) ($whRow['accepted_net'] ?? '0'))
            + $delta->scaledAcceptedDelta;
        $newWhRes = StockItemDelta::toScaledUnits((string) ($whRow['reserved_net'] ?? '0'))
            + $delta->scaledReservedDelta;
        $oldGlobalUnits = StockItemDelta::toScaledUnits((string) ($catRow['stock_quantity'] ?? '0'));
        $minStockUnits = StockItemDelta::toScaledUnits((string) ($catRow['min_stock_level'] ?? '0'));
        $newGlobalQty = $oldGlobalUnits + $delta->scaledQtyDelta;
        $newGlobalRes = StockItemDelta::toScaledUnits((string) ($catRow['stock_reserved_net'] ?? '0'))
            + $delta->scaledReservedDelta;

        $this->upsertWarehouseStockRow(
            $meta['warehouse_id'],
            $delta->itemType,
            $delta->itemId,
            $whRow !== null ? (int) $whRow['id'] : null,
            StockItemDelta::formatScaledUnits($newWhQtyUnits),
            StockItemDelta::formatScaledUnits($newWhAcc),
            StockItemDelta::formatScaledUnits($newWhRes)
        );

        $fmtGlobalQty = StockItemDelta::formatScaledUnits($newGlobalQty);
        $fmtGlobalRes = StockItemDelta::formatScaledUnits($newGlobalRes);
        $fmtNewDiff = StockItemDelta::formatScaledUnits($newGlobalQty - $minStockUnits);
        $this->updateCatalogGlobalStock($delta->itemType, $delta->itemId, $fmtGlobalQty, $fmtGlobalRes, $fmtNewDiff);

        if ($delta->scaledQtyDelta !== 0 || $delta->scaledReservedDelta !== 0) {
            $oldQtyFmt = StockItemDelta::formatScaledUnits($oldGlobalUnits);
            $oldDiffFmt = StockItemDelta::formatScaledUnits($oldGlobalUnits - $minStockUnits);
            $oldResFmt = StockItemDelta::formatScaledUnits(
                StockItemDelta::toScaledUnits((string) ($catRow['stock_reserved_net'] ?? '0'))
            );
            $this->lastCatalogTransitions[] = [
                'module' => $delta->itemType->moduleName(), 'item_id' => $delta->itemId,
                'diff' => [
                    'stock_quantity' => ['old' => $oldQtyFmt, 'new' => $fmtGlobalQty],
                    'stock_reserved_net' => ['old' => $oldResFmt, 'new' => $fmtGlobalRes],
                    'stock_min_diff' => ['old' => $oldDiffFmt, 'new' => $fmtNewDiff],
                ],
            ];
        }

        if ($delta->scaledQtyDelta !== 0) {
            $this->insertLedgerEntry(
                $meta,
                $delta,
                StockItemDelta::formatScaledUnits($newWhQtyUnits),
                $fmtGlobalQty
            );
        }

        if ((int) ($catRow['is_for_sale'] ?? 0) === 1 && $delta->scaledQtyDelta !== 0) {
            $this->enqueueCmsStorefrontStockSync($delta->itemType, $delta->itemId);
        }
    }

    /** @return array<string, mixed>|null */
    private function lockCatalogItem(CatalogStockItemType $type, int $itemId, string $lockSuffix): ?array
    {
        $rawTable = $this->prefix . $type->tableSuffix();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $table = SqlIdentifierValidator::quote($rawTable);
        $nameCol = SqlIdentifierValidator::quote($type->nameColumn());
        $minExpr = isset($cols['min_stock_level']) ? ', `min_stock_level`' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, {$nameCol} AS `item_name`, `allow_negative_stock`, `stock_quantity`, "
            . "`stock_reserved_net`, `is_for_sale`{$minExpr} "
            . "FROM {$table} WHERE `id` = :id AND `special_access` = 1{$lockSuffix}"
        );
        $stmt->execute([':id' => $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function lockWarehouseStockRow(
        int $warehouseId,
        CatalogStockItemType $type,
        int $itemId,
        string $lockSuffix,
    ): ?array {
        $table = SqlIdentifierValidator::quote($this->prefix . 'mod_warehouse_stock_records');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `stock_quantity`, `accepted_net`, `reserved_net` "
            . "FROM {$table} WHERE `warehouse_id` = :wh AND `item_type` = :type AND `item_id` = :id{$lockSuffix}"
        );
        $stmt->execute([':wh' => $warehouseId, ':type' => $type->value, ':id' => $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function upsertWarehouseStockRow(
        int $warehouseId,
        CatalogStockItemType $type,
        int $itemId,
        ?int $existingRowId,
        string $qty,
        string $accepted,
        string $reserved,
    ): void {
        $table = SqlIdentifierValidator::quote($this->prefix . 'mod_warehouse_stock_records');
        if ($existingRowId !== null && $existingRowId > 0) {
            $stmt = $this->pdo->prepare(
                "UPDATE {$table} SET `stock_quantity` = :qty, `accepted_net` = :acc, `reserved_net` = :res, "
                . "`updated_at` = CURRENT_TIMESTAMP WHERE `id` = :id"
            );
            $stmt->execute([':qty' => $qty, ':acc' => $accepted, ':res' => $reserved, ':id' => $existingRowId]);

            return;
        }
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$table} (`warehouse_id`, `item_type`, `item_id`, `stock_quantity`, `accepted_net`, "
            . "`reserved_net`, `min_stock_level`, `updated_at`) "
            . "VALUES (:wh, :type, :id, :qty, :acc, :res, 0.0000, CURRENT_TIMESTAMP)"
        );
        $stmt->execute([
            ':wh' => $warehouseId, ':type' => $type->value, ':id' => $itemId,
            ':qty' => $qty, ':acc' => $accepted, ':res' => $reserved,
        ]);
    }

    private function updateCatalogGlobalStock(
        CatalogStockItemType $type,
        int $itemId,
        string $globalQty,
        string $globalReserved,
        string $minDiff = '0.0000',
    ): void {
        $rawTable = $this->prefix . $type->tableSuffix();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $table = SqlIdentifierValidator::quote($rawTable);
        $hasDiff = isset($cols['stock_min_diff']);
        $diffSql = $hasDiff ? ', `stock_min_diff` = :diff' : '';
        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET `stock_quantity` = :qty, `stock_reserved_net` = :res{$diffSql}, "
            . "`updated_at` = CURRENT_TIMESTAMP WHERE `id` = :id"
        );
        $params = [':qty' => $globalQty, ':res' => $globalReserved, ':id' => $itemId];
        if ($hasDiff) {
            $params[':diff'] = $minDiff;
        }
        $stmt->execute($params);
    }

    /**
     * @param array{
     *     warehouse_id: int,
     *     document_module: string,
     *     document_id: int,
     *     document_number: string,
     *     direction: int,
     *     from_status: string,
     *     to_status: string,
     *     actor_user_id: int
     * } $meta
     */
    private function insertLedgerEntry(
        array $meta,
        StockItemDelta $delta,
        string $whBalanceAfter,
        string $globalBalanceAfter,
    ): void {
        $rawTable = $this->prefix . 'logs_stock_ledger_records';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return;
        }
        $table = SqlIdentifierValidator::quote($rawTable);
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$table} (`warehouse_id`, `item_type`, `item_id`, `document_module`, `document_id`, "
            . "`document_number`, `direction`, `from_status`, `to_status`, `qty_delta`, "
            . "`warehouse_balance_after`, `global_balance_after`, `actor_user_id`, `occurred_at`) "
            . "VALUES (:wh, :type, :iid, :dmod, :did, :dno, :dir, :fstat, :tstat, :delta, :wh_aft, :gl_aft, "
            . ":actor, CURRENT_TIMESTAMP)"
        );
        $stmt->execute([
            ':wh' => $meta['warehouse_id'], ':type' => $delta->itemType->value, ':iid' => $delta->itemId,
            ':dmod' => $meta['document_module'], ':did' => $meta['document_id'], ':dno' => $meta['document_number'],
            ':dir' => $meta['direction'], ':fstat' => $meta['from_status'], ':tstat' => $meta['to_status'],
            ':delta' => $delta->formattedQtyDelta(), ':wh_aft' => $whBalanceAfter, ':gl_aft' => $globalBalanceAfter,
            ':actor' => max(1, $meta['actor_user_id']),
        ]);
    }

    private function enqueueCmsStorefrontStockSync(CatalogStockItemType $type, int $itemId): void
    {
        $outbox = new SqlCoreSyncOutboxRepository($this->pdo, $this->prefix);
        if (!$outbox->hasOutboxTable()) {
            return;
        }
        $stockTable = SqlIdentifierValidator::quote($this->prefix . 'mod_warehouse_stock_records');
        $whTable = SqlIdentifierValidator::quote($this->prefix . 'mod_warehouses_records');
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(s.`stock_quantity`), 0) FROM {$stockTable} s "
            . "JOIN {$whTable} w ON w.`id` = s.`warehouse_id` "
            . "WHERE s.`item_type` = :type AND s.`item_id` = :iid "
            . "AND w.`special_access` = 1 AND w.`warehouse_status` = 'active' AND w.`feeds_cms_storefront` = 1"
        );
        $stmt->execute([':type' => $type->value, ':iid' => $itemId]);
        $sum = (float) ($stmt->fetchColumn() ?: 0.0);
        $outbox->enqueue($type->moduleName(), $itemId, 'upsert', [
            'stock_quantity' => max(0, (int) floor($sum)),
        ]);
    }

    private function lockClause(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }
}
