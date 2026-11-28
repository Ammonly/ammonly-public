<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;
use App\Core\Sync\Domain\Support\BootstrapSyncCatalogDefaults;

/**
 * Pure domain builder transforming Shop carts and line items into CRM Carts & inventory payloads.
 *
 * @package App\Core\Sync\Domain\Service
 */
final readonly class ShopCartCrmPayloadBuilder
{
    private const array ALLOWED_CART_STATUSES = [
        'active',
        'abandoned',
        'checkout_started',
        'converted_quote',
        'converted_order',
        'archived',
    ];

    private DeclarativeSyncCatalogReaderInterface $catalogReader;

    public function __construct(
        ?DeclarativeSyncCatalogReaderInterface $catalogReader = null,
    ) {
        $this->catalogReader = $catalogReader ?? new BootstrapSyncCatalogDefaults();
    }

    /**
     * @param array<string, mixed>       $shopCart
     * @param list<array<string, mixed>> $items
     * @param array{
     *     identification_type: string,
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     crm_company_id: ?int,
     *     crm_contact_id: ?int
     * }                                 $identity
     * @param array<string, mixed>|null  $existingCrm
     * @return array<string, mixed>
     */
    public function buildHeaderPayload(
        array $shopCart,
        int $shopCartId,
        array $items,
        array $identity,
        int $ownerId,
        ?array $existingCrm,
    ): array {
        $existingNum = trim((string) ($existingCrm['cart_number'] ?? ($shopCart['cart_number'] ?? '')));
        $number = $existingNum !== '' ? $existingNum : $this->catalogReader->formatCartFallbackNumber($shopCartId);
        $rawCurrency = trim((string) ($shopCart['currency'] ?? ''));
        $currency = strtoupper($rawCurrency !== '' ? $rawCurrency : $this->catalogReader->resolveBaseCurrency());
        [$subtotal, $taxTotal, $grandTotal, $itemsCount] = $this->calculateTotals($shopCart, $items);
        $nameLabel = trim($identity['first_name'] . ' ' . $identity['last_name']);
        $subject = $nameLabel !== ''
            ? mb_substr(sprintf('%s — %s (%d)', $number, $nameLabel, $itemsCount), 0, 255)
            : mb_substr(sprintf('Shop %s (%d)', $number, $itemsCount), 0, 255);

        return [
            'cart_number'         => $number,
            'subject'             => $subject,
            'cart_status'         => $this->normalizeCartStatus((string) ($shopCart['cart_status'] ?? 'active')),
            'identification_type' => $identity['identification_type'],
            'contact_id'          => $identity['crm_contact_id'] ?? ($existingCrm['contact_id'] ?? null),
            'company_id'          => $identity['crm_company_id'] ?? ($existingCrm['company_id'] ?? null),
            'shop_cart_id'        => $shopCartId,
            'shop_session_token'  => null,
            'customer_email'      => $identity['email'] !== '' ? $identity['email'] : null,
            'customer_first_name' => $identity['first_name'] !== '' ? $identity['first_name'] : null,
            'customer_last_name'  => $identity['last_name'] !== '' ? $identity['last_name'] : null,
            'coupon_code'         => $shopCart['coupon_code'] ?? null,
            'currency'            => $currency,
            'exchange_rate'       => 1.0,
            'items_count'         => $itemsCount,
            'subtotal'            => $subtotal,
            'tax_total'           => $taxTotal,
            'grand_total'         => $grandTotal,
            'last_activity_at'    => $shopCart['last_activity_at'] ?? gmdate('Y-m-d H:i:s'),
            'special_access'      => (int) ($shopCart['special_access'] ?? 1),
            'status'              => 'active',
            'owner'               => (int) ($existingCrm['owner'] ?? $ownerId),
            'owner_type'          => 'user',
            'created_by'          => (int) ($existingCrm['created_by'] ?? $ownerId),
        ];
    }

    /**
     * @param list<array<string, mixed>>           $items
     * @param callable(string, ?int): (?int)       $resolveCrmItemId
     * @return list<array<string, mixed>>
     */
    public function buildInventoryRows(array $items, int $ownerId, callable $resolveCrmItemId): array
    {
        $rows = [];
        foreach ($items as $item) {
            $type = strtolower((string) ($item['item_type'] ?? 'product')) === 'service' ? 'service' : 'product';
            $shopProdId = isset($item['product_id']) ? (int) $item['product_id'] : null;
            $shopSvcId = isset($item['service_id']) ? (int) $item['service_id'] : null;
            $crmItemId = $resolveCrmItemId($type, $type === 'service' ? $shopSvcId : $shopProdId);
            $qty = max(1.0, (float) ($item['quantity'] ?? 1));
            $unitNet = round((float) ($item['unit_price_net'] ?? 0), 4);
            $taxPct = round((float) ($item['tax_rate'] ?? 0.0), 4);
            $net = round($unitNet * $qty, 2);
            $grossRaw = round((float) ($item['total_gross'] ?? 0), 2);
            $gross = $grossRaw > 0.0 ? $grossRaw : round($net * (1.0 + $taxPct / 100.0), 2);

            $rows[] = [
                'item_id'              => $crmItemId,
                'product_id'           => $crmItemId,
                'variant_id'           => isset($item['variant_id']) ? (int) $item['variant_id'] : null,
                'sku'                  => $item['sku'] ?? null,
                'item_type'            => $type,
                'item_name'            => mb_substr((string) ($item['item_name'] ?? ''), 0, 255),
                'quantity'             => $qty,
                'unit_price'           => $unitNet,
                'price_after_discount' => $unitNet,
                'net_amount'           => $net,
                'tax_percent'          => $taxPct,
                'tax_amount'           => max(0.0, round($gross - $net, 2)),
                'gross_amount'         => $gross,
                'created_by'           => $ownerId,
                'owner'                => $ownerId,
            ];
        }

        return $rows;
    }

    public function normalizeCartStatus(string $status): string
    {
        $clean = strtolower(trim($status));

        return in_array($clean, self::ALLOWED_CART_STATUSES, true) ? $clean : 'active';
    }

    /**
     * @param array<string, mixed>       $shopCart
     * @param list<array<string, mixed>> $items
     * @return array{0: float, 1: float, 2: float, 3: int}
     */
    private function calculateTotals(array $shopCart, array $items): array
    {
        if ($items === []) {
            $net = round((float) ($shopCart['total_net'] ?? 0), 2);
            $gross = round((float) ($shopCart['total_gross'] ?? 0), 2);

            return [$net, max(0.0, round($gross - $net, 2)), $gross, (int) ($shopCart['items_count'] ?? 0)];
        }
        $netSum = 0.0;
        $grossSum = 0.0;
        foreach ($items as $item) {
            $qty = max(1.0, (float) ($item['quantity'] ?? 1));
            $net = round((float) ($item['unit_price_net'] ?? 0) * $qty, 2);
            $taxPct = (float) ($item['tax_rate'] ?? 0.0);
            $grossRaw = round((float) ($item['total_gross'] ?? 0), 2);
            $gross = $grossRaw > 0.0 ? $grossRaw : round($net * (1.0 + $taxPct / 100.0), 2);
            $netSum += $net;
            $grossSum += $gross;
        }
        $count = max(count($items), (int) ($shopCart['items_count'] ?? 0));

        return [round($netSum, 2), max(0.0, round($grossSum - $netSum, 2)), round($grossSum, 2), $count];
    }
}
