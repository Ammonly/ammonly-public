<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\WorkflowCrossTierRepositoryInterface;
use App\Core\Sync\Domain\Service\WorkflowCmsCatalogPayloadBuilder;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Sync\Infrastructure\Repository\SqlSyncProfileQueryHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Declarative Workspace -> CMS (`t2_mod_*` -> `t3_mod_*`) catalog & ERP mirror replicator for Workflow #3.
 *
 * @package App\Core\Sync\Application\Service
 */
final class WorkflowCmsTierReplicator
{
    private readonly WorkflowCrossTierPersistenceBridge $bridge;
    private readonly WorkflowCmsCatalogPayloadBuilder $payloadBuilder;
    private readonly SqlDeclarativeSyncProfileReader $catalogReader;
    private readonly ?PDO $rawPdo;
    private int $lastMutatedCount = 0;
    /** @var list<string> */
    private array $lastChangedProductSlugs = [];

    public function __construct(
        WorkflowCrossTierRepositoryInterface|PDO $pdo,
        ?WorkflowCrossTierPersistenceBridge $bridge = null,
        ?WorkflowCmsCatalogPayloadBuilder $payloadBuilder = null
    ) {
        $this->rawPdo = $pdo instanceof PDO ? $pdo : null;
        $this->bridge = $bridge ?? new WorkflowCrossTierPersistenceBridge($pdo);
        $this->catalogReader = new SqlDeclarativeSyncProfileReader($this->rawPdo);
        $this->payloadBuilder = $payloadBuilder ?? new WorkflowCmsCatalogPayloadBuilder($this->catalogReader);
    }

    /** @param array<string, string> $skuImageMap @return array<string, int> */
    public function replicateFromCrmToShop(
        int $workflowId = 3, array $skuImageMap = [], array $skuCatSlugMap = []
    ): array {
        $stats = $this->replicateCatalogOnly($workflowId, $skuImageMap, $skuCatSlugMap);
        if ($this->rawPdo instanceof PDO) {
            CmsErpMirrorSyncService::createFromPdo($this->rawPdo)->reconcileErpMirrorsBatch(200);
        }

        return $stats;
    }

    /** @param array<string, string> $skuImageMap @return array<string, int> */
    public function replicateCatalogOnly(
        int $workflowId = 2, array $skuImageMap = [], array $skuCatSlugMap = []
    ): array {
        return SyncExecutionContext::runSuppressed(function () use ($workflowId, $skuImageMap, $skuCatSlugMap): array {
            [$this->lastMutatedCount, $this->lastChangedProductSlugs] = [0, []];
            $run = function () use ($workflowId, $skuImageMap, $skuCatSlugMap): array {
                [$supMap, $catMap] = [$this->syncSuppliers($workflowId), $this->syncCategories($workflowId)];
                return [
                    'suppliers'  => count($supMap),
                    'categories' => count($catMap),
                    'products'   => $this->syncProducts($supMap, $catMap, $workflowId, $skuImageMap, $skuCatSlugMap),
                    'services'   => $this->syncServices($supMap, $catMap, $workflowId, $skuImageMap, $skuCatSlugMap),
                ];
            };
            $stats = $this->bridge->runInTransaction($run);
            if ($this->rawPdo instanceof PDO) {
                CmsCatalogReplicationPostProcessor::runPostReplicationSideEffects(
                    $this->rawPdo,
                    $this->lastMutatedCount,
                    $this->lastChangedProductSlugs
                );
            }

            return $stats;
        });
    }

