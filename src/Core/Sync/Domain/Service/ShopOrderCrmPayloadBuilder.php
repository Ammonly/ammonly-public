<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain builder transforming Shop order records and line items into CRM order and inventory rows.
 *
 * @package App\Core\Sync\Domain\Service
 */
final readonly class ShopOrderCrmPayloadBuilder
{
    private ShopOrderStatusSyncMapper $statusMapper;

    public function __construct(?ShopOrderStatusSyncMapper $statusMapper = null)
    {
        $this->statusMapper = $statusMapper ?? new ShopOrderStatusSyncMapper();
    }

    /**
     * Builds a normalized `c_mod_orders_records` header dictionary.
     *
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    public function buildHeaderPayload(
        array $order,
        array $items,
        string $orderNumber,
        int $currencyId = 1
    ): array {
        $hasProducts = false;
        $hasServices = false;
        foreach ($items as $it) {
            if (($it['item_type'] ?? 'product') === 'service') {
                $hasServices = true;
            } else {
                $hasProducts = true;
            }
        }

        $currency = strtoupper((string) ($order['currency'] ?? 'EUR'));
        [$exchangeRate, $rateTableNo, $rateDate] = $this->extractCurrencySnapshot($order);
        $subtotal = round((float) ($order['subtotal'] ?? $order['total_net'] ?? 0.0), 4);
        $taxTotal = round((float) ($order['tax_total'] ?? $order['total_tax'] ?? 0.0), 4);
        $discount = round((float) ($order['discount_total'] ?? $order['discount_gross'] ?? 0.0), 4);
        $grandTotal = round((float) ($order['grand_total'] ?? $order['total_gross'] ?? 0.0), 4);
        $crmStatus = $this->statusMapper->mapShopToCrmStatus(
            (string) ($order['status'] ?? 'new'),
            (string) ($order['payment_status'] ?? 'pending')
        );
        $crmCmpId = $this->positiveIntOrNull($order['crm_company_id'] ?? null);
        $crmCntId = $this->positiveIntOrNull($order['crm_contact_id'] ?? null);

        return [
            'shop_order_id'      => $this->positiveIntOrNull($order['id'] ?? null),
            'subject'            => 'Shop Order ' . $orderNumber,
            'order_number'       => $orderNumber,
            'order_status'       => $crmStatus,
            'category'           => $this->statusMapper->resolveOrderCategory($hasProducts, $hasServices),
            'order_source'       => 'shop_sync',
            'company_id'         => $crmCmpId,
            'account_id'         => $crmCntId,
            'delivery_date'      => date('Y-m-d', strtotime('+3 days')),
            'currency'           => $currency,
            'currency_id'        => max(1, $currencyId),
            'exchange_rate'      => $exchangeRate,
            'currency_table_no'  => $rateTableNo,
            'currency_rate_date' => $rateDate,
            'subtotal'        => $subtotal,
            'tax_total'       => $taxTotal,
            'discount_total'  => $discount,
            'grand_total'     => $grandTotal,
            'subtotal_net'    => $subtotal,
            'discount_net'    => $discount,
            'tax_amount'      => $taxTotal,
            'total_net'       => $subtotal,
            'total_gross'     => $grandTotal,
            'shipping_method' => (string) ($order['shipping_method'] ?? 'courier'),
            'payment_method'  => (string) ($order['payment_method'] ?? 'transfer'),
            'payment_status'  => (string) ($order['payment_status'] ?? 'pending'),
            'description'     => $this->buildOrderDescription($order),
            'status'          => 'active',
            'special_access'  => 1,
            'created_by'      => max(1, (int) ($order['resolved_owner'] ?? 1)),
            'owner'           => max(1, (int) ($order['resolved_owner'] ?? 1)),
            'co_owners'       => $order['resolved_co_owners'] ?? null,
            'shared_with'     => $order['resolved_shared_with'] ?? null,
        ];
    }

    /**
     * Builds normalized `c_mod_orders_inventory` rows including shipping line item when applicable.
     *
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public function buildInventoryRows(array $order, array $items): array
    {
        $currency = strtoupper((string) ($order['currency'] ?? 'EUR'));
        [$exchangeRate] = $this->extractCurrencySnapshot($order);
        $rows = [];
        foreach ($items as $item) {
            $row = $this->buildSingleInventoryRow($item, $currency);
            $row['exchange_rate'] = $exchangeRate;
            $rows[] = $row;
        }

        $shipGross = round((float) ($order['shipping_cost_gross'] ?? 0.0), 2);
        if ($shipGross > 0.0 && $rows !== []) {
            $shipTaxRate = $this->resolveShippingTaxRate($order, $items);
            $shipNet = $shipTaxRate > 0.0
                ? round($shipGross / (1.0 + ($shipTaxRate / 100.0)), 4)
                : round($shipGross, 4);
            $rows[] = [
                'item_id'       => null,
                'item_type'     => 'service',
                'item_name'     => 'Shipping (' . (string) ($order['shipping_method'] ?? 'courier') . ')',
                'currency'      => $currency,
                'exchange_rate' => $exchangeRate,
                'unit'          => 'usl',
                'quantity'      => 1.0,
                'unit_price'    => $shipNet,
                'net_amount'    => $shipNet,
                'tax_percent'   => $shipTaxRate,
                'tax_amount'    => round($shipGross - $shipNet, 4),
                'gross_amount'  => $shipGross,
                'comment'       => null,
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function buildSingleInventoryRow(array $item, string $currency): array
    {
        $isService = ($item['item_type'] ?? 'product') === 'service';
        $qty = max(1, (int) ($item['quantity'] ?? 1));
        $unitNet = (float) ($item['unit_price_net'] ?? 0.0);
        $gross = (float) ($item['total_gross'] ?? 0.0);
        $net = round($unitNet * $qty, 4);
        $taxRate = $this->resolveItemTaxRate($item, $net, $gross);
        $crmItemId = $isService ? ($item['crm_service_id'] ?? null) : ($item['crm_product_id'] ?? null);
        $unit = (string) ($isService ? ($item['service_unit'] ?? 'usl') : ($item['product_unit'] ?? 'szt'));

        return [
            'item_id'      => $crmItemId !== null && (int) $crmItemId > 0 ? (int) $crmItemId : null,
            'item_type'    => $isService ? 'service' : 'product',
            'item_name'    => (string) ($item['name'] ?? $item['item_name'] ?? ''),
            'currency'     => $currency,
            'unit'         => $unit !== '' ? $unit : 'szt',
            'quantity'     => (float) $qty,
            'unit_price'   => $unitNet,
            'net_amount'   => $net,
            'tax_percent'  => $taxRate,
            'tax_amount'   => round($gross - $net, 4),
            'gross_amount' => $gross,
            'comment'      => !empty($item['sku']) ? ('SKU: ' . $item['sku']) : null,
        ];
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $items
     */
    private function resolveShippingTaxRate(array $order, array $items): float
    {
        if (isset($order['shipping_tax_rate']) && is_numeric($order['shipping_tax_rate'])) {
            return max(0.0, round((float) $order['shipping_tax_rate'], 2));
        }

        $orderTax = $order['tax_total'] ?? $order['total_tax'] ?? null;
        if ($orderTax !== null && is_numeric($orderTax) && round((float) $orderTax, 4) <= 0.0) {
            return 0.0;
        }

        $orderNet = (float) ($order['subtotal'] ?? $order['total_net'] ?? 0.0);
        $headerFallback = ($orderNet > 0.0 && is_numeric($orderTax) && (float) $orderTax > 0.0)
            ? round((((float) $orderTax) / $orderNet) * 100.0, 2)
            : 0.0;

        return $this->resolveDominantItemTaxRate($items) ?? $headerFallback;
    }

    /** @param list<array<string, mixed>> $items */
    private function resolveDominantItemTaxRate(array $items): ?float
    {
        $weights = [];
        $ratesByKey = [];
        foreach ($items as $it) {
            $qty = max(1, (int) ($it['quantity'] ?? 1));
            $net = round(((float) ($it['unit_price_net'] ?? 0.0)) * $qty, 4);
            $gross = (float) ($it['total_gross'] ?? 0.0);
            if (!array_key_exists('tax_rate', $it) && ($net <= 0.0 || $gross <= 0.0)) {
                continue;
            }
            $rate = $this->resolveItemTaxRate($it, $net, $gross);
            $key = sprintf('%.2f', $rate);
            $weight = $gross > 0.0 ? $gross : max(0.01, $net);
            $weights[$key] = ($weights[$key] ?? 0.0) + $weight;
            $ratesByKey[$key] = $rate;
        }
        if ($weights === []) {
            return null;
        }

        $bestKey = null;
        $bestWeight = -1.0;
        foreach ($weights as $key => $weight) {
            $isTieHigherRate = abs($weight - $bestWeight) < 0.0001
                && $bestKey !== null
                && $ratesByKey[$key] > $ratesByKey[$bestKey];
            if ($weight > $bestWeight || $isTieHigherRate) {
                $bestWeight = $weight;
                $bestKey = $key;
            }
        }

        return $ratesByKey[$bestKey];
    }

    /** @param array<string, mixed> $item */
    private function resolveItemTaxRate(array $item, float $net, float $gross): float
    {
        if (isset($item['tax_rate']) && is_numeric($item['tax_rate'])) {
            return max(0.0, round((float) $item['tax_rate'], 2));
        }

        return ($net > 0.0 && $gross > $net)
            ? round((($gross - $net) / $net) * 100.0, 2)
            : 0.0;
    }

    /** @param array<string, mixed> $order */
    private function buildOrderDescription(array $order): ?string
    {
        $parts = [];
        $note = trim((string) ($order['customer_note'] ?? ''));
        if ($note !== '') {
            $parts[] = $note;
        }
        $shipMethod = trim((string) ($order['shipping_method'] ?? ''));
        $payMethod = trim((string) ($order['payment_method'] ?? ''));
        if ($shipMethod !== '' || $payMethod !== '') {
            $parts[] = sprintf('Shipping: %s | Payment: %s', $shipMethod ?: 'courier', $payMethod ?: 'transfer');
        }

        return $parts !== [] ? implode("\n", $parts) : null;
    }

    /**
     * @param array<string, mixed> $order
     * @return array{0: float, 1: ?string, 2: ?string}
     */
    private function extractCurrencySnapshot(array $order): array
    {
        $rate = isset($order['exchange_rate']) && (float) $order['exchange_rate'] > 0.0
            ? round((float) $order['exchange_rate'], 8)
            : 1.0;
        $tableNo = isset($order['currency_table_no']) && trim((string) $order['currency_table_no']) !== ''
            ? trim((string) $order['currency_table_no'])
            : null;
        $rateDate = isset($order['currency_rate_date']) && trim((string) $order['currency_rate_date']) !== ''
            ? trim((string) $order['currency_rate_date'])
            : null;

        return [$rate, $tableNo, $rateDate];
    }

    private function positiveIntOrNull(mixed $raw): ?int
    {
        return isset($raw) && (int) $raw > 0 ? (int) $raw : null;
    }
}
