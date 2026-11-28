<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * PDO repository for Checkout 2.0 logistics matrix, HMAC payment webhooks,
 * and Post-Purchase 20-Minute Grace Window order queries & modifications.
 */
final readonly class SqlShopCheckoutLogisticsRepository
{
    private const string ORDERS_TABLE = 's_mod_orders_records';
    private const string PRODUCTS_TABLE = 's_mod_products_records';
    private const string SQL_UPD_ORDERS = 'UPDATE `s_mod_orders_records` SET ';

    public function __construct(
        private PDO $pdo
    ) {
    }

    public static function resolveDocumentPrefix(?PDO $pdo, string $entityKey): string
    {
        return ShopDocumentNumberAllocator::resolveDocumentPrefix($pdo, $entityKey);
    }

    public static function allocateDocumentNumber(
        ?PDO $pdo,
        string $entityKey,
        ?int $fallbackNumber = null
    ): string {
        return ShopDocumentNumberAllocator::allocateDocumentNumber($pdo, $entityKey, $fallbackNumber);
    }

    public static function formatExistingDocumentNumber(?PDO $pdo, string $entityKey, int $recordId): string
    {
        return ShopDocumentNumberAllocator::formatExistingDocumentNumber($pdo, $entityKey, $recordId);
    }

    /** @return ?array<string, mixed> */
    public function findTrackedOrderByNumber(string $cleanOrderNumber): ?array
    {
        if ($cleanOrderNumber === '') {
            return null;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ORDERS_TABLE);
        $optCols = '';
        foreach (['paid_amount_gross', 'tracking_number', 'carrier_url', 'delivered_at'] as $opt) {
            if (isset($cols[$opt])) {
                $optCols .= ', o.`' . $opt . '`';
            }
        }
        $stmt = $this->pdo->prepare(
            'SELECT o.`id`, o.`order_number`, o.`user_id`, o.`order_type`, o.`status`, o.`company_id`, '
            . 'o.`contact_id`, o.`billing_address`, o.`shipping_address`, o.`shipping_method`, '
            . 'o.`shipping_cost_gross`, o.`payment_method`, o.`payment_status`, o.`payment_transaction_id`, '
            . 'o.`coupon_code`, o.`discount_gross`, o.`total_net`, o.`total_tax`, o.`total_gross`, '
            . 'o.`currency`, o.`crm_order_id`, o.`customer_note`, o.`created_at`, o.`updated_at`' . $optCols . ', '
            . 'c.`email` AS `contact_email` '
            . 'FROM `' . self::ORDERS_TABLE . '` o '
            . 'LEFT JOIN `s_mod_contacts_records` c ON c.`id` = o.`contact_id` '
            . 'WHERE o.`order_number` = :no AND o.`special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':no' => $cleanOrderNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function fetchTrackedOrderItems(int $orderId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `sku`, `name`, `quantity`, `unit_price_gross`, `total_gross` '
            . 'FROM `s_mod_order_items_records` WHERE `order_id` = :oid ORDER BY `id` ASC'
        );
        $stmt->execute([':oid' => $orderId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateOrderAddresses(int $orderId, string $shippingJson, string $billingJson): void
    {
        $upd = $this->pdo->prepare(
            self::SQL_UPD_ORDERS . '`shipping_address` = :sh, `billing_address` = :bl WHERE `id` = :id'
        );
        $upd->execute([':sh' => $shippingJson, ':bl' => $billingJson, ':id' => $orderId]);
    }

    /** @return ?array<string, mixed> */
    public function findAvailableAccessoryProduct(int $productId): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::PRODUCTS_TABLE);
        $opt = '';
        $optCols = [
            'category_id', 'stock_quantity', 'view_access', 'parcel_size',
            'weight_kg', 'sale_start_date', 'sale_end_date', 'is_digital_or_custom',
        ];
        foreach ($optCols as $c) {
            if (isset($cols[$c])) {
                $opt .= ', `' . $c . '`';
            }
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `product_name`, `sku`, `sales_price_net`, `sales_price_gross`, `tax_rate`' . $opt . ' '
            . 'FROM `' . self::PRODUCTS_TABLE . '` '
            . 'WHERE `id` = :pid AND `is_for_sale` = 1 AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':pid' => $productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return ?array<string, mixed> */
    public function lockOrderForGraceUpdate(int $orderId): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ORDERS_TABLE);
        $sel = '`id`, `status`, `payment_status`, `total_gross`, `order_type`, `user_id`, '
            . '`company_id`, `payment_method`, `shipping_method`, `created_at`'
            . (isset($cols['paid_amount_gross']) ? ', `paid_amount_gross`' : '');
        $access = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $forUpd = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $stmt = $this->pdo->prepare(
            "SELECT {$sel} FROM `" . self::ORDERS_TABLE . '` '
            . "WHERE `id` = :id AND `status` IN ('new', 'confirmed', 'paid'){$access} LIMIT 1{$forUpd}"
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function sumOrderItemsWeightKg(int $orderId): float
    {
        $pCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::PRODUCTS_TABLE);
        $iCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_order_items_records');
        if ($orderId <= 0 || !isset($pCols['weight_kg'], $iCols['product_id'])) {
            return 0.0;
        }
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(COALESCE(p.`weight_kg`, 0) * i.`quantity`), 0) '
            . 'FROM `s_mod_order_items_records` i '
            . 'LEFT JOIN `' . self::PRODUCTS_TABLE . '` p ON p.`id` = i.`product_id` '
            . 'WHERE i.`order_id` = :oid'
        );
        $stmt->execute([':oid' => $orderId]);

        return round((float) $stmt->fetchColumn(), 3);
    }

    /**
     * @param array<string, mixed>                     $itemParams
     * @param array{net: float, tax: float, gross: float} $deltas
     */
    public function appendOrderItemAndAdjustTotals(
        int $orderId,
        array $itemParams,
        array $deltas,
        bool $requiresSurcharge = false,
        float $priorPaidGross = 0.0,
        ?int $b2bCreditCompanyId = null
    ): void {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->decrementAccessoryStockAndTradeCredit($itemParams, $deltas['gross'], $b2bCreditCompanyId);
            $ins = $this->pdo->prepare(
                'INSERT INTO `s_mod_order_items_records` '
                . '(`order_id`, `item_type`, `product_id`, `sku`, `name`, `unit_price_net`, '
                . '`unit_price_gross`, `tax_rate`, `quantity`, `total_gross`) '
                . "VALUES (:oid, 'product', :pid, :sku, :nm, :net, :gr, :tax, :qty, :tot)"
            );
            $ins->execute($itemParams);

            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ORDERS_TABLE);
            $params = [
                ':dn' => $deltas['net'], ':dt' => $deltas['tax'],
                ':dg' => $deltas['gross'], ':id' => $orderId,
            ];
            $surchargeSql = '';
            if ($requiresSurcharge) {
                $surchargeSql = ", `payment_status` = 'pending', `status` = 'confirmed'";
                if (isset($cols['paid_amount_gross'])) {
                    $surchargeSql .= ', `paid_amount_gross` = :paid_amt';
                    $params[':paid_amt'] = $priorPaidGross;
                }
            }
            $upd = $this->pdo->prepare(
                self::SQL_UPD_ORDERS
                . '`total_net` = `total_net` + :dn, `total_tax` = `total_tax` + :dt, '
                . '`total_gross` = `total_gross` + :dg'
                . $surchargeSql . " WHERE `id` = :id AND `status` IN ('new', 'confirmed', 'paid')"
            );
            $upd->execute($params);
            if ($upd->rowCount() !== 1) {
                throw new \InvalidArgumentException('The self-service order add-on window has closed.');
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (\PDOException | \InvalidArgumentException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $itemParams */
    private function decrementAccessoryStockAndTradeCredit(
        array $itemParams,
        float $deltaGross,
        ?int $b2bCreditCompanyId
    ): void {
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::PRODUCTS_TABLE);
        if (isset($prodCols['stock_quantity'])) {
            $qty = max(1, (int) ($itemParams[':qty'] ?? 1));
            $decStmt = $this->pdo->prepare(
                'UPDATE `' . self::PRODUCTS_TABLE . '` '
                . 'SET `stock_quantity` = CASE WHEN `stock_quantity` IS NULL '
                . 'THEN NULL ELSE `stock_quantity` - :qty END '
                . 'WHERE `id` = :pid AND `is_for_sale` = 1 AND `special_access` = 1 '
                . 'AND (`stock_quantity` IS NULL OR `stock_quantity` >= :qty_chk)'
            );
            $decStmt->execute([':qty' => $qty, ':pid' => (int) $itemParams[':pid'], ':qty_chk' => $qty]);
            if ($decStmt->rowCount() !== 1) {
                throw new \InvalidArgumentException('Selected accessory product is out of stock.');
            }
        }
        if ($b2bCreditCompanyId !== null && $b2bCreditCompanyId > 0 && $deltaGross > 0.0) {
            $b2bRepo = new \App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bCommercialRepository(
                $this->pdo
            );
            if (!$b2bRepo->consumeCompanyTradeCredit($b2bCreditCompanyId, $deltaGross)) {
                throw new \InvalidArgumentException('Insufficient B2B trade credit limit for selected add-on.');
            }
        }
    }

    public function hasProductParcelSizeColumn(): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::PRODUCTS_TABLE);

        return isset($cols['parcel_size']);
    }

    /**
     * @param list<int> $productIds
     * @return array<int, array{0: float, 1: string}>
     */
    public function fetchProductsWeightAndParcelSizes(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter($productIds, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $inSql = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `weight_kg`, `parcel_size` FROM `' . self::PRODUCTS_TABLE . "` WHERE `id` IN ({$inSql})"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = [
                (float) ($row['weight_kg'] ?? 0.0),
                strtolower(trim((string) ($row['parcel_size'] ?? 'B'))),
            ];
        }

        return $map;
    }

    /** @return array{0: float, 1: string} */
    public function fetchProductWeightAndParcelSize(int $productId): array
    {
        return $this->fetchProductsWeightAndParcelSizes([$productId])[$productId] ?? [0.0, 'B'];
    }

    /** @return ?array<string, mixed> */
    public function findOrderPaymentState(string $orderNumber, bool $forUpdate = false): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ORDERS_TABLE);
        $extra = (isset($cols['status']) ? ', `status`' : '')
            . (isset($cols['paid_amount_gross']) ? ', `paid_amount_gross`' : '')
            . (isset($cols['billing_address']) ? ', `billing_address`' : '')
            . (isset($cols['ewallet_used_gross']) ? ', `ewallet_used_gross`' : '');
        $access = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $lock = ($forUpdate && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite')
            ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `payment_status`, `total_gross`{$extra} FROM `" . self::ORDERS_TABLE . '` '
            . "WHERE `order_number` = :no{$access} LIMIT 1{$lock}"
        );
        $stmt->execute([':no' => $orderNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markOrderPaid(int $orderId, string $transactionId, ?float $paidGross = null): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ORDERS_TABLE);
        $sets = ["`payment_status` = 'paid'", "`status` = 'paid'"];
        $params = [':id' => $orderId];
        if (isset($cols['payment_transaction_id'])) {
            $sets[] = '`payment_transaction_id` = :tx';
            $params[':tx'] = substr(trim($transactionId), 0, 128);
        }
        if (isset($cols['paid_amount_gross'])) {
            $sets[] = '`paid_amount_gross` = COALESCE(:paid_amt, `total_gross`)';
            $params[':paid_amt'] = $paidGross;
        }
        $upd = $this->pdo->prepare(
            self::SQL_UPD_ORDERS . implode(', ', $sets)
            . " WHERE `id` = :id AND COALESCE(`payment_status`, '') <> 'paid' "
            . "AND COALESCE(`status`, '') NOT IN ('cancelled', 'returned')"
        );
        $upd->execute($params);

        return $upd->rowCount() === 1;
    }

    public function markOrderPaymentFailed(int $orderId): void
    {
        $upd = $this->pdo->prepare(
            self::SQL_UPD_ORDERS . "`payment_status` = 'failed' WHERE `id` = :id"
        );
        $upd->execute([':id' => $orderId]);
    }

    public function updateOrderEwalletSettlement(
        int $orderId,
        float $ewalletUsed,
        string $paymentStatus,
        string $orderStatus
    ): void {
        $this->pdo->prepare(
            self::SQL_UPD_ORDERS
            . '`ewallet_used_gross` = :ew, `paid_amount_gross` = :paid, '
            . '`payment_status` = :pst, `status` = :ost WHERE `id` = :id'
        )->execute([
            ':ew' => $ewalletUsed, ':paid' => $ewalletUsed,
            ':pst' => $paymentStatus, ':ost' => $orderStatus, ':id' => $orderId,
        ]);
    }

    public function assignKsefReferenceNumberIfEmpty(int $orderId, string $refNo): void
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ORDERS_TABLE);
        if (!isset($cols['ksef_reference_number'])) {
            return;
        }
        $this->pdo->prepare(
            self::SQL_UPD_ORDERS . '`ksef_reference_number` = :ref '
            . 'WHERE `id` = :id AND (`ksef_reference_number` IS NULL OR `ksef_reference_number` = \'\')'
        )->execute([':ref' => $refNo, ':id' => $orderId]);
    }

    public function provisionDigitalDeliveriesForPaidOrder(int $orderId): int
    {
        return (new SqlShopDigitalDeliveryProvisioner($this->pdo))->provisionForPaidOrder($orderId);
    }
}
