<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Workspace\Start\LineItems\Infrastructure\Repository\SqlLineItemCatalogRepository;
use Exception;
use PDO;

/**
 * Service providing catalog product, service, and digital items for inventory line item picker.
 *
 * @phpstan-type CatalogItem array{
 *     id: int,
 *     name: string,
 *     type: string,
 *     sku: string,
 *     barcode: string,
 *     price: float,
 *     purchase_price: float,
 *     tax: float,
 *     tax_id: int|null,
 *     tax_code: string|null,
 *     tax_rates: list<array{id: int, tax_code: string, tax_name: string, rate_percent: float}>,
 *     unit: string,
 *     quantity_format: string,
 *     stock_quantity?: float,
 *     min_stock_level?: float,
 *     pkwiu?: string,
 *     cn_code?: string,
 *     gtu_code?: string,
 *     is_mpp_annex15?: int
 * }
 */
final class LineItemCatalogProvider implements ResettableCacheInterface
{
    /** @var array<string, list<CatalogItem>> */
    private static array $catalogCache = [];

    private readonly ?object $fallbackProvider;
    private readonly LineItemTaxRateResolver $taxRateResolver;
    private readonly SqlLineItemCatalogRepository $catalogRepository;

    public function __construct(
        private readonly ?InstanceContextManagerInterface $instanceContextManager = null,
        private readonly ?RemoteInstanceEngineGatewayInterface $remoteGateway = null,
        private readonly ?PDO $pdo = null,
        ?object $fallbackProvider = null,
        ?LineItemTaxRateResolver $taxRateResolver = null,
        ?SqlLineItemCatalogRepository $catalogRepository = null,
        private readonly ?PermissionGuard $permissionGuard = null,
    ) {
        $this->fallbackProvider = $fallbackProvider;
        $this->catalogRepository = $catalogRepository ?? new SqlLineItemCatalogRepository($this->pdo);
        $this->taxRateResolver = $taxRateResolver ?? new LineItemTaxRateResolver($this->pdo, $this->catalogRepository);
    }

