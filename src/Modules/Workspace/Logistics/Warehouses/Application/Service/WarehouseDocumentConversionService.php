<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LineItemsApplicationService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\WarehouseDocumentConversionDto;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Repository\WarehouseStockReadRepositoryInterface;
use Exception;

/**
 * Universal document-to-document conversion orchestrator ("Create B from A") supporting:
 * - `MW -> MP` (`warehouse_transfers_out -> warehouse_transfers_in`, swapping warehouses & linking `paired_mw_id`),
 * - `quotes -> proforma_invoices | invoices`,
 * - `orders -> proforma_invoices | invoices | goods_issues (WZ) | goods_receipts (PZ) | purchase_orders`,
 * - `purchase_orders -> goods_receipts (PZ) | cost_invoices`,
 * - `proforma_invoices -> invoices`, `invoices -> goods_issues (WZ)`, `cost_invoices -> goods_receipts (PZ)`.
 */
final readonly class WarehouseDocumentConversionService
{
    private const string REDIRECT_INVOICES = '/invoices';
    private const string REDIRECT_PROFORMA = '/proforma-invoices';
    private const string REDIRECT_PZ = '/logistics/pz';
    private const string REDIRECT_WZ = '/logistics/wz';

    private const array DEFAULT_TARGETS = [
        'orders'                  => 'goods_issues',
        'invoices'                => 'goods_issues',
        'cost_invoices'           => 'goods_receipts',
        'purchase_orders'         => 'goods_receipts',
        'warehouse_transfers_out' => 'warehouse_transfers_in',
        'quotes'                  => 'proforma_invoices',
        'proforma_invoices'       => 'invoices',
    ];

    private const array TRANSITIONS = [
        'warehouse_transfers_out->warehouse_transfers_in' => [
            'source_module_id' => 156, 'target_module' => 'warehouse_transfers_in', 'target_module_id' => 157,
            'redirect_base' => '/logistics/mp', 'requires_warehouse' => true, 'line_mode' => 'quantitative',
        ],
        'quotes->proforma_invoices' => [
            'source_module_id' => 66, 'target_module' => 'proforma_invoices', 'target_module_id' => 73,
            'redirect_base' => self::REDIRECT_PROFORMA, 'requires_warehouse' => false, 'line_mode' => 'commercial',
        ],
        'quotes->invoices' => [
            'source_module_id' => 66, 'target_module' => 'invoices', 'target_module_id' => 70,
            'redirect_base' => self::REDIRECT_INVOICES, 'requires_warehouse' => false, 'line_mode' => 'commercial',
        ],
        'orders->proforma_invoices' => [
            'source_module_id' => 69, 'target_module' => 'proforma_invoices', 'target_module_id' => 73,
            'redirect_base' => self::REDIRECT_PROFORMA, 'requires_warehouse' => false, 'line_mode' => 'commercial',
        ],
        'orders->invoices' => [
            'source_module_id' => 69, 'target_module' => 'invoices', 'target_module_id' => 70,
            'redirect_base' => self::REDIRECT_INVOICES, 'requires_warehouse' => false, 'line_mode' => 'commercial',
        ],
        'orders->goods_issues' => [
            'source_module_id' => 69, 'target_module' => 'goods_issues', 'target_module_id' => 152,
            'redirect_base' => self::REDIRECT_WZ, 'requires_warehouse' => true, 'line_mode' => 'quantitative',
        ],
        'orders->goods_receipts' => [
            'source_module_id' => 69, 'target_module' => 'goods_receipts', 'target_module_id' => 151,
            'redirect_base' => self::REDIRECT_PZ, 'requires_warehouse' => true, 'line_mode' => 'quantitative',
        ],
        'orders->purchase_orders' => [
            'source_module_id' => 69, 'target_module' => 'purchase_orders', 'target_module_id' => 158,
            'redirect_base' => '/logistics/purchase-orders', 'requires_warehouse' => true, 'line_mode' => 'purchase',
        ],
        'purchase_orders->goods_receipts' => [
            'source_module_id' => 158, 'target_module' => 'goods_receipts', 'target_module_id' => 151,
            'redirect_base' => self::REDIRECT_PZ, 'requires_warehouse' => true, 'line_mode' => 'quantitative',
        ],
        'purchase_orders->cost_invoices' => [
            'source_module_id' => 158, 'target_module' => 'cost_invoices', 'target_module_id' => 72,
            'redirect_base' => '/cost-invoices', 'requires_warehouse' => false, 'line_mode' => 'commercial',
        ],
        'proforma_invoices->invoices' => [
            'source_module_id' => 73, 'target_module' => 'invoices', 'target_module_id' => 70,
            'redirect_base' => self::REDIRECT_INVOICES, 'requires_warehouse' => false, 'line_mode' => 'commercial',
        ],
        'invoices->goods_issues' => [
            'source_module_id' => 70, 'target_module' => 'goods_issues', 'target_module_id' => 152,
            'redirect_base' => self::REDIRECT_WZ, 'requires_warehouse' => true, 'line_mode' => 'quantitative',
        ],
        'cost_invoices->goods_receipts' => [
            'source_module_id' => 72, 'target_module' => 'goods_receipts', 'target_module_id' => 151,
            'redirect_base' => self::REDIRECT_PZ, 'requires_warehouse' => true, 'line_mode' => 'quantitative',
        ],
    ];

    private CommercialDocumentConversionBuilder $builder;

    public function __construct(
        private UniversalCrudServiceInterface $crudService,
        private LineItemsApplicationService $lineItemsService,
        private PermissionGuard $permissionGuard,
        private WarehouseStockReadRepositoryInterface $readRepository,
        ?CommercialDocumentConversionBuilder $builder = null,
    ) {
        $this->builder = $builder ?? new CommercialDocumentConversionBuilder();
    }

    /**
     * @return array{
     *     source_module: string,
     *     source_id: int,
     *     target_module: string,
     *     target_id: int,
     *     warehouse_id: int,
     *     copied_items_count: int,
     *     redirect_url: string
     * }
     */
    public function convert(
        string $rawSourceModule,
        int $sourceId,
        WarehouseDocumentConversionDto $dto,
        PermissionContext $context,
        ?string $routeTargetModule = null,
    ): array {
        if (!$context->isAuthenticated()) {
            throw new PermissionDeniedException('Authentication required.');
        }
        $sourceModule = str_replace('-', '_', strtolower(trim($rawSourceModule)));
        $targetModule = $dto->resolvedTargetModule($routeTargetModule)
            ?? (self::DEFAULT_TARGETS[$sourceModule] ?? '');
        $spec = self::TRANSITIONS["{$sourceModule}->{$targetModule}"] ?? null;
        if ($spec === null || $sourceId <= 0) {
            throw new ValidationException([
                'source_module' => 'Unsupported conversion transition or invalid source record ID.',
            ]);
        }

        $requiresWarehouse = (bool) $spec['requires_warehouse'];
        $this->assertConversionAuthorized($sourceModule, $targetModule, $requiresWarehouse, $context);

        $sourceRecord = $this->crudService->read($sourceModule, $sourceId, $context);
        if ($sourceRecord === [] || (int) ($sourceRecord['special_access'] ?? 1) !== 1) {
            throw RecordNotFoundException::forId($sourceModule, $sourceId);
        }

        $warehouseId = $requiresWarehouse
            ? $this->resolveConversionWarehouse($sourceModule, $sourceRecord, $dto->resolvedWarehouseId(), $context)
            : 0;
        $rawItems = $this->lineItemsService->getRecordItems((int) $spec['source_module_id'], $sourceId, $context);
        $supplierRow = ($targetModule === 'cost_invoices' && !empty($sourceRecord['supplier_id']))
            ? $this->tryReadSupplier((int) $sourceRecord['supplier_id'], $context)
            : null;

        $built = $this->builder->buildConversionData([
            'source_module' => $sourceModule,
            'source_id'     => $sourceId,
            'spec'          => $spec,
            'source'        => $sourceRecord,
            'raw_items'     => $rawItems,
            'warehouse_id'  => $warehouseId,
            'dto'           => $dto,
            'supplier_row'  => $supplierRow,
        ]);
        $targetId = $this->crudService->create($targetModule, $built['payload'], $context);

        if ($built['items'] !== []) {
            $ownerId = $context->actorUserId > 0 ? $context->actorUserId : 1;
            $this->lineItemsService->saveRecordItems(
                (int) $spec['target_module_id'],
                $targetId,
                $built['items'],
                $ownerId,
                $context
            );
        }
        if ($sourceModule === 'warehouse_transfers_out' && $targetModule === 'warehouse_transfers_in') {
            $this->tryLinkPairedTransferIn($sourceId, $sourceRecord, $targetId, $context);
        }

        return [
            'source_module'      => $sourceModule,
            'source_id'          => $sourceId,
            'target_module'      => $targetModule,
            'target_id'          => $targetId,
            'warehouse_id'       => $warehouseId,
            'copied_items_count' => count($built['items']),
            'redirect_url'       => $spec['redirect_base'] . '/' . $targetId,
        ];
    }

    private function assertConversionAuthorized(
        string $sourceModule,
        string $targetModule,
        bool $requiresWarehouse,
        PermissionContext $context,
    ): void {
        $canSource = $this->permissionGuard->canView($context, 'module', $sourceModule);
        $canCreateTarget = $this->permissionGuard->canAction($context, 'create', $targetModule);
        $canWarehouse = !$requiresWarehouse || $this->permissionGuard->canView($context, 'module', 'warehouses');
        if (!$canSource || !$canCreateTarget || !$canWarehouse) {
            throw new PermissionDeniedException('Missing capability to create target document from source record.');
        }
    }

    /** @param array<string, mixed> $source */
    private function resolveConversionWarehouse(
        string $sourceModule,
        array $source,
        ?int $requestedWarehouseId,
        PermissionContext $context,
    ): int {
        $preferred = $requestedWarehouseId;
        if ($preferred === null && $sourceModule === 'warehouse_transfers_out') {
            $preferred = !empty($source['target_warehouse_id']) ? (int) $source['target_warehouse_id'] : null;
        } elseif ($preferred === null && !empty($source['warehouse_id'])) {
            $preferred = (int) $source['warehouse_id'];
        }

        return $this->resolveTargetWarehouseId($preferred, $context);
    }

    private function resolveTargetWarehouseId(?int $requestedWarehouseId, PermissionContext $context): int
    {
        if ($requestedWarehouseId !== null && $requestedWarehouseId > 0) {
            $wh = $this->crudService->read('warehouses', $requestedWarehouseId, $context);
            if ($wh === [] || (int) ($wh['special_access'] ?? 1) !== 1) {
                throw new ValidationException(['warehouse_id' => 'Selected warehouse was not found.']);
            }

            return $requestedWarehouseId;
        }

        foreach ($this->readRepository->fetchActiveWarehouseSecurityRows() as $row) {
            $wid = (int) ($row['id'] ?? 0);
            $status = strtolower(trim((string) ($row['warehouse_status'] ?? 'active')));
            $subject = $row + ['module_name' => 'warehouses', 'module' => 'warehouses'];
            if ($wid > 0 && $status !== 'inactive' && $this->permissionGuard->canRecord($context, $subject, 'read')) {
                return $wid;
            }
        }

        throw new ValidationException([
            'warehouse_id' => 'Create at least one active warehouse before generating a warehouse document.',
        ]);
    }

    /** @return array<string, mixed>|null */
    private function tryReadSupplier(int $supplierId, PermissionContext $context): ?array
    {
        if ($supplierId <= 0 || !$this->permissionGuard->canView($context, 'module', 'suppliers')) {
            return null;
        }
        try {
            $row = $this->crudService->read('suppliers', $supplierId, $context);

            return $row !== [] ? $row : null;
        } catch (Exception $e) {
            error_log('[WarehouseDocumentConversionService] Supplier lookup skipped: ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, mixed> $mwRecord */
    private function tryLinkPairedTransferIn(
        int $mwId,
        array $mwRecord,
        int $mpId,
        PermissionContext $context,
    ): void {
        if (!empty($mwRecord['paired_mp_id'])) {
            return;
        }
        $canEditMw = $this->permissionGuard->canAction($context, 'edit', 'warehouse_transfers_out')
            && $this->permissionGuard->canRecord(
                $context,
                $mwRecord + ['module_name' => 'warehouse_transfers_out'],
                'edit'
            );
        if (!$canEditMw) {
            return;
        }
        try {
            $this->crudService->update('warehouse_transfers_out', $mwId, ['paired_mp_id' => $mpId], $context);
        } catch (Exception $e) {
            error_log('[WarehouseDocumentConversionService] Paired MP back-link skipped: ' . $e->getMessage());
        }
    }
}
