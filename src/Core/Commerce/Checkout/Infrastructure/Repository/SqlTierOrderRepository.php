<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\SharedEmailsTransformer;
use App\Core\Engine\Infrastructure\Repository\SqlRecordSharedEmailRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Commerce\Cart\Domain\Model\CartItem;
use App\Core\Commerce\Checkout\Domain\Model\Order;
use App\Core\Commerce\Checkout\Domain\Model\OrderItem;
use App\Core\Commerce\Checkout\Domain\Repository\CmsOrderRepositoryInterface;
use DateTimeImmutable;
use PDO;

/**
 * SQL PDO implementation for storefront order persistence.
 *
 * @package App\Core\Commerce\Checkout\Infrastructure\Repository
 */
final readonly class SqlTierOrderRepository implements CmsOrderRepositoryInterface
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    public function insertOrder(array $d): int
    {
        $shopPrefix = ActiveTierContext::prefix();
        $ordersTable = ActiveTierContext::tier()->moduleTable('orders');
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $extraCols = '';
        $extraVals = '';
        $params = [
            ':num'     => $d['order_number'],
            ':uid'     => $d['user_id'],
            ':type'    => $d['order_type'],
            ':status'  => $d['status'] ?? 'new',
            ':cmp'     => $d['company_id'],
            ':cnt'     => $d['contact_id'],
            ':bill'    => json_encode($d['billing_address']),
            ':ship'    => json_encode($d['shipping_address']),
            ':smethod' => $d['shipping_method'],
            ':scost'   => $d['shipping_cost_gross'],
            ':pmethod' => $d['payment_method'],
            ':pstatus' => $d['payment_status'] ?? 'pending',
            ':net'     => $d['total_net'],
            ':tax'     => $d['total_tax'],
            ':gross'   => $d['total_gross'],
            ':curr'    => $d['currency'],
            ':note'    => $d['customer_note'],
        ];

        $optionalColumns = [
            'exchange_rate'            => ':exchange_rate',
            'currency_table_no'        => ':curr_table_no',
            'currency_rate_date'       => ':curr_rate_date',
            'shipping_tax_rate'        => ':ship_tax_rate',
            'terms_accepted_at'        => ':terms_at',
            'coupon_code'              => ':coupon_code',
            'discount_gross'           => ':disc_gross',
            'paid_amount_gross'        => ':paid_amt',
            'ewallet_used_gross'       => ':ewallet_amt',
            'gift_card_code'           => ':gift_code',
            'requested_delivery_date'  => ':req_deliv_dt',
            'split_shipment_mode'      => ':split_mode',
            'vies_consultation_number' => ':vies_no',
            'ksef_reference_number'    => ':ksef_no',
            'created_by'               => ':created_by',
            'owner'                    => ':owner',
            'shared_with'              => ':shared_with',
        ];
        if (isset($d['shared_with']) && is_array($d['shared_with'])) {
            $d['shared_with'] = (new SharedEmailsTransformer())->toDatabase($d['shared_with']);
        }
        foreach ($optionalColumns as $col => $param) {
            $canWrite = $col === 'terms_accepted_at'
                ? !empty($d[$col])
                : isset($schemaCols[$col]) && array_key_exists($col, $d);
            if ($canWrite && $d[$col] !== null && $d[$col] !== '') {
                $extraCols .= ", `{$col}`";
                $extraVals .= ", {$param}";
                $params[$param] = $d[$col];
            }
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$shopPrefix}mod_orders_records` ("
            . '`order_number`, `user_id`, `order_type`, `status`, `company_id`, `contact_id`, '
            . '`billing_address`, `shipping_address`, `shipping_method`, `shipping_cost_gross`, '
            . '`payment_method`, `payment_status`, `total_net`, `total_tax`, '
            . '`total_gross`, `currency`, `customer_note`' . $extraCols
            . ') VALUES ('
            . ':num, :uid, :type, :status, :cmp, :cnt, :bill, :ship, :smethod, :scost, '
            . ':pmethod, :pstatus, :net, :tax, :gross, :curr, :note' . $extraVals . ')'
        );
        $stmt->execute($params);
        $newOrderId = (int) $this->pdo->lastInsertId();
        if (isset($d['shared_with']) && SqlTableSchemaHelper::getTableColumns(
            $this->pdo, ActiveTierContext::tier()->coreTable('record_shared_emails')
        ) !== []) {
            (new SqlRecordSharedEmailRepository($this->pdo, ActiveTierContext::prefix()))->syncSharedEmails(
                'orders',
                $newOrderId,
                SharedEmailsTransformer::normalizeEntries($d['shared_with'])
            );
        }

        return $newOrderId;
    }

    public function insertOrderItems(int $orderId, array $cartItems, bool $zeroRated): array
    {
        if ($cartItems === []) {
            return [];
        }
        $shopPrefix = ActiveTierContext::prefix();
        $tuples = [];
        $flat = [];
        $prepared = [];

        foreach ($cartItems as $item) {
            [$unitNet, $effectiveUnitGross, $taxRate, $totalGross, $snap] = $this->computeOrderItemValues(
                $item,
                $zeroRated
            );
            $tuples[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
            array_push(
                $flat,
                $orderId,
                $item->itemType,
                $item->productId,
                $item->variantId,
                $item->serviceId,
                $item->sku,
                $item->itemName,
                $unitNet,
                $effectiveUnitGross,
                $taxRate,
                $item->quantity,
                $totalGross,
                $snap
            );
            $prepared[] = [$item, $unitNet, $effectiveUnitGross, $taxRate, $totalGross];
        }

        $this->pdo->prepare(
            "INSERT INTO `{$shopPrefix}mod_order_items_records` ("
            . '`order_id`, `item_type`, `product_id`, `variant_id`, `service_id`, `sku`, '
            . '`name`, `unit_price_net`, `unit_price_gross`, `tax_rate`, `quantity`, '
            . '`total_gross`, `attributes_snapshot`) VALUES ' . implode(', ', $tuples)
        )->execute($flat);

        $idStmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$shopPrefix}mod_order_items_records` WHERE `order_id` = :oid ORDER BY `id` ASC"
        );
        $idStmt->execute([':oid' => $orderId]);
        $insertedIds = array_values(array_map('intval', $idStmt->fetchAll(PDO::FETCH_COLUMN)));

        $orderItems = [];
        foreach ($prepared as $idx => [$item, $unitNet, $effectiveUnitGross, $taxRate, $totalGross]) {
            $orderItems[] = new OrderItem(
                id: $insertedIds[$idx] ?? 0,
                orderId: $orderId,
                itemType: $item->itemType,
                productId: $item->productId,
                variantId: $item->variantId,
                serviceId: $item->serviceId,
                sku: $item->sku,
                name: $item->itemName,
                unitPriceNet: $unitNet,
                unitPriceGross: $effectiveUnitGross,
                taxRate: $taxRate,
                quantity: $item->quantity,
                totalGross: $totalGross,
                attributesSnapshot: $item->attributesSnapshot
            );
        }

        return $orderItems;
    }

    /** @return array{0: float, 1: float, 2: float, 3: float, 4: ?string} */
    private function computeOrderItemValues(CartItem $item, bool $zeroRated): array
    {
        $snap = null;
        if ($item->attributesSnapshot !== []) {
            $encoded = json_encode($item->attributesSnapshot);
            $snap = is_string($encoded) ? $encoded : null;
        }
        $baseRate = max(0.0, $item->taxRate);
        $taxRate = $zeroRated ? 0.0 : $baseRate;
        $unitNet = $item->unitPriceNet > 0.0
            ? round($item->unitPriceNet, 2)
            : round($item->unitPriceGross / (1.0 + ($baseRate / 100.0)), 2);
        $effectiveUnitGross = $zeroRated ? $unitNet : $item->unitPriceGross;
        $isExclusive = !$zeroRated
            && (($item->attributesSnapshot['tax_calc_mode'] ?? '') === 'exclusive')
            && $unitNet > 0.0;
        $netLine = round($unitNet * $item->quantity, 2);
        $totalGross = $isExclusive
            ? round($netLine + round($netLine * ($taxRate / 100.0), 2), 2)
            : round($effectiveUnitGross * $item->quantity, 2);

        return [$unitNet, $effectiveUnitGross, $taxRate, $totalGross, $snap];
    }

    public function findByNumber(string $orderNumber): ?Order
    {
        $shopPrefix = ActiveTierContext::prefix();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, ActiveTierContext::tier()->moduleTable('orders'));
        $wanted = [
            'id', 'order_number', 'user_id', 'order_type', 'status', 'company_id', 'contact_id',
            'billing_address', 'shipping_address', 'shipping_method', 'shipping_cost_gross',
            'payment_method', 'payment_status', 'total_net', 'total_tax', 'total_gross',
            'currency', 'exchange_rate', 'currency_table_no', 'currency_rate_date',
            'customer_note', 'created_at',
        ];
        $present = $cols === []
            ? $wanted
            : array_values(array_filter($wanted, static fn(string $c): bool => isset($cols[$c])));
        if ($present === []) {
            return null;
        }
        $select = '`' . implode('`, `', $present) . '`';
        $sql = "SELECT {$select} FROM `{$shopPrefix}mod_orders_records` WHERE `order_number` = :num LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':num' => $orderNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $items = $this->hydrateOrderItems((int) $row['id']);

        return $this->hydrateOrder($row, $items);
    }

    private function hydrateOrderItems(int $orderId): array
    {
        $shopPrefix = ActiveTierContext::prefix();
        $sql = 'SELECT `id`, `order_id`, `item_type`, `product_id`, `variant_id`, `service_id`, '
            . '`sku`, `name`, `unit_price_net`, `unit_price_gross`, `tax_rate`, `quantity`, '
            . '`total_gross`, `attributes_snapshot` '
            . "FROM `{$shopPrefix}mod_order_items_records` WHERE `order_id` = :oid";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':oid' => $orderId]);
        $items = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $snap = !empty($r['attributes_snapshot']) ? json_decode((string) $r['attributes_snapshot'], true) : [];
            $items[] = new OrderItem(
                id: (int) $r['id'],
                orderId: (int) $r['order_id'],
                itemType: (string) $r['item_type'],
                productId: !empty($r['product_id']) ? (int) $r['product_id'] : null,
                variantId: !empty($r['variant_id']) ? (int) $r['variant_id'] : null,
                serviceId: !empty($r['service_id']) ? (int) $r['service_id'] : null,
                sku: (string) $r['sku'],
                name: (string) $r['name'],
                unitPriceNet: (float) $r['unit_price_net'],
                unitPriceGross: (float) $r['unit_price_gross'],
                taxRate: (float) $r['tax_rate'],
                quantity: (int) $r['quantity'],
                totalGross: (float) $r['total_gross'],
                attributesSnapshot: is_array($snap) ? $snap : []
            );
        }

        return $items;
    }

    private function hydrateOrder(array $row, array $items): Order
    {
        $billing = !empty($row['billing_address']) ? json_decode((string) $row['billing_address'], true) : [];
        $shipping = !empty($row['shipping_address']) ? json_decode((string) $row['shipping_address'], true) : [];
        $rate = isset($row['exchange_rate']) && (float) $row['exchange_rate'] > 0.0
            ? round((float) $row['exchange_rate'], 8)
            : 1.0;

        return new Order(
            id: (int) $row['id'],
            orderNumber: (string) $row['order_number'],
            userId: !empty($row['user_id']) ? (int) $row['user_id'] : null,
            orderType: (string) $row['order_type'],
            status: (string) $row['status'],
            companyId: !empty($row['company_id']) ? (int) $row['company_id'] : null,
            contactId: (int) $row['contact_id'],
            billingAddress: is_array($billing) ? $billing : [],
            shippingAddress: is_array($shipping) ? $shipping : [],
            shippingMethod: (string) $row['shipping_method'],
            shippingCostGross: (float) $row['shipping_cost_gross'],
            paymentMethod: (string) $row['payment_method'],
            paymentStatus: (string) $row['payment_status'],
            totalNet: (float) $row['total_net'],
            totalTax: (float) $row['total_tax'],
            totalGross: (float) $row['total_gross'],
            currency: (string) $row['currency'],
            customerNote: $row['customer_note'] ? (string) $row['customer_note'] : null,
            createdAt: !empty($row['created_at']) ? new DateTimeImmutable((string) $row['created_at']) : null,
            items: $items,
            exchangeRate: $rate,
            currencyTableNo: !empty($row['currency_table_no']) ? (string) $row['currency_table_no'] : null,
            currencyRateDate: !empty($row['currency_rate_date']) ? (string) $row['currency_rate_date'] : null
        );
    }
}
