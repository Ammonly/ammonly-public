<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\ShopCartCrmSyncService;
use App\Core\Sync\Application\Service\ShopErpMirrorSyncService;
use App\Core\Sync\Application\Service\ShopInquiryCrmSyncService;
use App\Core\Sync\Application\Service\ShopReviewCrmSyncService;
use App\Core\Sync\Application\Service\ShopToCrmSyncOutboxWorker;
use App\Core\Sync\Infrastructure\Repository\PanelShopTierConnectionPool;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use LogicException;
use PDO;

/**
 * Background CRON task draining `s_core_sync_outbox`, marking abandoned carts (`sync.abandoned_cart_idle_minutes`),
 * and reconciling unsynchronized Shop carts, inquiries, and ERP mirrors into CRM/Shop.
 */
final readonly class ReconcileShopCartsAndInquiriesTask implements CronTaskInterface
{
    public const int CART_ABANDON_INACTIVITY_MINUTES = 45;

    public function __construct(
        private ?ShopToCrmSyncOutboxWorker $outboxWorker = null,
        private ?ShopCartCrmSyncService $cartSync = null,
        private ?ShopInquiryCrmSyncService $inquirySync = null,
        private ?AppTier $activeTier = null,
        private ?ShopErpMirrorSyncService $erpMirrorSync = null,
        private ?PDO $pdo = null,
    ) {
    }

    public function run(): string
    {
        $started = microtime(true);
        $tier = $this->activeTier ?? (new TierPrefixResolver())->resolveTier();
        if (!$tier->isControlPlane()) {
            return sprintf('ReconcileShopCartsAndInquiriesTask skipped on tier %s.', $tier->value);
        }

        if ($this->outboxWorker === null && $this->cartSync === null && $this->inquirySync === null) {
            $panelPdo = $this->resolvePanelPdo();
            $shopLocal = \App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                AppTier::from('shop'), $panelPdo, 'mod_carts_records'
            );
            $crmLocal = \App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                AppTier::from('crm'), $panelPdo, 'mod_inquiries_records'
            );
            if (!$shopLocal || !$crmLocal) {
                $hub = \App\Core\Sync\Application\Service\OneWayPanelSyncHubService::fromPanelPdo($panelPdo);
                $shopOnDemand = (new TierResidencyPolicy($panelPdo))->isOnDemandTier(AppTier::from('shop'), $panelPdo);
                $s2c = $hub->drainTierOutbox(AppTier::from('shop'), AppTier::from('crm'), null, 100);
                $c2s = $shopOnDemand
                    ? ['acked' => 0, 'failed' => 0]
                    : $hub->drainTierOutbox(AppTier::from('crm'), AppTier::from('shop'), null, 100);
                if ($shopOnDemand) {
                    $hub->hydrationOrchestrator()->syncPublicProductFaq(
                        AppTier::from('crm'),
                        AppTier::from('shop'),
                        50
                    );
                }
                $newsStats = \App\Core\Sync\Application\Service\WorkflowNewsletterSyncService::createFromPdo($panelPdo)
                    ->reconcileNewsletterBatch(50);
                $durationMs = (int) round((microtime(true) - $started) * 1000);
                return sprintf(
                    'ReconcileShopCartsAndInquiriesTask completed via API in %d ms '
                    . '(outbox_ok=%d, outbox_err=%d, abandoned=0, carts=0, inquiries=%d).',
                    $durationMs,
                    $s2c['acked'] + $c2s['acked'] + $newsStats['shop_to_crm'] + $newsStats['crm_to_shop'],
                    $s2c['failed'] + $c2s['failed'],
                    $s2c['acked']
                );
            }
        }

        [$worker, $cartService, $inquiryService, $mirrorService, $resolvedPdo] = $this->resolveServices();
        $idleMinutes = max(1, RuntimeSettingResolver::getInt(
            'sync.abandoned_cart_idle_minutes',
            $resolvedPdo,
            AppTier::panel()->prefix(),
            self::CART_ABANDON_INACTIVITY_MINUTES
        ));
        $outbox = $worker->processDueBatch(100);
        $cartStats = $cartService->reconcileAbandonedAndUnsyncedBatch($idleMinutes, 100);
        $inquiryStats = $inquiryService->reconcileBatch(50);
        $mirrorService?->reconcileErpMirrorsBatch(100);
        if ($resolvedPdo instanceof PDO) {
            ShopReviewCrmSyncService::createFromPdo($resolvedPdo)->reconcileBatch(50);
            (new \App\Core\Sync\Application\Service\WorkflowShopTierReplicator($resolvedPdo))
                ->replicateCatalogOnly(2);
            if ((new TierResidencyPolicy($resolvedPdo))->isOnDemandTier(AppTier::from('shop'), $resolvedPdo)) {
                \App\Core\Sync\Application\Service\OneWayPanelSyncHubService::fromPanelPdo($resolvedPdo)
                    ->hydrationOrchestrator()
                    ->syncPublicProductFaq(AppTier::from('crm'), AppTier::from('shop'), 50);
            }
        }
        $durationMs = (int) round((microtime(true) - $started) * 1000);

        return sprintf(
            'ReconcileShopCartsAndInquiriesTask completed in %d ms '
            . '(outbox_ok=%d, outbox_err=%d, abandoned=%d, carts=%d, inquiries=%d).',
            $durationMs,
            $outbox['processed'],
            $outbox['failed'],
            $cartStats['abandoned_promoted'],
            $cartStats['synced_carts'],
            $inquiryStats['shop_to_crm']
        );
    }

    /**
     * @return array{
     *     0: ShopToCrmSyncOutboxWorker,
     *     1: ShopCartCrmSyncService,
     *     2: ShopInquiryCrmSyncService,
     *     3: ?ShopErpMirrorSyncService,
     *     4: ?PDO
     * }
     */
    private function resolveServices(): array
    {
        if ($this->outboxWorker !== null && $this->cartSync !== null && $this->inquirySync !== null) {
            return [$this->outboxWorker, $this->cartSync, $this->inquirySync, $this->erpMirrorSync, $this->pdo];
        }

        $pdo = $this->resolvePanelPdo();
        $pool = PanelShopTierConnectionPool::fromEnvironment($pdo);
        $inquiryService = $this->inquirySync ?? ShopInquiryCrmSyncService::createFromPdo($pdo);
        $cartService = $this->cartSync ?? ShopCartCrmSyncService::createFromPdo($pdo);
        $mirrorService = $this->erpMirrorSync ?? ShopErpMirrorSyncService::createFromPdo($pdo);
        $orderService = \App\Core\Sync\Application\Service\ShopOrderCrmSyncService::createFromPdo($pdo);
        $newsletterService = \App\Core\Sync\Application\Service\WorkflowNewsletterSyncService::createFromPdo($pdo);
        $worker = $this->outboxWorker ?? new ShopToCrmSyncOutboxWorker(
            new SqlShopSyncOutboxRepository($pool->shop()),
            $inquiryService,
            $cartService,
            null,
            $mirrorService,
            $orderService,
            $pdo,
            $newsletterService
        );

        return [$worker, $cartService, $inquiryService, $mirrorService, $pdo];
    }

    private function resolvePanelPdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $dbConfig = InstallerConfigLoader::resolveTierDbConfig(AppTier::from('panel'));
        $hasCreds = trim((string) ($dbConfig['username'] ?? $dbConfig['user'] ?? '')) !== '';
        $pdo = $hasCreds
            ? (new MultiDbRouter(['default' => $dbConfig]))->getConnection('default')
            : FallbackPdoResolver::resolveDefaultConnection();
        if ($pdo === null) {
            throw new LogicException('Unable to resolve Panel database connection for Shop sync task.');
        }

        return $pdo;
    }
}
