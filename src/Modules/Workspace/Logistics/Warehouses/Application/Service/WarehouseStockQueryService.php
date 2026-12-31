<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\CatalogWarehouseStockQueryDto;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\WarehouseCatalogItemsQueryDto;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\WarehouseDocumentModule;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Repository\WarehouseStockReadRepositoryInterface;

/**
 * CBAC- and BOLA-enforced application query service for item-level warehouse trees
 * and Warehouse 360° center-column assortment listings.
 */
final readonly class WarehouseStockQueryService
{
    private const array DOC_ROUTES = [
        'goods_receipts'          => '/logistics/pz',
        'goods_issues'            => '/logistics/wz',
        'internal_receipts'       => '/logistics/pw',
        'internal_issues'         => '/logistics/rw',
        'warehouse_returns'       => '/logistics/zw',
        'warehouse_transfers_out' => '/logistics/mw',
        'warehouse_transfers_in'  => '/logistics/mp',
    ];

    private const array ITEM_ROUTES = [
        'product' => '/products',
        'service' => '/services',
        'digital' => '/digitals',
    ];

    public function __construct(
        private WarehouseStockReadRepositoryInterface $readRepository,
        private UniversalCrudServiceInterface $crudService,
        private PermissionGuard $permissionGuard,
    ) {
    }

    /**
     * @return array{
     *     item_type: string,
     *     module_name: string,
     *     item: array<string, mixed>,
     *     warehouses: list<array<string, mixed>>,
     *     ledger: list<array<string, mixed>>
     * }
     */
    public function getCatalogItemStockOverview(
        string $rawItemType,
        int $itemId,
        CatalogWarehouseStockQueryDto $query,
        PermissionContext $context,
    ): array {
        if (!$context->isAuthenticated()) {
            throw new PermissionDeniedException('Authentication required.');
        }
        $itemType = CatalogStockItemType::tryFromNormalized($rawItemType);
        if ($itemType === null || $itemId <= 0) {
            throw new ValidationException(['item_type' => 'Unsupported catalog item type or invalid item ID.']);
        }
        $catModule = $itemType->moduleName();
        if (
            !$this->permissionGuard->canView($context, 'module', $catModule)
            || !$this->permissionGuard->canView($context, 'module', 'warehouses')
        ) {
            throw new PermissionDeniedException('Access denied to catalog or warehouse stock.');
        }

        $record = $this->crudService->read($catModule, $itemId, $context);
        if ($record === [] || (int) ($record['special_access'] ?? 1) !== 1) {
            throw RecordNotFoundException::forId($catModule, $itemId);
        }

        $overview = $this->readRepository->fetchItemStockOverview($itemType, $itemId, $query->resolvedLedgerLimit());
        if ($overview['item'] === null) {
            throw RecordNotFoundException::forId($catModule, $itemId);
        }
        $allowedWarehouseIds = $this->resolveAuthorizedWarehouseIds($context);

        return [
            'item_type'   => $itemType->value,
            'module_name' => $catModule,
            'item'        => $overview['item'],
            'warehouses'  => $this->filterAuthorizedWarehouses($overview['warehouses'], $allowedWarehouseIds),
            'ledger'      => $this->enrichAuthorizedLedger($overview['ledger'], $allowedWarehouseIds, $context),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getWarehouseCatalogItems(
        int $warehouseId,
        WarehouseCatalogItemsQueryDto $query,
        PermissionContext $context,
    ): array {
        if (!$context->isAuthenticated()) {
            throw new PermissionDeniedException('Authentication required.');
        }
        if ($warehouseId <= 0) {
            throw new ValidationException(['warehouse_id' => 'Invalid warehouse ID.']);
        }
        if (!$this->permissionGuard->canView($context, 'module', 'warehouses')) {
            throw new PermissionDeniedException('Access denied to warehouses module.');
        }

        $warehouse = $this->crudService->read('warehouses', $warehouseId, $context);
        if ($warehouse === [] || (int) ($warehouse['special_access'] ?? 1) !== 1) {
            throw RecordNotFoundException::forId('warehouses', $warehouseId);
        }

        $allowedTypes = $this->resolveAllowedItemTypes($context);
        $reqType = $query->resolvedItemType();
        if ($allowedTypes === [] || ($reqType !== 'all' && !isset($allowedTypes[$reqType]))) {
            return $this->emptyWarehouseCatalogResult($warehouse, $query);
        }

        $effectiveType = count($allowedTypes) === 1 && $reqType === 'all'
            ? (string) array_key_first($allowedTypes)
            : $reqType;
        $result = $this->readRepository->fetchWarehouseCatalogItems($warehouseId, [
            'include_subwarehouses' => $query->resolvedIncludeSubwarehouses(),
            'item_type'             => $effectiveType,
            'search'                => $query->resolvedSearch(),
            'sort_by'               => $query->resolvedSortBy(),
            'sort_dir'              => $query->resolvedSortDir(),
            'page'                  => $query->resolvedPage(),
            'per_page'              => $query->resolvedPerPage(),
        ]);

        $items = [];
        foreach ($result['items'] as $row) {
            $type = (string) ($row['item_type'] ?? '');
            if (isset($allowedTypes[$type])) {
                $row['item_url'] = (self::ITEM_ROUTES[$type] ?? '/products') . '/' . (int) ($row['item_id'] ?? 0);
                $items[] = $row;
            }
        }

        return [
            'warehouse'   => $warehouse,
            'items'       => $items,
            'total_count' => $result['total_count'],
            'page'        => $result['page'],
            'per_page'    => $result['per_page'],
            'total_pages' => $result['total_pages'],
            'filters'     => [
                'include_subwarehouses' => $query->resolvedIncludeSubwarehouses(),
                'item_type'             => $reqType,
                'search'                => $query->resolvedSearch(),
                'sort_by'               => $query->resolvedSortBy(),
                'sort_dir'              => $query->resolvedSortDir(),
            ],
        ];
    }

    /** @return array<int, bool> */
    private function resolveAuthorizedWarehouseIds(PermissionContext $context): array
    {
        $allowed = [];
        foreach ($this->readRepository->fetchActiveWarehouseSecurityRows() as $row) {
            $id = (int) ($row['id'] ?? 0);
            $subject = $row + ['module_name' => 'warehouses', 'module' => 'warehouses'];
            if ($id > 0 && $this->permissionGuard->canRecord($context, $subject, 'read')) {
                $allowed[$id] = true;
            }
        }

        return $allowed;
    }

    /**
     * @param list<array<string, mixed>> $warehouses
     * @param array<int, bool>           $allowedIds
     * @return list<array<string, mixed>>
     */
    private function filterAuthorizedWarehouses(array $warehouses, array $allowedIds): array
    {
        $filtered = [];
        foreach ($warehouses as $wh) {
            $wid = (int) ($wh['id'] ?? 0);
            if (isset($allowedIds[$wid])) {
                $wh['warehouse_url'] = '/warehouses/' . $wid;
                $filtered[] = $wh;
            }
        }

        return $filtered;
    }

    /**
     * @param list<array<string, mixed>> $ledger
     * @param array<int, bool>           $allowedWarehouseIds
     * @return list<array<string, mixed>>
     */
    private function enrichAuthorizedLedger(
        array $ledger,
        array $allowedWarehouseIds,
        PermissionContext $context,
    ): array {
        $rows = [];
        foreach ($ledger as $entry) {
            $wid = (int) ($entry['warehouse_id'] ?? 0);
            if (!isset($allowedWarehouseIds[$wid])) {
                continue;
            }
            $docMod = strtolower(trim((string) ($entry['document_module'] ?? '')));
            $docEnum = WarehouseDocumentModule::tryFrom($docMod);
            $docId = (int) ($entry['document_id'] ?? 0);
            $canViewDoc = $docMod !== '' && $this->permissionGuard->canView($context, 'module', $docMod);
            $entry['document_code'] = $docEnum?->shortCode() ?? strtoupper($docMod);
            $entry['document_url'] = ($canViewDoc && $docId > 0 && isset(self::DOC_ROUTES[$docMod]))
                ? (self::DOC_ROUTES[$docMod] . '/' . $docId)
                : '';
            $rows[] = $entry;
        }

        return $rows;
    }

    /** @return array<string, bool> */
    private function resolveAllowedItemTypes(PermissionContext $context): array
    {
        $allowed = [];
        foreach (CatalogStockItemType::cases() as $case) {
            if ($this->permissionGuard->canView($context, 'module', $case->moduleName())) {
                $allowed[$case->value] = true;
            }
        }

        return $allowed;
    }

    /** @param array<string, mixed> $warehouse @return array<string, mixed> */
    private function emptyWarehouseCatalogResult(
        array $warehouse,
        WarehouseCatalogItemsQueryDto $query,
    ): array {
        return [
            'warehouse'   => $warehouse,
            'items'       => [],
            'total_count' => 0,
            'page'        => $query->resolvedPage(),
            'per_page'    => $query->resolvedPerPage(),
            'total_pages' => 1,
            'filters'     => [
                'include_subwarehouses' => $query->resolvedIncludeSubwarehouses(),
                'item_type'             => $query->resolvedItemType(),
                'search'                => $query->resolvedSearch(),
                'sort_by'               => $query->resolvedSortBy(),
                'sort_dir'              => $query->resolvedSortDir(),
            ],
        ];
    }
}
