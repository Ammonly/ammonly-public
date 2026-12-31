<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\PurchaseOrders\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LineItemsApplicationService;
use App\Core\Engine\Application\Service\LineItemsCalculationService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Logistics\PurchaseOrders\Application\Dto\CatalogReorderPreviewQueryDto;
use App\Modules\Workspace\Logistics\PurchaseOrders\Application\Dto\CreatePurchaseOrderFromCatalogDto;
use App\Modules\Workspace\Logistics\PurchaseOrders\Domain\Repository\PurchaseOrderCatalogReadRepositoryInterface;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Repository\WarehouseStockReadRepositoryInterface;

/**
 * Application service building reorder previews and creating draft Purchase Orders (`#158`)
 * from selected catalog rows (`products`, `services`, `digitals`) with per-supplier line grouping
 * (`group_by_supplier`) or per-supplier document splitting (`split_by_supplier`).
 */
final readonly class CatalogPurchaseOrderCreatorService
{
    private const int PURCHASE_ORDERS_MODULE_ID = 158;
    private const string UNASSIGNED_SUPPLIER_GROUP = 'Unassigned Supplier';

    private LineItemsCalculationService $calculator;

    public function __construct(
        private UniversalCrudServiceInterface $crudService,
        private LineItemsApplicationService $lineItemsService,
        private PermissionGuard $permissionGuard,
        private WarehouseStockReadRepositoryInterface $warehouseReadRepository,
        private PurchaseOrderCatalogReadRepositoryInterface $catalogReadRepository,
        ?LineItemsCalculationService $calculator = null,
    ) {
        $this->calculator = $calculator ?? new LineItemsCalculationService();
    }

    /** @return array<string, mixed> */
    public function previewReorder(CatalogReorderPreviewQueryDto $dto, PermissionContext $context): array
    {
        $itemType = $this->assertCatalogReorderAuthorized($dto->catalogModule, $context);
        $ids = $dto->resolvedIds();
        if ($ids === []) {
            throw new ValidationException(['ids' => 'Select at least one catalog item.']);
        }
        $rowsById = $this->loadAuthorizedCatalogRows($dto->catalogModule, $itemType, $ids, $context);
        $suppliersById = $this->loadAuthorizedSuppliers($context);
        $items = [];
        foreach ($ids as $id) {
            $items[] = $this->projectPreviewItem($id, $rowsById[$id], $suppliersById, $itemType);
        }

        return [
            'catalog_module' => $dto->catalogModule,
            'currency'       => $this->catalogReadRepository->resolveTierDefaultCurrency(),
            'warehouses'     => $this->loadAuthorizedWarehouses($context),
            'suppliers'      => array_values($suppliersById),
            'items'          => $items,
        ];
    }

    /** @return array<string, mixed> */
    public function createFromCatalog(CreatePurchaseOrderFromCatalogDto $dto, PermissionContext $context): array
    {
        $itemType = $this->assertCatalogReorderAuthorized($dto->catalogModule, $context);
        $warehouse = $this->assertValidWarehouse($dto->resolvedWarehouseId(), $context);
        $requestedItems = $dto->normalizedItems();
        $ids = array_values(array_unique(array_map(static fn(array $r): int => $r['id'], $requestedItems)));
        $rowsById = $this->loadAuthorizedCatalogRows($dto->catalogModule, $itemType, $ids, $context);
        $suppliersById = $this->loadAuthorizedSuppliers($context);

        $headerSupplierId = $dto->resolvedSupplierId();
        if ($headerSupplierId !== null && !isset($suppliersById[$headerSupplierId])) {
            throw new ValidationException(['supplier_id' => 'Selected supplier was not found or is not accessible.']);
        }
        $lines = [];
        foreach ($requestedItems as $req) {
            $lines[] = $this->buildPreparedLine($req, $rowsById[$req['id']], $suppliersById, $itemType);
        }
        $mode = $dto->resolvedGroupingMode();
        $currency = $this->catalogReadRepository->resolveTierDefaultCurrency();
        $created = $mode === 'split_by_supplier'
            ? $this->createSplitBySupplierOrders($lines, $dto, $warehouse, $suppliersById, $currency, $context)
            : [$this->createSingleGroupedOrder($lines, $dto, $warehouse, $headerSupplierId, $currency, $context)];

        return [
            'grouping_mode' => $mode, 'created_count' => count($created), 'purchase_orders' => $created,
            'redirect_url' => count($created) === 1
                ? '/logistics/purchase-orders/' . $created[0]['id'] : '/logistics/purchase-orders',
        ];
    }

    /**
     * @param array<string, mixed>                     $row
     * @param array<int, array{id: int, name: string}> $suppliersById
     * @return array<string, mixed>
     */
    private function projectPreviewItem(int $id, array $row, array $suppliersById, CatalogStockItemType $type): array
    {
        $stock = (float) ($row['stock_quantity'] ?? 0.0);
        $min = (float) ($row['min_stock_level'] ?? 0.0);
        $diff = (float) ($row['stock_min_diff'] ?? ($stock - $min));
        $supId = !empty($row['supplier_id']) ? (int) $row['supplier_id'] : null;
        $supName = $this->resolveSupplierLabel($supId, $row, $suppliersById);
        $qtyFormat = (string) ($row['quantity_format'] ?? 'decimal_2');
        $rawQty = $diff < 0.0 ? abs($diff) : max(1.0, $min);
        $suggested = strtolower(trim($qtyFormat)) === 'integer'
            ? max(1.0, ceil($rawQty))
            : round(max(0.0001, $rawQty), 4);

        return [
            'id' => $id, 'item_type' => $type->value,
            'item_no' => (string) ($row['item_no'] ?? ''), 'item_name' => (string) ($row['item_name'] ?? ''),
            'sku' => (string) ($row['sku'] ?? ''), 'unit' => (string) ($row['unit'] ?? 'pcs'),
            'quantity_format' => $qtyFormat, 'stock_quantity' => round($stock, 4),
            'min_stock_level' => round($min, 4), 'stock_min_diff' => round($diff, 4),
            'suggested_quantity' => $suggested,
            'unit_price' => $row['purchase_price'] !== null ? (float) $row['purchase_price'] : 0.0,
            'supplier_id' => $supId, 'supplier_name' => $supName,
            'group_name' => $supName !== '' ? $supName : self::UNASSIGNED_SUPPLIER_GROUP,
        ];
    }

    private function assertCatalogReorderAuthorized(string $module, PermissionContext $ctx): CatalogStockItemType
    {
        if (!$ctx->isAuthenticated()) {
            throw new PermissionDeniedException('Authentication required.');
        }
        $type = CatalogStockItemType::tryFromNormalized($module);
        if ($type === null) {
            throw new ValidationException(['catalog_module' => 'Unsupported catalog module.']);
        }
        $ok = $this->permissionGuard->canView($ctx, 'module', $module)
            && $this->permissionGuard->canView($ctx, 'module', 'warehouses')
            && $this->permissionGuard->canAction($ctx, 'create_purchase_order', $module)
            && $this->permissionGuard->canAction($ctx, 'create', 'purchase_orders');
        if (!$ok) {
            throw new PermissionDeniedException('Missing capability to create Purchase Orders from catalog.');
        }
        return $type;
    }

    /** @return array<string, mixed> */
    private function assertValidWarehouse(int $warehouseId, PermissionContext $context): array
    {
        $wh = $warehouseId > 0 ? $this->crudService->read('warehouses', $warehouseId, $context) : [];
        if ($wh === [] || (int) ($wh['special_access'] ?? 1) !== 1) {
            throw new ValidationException(['warehouse_id' => 'Selected delivery warehouse was not found.']);
        }
        if (strtolower(trim((string) ($wh['warehouse_status'] ?? 'active'))) === 'inactive') {
            throw new ValidationException(['warehouse_id' => 'Selected delivery warehouse is inactive.']);
        }
        return $wh;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function loadAuthorizedCatalogRows(
        string $mod,
        CatalogStockItemType $type,
        array $ids,
        PermissionContext $ctx,
    ): array {
        $rows = $this->catalogReadRepository->fetchCatalogReorderRows($type, $ids);
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                throw RecordNotFoundException::forId($mod, $id);
            }
            if (!$this->permissionGuard->canRecord($ctx, $rows[$id] + ['module_name' => $mod], 'read')) {
                throw new PermissionDeniedException('Access denied to one or more selected catalog items.');
            }
        }
        return $rows;
    }

    /** @return array<int, array{id: int, name: string}> */
    private function loadAuthorizedSuppliers(PermissionContext $context): array
    {
        if (!$this->permissionGuard->canView($context, 'module', 'suppliers')) {
            return [];
        }
        $out = [];
        foreach ($this->catalogReadRepository->fetchActiveSupplierSecurityRows() as $supId => $row) {
            if ($this->permissionGuard->canRecord($context, $row + ['module_name' => 'suppliers'], 'read')) {
                $out[$supId] = ['id' => $supId, 'name' => trim((string) ($row['name'] ?? ('#' . $supId)))];
            }
        }
        return $out;
    }

    /** @return list<array{id: int, code: string, name: string}> */
    private function loadAuthorizedWarehouses(PermissionContext $context): array
    {
        $out = [];
        foreach ($this->warehouseReadRepository->fetchActiveWarehouseSecurityRows() as $row) {
            $wid = (int) ($row['id'] ?? 0);
            $active = strtolower(trim((string) ($row['warehouse_status'] ?? 'active'))) !== 'inactive';
            $subject = $row + ['module_name' => 'warehouses'];
            if ($wid > 0 && $active && $this->permissionGuard->canRecord($context, $subject, 'read')) {
                $out[] = [
                    'id' => $wid, 'code' => trim((string) ($row['warehouse_code'] ?? '')),
                    'name' => trim((string) ($row['name'] ?? ('#' . $wid))),
                ];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed>                     $cat
     * @param array<int, array{id: int, name: string}> $suppliersById
     */
    private function resolveSupplierLabel(?int $supId, array $cat, array $suppliersById): string
    {
        return ($supId !== null && isset($suppliersById[$supId]))
            ? $suppliersById[$supId]['name']
            : trim((string) ($cat['supplier_name'] ?? ''));
    }

    /**
     * @param array{id: int, quantity: float, unit_price: float|null, supplier_id: int|null, group_name: ?string} $req
     * @param array<string, mixed>                     $cat
     * @param array<int, array{id: int, name: string}> $suppliersById
     * @return array<string, mixed>
     */
    private function buildPreparedLine(
        array $req,
        array $cat,
        array $suppliersById,
        CatalogStockItemType $itemType,
    ): array {
        $catSupId = !empty($cat['supplier_id']) ? (int) $cat['supplier_id'] : null;
        $supId = $req['supplier_id'] ?? $catSupId;
        if ($req['supplier_id'] !== null && !isset($suppliersById[$req['supplier_id']])) {
            throw new ValidationException(['supplier_id' => 'Selected item supplier is not accessible.']);
        }
        $supName = $this->resolveSupplierLabel($supId, $cat, $suppliersById);
        $unitPrice = $req['unit_price'] ?? ($cat['purchase_price'] !== null ? (float) $cat['purchase_price'] : 0.0);

        return [
            'supplier_bucket' => $supId ?? 0, 'item_id' => (int) $cat['id'], 'item_type' => $itemType->value,
            'item_name' => trim((string) ($cat['item_name'] ?? 'Item')), 'sku' => trim((string) ($cat['sku'] ?? '')),
            'group_name' => $req['group_name'] ?? ($supName !== '' ? $supName : self::UNASSIGNED_SUPPLIER_GROUP),
            'unit' => trim((string) ($cat['unit'] ?? 'pcs')) ?: 'pcs',
            'quantity_format' => trim((string) ($cat['quantity_format'] ?? 'decimal_2')) ?: 'decimal_2',
            'quantity' => $req['quantity'], 'unit_price' => $unitPrice, 'purchase_cost' => $unitPrice,
            'tax_rate_id' => !empty($cat['default_tax_rate_id']) ? (int) $cat['default_tax_rate_id'] : null,
            'tax_percent' => (float) ($cat['tax_percent'] ?? 0.0),
            'tax_code' => trim((string) ($cat['tax_code'] ?? '')),
            'tax_mode' => 'individual', 'discount_mode' => 'individual',
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed>       $warehouse
     * @return array<string, mixed>
     */
    private function createSingleGroupedOrder(
        array $lines,
        CreatePurchaseOrderFromCatalogDto $dto,
        array $warehouse,
        ?int $explicitSupplierId,
        string $currency,
        PermissionContext $context,
    ): array {
        [$byBucket, $distinct] = [[], []];
        foreach ($lines as $line) {
            $bucket = (int) ($line['supplier_bucket'] ?? 0);
            $byBucket[$bucket][] = $line;
            if ($bucket > 0) {
                $distinct[$bucket] = true;
            }
        }
        $orderedLines = array_merge(...array_values($byBucket));
        $supId = $explicitSupplierId ?? (count($distinct) === 1 ? (int) array_key_first($distinct) : null);
        $whName = trim((string) ($warehouse['name'] ?? ('#' . $dto->resolvedWarehouseId())));
        $customSubj = trim((string) ($dto->subject ?? ''));
        $subject = $customSubj !== '' ? $customSubj : sprintf('Purchase Order — %s (%s)', $whName, date('Y-m-d'));

        return $this->persistDraftPurchaseOrder($orderedLines, $dto, $supId, $subject, $currency, $context);
    }

    /**
     * @param list<array<string, mixed>>               $lines
     * @param array<string, mixed>                     $warehouse
     * @param array<int, array{id: int, name: string}> $suppliersById
     * @return list<array<string, mixed>>
     */
    private function createSplitBySupplierOrders(
        array $lines,
        CreatePurchaseOrderFromCatalogDto $dto,
        array $warehouse,
        array $suppliersById,
        string $currency,
        PermissionContext $context,
    ): array {
        $byBucket = [];
        foreach ($lines as $line) {
            $byBucket[(int) ($line['supplier_bucket'] ?? 0)][] = $line;
        }
        $whName = trim((string) ($warehouse['name'] ?? ('#' . $dto->resolvedWarehouseId())));
        $baseSubject = trim((string) ($dto->subject ?? ''));
        $created = [];
        foreach ($byBucket as $supId => $bucketLines) {
            $resolvedSup = $supId > 0 ? $supId : $dto->resolvedSupplierId();
            $supLabel = ($resolvedSup !== null && isset($suppliersById[$resolvedSup]))
                ? $suppliersById[$resolvedSup]['name']
                : self::UNASSIGNED_SUPPLIER_GROUP;
            $subject = $baseSubject !== ''
                ? "{$baseSubject} — {$supLabel}"
                : sprintf('Purchase Order — %s (%s)', $supLabel, $whName);
            $created[] = $this->persistDraftPurchaseOrder(
                $bucketLines,
                $dto,
                $resolvedSup,
                mb_substr($subject, 0, 255),
                $currency,
                $context
            );
        }

        return $created;
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    private function persistDraftPurchaseOrder(
        array $lines,
        CreatePurchaseOrderFromCatalogDto $dto,
        ?int $supplierId,
        string $subject,
        string $currency,
        PermissionContext $context,
    ): array {
        foreach ($lines as $idx => &$line) {
            $line['sort_order'] = ($idx + 1) * 10;
            unset($line['supplier_bucket']);
        }
        unset($line);

        $calc = $this->calculator->calculateItemsSummary($lines, $currency, 1.0, true, true, false);
        $sum = is_array($calc['summary'] ?? null) ? $calc['summary'] : [];
        $subtotal = round((float) ($sum['total_after_discount'] ?? $sum['total_net'] ?? 0.0), 2);
        $discount = round((float) ($sum['total_discount'] ?? 0.0), 2);
        $tax = round((float) ($sum['total_tax'] ?? 0.0), 2);
        $gross = round((float) ($sum['total_gross'] ?? 0.0), 2);

        $payload = [
            'subject' => $subject, 'po_status' => 'draft', 'warehouse_id' => $dto->resolvedWarehouseId(),
            'order_date' => date('Y-m-d'), 'currency' => $currency, 'exchange_rate' => 1.0,
            'subtotal' => $subtotal, 'discount_total' => $discount, 'tax_total' => $tax, 'grand_total' => $gross,
            'remaining_amount' => $gross, 'remaining_cost_net' => $subtotal, 'cost_settlement_status' => 'unsettled',
        ];
        if ($supplierId !== null && $supplierId > 0) {
            $payload['supplier_id'] = $supplierId;
        }
        if (trim((string) ($dto->expectedDeliveryDate ?? '')) !== '') {
            $payload['expected_delivery_date'] = trim((string) $dto->expectedDeliveryDate);
        }
        if (trim((string) ($dto->notes ?? '')) !== '') {
            $payload['notes'] = trim((string) $dto->notes);
        }

        $poId = $this->crudService->create('purchase_orders', $payload, $context);
        $ownerId = $context->actorUserId > 0 ? $context->actorUserId : 1;
        $this->lineItemsService->saveRecordItems(
            self::PURCHASE_ORDERS_MODULE_ID,
            $poId,
            $calc['items'],
            $ownerId,
            $context
        );

        return [
            'id' => $poId, 'subject' => $subject, 'supplier_id' => $supplierId,
            'warehouse_id' => $dto->resolvedWarehouseId(), 'items_count' => count($calc['items']),
            'subtotal' => $subtotal, 'grand_total' => $gross, 'currency' => $currency,
            'url' => '/logistics/purchase-orders/' . $poId,
        ];
    }
}