    /** @return array<int, int> */
    public function syncSuppliers(int $workflowId = 3): array
    {
        $wsSuppliers = AppTier::workspace()->moduleTable('suppliers');
        $cmsSuppliers = AppTier::cms()->moduleTable('suppliers');
        if (!$this->hasTables($wsSuppliers, $cmsSuppliers)) {
            return [];
        }

        $cmsCols = $this->bridge->getColumns($cmsSuppliers);
        $idMap = $this->bridge->preloadIdentityMap('workspace', 'suppliers', 'cms', 'suppliers');
        $slugLookup = $this->bridge->preloadUniqueLookup($cmsSuppliers, 'slug');
        $nameLookup = $this->bridge->preloadUniqueLookup($cmsSuppliers, 'name');
        $rows = $this->bridge->iterateRowsKeyset($wsSuppliers);

        $spec = [
            'mod' => 'suppliers', 'table' => $cmsSuppliers,
            'cols' => $cmsCols, 'rule' => 'workspace.suppliers.* > cms.suppliers.*', 'wf' => $workflowId,
        ];
        $map = [];
        foreach ($rows as $row) {
            $wsId = (int) $row['id'];
            $name = trim((string) ($row['name'] ?? ''));
            $slug = $this->payloadBuilder->slugify((string) ($row['slug'] ?? $name), 'sup-' . $wsId);
            $existingId = $idMap[$wsId]['target_id']
                ?? ($slugLookup[$slug] ?? ($name !== '' ? ($nameLookup[$name] ?? null) : null));
            $isPublic = (int) ($row['is_public'] ?? 1);
            $sa = (int) ($row['special_access'] ?? 1);
            $active = $isPublic === 1 && $sa === 1;
            if ($existingId === null && !$active) {
                continue;
            }
            $payload = $this->payloadBuilder->buildSupplierPayload($row, $wsId, $slug, $isPublic, $sa);
            $targetId = $this->upsertReplicatedRow($spec, $wsId, $existingId, $idMap, $payload);
            if ($active && $targetId > 0) {
                $map[$wsId] = $targetId;
            }
        }

        return $map;
    }

