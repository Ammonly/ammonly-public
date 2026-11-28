<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\Shop\Customer\Domain\Exception\ShopAftersalesException;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Service managing consumer returns (contract withdrawals, statutory floor >= 14d) and statement generation.
 */
final readonly class ShopReturnService
{
    private const string SQL_SELECT = 'SELECT ';
    private const string SQL_JOIN_ORDERS = 'JOIN `s_mod_orders_records` o ON o.`id` = r.`order_id` ';
    private const string SQL_FROM_RETURN_ITEMS = 'FROM `s_mod_return_items_records` ri ';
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

    private StorefrontConfigService $configService;

    public function __construct(
        private PDO $pdo,
        ?StorefrontConfigService $configService = null
    ) {
        $this->configService = $configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
    }

    public function resolveReturnWindowDays(): int
    {
        return max(14, $this->configService->returnWindowDays());
    }

    /**
     * Submits a new return request with anti-IDOR ownership check and cumulative quantity validation.
     *
     * @param list<array{order_item_id: int, quantity: int}> $selectedItems
     * @return array{id: int, return_number: string, refund_amount: float, total_refund_gross: float}
     */
    public function createReturn(
        int $orderId, int $customerId, array $selectedItems, ?string $reason = null, ?string $refundIban = null
    ): array {
        if ($selectedItems === []) {
            throw new InvalidArgumentException('Please select at least one product to return.');
        }

        $orderRow = ShopOrderRefundCapCalculator::findCustomerOrder($this->pdo, $orderId, $customerId);
        if ($orderRow === null) {
            throw new ShopAftersalesException('Order not found or insufficient permissions to return it.');
        }
        ShopOrderRefundCapCalculator::assertOrderReturnable($orderRow);

        $windowDays = $this->resolveReturnWindowDays();
        $referenceDate = new DateTimeImmutable(ShopOrderRefundCapCalculator::resolveWithdrawalStartDate($orderRow));
        if ($referenceDate < (new DateTimeImmutable())->modify(sprintf('-%d days', $windowDays))) {
            throw new InvalidArgumentException(sprintf(
                'The %d-day withdrawal period for this order has expired.',
                $windowDays
            ));
        }

        $cleanIban = $refundIban !== null ? preg_replace('/[^A-Za-z0-9]/', '', $refundIban) : null;
        $cleanReason = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;

        $this->pdo->beginTransaction();
        try {
            $remainingCap = ShopOrderRefundCapCalculator::resolveRemainingOrderRefundCap(
                $this->pdo,
                $orderId,
                $orderRow
            );
            $returnNumber = $this->generateReturnNumber();
            $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
            $returnId = $this->insertReturnHeader($returnNumber, $orderId, $customerId, $cleanReason, $cleanIban, $now);
            $totalRefundAmount = $this->insertReturnItems(
                $returnId, $orderId, $selectedItems, $orderRow, $remainingCap
            );
            $this->executeFallbackQuery(
                'UPDATE `s_mod_returns_records` SET `total_refund_gross` = :amt WHERE `id` = :id',
                'UPDATE `s_mod_returns_records` SET `refund_amount` = :amt WHERE `id` = :id',
                [':amt' => $totalRefundAmount, ':id' => $returnId]
            );

            $this->pdo->commit();
            (new \App\Core\Sync\Application\Service\ShopSyncOutboxService(
                new \App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository($this->pdo),
                null,
                $this->pdo
            ))->enqueueImmediateSync('shop_return', $returnId, 'create');

            return [
                'id'                 => $returnId,
                'return_number'      => $returnNumber,
                'refund_amount'      => $totalRefundAmount,
                'total_refund_gross' => $totalRefundAmount,
            ];
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> */
    public function getCustomerReturns(int $customerId): array
    {
        $suffix = ', o.`order_number` FROM `s_mod_returns_records` r '
            . self::SQL_JOIN_ORDERS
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
    public function getReturnDetails(int $returnId, int $customerId): ?array
    {
        $returnRow = $this->fetchReturnHeaderWithCustomer($returnId, $customerId);
        if ($returnRow === null) {
            return null;
        }

        $returnRow = $this->normalizeReturnRow($returnRow);
        $returnRow['items'] = $this->fetchReturnItems($returnId);

        return $returnRow;
    }

    private function insertReturnHeader(
        string $returnNumber,
        int $orderId,
        int $customerId,
        ?string $reason,
        ?string $iban,
        string $now
    ): int {
        $values = "VALUES (:num, :oid, :cid, 'submitted', :reason, :iban, 0.00, :now, :now)";
        $this->executeFallbackQuery(
            'INSERT INTO `s_mod_returns_records` (`return_number`, `order_id`, `customer_id`, `status`, '
            . "`return_reason`, `iban`, `total_refund_gross`, `created_at`, `updated_at`) {$values}",
            'INSERT INTO `s_mod_returns_records` (`return_number`, `order_id`, `customer_id`, `status`, '
            . "`reason`, `refund_bank_iban`, `refund_amount`, `created_at`, `updated_at`) {$values}",
            [
                ':num' => $returnNumber, ':oid' => $orderId, ':cid' => $customerId,
                ':reason' => $reason, ':iban' => $iban, ':now' => $now,
            ]
        );

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param list<array{order_item_id: int, quantity: int}> $selectedItems
     * @param array<string, mixed> $orderRow
     */
    private function insertReturnItems(
        int $returnId,
        int $orderId,
        array $selectedItems,
        array $orderRow,
        ?float $remainingCap
    ): float {
        $itemsSubtotal = ShopOrderRefundCapCalculator::fetchOrderItemsSubtotalGross($this->pdo, $orderId);
        [$totalRefundAmount, $insertedCount] = [0.0, 0];
        foreach ($selectedItems as $si) {
            [$oiId, $qty] = [(int) $si['order_item_id'], max(1, (int) $si['quantity'])];
            $itemRow = $this->findOrderItem($oiId, $orderId);
            if ($itemRow === null) {
                continue;
            }
            $remainingQty = (int) $itemRow['quantity'] - $this->sumActiveReturnedQuantity($orderId, $oiId);
            if ($remainingQty <= 0 || $qty > $remainingQty) {
                throw new InvalidArgumentException(sprintf(
                    'Requested return quantity (%d) exceeds remaining returnable quantity (%d).',
                    $qty,
                    max(0, $remainingQty)
                ));
            }
            $unitPrice = (float) $itemRow['unit_price_gross'];
            $prorated = ShopOrderRefundCapCalculator::computeProratedLineRefund(
                round($unitPrice * $qty, 2), $itemsSubtotal, $orderRow
            );
            $lineRefund = ShopOrderRefundCapCalculator::clampLineRefundToCap($prorated, $remainingCap);
            $this->persistReturnItem($returnId, $oiId, $itemRow, $qty, $unitPrice, $lineRefund);
            $totalRefundAmount += $lineRefund;
            $insertedCount++;
        }
        if ($insertedCount === 0) {
            throw new InvalidArgumentException('Selected items do not belong to this order.');
        }

        return round($totalRefundAmount, 2);
    }

    private function sumActiveReturnedQuantity(int $orderId, int $orderItemId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(ri.`quantity`), 0) '
            . self::SQL_FROM_RETURN_ITEMS
            . 'JOIN `s_mod_returns_records` r ON r.`id` = ri.`return_id` '
            . 'WHERE r.`order_id` = :oid AND ri.`order_item_id` = :oiid '
            . "AND r.`status` NOT IN ('rejected', 'cancelled')"
        );
        $stmt->execute([':oid' => $orderId, ':oiid' => $orderItemId]);

        return (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $itemRow */
    private function persistReturnItem(
        int $returnId,
        int $oiId,
        array $itemRow,
        int $returnQty,
        float $unitPrice,
        float $lineRefund
    ): void {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_return_items_records');
        if (isset($cols['product_name'])) {
            $hasTotalGross = isset($cols['total_gross']);
            $extraCol = $hasTotalGross ? ', `total_gross`' : '';
            $extraVal = $hasTotalGross ? ', :total' : '';
            $stmt = $this->pdo->prepare(
                'INSERT INTO `s_mod_return_items_records` '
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
            'INSERT INTO `s_mod_return_items_records` '
            . '(`return_id`, `order_item_id`, `quantity`, `item_price_gross`) VALUES (:rid, :oiid, :qty, :price)'
        );
        $stmt->execute([':rid' => $returnId, ':oiid' => $oiId, ':qty' => $returnQty, ':price' => $unitPrice]);
    }

    /** @return array<string, mixed>|null */
    private function findOrderItem(int $orderItemId, int $orderId): ?array
    {
        $stmt = $this->executeFallbackQuery(
            'SELECT `id`, `product_id`, `name` AS product_name, `sku`, `unit_price_gross`, `quantity` '
            . 'FROM `s_mod_order_items_records` WHERE `id` = :item_id AND `order_id` = :oid LIMIT 1',
            'SELECT `id`, `item_name` AS product_name, `sku`, `unit_price_gross`, `quantity` '
            . 'FROM `s_mod_order_items_records` WHERE `id` = :item_id AND `order_id` = :oid LIMIT 1',
            [':item_id' => $orderItemId, ':oid' => $orderId]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function fetchReturnHeaderWithCustomer(int $returnId, int $customerId): ?array
    {
        $stmt = $this->executeFallbackQuery(
            self::SQL_SELECT . self::RETURN_COLS_MODERN . ', o.`order_number`, o.`created_at` AS order_date, '
            . 'c.`first_name`, c.`last_name`, c.`email` '
            . 'FROM `s_mod_returns_records` r '
            . self::SQL_JOIN_ORDERS
            . 'LEFT JOIN `s_mod_users_records` c ON c.`id` = r.`customer_id` '
            . 'WHERE r.`id` = :rid AND r.`customer_id` = :cid LIMIT 1',
            self::SQL_SELECT . self::RETURN_COLS_LEGACY . ', o.`order_number`, o.`created_at` AS order_date, '
            . 'c.`first_name`, c.`last_name`, c.`email` '
            . 'FROM `s_mod_returns_records` r '
            . self::SQL_JOIN_ORDERS
            . 'LEFT JOIN `s_mod_customer_records` c ON c.`id` = r.`customer_id` '
            . 'WHERE r.`id` = :rid AND r.`customer_id` = :cid LIMIT 1',
            [':rid' => $returnId, ':cid' => $customerId]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    private function fetchReturnItems(int $returnId): array
    {
        $stmt = $this->executeFallbackQuery(
            self::SQL_SELECT . self::RETURN_ITEM_COLS_MODERN . ', oi.`name` AS item_name '
            . self::SQL_FROM_RETURN_ITEMS
            . 'JOIN `s_mod_order_items_records` oi ON oi.`id` = ri.`order_item_id` WHERE ri.`return_id` = :rid',
            self::SQL_SELECT . self::RETURN_ITEM_COLS_LEGACY . ', oi.`item_name`, oi.`sku` '
            . self::SQL_FROM_RETURN_ITEMS
            . 'JOIN `s_mod_order_items_records` oi ON oi.`id` = ri.`order_item_id` WHERE ri.`return_id` = :rid',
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

    /** @param array<string, mixed> $row */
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

    private function generateReturnNumber(): string
    {
        $pfx = SqlShopCheckoutLogisticsRepository::resolveDocumentPrefix($this->pdo, 'returns');

        return sprintf('%s-%s-%s', $pfx, (new DateTimeImmutable())->format('Ym'), strtoupper(bin2hex(random_bytes(2))));
    }
}
