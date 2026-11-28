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
    private readonly WorkflowHelpdeskTierReplicator $helpdeskReplicator;
    private readonly WorkflowShopTierReplicator $shopReplicator;
    private readonly ?ShopOrderCrmSyncService $shopOrderSync;
    private readonly ?WorkflowNewsletterSyncService $newsletterSync;

    public function __construct(
        WorkflowCrossTierRepositoryInterface|PDO $pdo,
        ?WorkflowCrossTierPersistenceBridge $bridge = null,
        ?WorkflowHelpdeskTierReplicator $helpdeskReplicator = null,
        ?WorkflowShopTierReplicator $shopReplicator = null,
        ?ShopOrderCrmSyncService $shopOrderSync = null,
        ?WorkflowNewsletterSyncService $newsletterSync = null
    ) {
        $this->bridge = $bridge ?? new WorkflowCrossTierPersistenceBridge($pdo);
        $this->helpdeskReplicator = $helpdeskReplicator ?? new WorkflowHelpdeskTierReplicator($pdo, $this->bridge);
        $this->shopReplicator = $shopReplicator ?? new WorkflowShopTierReplicator($pdo, $this->bridge);
        $this->shopOrderSync = $shopOrderSync ?? (
            $pdo instanceof PDO ? ShopOrderCrmSyncService::createFromPdo($pdo) : null
        );
        $this->newsletterSync = $newsletterSync ?? (
            $pdo instanceof PDO ? WorkflowNewsletterSyncService::createFromPdo($pdo) : null
        );
    }

    /**
     * Executes active Cross-Tier Synchronization Workflows (Helpdesk and/or Shop).
     *
     * @param string                $targetScope   'all' | 'helpdesk' | 'shop'
     * @param array<string, string> $skuImageMap   Optional SKU => image URL map for Shop products.
     * @param array<string, string> $skuCatSlugMap Optional SKU => category slug fallback map for Shop.
     * @return array{
     *     helpdesk: array<string, int>,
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
        $helpdeskStats = ($targetScope === 'all' || $targetScope === 'helpdesk')
            ? $this->executeHelpdeskWorkflowSync($executedWorkflows)
            : ['companies' => 0, 'contacts' => 0, 'contracts' => 0, 'sold_items' => 0, 'tickets' => 0, 'comments' => 0];
        $shopStats = ($targetScope === 'all' || $targetScope === 'shop')
            ? $this->executeShopWorkflowSync($skuImageMap, $skuCatSlugMap, $executedWorkflows)
            : ['suppliers' => 0, 'categories' => 0, 'products' => 0, 'services' => 0];

        return [
            'helpdesk'           => $helpdeskStats,
            'shop'               => $shopStats,
            'workflows_executed' => $executedWorkflows,
        ];
    }

    /**
     * @param list<int> $executedWorkflows
     * @return array<string, int>
     */
    private function executeHelpdeskWorkflowSync(array &$executedWorkflows): array
    {
        $hdWorkflowId = $this->bridge->resolveActiveSyncWorkflowId('helpdesk', 2);
        if ($hdWorkflowId === null) {
            return [
                'companies' => 0, 'contacts' => 0, 'contracts' => 0,
                'sold_items' => 0, 'tickets' => 0, 'comments' => 0,
            ];
        }

        $t0 = microtime(true);
        $helpdeskStats = $this->helpdeskReplicator->replicateFromCrmToHelpdesk($hdWorkflowId);
        $elapsedMs = max(1, (int) round((microtime(true) - $t0) * 1000));
        $catalog = BuiltInSyncScriptManifestCatalog::getAll();
        $this->bridge->recordWorkflowExecution(
            $hdWorkflowId,
            'crm_to_helpdesk',
            $helpdeskStats,
            $elapsedMs,
            array_merge(
                $catalog['CompanyAndContractSyncScript']['declarative_rules'],
                $catalog['TicketCrossTierSyncScript']['declarative_rules'],
                $catalog['CommentCrossTierSyncScript']['declarative_rules']
            )
        );
        $executedWorkflows[] = $hdWorkflowId;

        return $helpdeskStats;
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
        $shopWorkflowId = $this->bridge->resolveActiveSyncWorkflowId('shop', 3);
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
        $this->bridge->recordWorkflowExecution(
            $shopWorkflowId,
            'crm_to_shop',
            $shopStats,
            $elapsedMs,
            array_merge(
                $catalog['ShopCatalogSyncScript']['declarative_rules'],
                $catalog['NewsletterCrossTierSyncScript']['declarative_rules']
            )
        );
        $executedWorkflows[] = $shopWorkflowId;

        return $shopStats;
    }

    /**
     * Executes an explicit on-demand synchronization run for a single workflow regardless of `execution_mode`,
     * invoking `$stepObserver` between replication stages so cooperative abort requests stop promptly.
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
        if ($normalizedTier === 'shop') {
            if ($stepObserver !== null) {
                $stepObserver('shop_catalog', 'ShopCatalogSyncScript');
            }
            $shopStats = $this->shopReplicator->replicateFromCrmToShop($workflowId, [], []);
            if ($this->shopOrderSync !== null) {
                if ($stepObserver !== null) {
                    $stepObserver('shop_orders', 'ShopCustomerAndOrderSyncScript');
                }
                $ord = $this->shopOrderSync->reconcileOrdersBatch();
                $shopStats['orders_to_crm'] = $ord['shop_to_crm'];
                $shopStats['order_statuses_to_shop'] = $ord['crm_to_shop'];
            }
            if ($this->newsletterSync !== null) {
                if ($stepObserver !== null) {
                    $stepObserver('shop_newsletter', 'NewsletterCrossTierSyncScript');
                }
                $nwl = $this->newsletterSync->reconcileNewsletterBatch();
                $shopStats['newsletter_to_crm'] = $nwl['shop_to_crm'];
                $shopStats['newsletter_to_shop'] = $nwl['crm_to_shop'];
            }

            return ['scope' => 'shop', 'synced_records' => $shopStats];
        }

        if ($stepObserver !== null) {
            $stepObserver('helpdesk_sync', 'CompanyAndContract / Ticket / Comment Sync');
        }
        $hdStats = $this->helpdeskReplicator->replicateFromCrmToHelpdesk($workflowId);

        return ['scope' => 'helpdesk', 'synced_records' => $hdStats];
    }

    public function getHelpdeskReplicator(): WorkflowHelpdeskTierReplicator
    {
        return $this->helpdeskReplicator;
    }

    public function getShopReplicator(): WorkflowShopTierReplicator
    {
        return $this->shopReplicator;
    }
}
