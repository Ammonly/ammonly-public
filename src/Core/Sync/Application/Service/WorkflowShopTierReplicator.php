<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\WorkflowCrossTierRepositoryInterface;
use App\Core\Sync\Domain\Service\WorkflowShopCatalogPayloadBuilder;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Sync\Infrastructure\Repository\SqlSyncProfileQueryHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Declarative CRM -> Shop (`c_mod_*` -> `s_mod_*`) catalog & ERP mirror replicator for Workflow #3.
 *
 * @package App\Core\Sync\Application\Service
 */
final class WorkflowShopTierReplicator
{
    private readonly WorkflowCrossTierPersistenceBridge $bridge;
    private readonly WorkflowShopCatalogPayloadBuilder $payloadBuilder;
    private readonly SqlDeclarativeSyncProfileReader $catalogReader;
    private readonly ?PDO $rawPdo;

    public function __construct(
        WorkflowCrossTierRepositoryInterface|PDO $pdo,
        ?WorkflowCrossTierPersistenceBridge $bridge = null,
        ?WorkflowShopCatalogPayloadBuilder $payloadBuilder = null
    ) {
        $this->rawPdo = $pdo instanceof PDO ? $pdo : null;
        $this->bridge = $bridge ?? new WorkflowCrossTierPersistenceBridge($pdo);
        $this->catalogReader = new SqlDeclarativeSyncProfileReader($this->rawPdo);
        $this->payloadBuilder = $payloadBuilder ?? new WorkflowShopCatalogPayloadBuilder($this->catalogReader);
    }

    /**
     * @param array<string, string> $skuImageMap
     * @param array<string, string> $skuCatSlugMap
     * @return array<string, int>
     */
    public function replicateFromCrmToShop(
        int $workflowId = 3, array $skuImageMap = [], array $skuCatSlugMap = []
    ): array {
        $stats = $this->replicateCatalogOnly($workflowId, $skuImageMap, $skuCatSlugMap);
        if ($this->rawPdo instanceof PDO) {
            ShopErpMirrorSyncService::createFromPdo($this->rawPdo)->reconcileErpMirrorsBatch(200);
        }

        return $stats;
    }

    /**
     * @param array<string, string> $skuImageMap
     * @param array<string, string> $skuCatSlugMap
     * @return array<string, int>
     */
    public function replicateCatalogOnly(
        int $workflowId = 2, array $skuImageMap = [], array $skuCatSlugMap = []
    ): array {
        return SyncExecutionContext::runSuppressed(function () use ($workflowId, $skuImageMap, $skuCatSlugMap): array {
            $run = function () use ($workflowId, $skuImageMap, $skuCatSlugMap): array {
                $supplierMap = $this->syncSuppliers($workflowId);
                $categoryMap = $this->syncCategories($workflowId);
                $productsCount = $this->syncProducts(
                    $supplierMap, $categoryMap, $workflowId, $skuImageMap, $skuCatSlugMap
                );
                $servicesCount = $this->syncServices(
                    $supplierMap, $categoryMap, $workflowId, $skuImageMap, $skuCatSlugMap
                );

                return [
                    'suppliers'  => count($supplierMap),
                    'categories' => count($categoryMap),
                    'products'   => $productsCount,
                    'services'   => $servicesCount,
                ];
            };
            $stats = $this->bridge->runInTransaction($run);
            if ($this->rawPdo instanceof PDO) {
                $shopPdo = \App\Core\Sync\Infrastructure\Repository\PanelShopTierConnectionPool::fromEnvironment(
                    $this->rawPdo
                )->shop();
                $this->runPostReplicationIndexingAndAlerts($shopPdo);
            }

            return $stats;
        });
    }

