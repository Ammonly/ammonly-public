<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;
use PDOException;
use PDOStatement;

/**
 * PDO persistence repository for storefront consumer returns (`<prefix>mod_returns_records`
 * and `<prefix>mod_return_items_records`), supporting modern and legacy column projections.
 */
final readonly class SqlCmsReturnRepository
{
    private const string SQL_SELECT = 'SELECT ';
    private const string SQL_JOIN_PREFIX = 'JOIN `';
    private const string RETURN_COLS_MODERN =
        'r.`id`, r.`return_number`, r.`order_id`, r.`customer_id`, r.`status`, '
        . 'r.`return_reason`, r.`iban`, r.`total_refund_gross`, r.`created_at`, r.`updated_at`';
    private const string RETURN_COLS_LEGACY =
        'r.`id`, r.`return_number`, r.`order_id`, r.`customer_id`, r.`status`, '
        . 'r.`reason`, r.`refund_bank_iban`, r.`refund_amount`, r.`created_at`, r.`updated_at`';
    private const string RETURN_ITEM_COLS_MODERN =
        'ri.`id`, ri.`return_id`, ri.`order_item_id`, ri.`product_id`, ri.`product_name`, '
        . 'ri.`sku`, ri.`quantity`, ri.`unit_price_gross`, ri.`refund_gross`';
    private const string RETURN_ITEM_COLS_LEGACY =
        'ri.`id`, ri.`return_id`, ri.`order_item_id`, ri.`quantity`, ri.`item_price_gross`';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    public function insertReturnHeader(
        string $returnNumber,
        int $orderId,
        int $customerId,
        ?string $reason,
        ?string $iban,
        string $now
    ): int {
        $returnsTable = $this->returnsTable();
        $values = "VALUES (:num, :oid, :cid, 'submitted', :reason, :iban, 0.00, :created, :updated)";
        $this->executeFallbackQuery(
            "INSERT INTO `{$returnsTable}` (`return_number`, `order_id`, `customer_id`, `status`, "
            . "`return_reason`, `iban`, `total_refund_gross`, `created_at`, `updated_at`) {$values}",
            "INSERT INTO `{$returnsTable}` (`return_number`, `order_id`, `customer_id`, `status`, "
            . "`reason`, `refund_bank_iban`, `refund_amount`, `created_at`, `updated_at`) {$values}",
            [
                ':num' => $returnNumber, ':oid' => $orderId, ':cid' => $customerId,
                ':reason' => $reason, ':iban' => $iban, ':created' => $now, ':updated' => $now,
            ]
        );

        return (int) $this->pdo->lastInsertId();
    }

    public function updateReturnRefundTotal(int $returnId, float $totalRefundAmount): void
    {
        $returnsTable = $this->returnsTable();
        $this->executeFallbackQuery(
            "UPDATE `{$returnsTable}` SET `total_refund_gross` = :amt WHERE `id` = :id",
            "UPDATE `{$returnsTable}` SET `refund_amount` = :amt WHERE `id` = :id",
            [':amt' => $totalRefundAmount, ':id' => $returnId]
        );
    }

    public function sumActiveReturnedQuantity(int $orderId, int $orderItemId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(ri.`quantity`), 0) '
            . $this->fromReturnItemsSql()
            . self::SQL_JOIN_PREFIX . $this->returnsTable() . '` r ON r.`id` = ri.`return_id` '
            . 'WHERE r.`order_id` = :oid AND ri.`order_item_id` = :oiid '
            . "AND r.`status` NOT IN ('rejected', 'cancelled')"
        );
        $stmt->execute([':oid' => $orderId, ':oiid' => $orderItemId]);

        return (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $itemRow */
    public function persistReturnItem(
        int $returnId,
        int $oiId,
        array $itemRow,
        int $returnQty,
        float $unitPrice,
        float $lineRefund
    ): void {
        $returnItemsTable = $this->returnItemsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $returnItemsTable);
        if (isset($cols['product_name'])) {
            $hasTotalGross = isset($cols['total_gross']);
            $extraCol = $hasTotalGross ? ', `total_gross`' : '';
            $extraVal = $hasTotalGross ? ', :total' : '';
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$returnItemsTable}` "
                . '(`return_id`, `order_item_id`, `product_id`, `product_name`, `sku`, '
                . "`quantity`, `unit_price_gross`, `refund_gross`{$extraCol}) "
                . "VALUES (:rid, :oiid, :pid, :pname, :sku, :qty, :price, :refund{$extraVal})"
            );
            $params = [
                ':rid' => $returnId, ':oiid' => $oiId,
                ':pid' => !empty($itemRow['product_id']) ? (int) $itemRow['product_id'] : null,
                ':pname' => (string) ($itemRow['product_name'] ?? ''), ':sku' => (string) ($itemRow['sku'] ?? ''),
                ':qty' => $returnQty, ':price' => $unitPrice, ':refund' => $lineRefund,
            ];
            if ($hasTotalGross) {
                $params[':total'] = $lineRefund;
            }
            $stmt->execute($params);
            return;
        }
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$returnItemsTable}` "
            . '(`return_id`, `order_item_id`, `quantity`, `item_price_gross`) VALUES (:rid, :oiid, :qty, :price)'
        );
        $stmt->execute([':rid' => $returnId, ':oiid' => $oiId, ':qty' => $returnQty, ':price' => $unitPrice]);
    }

    /** @return array<string, mixed>|null */
    public function findOrderItem(int $orderItemId, int $orderId): ?array
    {
        $orderItemsTable = $this->orderItemsTable();
        $whereSql = "FROM `{$orderItemsTable}` WHERE `id` = :item_id AND `order_id` = :oid LIMIT 1";
        $stmt = $this->executeFallbackQuery(
            'SELECT `id`, `product_id`, `name` AS product_name, `sku`, `unit_price_gross`, `quantity` ' . $whereSql,
            'SELECT `id`, `item_name` AS product_name, `sku`, `unit_price_gross`, `quantity` ' . $whereSql,
            [':item_id' => $orderItemId, ':oid' => $orderId]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function fetchCustomerReturns(int $customerId): array
    {
        $suffix = ', o.`order_number` FROM `' . $this->returnsTable() . '` r '
            . $this->joinOrdersSql()
            . 'WHERE r.`customer_id` = :cid ORDER BY r.`id` DESC';
        $stmt = $this->executeFallbackQuery(
            self::SQL_SELECT . self::RETURN_COLS_MODERN . $suffix,
            self::SQL_SELECT . self::RETURN_COLS_LEGACY . $suffix,
            [':cid' => $customerId]
        );

        /** @var list<array<string, mixed>> */
        return array_map(
            fn(array $row): array => $this->normalizeReturnRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<string, mixed>|null */
    public function fetchReturnDetails(int $returnId, int $customerId): ?array
    {
        $returnsTable = $this->returnsTable();
        $joinOrders = $this->joinOrdersSql();
        $usersTable = $this->tablePrefix . 'mod_users_records';
        $stmt = $this->executeFallbackQuery(
            self::SQL_SELECT . self::RETURN_COLS_MODERN . ', o.`order_number`, o.`created_at` AS order_date, '
            . 'c.`first_name`, c.`last_name`, c.`email` '
            . "FROM `{$returnsTable}` r " . $joinOrders
            . "LEFT JOIN `{$usersTable}` c ON c.`id` = r.`customer_id` "
            . 'WHERE r.`id` = :rid AND r.`customer_id` = :cid LIMIT 1',
            self::SQL_SELECT . self::RETURN_COLS_LEGACY . ', o.`order_number`, o.`created_at` AS order_date, '
            . 'c.`first_name`, c.`last_name`, c.`email` '
            . "FROM `{$returnsTable}` r " . $joinOrders
            . "LEFT JOIN `{$this->tablePrefix}mod_customer_records` c ON c.`id` = r.`customer_id` "
            . 'WHERE r.`id` = :rid AND r.`customer_id` = :cid LIMIT 1',
            [':rid' => $returnId, ':cid' => $customerId]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $normalized = $this->normalizeReturnRow($row);
        $normalized['items'] = $this->fetchReturnItems($returnId);

        return $normalized;
    }

    /** @return list<array<string, mixed>> */
    private function fetchReturnItems(int $returnId): array
    {
        $joinOrderItems = self::SQL_JOIN_PREFIX . $this->orderItemsTable() . '` oi ON oi.`id` = ri.`order_item_id` ';
        $stmt = $this->executeFallbackQuery(
            self::SQL_SELECT . self::RETURN_ITEM_COLS_MODERN . ', oi.`name` AS item_name '
            . $this->fromReturnItemsSql() . $joinOrderItems . 'WHERE ri.`return_id` = :rid',
            self::SQL_SELECT . self::RETURN_ITEM_COLS_LEGACY . ', oi.`item_name`, oi.`sku` '
            . $this->fromReturnItemsSql() . $joinOrderItems . 'WHERE ri.`return_id` = :rid',
            [':rid' => $returnId]
        );
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($items as &$item) {
            $item['item_name'] = $item['product_name'] ?? $item['item_name'] ?? '';
            $item['product_name'] = $item['product_name'] ?? $item['item_name'];
            $item['item_price_gross'] = (float) ($item['unit_price_gross'] ?? $item['item_price_gross'] ?? 0.0);
            $item['unit_price_gross'] = $item['item_price_gross'];
        }

        /** @var list<array<string, mixed>> $items */
        return $items;
    }

    /** @param array<string, mixed> $params */
    private function executeFallbackQuery(string $primarySql, string $fallbackSql, array $params): PDOStatement
    {
        try {
            $stmt = $this->pdo->prepare($primarySql);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException) {
            $stmt = $this->pdo->prepare($fallbackSql);
            $stmt->execute($params);
            return $stmt;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeReturnRow(array $row): array
    {
        $refund = (float) ($row['total_refund_gross'] ?? $row['refund_amount'] ?? 0.0);
        $row['total_refund_gross'] = $refund;
        $row['refund_amount'] = $refund;
        $row['return_reason'] = $row['return_reason'] ?? $row['reason'] ?? null;
        $row['reason'] = $row['return_reason'];
        $row['iban'] = $row['iban'] ?? $row['refund_bank_iban'] ?? null;
        $row['refund_bank_iban'] = $row['iban'];

        return $row;
    }

    private function returnsTable(): string
    {
        return $this->tablePrefix . 'mod_returns_records';
    }

    private function returnItemsTable(): string
    {
        return $this->tablePrefix . 'mod_return_items_records';
    }

    private function fromReturnItemsSql(): string
    {
        return 'FROM `' . $this->returnItemsTable() . '` ri ';
    }

    private function joinOrdersSql(): string
    {
        return self::SQL_JOIN_PREFIX . $this->tablePrefix . 'mod_orders_records` o ON o.`id` = r.`order_id` ';
    }

    private function orderItemsTable(): string
    {
        return $this->tablePrefix . 'mod_order_items_records';
    }
}
