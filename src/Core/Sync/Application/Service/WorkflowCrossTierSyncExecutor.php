<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\WorkflowCrossTierRepositoryInterface;
use App\Core\Sync\Domain\Service\BuiltInSyncScriptManifestCatalog;
use Closure;
use PDO;

/**
 * Orchestrates Cross-Tier Synchronization driven by active Automation Workflows (`#2` CRM <-> Helpdesk
 * and `#3` CRM <-> Shop), executing declarative `tier.module.field > tier.module.field` mappings and
 * recording execution traces in `p_mod_workflow_runs_records` and `c_mod_workflow_runs_records`.
 *
 * @package App\Core\Sync\Application\Service
 */
final class WorkflowCrossTierSyncExecutor
{
    private readonly WorkflowCrossTierPersistenceBridge $bridge;
    private readonly WorkflowCmsTierReplicator $shopReplicator;
    private readonly ?CmsOrderWorkspaceSyncService $shopOrderSync;
    private readonly ?WorkflowNewsletterSyncService $newsletterSync;

    public function __construct(
        WorkflowCrossTierRepositoryInterface|PDO $pdo,
        ?WorkflowCrossTierPersistenceBridge $bridge = null,
        ?WorkflowCmsTierReplicator $shopReplicator = null,
        ?CmsOrderWorkspaceSyncService $shopOrderSync = null,
        ?WorkflowNewsletterSyncService $newsletterSync = null
    ) {
        $this->bridge = $bridge ?? new WorkflowCrossTierPersistenceBridge($pdo);
        $this->shopReplicator = $shopReplicator ?? new WorkflowCmsTierReplicator($pdo, $this->bridge);
        $this->shopOrderSync = $shopOrderSync ?? (
            $pdo instanceof PDO ? CmsOrderWorkspaceSyncService::createFromPdo($pdo) : null
        );
        $this->newsletterSync = $newsletterSync ?? (
            $pdo instanceof PDO ? WorkflowNewsletterSyncService::createFromPdo($pdo) : null
        );
    }

    /**
     * Executes active Cross-Tier Synchronization Workflows (Workspace <-> CMS).
     *
     * @param string                $targetScope   'all' | 'cms' | 'shop'
     * @param array<string, string> $skuImageMap   Optional SKU => image URL map for CMS products.
     * @param array<string, string> $skuCatSlugMap Optional SKU => category slug fallback map for CMS.
     * @return array{
     *     cms: array<string, int>,
     *     shop: array<string, int>,
     *     workflows_executed: list<int>
     * }
     */
    public function synchronizeActiveWorkflows(
        string $targetScope = 'all',
        array $skuImageMap = [],
        array $skuCatSlugMap = []
    ): array {
        $executedWorkflows = [];
        $shopStats = in_array($targetScope, ['all', 'cms', 'shop'], true)
            ? $this->executeShopWorkflowSync($skuImageMap, $skuCatSlugMap, $executedWorkflows)
            : ['suppliers' => 0, 'categories' => 0, 'products' => 0, 'services' => 0];

        return [
            'cms'                => $shopStats,
            'shop'               => $shopStats,
            'workflows_executed' => $executedWorkflows,
        ];
    }

    /**
     * @param array<string, string> $skuImageMap
     * @param array<string, string> $skuCatSlugMap
     * @param list<int>             $executedWorkflows
     * @return array<string, int>
     */
    private function executeShopWorkflowSync(
        array $skuImageMap,
        array $skuCatSlugMap,
        array &$executedWorkflows
    ): array {
        $shopWorkflowId = $this->bridge->resolveActiveSyncWorkflowId('cms', 3)
            ?? $this->bridge->resolveActiveSyncWorkflowId('shop', 3);
        if ($shopWorkflowId === null) {
            return ['suppliers' => 0, 'categories' => 0, 'products' => 0, 'services' => 0];
        }

        $t0 = microtime(true);
        $shopStats = $this->shopReplicator->replicateFromCrmToShop($shopWorkflowId, $skuImageMap, $skuCatSlugMap);
        if ($this->shopOrderSync !== null) {
            $orderSyncStats = $this->shopOrderSync->reconcileOrdersBatch();
            if ($orderSyncStats['shop_to_crm'] > 0 || $orderSyncStats['crm_to_shop'] > 0) {
                $shopStats['orders_to_crm'] = $orderSyncStats['shop_to_crm'];
                $shopStats['order_statuses_to_shop'] = $orderSyncStats['crm_to_shop'];
            }
        }
        if ($this->newsletterSync !== null) {
            $nwlStats = $this->newsletterSync->reconcileNewsletterBatch();
            if ($nwlStats['shop_to_crm'] > 0 || $nwlStats['crm_to_shop'] > 0) {
                $shopStats['newsletter_to_crm'] = $nwlStats['shop_to_crm'];
                $shopStats['newsletter_to_shop'] = $nwlStats['crm_to_shop'];
            }
        }
        $elapsedMs = max(1, (int) round((microtime(true) - $t0) * 1000));
        $catalog = BuiltInSyncScriptManifestCatalog::getAll();
        $rules = array_merge(
            $catalog['ShopCatalogSyncScript']['declarative_rules'] ?? [],
            $catalog['NewsletterCrossTierSyncScript']['declarative_rules'] ?? []
        );
        $this->bridge->recordWorkflowExecution($shopWorkflowId, 'workspace_to_cms', $shopStats, $elapsedMs, $rules);
        $executedWorkflows[] = $shopWorkflowId;

        return $shopStats;
    }

    /**
     * Executes an explicit on-demand synchronization run for a single workflow regardless of `execution_mode`.
     *
     * @param (Closure(string, string): void)|null $stepObserver
     * @return array<string, mixed>
     */
    public function executeSingleSyncWorkflow(
        int $workflowId,
        string $targetTierSlug,
        ?Closure $stepObserver = null
    ): array {
        $normalizedTier = strtolower(trim($targetTierSlug));
        if ($stepObserver !== null) {
            $stepObserver('cms_catalog', 'ShopCatalogSyncScript');
        }
        $shopStats = $this->shopReplicator->replicateFromCrmToShop($workflowId, [], []);
        if ($this->shopOrderSync !== null) {
            if ($stepObserver !== null) {
                $stepObserver('cms_orders', 'ShopCustomerAndOrderSyncScript');
            }
            $ord = $this->shopOrderSync->reconcileOrdersBatch();
            $shopStats['orders_to_crm'] = $ord['shop_to_crm'];
            $shopStats['order_statuses_to_shop'] = $ord['crm_to_shop'];
        }
        if ($this->newsletterSync !== null) {
            if ($stepObserver !== null) {
                $stepObserver('cms_newsletter', 'NewsletterCrossTierSyncScript');
            }
            $nwl = $this->newsletterSync->reconcileNewsletterBatch();
            $shopStats['newsletter_to_crm'] = $nwl['shop_to_crm'];
            $shopStats['newsletter_to_shop'] = $nwl['crm_to_shop'];
        }

        return ['scope' => $normalizedTier !== '' ? $normalizedTier : 'cms', 'synced_records' => $shopStats];
    }

    public function getShopReplicator(): WorkflowCmsTierReplicator
    {
        return $this->shopReplicator;
    }
}
