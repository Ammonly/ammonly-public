<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\ConversionFieldAutoCopyHelper;
use App\Core\Engine\Application\Service\LineItemsCalculationService;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\Workspace\Logistics\PurchaseOrders\Domain\Repository\PurchaseOrderCatalogReadRepositoryInterface;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\WarehouseDocumentConversionDto;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;

/**
 * Builds header payloads and line-item rows (quantitative, commercial, or purchase-priced)
 * for universal document conversions with automatic matching-field copying.
 */
final readonly class CommercialDocumentConversionBuilder
{
    private const array SUBJECT_KEYS = [
        'subject', 'po_number', 'order_number', 'quote_number',
        'proforma_number', 'invoice_number', 'document_number',
    ];

    private LineItemsCalculationService $calculator;

    public function __construct(
        private ?MetadataRepositoryInterface $metadataRepo = null,
        private ?PurchaseOrderCatalogReadRepositoryInterface $poCatalogRepo = null,
        ?LineItemsCalculationService $calculator = null,
    ) {
        $this->calculator = $calculator ?? new LineItemsCalculationService();
    }

    /**
     * @param array<string, mixed> $input
     * @return array{payload: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public function buildConversionData(array $input): array
    {
        $spec = $input['spec'];
        $source = $input['source'];
        $targetModule = (string) $spec['target_module'];
        $allowedKeys = ConversionFieldAutoCopyHelper::resolveTargetFieldKeys(
            $this->metadataRepo,
            (int) $spec['target_module_id']
        );
        $ctx = [
            'source_module' => $input['source_module'], 'source_id' => $input['source_id'],
            'target_module' => $targetModule, 'source' => $source,
            'auto_copied' => ConversionFieldAutoCopyHelper::copyMatchingFields($source, $allowedKeys),
            'warehouse_id' => $input['warehouse_id'],
            'subject' => $this->resolveSubject($input['source_module'], $input['source_id'], $source),
            'notes' => trim((string) ($source['notes'] ?? $source['description'] ?? '')),
            'today' => $input['dto']->resolvedOperationDate(), 'supplier_row' => $input['supplier_row'] ?? null,
        ];
        if (($spec['line_mode'] ?? 'quantitative') === 'quantitative') {
            return [
                'payload' => $this->buildWarehouseTargetPayload($ctx),
                'items' => $this->projectQuantitativeLines($input['raw_items']),
            ];
        }
        return $targetModule === 'purchase_orders'
            ? $this->buildPurchaseOrderTarget($ctx, $input['raw_items'])
            : $this->buildCommercialTarget($ctx, $input['raw_items']);
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function buildWarehouseTargetPayload(array $ctx): array
    {
        [$sourceModule, $targetModule, $sourceId] = [
            (string) $ctx['source_module'], (string) $ctx['target_module'], (int) $ctx['source_id'],
        ];
        $payload = array_merge($ctx['auto_copied'], [
            'document_status' => 'draft', 'warehouse_id' => (int) $ctx['warehouse_id'],
            'operation_date' => (string) $ctx['today'], 'subject' => (string) $ctx['subject'],
        ]);
        if ($ctx['notes'] !== '') {
            $payload['notes'] = $ctx['notes'];
        }
        if ($sourceModule === 'warehouse_transfers_out' && $targetModule === 'warehouse_transfers_in') {
            $srcWh = (int) ($ctx['source']['warehouse_id'] ?? 0);
            if ($srcWh > 0) {
                $payload['source_warehouse_id'] = $srcWh;
            }
            $payload['paired_mw_id'] = $sourceId;
            return $payload;
        }
        if ($sourceModule === 'cost_invoices') {
            $payload['cost_invoice_id'] = $sourceId;
        } elseif ($sourceModule === 'purchase_orders') {
            $payload['purchase_order_id'] = $sourceId;
        } elseif ($targetModule === 'goods_issues') {
            $payload['source_document_ref'] = "{$sourceModule}:{$sourceId}";
        }
        $this->applyCounterpartyFallback($payload, $ctx['source'], $targetModule);
        return $payload;
    }

    /** @param array<string, mixed> $payload @param array<string, mixed> $source */
    private function applyCounterpartyFallback(array &$payload, array $source, string $targetModule): void
    {
        if ($targetModule === 'goods_issues' && empty($payload['company_id']) && !empty($source['company_id'])) {
            $payload['company_id'] = (int) $source['company_id'];
        } elseif ($targetModule === 'goods_receipts' && empty($payload['supplier_id'])) {
            $supId = (int) ($source['supplier_id'] ?? $source['company_id'] ?? 0);
            if ($supId > 0) {
                $payload['supplier_id'] = $supId;
            }
        }
    }

    /**
     * @param array<string, mixed>       $ctx
     * @param list<array<string, mixed>> $rawItems
     * @return array{payload: array<string, mixed>, items: list<array<string, mixed>>}
     */
    private function buildPurchaseOrderTarget(array $ctx, array $rawItems): array
    {
        $source = $ctx['source'];
        $lines = $this->projectPurchaseOrderLines($rawItems);
        $currency = $this->resolveDocumentCurrency($source);
        $rate = max(0.000001, (float) ($source['exchange_rate'] ?? 1.0));
        $calc = $lines !== []
            ? $this->calculator->calculateItemsSummary($lines, $currency, $rate, true, true, false)
            : ['items' => [], 'summary' => []];
        $sum = is_array($calc['summary'] ?? null) ? $calc['summary'] : [];
        $subtotal = round((float) ($sum['total_after_discount'] ?? $sum['total_net'] ?? 0.0), 2);
        $gross = round((float) ($sum['total_gross'] ?? 0.0), 2);

        $payload = array_merge($ctx['auto_copied'], [
            'subject' => (string) $ctx['subject'], 'po_status' => 'draft',
            'warehouse_id' => (int) $ctx['warehouse_id'], 'source_order_id' => (int) $ctx['source_id'],
            'order_date' => (string) $ctx['today'], 'currency' => $currency, 'exchange_rate' => $rate,
            'subtotal' => $subtotal, 'discount_total' => round((float) ($sum['total_discount'] ?? 0.0), 2),
            'tax_total' => round((float) ($sum['total_tax'] ?? 0.0), 2), 'grand_total' => $gross,
            'remaining_amount' => $gross, 'remaining_cost_net' => $subtotal, 'cost_settlement_status' => 'unsettled',
        ]);
        if ($ctx['notes'] !== '') {
            $payload['notes'] = $ctx['notes'];
        }
        return ['payload' => $payload, 'items' => $calc['items']];
    }

    /**
     * @param array<string, mixed>       $ctx
     * @param list<array<string, mixed>> $rawItems
     * @return array{payload: array<string, mixed>, items: list<array<string, mixed>>}
     */
    private function buildCommercialTarget(array $ctx, array $rawItems): array
    {
        $source = $ctx['source'];
        $items = $this->projectCommercialLines($rawItems);
        $currency = $this->resolveDocumentCurrency($source);
        $rate = max(0.000001, (float) ($source['exchange_rate'] ?? 1.0));
        $calc = $items !== []
            ? $this->calculator->calculateItemsSummary($items, $currency, $rate, true, true, false)
            : ['items' => [], 'summary' => []];
        $sum = is_array($calc['summary'] ?? null) ? $calc['summary'] : [];
        $subtotal = round((float) ($sum['total_after_discount'] ?? $sum['total_net'] ?? $source['subtotal'] ?? 0.0), 2);
        $discount = round((float) ($sum['total_discount'] ?? $source['discount_total'] ?? 0.0), 2);
        $tax = round((float) ($sum['total_tax'] ?? $source['tax_total'] ?? 0.0), 2);
        $gross = round((float) ($sum['total_gross'] ?? $source['grand_total'] ?? 0.0), 2);

        $base = array_merge($ctx['auto_copied'], [
            'currency' => $currency, 'exchange_rate' => $rate,
            'subtotal' => $subtotal, 'discount_total' => $discount,
            'tax_total' => $tax, 'grand_total' => $gross,
            'remaining_amount' => $gross, 'issue_date' => (string) $ctx['today'],
        ]);
        if (empty($base['contact_id']) && !empty($source['account_id']) && (int) $source['account_id'] > 0) {
            $base['contact_id'] = (int) $source['account_id'];
        }
        $payload = $ctx['target_module'] === 'cost_invoices'
            ? $this->finalizeCostInvoicePayload($base, $ctx)
            : $this->finalizeSalesInvoicePayload($base, $ctx);

        return ['payload' => $payload, 'items' => $calc['items']];
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $ctx @return array<string, mixed> */
    private function finalizeCostInvoicePayload(array $base, array $ctx): array
    {
        $source = $ctx['source'];
        $supplier = is_array($ctx['supplier_row'] ?? null) ? $ctx['supplier_row'] : [];
        $poNo = trim((string) ($source['po_number'] ?? ('PO-' . (int) $ctx['source_id'])));
        $supName = trim((string) ($supplier['name'] ?? ''));
        $supNip = trim((string) ($supplier['tax_identifier'] ?? $supplier['nip'] ?? ''));
        [$subject, $notes] = [(string) $ctx['subject'], (string) $ctx['notes']];
        unset($base['subject'], $base['contact_id'], $base['discount_total']);

        return array_merge($base, [
            'invoice_number' => 'DRAFT-' . $poNo, 'invoice_kind' => 'VAT', 'invoice_status' => 'verification',
            'acquisition_source' => 'manual_upload', 'unallocated_cost_net' => $base['subtotal'] ?? 0.0,
            'cost_allocation_status' => 'unsettled',
            'seller_name' => $supName !== '' ? $supName : 'Supplier',
            'seller_nip' => $supNip !== '' ? $supNip : '0000000000',
            'description' => $notes !== '' ? "{$subject}\n{$notes}" : $subject,
        ]);
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $ctx @return array<string, mixed> */
    private function finalizeSalesInvoicePayload(array $base, array $ctx): array
    {
        $base['subject'] = (string) $ctx['subject'];
        $linkCol = match ((string) $ctx['source_module']) {
            'quotes' => 'quote_id', 'orders' => 'order_id', 'proforma_invoices' => 'proforma_id', default => null,
        };
        if ($linkCol !== null) {
            $base[$linkCol] = (int) $ctx['source_id'];
        }
        if ($ctx['target_module'] === 'proforma_invoices') {
            $base['proforma_status'] = 'draft';
            return $base;
        }
        [$base['invoice_status'], $base['invoice_kind'], $base['sale_date']] = ['draft', 'VAT', (string) $ctx['today']];
        if ($ctx['notes'] !== '' && empty($base['footer_notes'])) {
            $base['footer_notes'] = (string) $ctx['notes'];
        }
        return $base;
    }

    /** @param array<string, mixed> $source */
    private function resolveSubject(string $sourceModule, int $sourceId, array $source): string
    {
        foreach (self::SUBJECT_KEYS as $key) {
            $val = trim((string) ($source[$key] ?? ''));
            if ($val !== '') {
                return $val;
            }
        }

        return ucfirst(str_replace('_', ' ', $sourceModule)) . ' #' . $sourceId;
    }

    /** @param array<string, mixed> $source */
    private function resolveDocumentCurrency(array $source): string
    {
        $curr = strtoupper(trim((string) ($source['currency'] ?? '')));

        return $curr !== '' ? $curr : ($this->poCatalogRepo?->resolveTierDefaultCurrency() ?? '');
    }

    /** @param list<array<string, mixed>> $rawItems @return list<array<string, mixed>> */
    private function projectQuantitativeLines(array $rawItems): array
    {
        $clean = [];
        foreach ($rawItems as $idx => $item) {
            if ($this->isActiveLine($item)) {
                $clean[] = $this->mapBaseLineFields($item, (int) $idx);
            }
        }
        return $clean;
    }

    /** @param list<array<string, mixed>> $rawItems @return list<array<string, mixed>> */
    private function projectCommercialLines(array $rawItems): array
    {
        $clean = [];
        foreach ($rawItems as $idx => $item) {
            if (!$this->isActiveLine($item)) {
                continue;
            }
            $copy = $item;
            unset($copy['id'], $copy['record_id'], $copy['line_uuid'], $copy['paid_amount'], $copy['settled_cost_net']);
            $copy['sort_order'] = ((int) $idx + 1) * 10;
            $clean[] = $copy;
        }
        return $clean;
    }

    /** @param list<array<string, mixed>> $rawItems @return list<array<string, mixed>> */
    private function projectPurchaseOrderLines(array $rawItems): array
    {
        $catalogCosts = $this->loadCatalogPurchasePrices($rawItems);
        $clean = [];
        foreach ($rawItems as $idx => $item) {
            if ($this->isActiveLine($item)) {
                $clean[] = $this->mapPurchaseOrderLine($item, (int) $idx, $catalogCosts);
            }
        }
        return $clean;
    }

    /** @param array<string, mixed> $item */
    private function isActiveLine(array $item): bool
    {
        return (int) ($item['is_before_correction'] ?? 0) !== 1 && (float) ($item['quantity'] ?? 0.0) > 0.0;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function mapBaseLineFields(array $item, int $idx): array
    {
        $type = strtolower(trim((string) ($item['item_type'] ?? 'product')));
        $itemId = !empty($item['item_id']) && (int) $item['item_id'] > 0 ? (int) $item['item_id'] : null;

        return [
            'item_id'         => $itemId,
            'item_type'       => in_array($type, ['product', 'service', 'digital'], true) ? $type : 'product',
            'item_name'       => trim((string) ($item['item_name'] ?? 'Item')),
            'sku'             => trim((string) ($item['sku'] ?? '')),
            'group_name'      => trim((string) ($item['group_name'] ?? '')),
            'unit'            => trim((string) ($item['unit'] ?? 'pcs')) ?: 'pcs',
            'quantity_format' => trim((string) ($item['quantity_format'] ?? 'decimal_2')) ?: 'decimal_2',
            'quantity'        => (float) $item['quantity'],
            'comment'         => trim((string) ($item['comment'] ?? '')),
            'sort_order'      => ($idx + 1) * 10,
        ];
    }

    /**
     * @param array<string, mixed>                                       $item
     * @param array<string, array{price: float, supplier_name: string}>  $catalogCosts
     * @return array<string, mixed>
     */
    private function mapPurchaseOrderLine(array $item, int $idx, array $catalogCosts): array
    {
        $base = $this->mapBaseLineFields($item, $idx);
        $itemId = $base['item_id'] ?? 0;
        $catEntry = $itemId > 0 ? ($catalogCosts["{$base['item_type']}:{$itemId}"] ?? null) : null;
        $rowCost = (float) ($item['purchase_cost'] ?? 0.0);
        $unitPrice = $rowCost > 0.0 ? $rowCost : (float) ($catEntry['price'] ?? 0.0);
        if ($base['group_name'] === '' && !empty($catEntry['supplier_name'])) {
            $base['group_name'] = $catEntry['supplier_name'];
        }

        return array_merge($base, [
            'unit_price'    => $unitPrice,
            'purchase_cost' => $unitPrice,
            'tax_rate_id'   => !empty($item['tax_rate_id']) ? (int) $item['tax_rate_id'] : null,
            'tax_percent'   => (float) ($item['tax_percent'] ?? 0.0),
            'tax_code'      => trim((string) ($item['tax_code'] ?? '')),
            'tax_mode'      => 'individual',
            'discount_mode' => 'individual',
        ]);
    }

    /**
     * @param list<array<string, mixed>> $rawItems
     * @return array<string, array{price: float, supplier_name: string}>
     */
    private function loadCatalogPurchasePrices(array $rawItems): array
    {
        if ($this->poCatalogRepo === null) {
            return [];
        }
        $byType = [];
        foreach ($rawItems as $item) {
            $id = !empty($item['item_id']) ? (int) $item['item_id'] : 0;
            $type = CatalogStockItemType::tryFromNormalized((string) ($item['item_type'] ?? 'product'));
            if ($id > 0 && $type !== null) {
                $byType[$type->value][$id] = $id;
            }
        }
        $map = [];
        foreach ($byType as $typeVal => $ids) {
            $enum = CatalogStockItemType::from($typeVal);
            foreach ($this->poCatalogRepo->fetchCatalogReorderRows($enum, array_values($ids)) as $cid => $row) {
                $map["{$typeVal}:{$cid}"] = [
                    'price'         => $row['purchase_price'] !== null ? (float) $row['purchase_price'] : 0.0,
                    'supplier_name' => trim((string) ($row['supplier_name'] ?? '')),
                ];
            }
        }

        return $map;
    }
}