    public static function clearCache(): void
    {
        self::$catalogCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /**
     * @return list<CatalogItem>
     */
    public function getCatalogItems(
        bool $hasProducts = true,
        bool $hasServices = true,
        bool $hasDigitals = true,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        $activeInstance = $this->instanceContextManager?->isRemote() === true
            ? $this->instanceContextManager->getActiveInstance()
            : null;
        $remoteId = $activeInstance !== null ? (string) $activeInstance->id : 'local';
        $cacheKey = $remoteId . '_' . ($hasProducts ? '1' : '0')
            . '_' . ($hasServices ? '1' : '0')
            . '_' . ($hasDigitals ? '1' : '0');
        if (!isset(self::$catalogCache[$cacheKey])) {
            $fallbackItems = (
                $this->fallbackProvider !== null && method_exists($this->fallbackProvider, 'getCatalogItems')
            )
                ? $this->fallbackProvider->getCatalogItems($hasProducts, $hasServices, $hasDigitals)
                : [];
            self::$catalogCache[$cacheKey] = $this->fetchRemoteCatalogItems($hasProducts, $hasServices, $hasDigitals)
                ?? $this->fetchLocalCatalogItems($hasProducts, $hasServices, $hasDigitals)
                ?? $fallbackItems;
        }

        return $this->filterItemsForContext(self::$catalogCache[$cacheKey], $context, $guard ?? $this->permissionGuard);
    }

    /**
     * @param list<CatalogItem> $items
     * @return list<CatalogItem>
     */
    private function filterItemsForContext(
        array $items,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): array {
        if ($context === null && $guard === null) {
            return $items;
        }
        if ($context === null || !$context->isAuthenticated() || $guard === null) {
            return [];
        }
        $moduleByType = ['product' => 'products', 'service' => 'services', 'digital' => 'digitals'];
        $canViewMap = [];
        $canPurchaseMap = [];
        $filtered = [];
        foreach ($items as $item) {
            $srcMod = $moduleByType[(string) ($item['type'] ?? 'product')] ?? 'products';
            $canViewMap[$srcMod] ??= $guard->canView($context, 'module', $srcMod);
            if (!$canViewMap[$srcMod]) {
                continue;
            }
            $canPurchaseMap[$srcMod] ??= $guard->canField($context, $srcMod, 'purchase_price', 'read');
            if (!$canPurchaseMap[$srcMod]) {
                unset($item['purchase_price']);
            }
            $filtered[] = $item;
        }

        return $filtered;
    }

    /**
     * @return list<CatalogItem>|null
     */
    private function fetchRemoteCatalogItems(
        bool $hasProducts,
        bool $hasServices,
        bool $hasDigitals = true
    ): ?array {
        $activeInstance = $this->instanceContextManager?->getActiveInstance();
        if (
            !$this->instanceContextManager?->isRemote()
            || $this->remoteGateway === null
            || $activeInstance === null
            || (!$hasProducts && !$hasServices && !$hasDigitals)
        ) {
            return null;
        }

        try {
            $remoteItems = [];
            $defaultTax = $this->catalogRepository->fetchDefaultTaxRate();
            $prodUnit = RuntimeSettingResolver::getString('default_product_unit', $this->pdo, null, 'pcs');
            $srvUnit = RuntimeSettingResolver::getString('default_service_unit', $this->pdo, null, 'h');
            if ($hasProducts) {
                $this->loadRemoteEntities(
                    $activeInstance,
                    ['module' => 'products', 'type' => 'product', 'name_col' => 'product_name',
                     'unit' => $prodUnit, 'format' => 'integer', 'tax' => $defaultTax['rate_percent']],
                    $remoteItems
                );
            }
            if ($hasServices) {
                $this->loadRemoteEntities(
                    $activeInstance,
                    ['module' => 'services', 'type' => 'service', 'name_col' => 'service_name',
                     'unit' => $srvUnit, 'format' => 'decimal_2', 'tax' => $defaultTax['rate_percent']],
                    $remoteItems
                );
            }
            if ($hasDigitals) {
                $this->loadRemoteEntities(
                    $activeInstance,
                    ['module' => 'digitals', 'type' => 'digital', 'name_col' => 'digital_name',
                     'unit' => $prodUnit, 'format' => 'integer', 'tax' => $defaultTax['rate_percent']],
                    $remoteItems
                );
            }

            return $remoteItems !== [] ? $remoteItems : null;
        } catch (Exception $e) {
            error_log('Catalog remote items fetch failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array{module: string, type: string, name_col: string, unit: string, format: string, tax: float} $spec
     * @param list<CatalogItem> $remoteItems
     */
    private function loadRemoteEntities(object $activeInstance, array $spec, array &$remoteItems): void
    {
        if ($this->remoteGateway === null) {
            return;
        }
        $limit = RuntimeSettingResolver::getInt('line_items_catalog_picker_limit', $this->pdo, null, 500);
        $res = $this->remoteGateway->fetchList($activeInstance, $spec['module'], new GridRequest(limit: $limit));
        foreach ($res['records'] ?? [] as $r) {
            if (!isset($r['is_for_sale']) || (int) $r['is_for_sale'] === 1) {
                $remoteItems[] = $this->mapRemoteEntityRow($r, $spec);
            }
        }
    }

    /**
     * @param array<string, mixed> $r
     * @param array{module: string, type: string, name_col: string, unit: string, format: string, tax: float} $spec
     * @return CatalogItem
     */
    private function mapRemoteEntityRow(array $r, array $spec): array
    {
        $rowUnit = isset($r['unit']) && trim((string) $r['unit']) !== '' ? (string) $r['unit'] : $spec['unit'];

        return [
            'id'              => (int) ($r['id'] ?? 0),
            'name'            => (string) ($r[$spec['name_col']] ?? $r['name'] ?? ''),
            'type'            => $spec['type'],
            'sku'             => (string) ($r['sku'] ?? ''),
            'barcode'         => $spec['type'] === 'product' ? (string) ($r['barcode'] ?? '') : '',
            'price'           => (float) ($r['sales_price'] ?? 0.0),
            'purchase_price'  => (float) ($r['purchase_price'] ?? 0.0),
            'tax'             => isset($r['tax_percent']) && is_numeric($r['tax_percent'])
                ? (float) $r['tax_percent']
                : $spec['tax'],
            'tax_id'          => !empty($r['default_tax_rate_id']) ? (int) $r['default_tax_rate_id'] : null,
            'tax_code'        => !empty($r['tax_code']) ? (string) $r['tax_code'] : null,
            'tax_rates'       => [],
            'unit'            => $rowUnit,
            'quantity_format' => (string) ($r['quantity_format'] ?? $spec['format']),
            'stock_quantity'  => (float) ($r['stock_quantity'] ?? 0.0),
            'min_stock_level' => (float) ($r['min_stock_level'] ?? 0.0),
            'pkwiu'           => (string) ($r['pkwiu'] ?? ''),
            'cn_code'         => (string) ($r['cn_code'] ?? ''),
            'gtu_code'        => (string) ($r['gtu_code'] ?? ''),
            'is_mpp_annex15'  => !empty($r['is_mpp_annex15']) ? 1 : 0,
        ];
    }

    /**
     * @return list<CatalogItem>|null
     */
    private function fetchLocalCatalogItems(
        bool $hasProducts,
        bool $hasServices,
        bool $hasDigitals = true
    ): ?array {
        if ($this->pdo === null || (!$hasProducts && !$hasServices && !$hasDigitals)) {
            return null;
        }

        $items = [];
        $prodUnit = RuntimeSettingResolver::getString('default_product_unit', $this->pdo, null, 'pcs');
        $srvUnit = RuntimeSettingResolver::getString('default_service_unit', $this->pdo, null, 'h');
        try {
            if ($hasProducts) {
                $this->appendLocalEntities(
                    $items, 'product', 'mod_products_records', 'product_name', $prodUnit, 'integer', true
                );
            }
            if ($hasServices) {
                $this->appendLocalEntities(
                    $items, 'service', 'mod_services_records', 'service_name', $srvUnit, 'decimal_2', false
                );
            }
            if ($hasDigitals) {
                $this->appendLocalEntities(
                    $items, 'digital', 'mod_digitals_records', 'digital_name', $prodUnit, 'integer', false
                );
            }
        } catch (Exception $e) {
            error_log('Catalog local items fetch failed: ' . $e->getMessage());

            return null;
        }

        return $items !== [] ? $items : null;
    }

    /**
     * @param list<CatalogItem> $items
     */
    private function appendLocalEntities(
        array &$items,
        string $type,
        string $tableSuffix,
        string $nameCol,
        string $defaultUnit,
        string $defaultQtyFormat,
        bool $hasBarcode
    ): void {
        $rows = $this->catalogRepository->fetchCatalogEntityRows(
            $tableSuffix,
            $nameCol,
            $defaultUnit,
            $defaultQtyFormat,
            $hasBarcode
        );
        foreach ($rows as $row) {
            $itemId = (int) ($row['id'] ?? 0);
            $items[] = [
                'id'              => $itemId,
                'name'            => (string) ($row['name'] ?? ''),
                'type'            => $type,
                'sku'             => (string) ($row['sku'] ?? ''),
                'barcode'         => (string) ($row['barcode'] ?? ''),
                'price'           => (float) ($row['price'] ?? 0.0),
                'purchase_price'  => (float) ($row['purchase_price'] ?? 0.0),
                'tax'             => (float) ($row['tax_percent'] ?? 0.0),
                'tax_id'          => isset($row['tax_id']) ? (int) $row['tax_id'] : null,
                'tax_code'        => isset($row['tax_code']) ? (string) $row['tax_code'] : null,
                'tax_rates'       => $this->taxRateResolver->loadAllowedTaxRates($type, $itemId),
                'unit'            => (string) ($row['unit'] ?? $defaultUnit),
                'quantity_format' => (string) ($row['quantity_format'] ?? $defaultQtyFormat),
                'stock_quantity'  => (float) ($row['stock_quantity'] ?? 0.0),
                'min_stock_level' => (float) ($row['min_stock_level'] ?? 0.0),
                'pkwiu'           => (string) ($row['pkwiu'] ?? ''),
                'cn_code'         => (string) ($row['cn_code'] ?? ''),
                'gtu_code'        => (string) ($row['gtu_code'] ?? ''),
                'is_mpp_annex15'  => !empty($row['is_mpp_annex15']) ? 1 : 0,
            ];
        }
    }
}