    /** @return array<int, int> */
    public function syncCategories(int $workflowId = 3): array
    {
        $wsCategories = AppTier::workspace()->moduleTable('categories');
        $cmsCategories = AppTier::cms()->moduleTable('categories');
        if (!$this->hasTables($wsCategories, $cmsCategories)) {
            return [];
        }

        $cmsCols = $this->bridge->getColumns($cmsCategories);
        $idMap = $this->bridge->preloadIdentityMap('workspace', 'categories', 'cms', 'categories');
        $slugLookup = $this->bridge->preloadUniqueLookup($cmsCategories, 'slug');
        $defaultTemplateId = $this->bridge->resolveDefaultCategoryTemplateId();
        $rows = $this->payloadBuilder->sortCategoriesParentsFirst($this->bridge->fetchRows($wsCategories));

        $spec = [
            'mod' => 'categories', 'table' => $cmsCategories,
            'cols' => $cmsCols, 'rule' => 'workspace.categories.* > cms.categories.*', 'wf' => $workflowId,
        ];
        $beforeMutated = $this->lastMutatedCount;
        $map = [];
        foreach ($rows as $row) {
            $wsId = (int) $row['id'];
            $slug = $this->payloadBuilder->slugify((string) ($row['slug'] ?? $row['category_name']), 'cat-' . $wsId);
            $existingId = $idMap[$wsId]['target_id'] ?? ($slugLookup[$slug] ?? null);
            $isActive = array_key_exists('is_active', $row) ? (int) $row['is_active'] : 1;
            $sa = array_key_exists('special_access', $row) ? (int) $row['special_access'] : $isActive;
            $active = $isActive === 1 && $sa === 1;
            if ($existingId === null && !$active) {
                continue;
            }
            $payload = $this->payloadBuilder->buildCategoryPayload(
                $row, $slug, $map, $defaultTemplateId, $isActive, $sa
            );
            $targetId = $this->upsertReplicatedRow($spec, $wsId, $existingId, $idMap, $payload);
            if ($active && $targetId > 0) {
                $map[$wsId] = $targetId;
            }
        }
        if ($map !== [] && $this->lastMutatedCount > $beforeMutated && in_array('lft', $cmsCols, true)) {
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
        array $spec, int $wsId, ?int $existingId, array $idMap, array $payload
    ): int {
        if ($this->bridge->isUnchangedDelta('workspace', $spec['mod'], $wsId, 'cms', $spec['mod'], $payload)) {
            return (int) ($idMap[$wsId]['target_id'] ?? 0);
        }
        $writePayload = $this->payloadBuilder->filterUpdatePayload($payload, $existingId);
        $targetId = $this->bridge->upsertRecord($spec['table'], $spec['cols'], $writePayload, $existingId);
        if ($targetId > 0) {
            $this->lastMutatedCount++;
            $this->correlate($spec['mod'], $wsId, $targetId, $payload, $spec['wf'], $spec['rule']);
        }

        return $targetId;
    }

    /**
     * @param array<int, int>       $supplierMap
     * @param array<int, int>       $categoryMap
     * @param array<string, string> $skuImageMap
     * @param array<string, string> $skuCatSlugMap
     */
    public function syncProducts(
        array $supplierMap, array $categoryMap, int $workflowId = 3, array $skuImageMap = [], array $skuCatSlugMap = []
    ): int {
        return $this->syncCatalogItems(true, $supplierMap, $categoryMap, $workflowId, $skuImageMap, $skuCatSlugMap);
    }

    /**
     * @param array<int, int>       $supplierMap
     * @param array<int, int>       $categoryMap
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
        $wsTable = AppTier::workspace()->moduleTable($mod);
        $cmsTable = AppTier::cms()->moduleTable($mod);
        if (!$this->hasTables($wsTable, $cmsTable)) {
            return 0;
        }

        $ctx = $this->buildCatalogSyncContext(
            $isProduct, $mod, $cmsTable, $supplierMap, $categoryMap, $skuImageMap, $skuCatSlugMap
        );
        $count = 0;
        foreach ($this->bridge->iterateRowsKeyset($wsTable) as $row) {
            if ($this->syncSingleCatalogRow($row, $isProduct, $mod, $cmsTable, $workflowId, $ctx)) {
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
        bool $isProduct, string $mod, string $cmsTable, array $supplierMap,
        array $categoryMap, array $skuImageMap, array $skuCatSlugMap
    ): array {
        $cmsCategoriesTable = AppTier::cms()->moduleTable('categories');
        $taxContext = SqlSyncProfileQueryHelper::resolveCatalogTaxContext($this->rawPdo);
        $filterMeta = SqlDeclarativeSyncProfileReader::getFilterCriteria(
            'workspace', 'cms', $mod, "cms_{$mod}", $this->rawPdo
        );

        return [
            'nameCol'    => $isProduct ? 'product_name' : 'service_name',
            'prefix'     => $isProduct ? 'prod-' : 'srv-',
            'rule'       => "workspace.{$mod}.sales_price > cms.{$mod}.sales_price_gross | @gross_from_tax_rate",
            'cmsCols'    => $this->bridge->getColumns($cmsTable),
            'idMap'      => $this->bridge->preloadIdentityMap('workspace', $mod, 'cms', $mod),
            'skuLookup'          => $this->bridge->preloadUniqueLookup($cmsTable, 'sku'),
            'slugLookup'         => $this->bridge->preloadUniqueLookup($cmsTable, 'slug'),
            'preserveLocalStock' => $isProduct
                && CmsCatalogReplicationPostProcessor::hasPendingCmsOrderOutbox($this->rawPdo),
            'warehouseStock'     => $isProduct
                ? $this->bridge->preloadStorefrontWarehouseStocks(
                    AppTier::workspace()->moduleTable('warehouses'),
                    AppTier::workspace()->moduleTable('warehouse_stock')
                ) : [],
            'defaults'   => array_merge($filterMeta, [
                'default_tax_rate' => $taxContext['default_rate'],
                'base_currency'    => $this->catalogReader->resolveBaseCurrency(),
            ]),
            'maps' => [
                'supplier'       => $supplierMap,
                'category'       => $categoryMap,
                'skuImage'       => $skuImageMap,
                'skuCatSlug'     => $skuCatSlugMap,
                'catBySlug'      => $this->bridge->preloadUniqueLookup($cmsCategoriesTable, 'slug'),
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
        array $row, bool $isProduct, string $mod, string $cmsTable, int $workflowId, array $ctx
    ): bool {
        $wsId = (int) $row['id'];
        $baseSlug = $this->payloadBuilder->slugify((string) $row[$ctx['nameCol']], $ctx['prefix'] . $wsId);
        $slug = $this->payloadBuilder->slugify((string) $row[$ctx['nameCol']] . '-' . $wsId, $ctx['prefix'] . $wsId);
        $sku = trim((string) ($row['sku'] ?? ''));
        $existingId = $this->resolveExistingCatalogId($wsId, $sku, $slug, $baseSlug, $ctx);
        $isForSale = (int) ($row['is_for_sale'] ?? 0);
        $specialAccess = (int) ($row['special_access'] ?? 1);
        if ($existingId === null && ($isForSale !== 1 || $specialAccess !== 1)) {
            return false;
        }
        [$payload, $hasCat] = $this->payloadBuilder->buildItemPayload(
            $row, $isProduct, $wsId, $slug,
            ['for_sale' => $isForSale, 'access' => $specialAccess],
            $ctx['maps'], $ctx['defaults']
        );
        if ($this->bridge->isUnchangedDelta('workspace', $mod, $wsId, 'cms', $mod, $payload)) {
            return true;
        }
        $writePayload = $this->payloadBuilder->filterUpdatePayload($payload, $existingId, $hasCat);
        if ($isProduct) {
            $writePayload = $this->applyProductStockPolicy($writePayload, $wsId, $existingId, $ctx);
        }
        $targetId = $this->bridge->upsertRecord($cmsTable, $ctx['cmsCols'], $writePayload, $existingId);
        if ($targetId > 0) {
            $this->lastMutatedCount++;
            if ($isProduct && $isForSale === 1 && $specialAccess === 1) {
                $this->lastChangedProductSlugs[] = (string) ($writePayload['slug'] ?? $slug);
            }
            $this->correlate($mod, $wsId, $targetId, $payload, $workflowId, $ctx['rule']);
        }

        return $targetId > 0;
    }

    /** @param array<string, mixed> $ctx */
    private function resolveExistingCatalogId(
        int $wsId, string $sku, string $slug, string $baseSlug, array $ctx
    ): ?int {
        return $ctx['idMap'][$wsId]['target_id']
            ?? ($sku !== '' ? ($ctx['skuLookup'][$sku] ?? null) : null)
            ?? $ctx['slugLookup'][$slug]
            ?? $ctx['slugLookup'][$baseSlug]
            ?? null;
    }

    private function hasTables(string $wsTable, string $cmsTable): bool
    {
        return $this->bridge->tableExists($wsTable) && $this->bridge->tableExists($cmsTable);
    }

    /** @param array<string, mixed> $payload */
    private function correlate(string $mod, int $wsId, int $targetId, array $payload, int $wfId, string $rule): void
    {
        $dto = new SyncIdentityMapPayloadDto($wfId, 'workspace', $mod, $wsId, 'cms', $mod, $targetId);
        $this->bridge->recordSyncCorrelation($dto, $payload, $rule);
    }

    /**
     * @param array<string, mixed> $writePayload
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function applyProductStockPolicy(array $writePayload, int $wsId, ?int $existingId, array $ctx): array
    {
        $whMap = is_array($ctx['warehouseStock'] ?? null) ? $ctx['warehouseStock'] : [];
        if (array_key_exists($wsId, $whMap)) {
            $writePayload['stock_quantity'] = (int) $whMap[$wsId];
        }
        if ($existingId !== null && !empty($ctx['preserveLocalStock'])) {
            unset($writePayload['stock_quantity']);
        } elseif ($existingId === null && !isset($writePayload['stock_quantity'])) {
            $writePayload['stock_quantity'] = RuntimeSettingResolver::getInt(
                'sync.default_product_stock_quantity', $this->rawPdo, AppTier::panel()->prefix(), 50
            );
        }

        return $writePayload;
    }
}
