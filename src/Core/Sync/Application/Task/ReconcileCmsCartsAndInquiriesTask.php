<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\CmsCatalogReplicationPostProcessor;
use App\Core\Sync\Application\Service\OneWayPanelSyncHubService;
use App\Core\Sync\Application\Service\CmsCartWorkspaceSyncService;
use App\Core\Sync\Application\Service\CmsErpMirrorSyncService;
use App\Core\Sync\Application\Service\CmsInquiryWorkspaceSyncService;
use App\Core\Sync\Application\Service\CmsReviewWorkspaceSyncService;
use App\Core\Sync\Application\Service\WorkflowCmsTierReplicator;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use LogicException;
use PDO;

/**
 * Background CRON task draining `t3_core_sync_outbox` & `t2_core_sync_outbox` via `OneWayPanelSyncHubService`,
 * marking abandoned carts (`sync.abandoned_cart_idle_minutes`), and reconciling CMS/Workspace mirrors.
 */
final readonly class ReconcileCmsCartsAndInquiriesTask implements CronTaskInterface
{
    public const int CART_ABANDON_INACTIVITY_MINUTES = 45;

    public function __construct(
        private ?OneWayPanelSyncHubService $oneWayHub = null,
        private ?CmsCartWorkspaceSyncService $cartSync = null,
        private ?CmsInquiryWorkspaceSyncService $inquirySync = null,
        private ?AppTier $activeTier = null,
        private ?CmsErpMirrorSyncService $erpMirrorSync = null,
        private ?PDO $pdo = null,
    ) {
    }

    public function run(): string
    {
        $started = microtime(true);
        $tier = $this->activeTier ?? (new TierPrefixResolver())->resolveTier();
        if (!$tier->isControlPlane()) {
            return sprintf('ReconcileCmsCartsAndInquiriesTask skipped on tier %s.', $tier->value);
        }

        $cmsTier = AppTier::cms();
        $wsTier = AppTier::workspace();
        [$hub, $cartService, $inquiryService, $mirrorService, $resolvedPdo] = $this->resolveServices();

        $outboxOk = 0;
        $outboxErr = 0;
        $wsToCmsAcked = 0;
        if ($hub !== null) {
            $cmsOnDemand = $resolvedPdo instanceof PDO
                && (new TierResidencyPolicy($resolvedPdo))->isOnDemandTier($cmsTier, $resolvedPdo);
            $s2c = $hub->drainTierOutbox($cmsTier, $wsTier, null, 100);
            $c2s = $cmsOnDemand
                ? ['acked' => 0, 'failed' => 0]
                : $hub->drainTierOutbox($wsTier, $cmsTier, null, 100);
            $wsToCmsAcked = $c2s['acked'];
            $outboxOk = $s2c['acked'] + $c2s['acked'];
            $outboxErr = $s2c['failed'] + $c2s['failed'];
            if ($cmsOnDemand) {
                $hub->hydrationOrchestrator()->syncPublicProductFaq($wsTier, $cmsTier, 50);
            }
        }

        $idleMinutes = max(1, RuntimeSettingResolver::getInt(
            'sync.abandoned_cart_idle_minutes',
            $resolvedPdo,
            AppTier::panel()->prefix(),
            self::CART_ABANDON_INACTIVITY_MINUTES
        ));
        $cartStats = $cartService->reconcileAbandonedAndUnsyncedBatch($idleMinutes, 100);
        $inquiryStats = $inquiryService->reconcileBatch(50);
        $mirrorService?->reconcileErpMirrorsBatch(100);
        if ($resolvedPdo instanceof PDO) {
            CmsReviewWorkspaceSyncService::createFromPdo($resolvedPdo)->reconcileBatch(50);
            if (CmsCatalogReplicationPostProcessor::shouldReconcileCatalogOnCronTick($resolvedPdo, $wsToCmsAcked)) {
                (new WorkflowCmsTierReplicator($resolvedPdo))->replicateCatalogOnly(2);
            }
        }
        $durationMs = (int) round((microtime(true) - $started) * 1000);

        return sprintf(
            'ReconcileCmsCartsAndInquiriesTask completed in %d ms '
            . '(outbox_ok=%d, outbox_err=%d, abandoned=%d, carts=%d, inquiries=%d).',
            $durationMs,
            $outboxOk,
            $outboxErr,
            $cartStats['abandoned_promoted'],
            $cartStats['synced_carts'],
            $inquiryStats['shop_to_crm']
        );
    }

    /**
     * @return array{
     *     0: ?OneWayPanelSyncHubService,
     *     1: CmsCartWorkspaceSyncService,
     *     2: CmsInquiryWorkspaceSyncService,
     *     3: ?CmsErpMirrorSyncService,
     *     4: ?PDO
     * }
     */
    private function resolveServices(): array
    {
        if ($this->cartSync !== null && $this->inquirySync !== null) {
            return [$this->oneWayHub, $this->cartSync, $this->inquirySync, $this->erpMirrorSync, $this->pdo];
        }

        $pdo = $this->resolvePanelPdo();
        $hub = $this->oneWayHub ?? OneWayPanelSyncHubService::fromPanelPdo($pdo);
        $inquiryService = $this->inquirySync ?? CmsInquiryWorkspaceSyncService::createFromPdo($pdo);
        $cartService = $this->cartSync ?? CmsCartWorkspaceSyncService::createFromPdo($pdo);
        $mirrorService = $this->erpMirrorSync ?? CmsErpMirrorSyncService::createFromPdo($pdo);

        return [$hub, $cartService, $inquiryService, $mirrorService, $pdo];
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
            throw new LogicException('Unable to resolve Panel database connection for CMS sync task.');
        }

        return $pdo;
    }
}