    private function runPostReplicationIndexingAndAlerts(PDO $shopPdo): void
    {
        $repo = new \App\Modules\Shop\Infrastructure\Repository\SqlStorefrontDashboardAnalyticsRepository($shopPdo);
        $saleRows = $repo->fetchActiveSaleProductSlugs();
        $indexer = new \App\Modules\Shop\Catalog\Application\Service\ShopSearchDocumentIndexerService();
        $indexer->rebuildIndex($shopPdo);
        $appUrl = trim((string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? '')));
        if ($saleRows !== []) {
            (new \App\Modules\Shop\Catalog\Application\Cron\ShopStockAlertNotificationCronJob(
                pdo: $shopPdo,
                storeBaseUrl: $appUrl
            ))->run();
        }
        $host = $appUrl !== '' ? (string) parse_url($appUrl, PHP_URL_HOST) : '';
        if ($host !== '' && $saleRows !== []) {
            $urls = array_map(
                static fn(array $r): string => rtrim($appUrl, '/') . '/shop/p/' . rawurlencode($r['slug']),
                array_slice($saleRows, 0, 50)
            );
            (new \App\Core\Seo\Application\Service\IndexNowPingService(
                $shopPdo,
                tier: \App\Core\Tier\Domain\Model\AppTier::shop()
            ))->pingUrls($host, $urls);
        }
    }

    /** @return array<int, int> */
    public function syncSuppliers(int $workflowId = 3): array
    {
        if (!$this->hasTables(AppTier::crm()->moduleTable('suppliers'), AppTier::shop()->moduleTable('suppliers'))) {
            return [];
        }

        $shopCols = $this->bridge->getColumns(AppTier::shop()->moduleTable('suppliers'));
        $idMap = $this->bridge->preloadIdentityMap('crm', 'suppliers', 'shop', 'suppliers');
        $crmLookup = $this->bridge->preloadUniqueLookup(AppTier::shop()->moduleTable('suppliers'), 'crm_supplier_id');
        $slugLookup = $this->bridge->preloadUniqueLookup(AppTier::shop()->moduleTable('suppliers'), 'slug');
        $rows = $this->bridge->iterateRowsKeyset(AppTier::crm()->moduleTable('suppliers'));

        $spec = [
            'mod' => 'suppliers', 'table' => AppTier::shop()->moduleTable('suppliers'),
            'cols' => $shopCols, 'rule' => 'crm.suppliers.* > shop.suppliers.*', 'wf' => $workflowId,
        ];
        $map = [];
        foreach ($rows as $row) {
            $crmId = (int) $row['id'];
            $slug = $this->payloadBuilder->slugify((string) ($row['slug'] ?? $row['name']), 'sup-' . $crmId);
            $existingId = $idMap[$crmId]['target_id'] ?? ($crmLookup[(string) $crmId] ?? ($slugLookup[$slug] ?? null));
            $isPublic = (int) ($row['is_public'] ?? 1);
            $sa = (int) ($row['special_access'] ?? 1);
            $active = $isPublic === 1 && $sa === 1;
            if ($existingId === null && !$active) {
                continue;
            }
            $payload = $this->payloadBuilder->buildSupplierPayload($row, $crmId, $slug, $isPublic, $sa);
            $targetId = $this->upsertReplicatedRow($spec, $crmId, $existingId, $idMap, $payload);
            if ($active && $targetId > 0) {
                $map[$crmId] = $targetId;
            }
        }

        return $map;
    }

    /** @return array<int, int> */
    public function syncCategories(int $workflowId = 3): array
    {
        if (!$this->hasTables(AppTier::crm()->moduleTable('categories'), AppTier::shop()->moduleTable('categories'))) {
            return [];
        }

        $shopCols = $this->bridge->getColumns(AppTier::shop()->moduleTable('categories'));
        $idMap = $this->bridge->preloadIdentityMap('crm', 'categories', 'shop', 'categories');
        $slugLookup = $this->bridge->preloadUniqueLookup(AppTier::shop()->moduleTable('categories'), 'slug');
        $defaultTemplateId = $this->bridge->resolveDefaultCategoryTemplateId();
        $rows = $this->payloadBuilder->sortCategoriesParentsFirst(
            $this->bridge->fetchRows(AppTier::crm()->moduleTable('categories'))
        );

        $spec = [
            'mod' => 'categories', 'table' => AppTier::shop()->moduleTable('categories'),
            'cols' => $shopCols, 'rule' => 'crm.categories.* > shop.categories.*', 'wf' => $workflowId,
        ];
        $map = [];
        foreach ($rows as $row) {
            $crmId = (int) $row['id'];
            $slug = $this->payloadBuilder->slugify((string) ($row['slug'] ?? $row['category_name']), 'cat-' . $crmId);
            $existingId = $idMap[$crmId]['target_id'] ?? ($slugLookup[$slug] ?? null);
            $isActive = (int) ($row['is_active'] ?? 1);
            $sa = (int) ($row['special_access'] ?? 1);
            $active = $isActive === 1 && $sa === 1;
            if ($existingId === null && !$active) {
                continue;
            }
            $payload = $this->payloadBuilder->buildCategoryPayload(
                $row, $slug, $map, $defaultTemplateId, $isActive, $sa
            );
            $targetId = $this->upsertReplicatedRow($spec, $crmId, $existingId, $idMap, $payload);
            if ($active && $targetId > 0) {
                $map[$crmId] = $targetId;
            }
        }
        if ($map !== [] && in_array('lft', $shopCols, true)) {
            $this->bridge->rebuildCategoryNestedSet();
        }

        return $map;
    }

    /**
     * @param array{mod: string, table: string, cols: list<string>, rule: string, wf: int} $spec
     * @param array<int, array<string, mixed>>                                             $idMap
     * @param array<string, mixed>                                                         $payload
     */
    private function upsertReplicatedRow(
        array $spec, int $crmId, ?int $existingId, array $idMap, array $payload
    ): int {
        if ($this->bridge->isUnchangedDelta('crm', $spec['mod'], $crmId, 'shop', $spec['mod'], $payload)) {
            return (int) ($idMap[$crmId]['target_id'] ?? 0);
        }
        $writePayload = $this->payloadBuilder->filterUpdatePayload($payload, $existingId);
        $targetId = $this->bridge->upsertRecord($spec['table'], $spec['cols'], $writePayload, $existingId);
        if ($targetId > 0) {
            $this->correlate($spec['mod'], $crmId, $targetId, $payload, $spec['wf'], $spec['rule']);
        }

        return $targetId;
    }

    /**
     * @param array<int, int> $supplierMap
     * @param array<int, int> $categoryMap
     * @param array<string, string> $skuImageMap
     * @param array<string, string> $skuCatSlugMap
     */
    public function syncProducts(
        array $supplierMap, array $categoryMap, int $workflowId = 3, array $skuImageMap = [], array $skuCatSlugMap = []
    ): int {
        return $this->syncCatalogItems(true, $supplierMap, $categoryMap, $workflowId, $skuImageMap, $skuCatSlugMap);
    }

    /**
     * @param array<int, int> $supplierMap
     * @param array<int, int> $categoryMap
     * @param array<string, string> $skuImageMap
     * @param array<string, string> $skuCatSlugMap
     */
    public function syncServices(
        array $supplierMap, array $categoryMap, int $workflowId = 3, array $skuImageMap = [], array $skuCatSlugMap = []
    ): int {
        return $this->syncCatalogItems(false, $supplierMap, $categoryMap, $workflowId, $skuImageMap, $skuCatSlugMap);
    }

    /**
     * @param array<int, int>       $supplierMap
     * @param array<int, int>       $categoryMap
     * @param array<string, string> $skuImageMap
     * @param array<string, string> $skuCatSlugMap
     */
    private function syncCatalogItems(
        bool $isProduct, array $supplierMap, array $categoryMap,
        int $workflowId, array $skuImageMap, array $skuCatSlugMap
    ): int {
        $mod = $isProduct ? 'products' : 'services';
        $crmTable = AppTier::crm()->moduleTable($mod);
        $shopTable = AppTier::shop()->moduleTable($mod);
        if (!$this->hasTables($crmTable, $shopTable)) {
            return 0;
        }

        $ctx = $this->buildCatalogSyncContext(
            $isProduct, $mod, $shopTable, $supplierMap, $categoryMap, $skuImageMap, $skuCatSlugMap
        );
        $count = 0;
        foreach ($this->bridge->iterateRowsKeyset($crmTable) as $row) {
            if ($this->syncSingleCatalogRow($row, $isProduct, $mod, $shopTable, $workflowId, $ctx)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param array<int, int>       $supplierMap
     * @param array<int, int>       $categoryMap
     * @param array<string, string> $skuImageMap
     * @param array<string, string> $skuCatSlugMap
     * @return array<string, mixed>
     */
    private function buildCatalogSyncContext(
        bool $isProduct, string $mod, string $shopTable, array $supplierMap,
        array $categoryMap, array $skuImageMap, array $skuCatSlugMap
    ): array {
        $shopCategoriesTable = AppTier::shop()->moduleTable('categories');
        $crmFk = $isProduct ? 'crm_product_id' : 'crm_service_id';
        $taxContext = SqlSyncProfileQueryHelper::resolveCatalogTaxContext($this->rawPdo);
        $filterMeta = SqlDeclarativeSyncProfileReader::getFilterCriteria(
            'crm', 'shop', $mod, "shop_{$mod}", $this->rawPdo
        );

        return [
            'nameCol'    => $isProduct ? 'product_name' : 'service_name',
            'prefix'     => $isProduct ? 'prod-' : 'srv-',
            'rule'       => "crm.{$mod}.sales_price > shop.{$mod}.sales_price_gross | @gross_from_tax_rate",
            'shopCols'   => $this->bridge->getColumns($shopTable),
            'idMap'      => $this->bridge->preloadIdentityMap('crm', $mod, 'shop', $mod),
            'crmLookup'  => $this->bridge->preloadUniqueLookup($shopTable, $crmFk),
            'skuLookup'  => $this->bridge->preloadUniqueLookup($shopTable, 'sku'),
            'slugLookup' => $this->bridge->preloadUniqueLookup($shopTable, 'slug'),
            'defaults'   => array_merge($filterMeta, [
                'default_tax_rate' => $taxContext['default_rate'],
                'base_currency'    => $this->catalogReader->resolveBaseCurrency(),
            ]),
            'maps' => [
                'supplier'     => $supplierMap,
                'category'     => $categoryMap,
                'skuImage'     => $skuImageMap,
                'skuCatSlug'   => $skuCatSlugMap,
                'catBySlug'      => $this->bridge->preloadUniqueLookup($shopCategoriesTable, 'slug'),
                'taxRatesById'   => $taxContext['rates_by_id'],
                'taxClassesById' => $taxContext['classes_by_id'] ?? [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $ctx
     */
    private function syncSingleCatalogRow(
        array $row, bool $isProduct, string $mod, string $shopTable, int $workflowId, array $ctx
    ): bool {
        $crmId = (int) $row['id'];
        $slug = $this->payloadBuilder->slugify(
            (string) $row[$ctx['nameCol']] . '-' . $crmId,
            $ctx['prefix'] . $crmId
        );
        $sku = trim((string) ($row['sku'] ?? ''));
        $existingId = $this->resolveExistingCatalogId($crmId, $sku, $slug, $ctx);
        $isForSale = (int) ($row['is_for_sale'] ?? 0);
        $specialAccess = (int) ($row['special_access'] ?? 1);
        if ($existingId === null && ($isForSale !== 1 || $specialAccess !== 1)) {
            return false;
        }
        [$payload, $hasCat] = $this->payloadBuilder->buildItemPayload(
            $row, $isProduct, $crmId, $slug,
            ['for_sale' => $isForSale, 'access' => $specialAccess],
            $ctx['maps'], $ctx['defaults']
        );
        if ($this->bridge->isUnchangedDelta('crm', $mod, $crmId, 'shop', $mod, $payload)) {
            return true;
        }
        $writePayload = $this->payloadBuilder->filterUpdatePayload($payload, $existingId, $hasCat);
        if ($isProduct && $existingId === null && !isset($writePayload['stock_quantity'])) {
            $writePayload['stock_quantity'] = RuntimeSettingResolver::getInt(
                'sync.default_product_stock_quantity', $this->rawPdo, AppTier::panel()->prefix(), 50
            );
        }
        $targetId = $this->bridge->upsertRecord($shopTable, $ctx['shopCols'], $writePayload, $existingId);
        if ($targetId > 0) {
            $this->correlate($mod, $crmId, $targetId, $payload, $workflowId, $ctx['rule']);
        }

        return $targetId > 0;
    }

    /** @param array<string, mixed> $ctx */
    private function resolveExistingCatalogId(int $crmId, string $sku, string $slug, array $ctx): ?int
    {
        return $ctx['idMap'][$crmId]['target_id']
            ?? $ctx['crmLookup'][(string) $crmId]
            ?? ($sku !== '' ? ($ctx['skuLookup'][$sku] ?? null) : null)
            ?? $ctx['slugLookup'][$slug]
            ?? null;
    }

    private function hasTables(string $crmTable, string $shopTable): bool
    {
        return $this->bridge->tableExists($crmTable) && $this->bridge->tableExists($shopTable);
    }

    /** @param array<string, mixed> $payload */
    private function correlate(string $mod, int $crmId, int $targetId, array $payload, int $wfId, string $rule): void
    {
        $dto = new SyncIdentityMapPayloadDto($wfId, 'crm', $mod, $crmId, 'shop', $mod, $targetId);
        $this->bridge->recordSyncCorrelation($dto, $payload, $rule);
    }
}
