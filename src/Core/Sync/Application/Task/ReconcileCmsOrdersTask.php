<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Sync\Application\Service\OneWayPanelSyncHubService;
use App\Core\Sync\Application\Service\CmsOrderWorkspaceSyncService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use LogicException;
use PDO;

/**
 * Background CRON task reconciling CMS <-> Workspace orders uniformly via `OneWayPanelSyncHubService`.
 *
 * Runs every minute on the Panel Control Plane (`tier_id = 1`) as a self-healing safety net.
 */
final readonly class ReconcileCmsOrdersTask implements CronTaskInterface
{
    public function __construct(
        private ?CmsOrderWorkspaceSyncService $syncService = null,
        private ?AppTier $activeTier = null,
        private ?OneWayPanelSyncHubService $oneWayHub = null,
    ) {
    }

    public function run(): string
    {
        $started = microtime(true);
        $tier = $this->activeTier ?? (new TierPrefixResolver())->resolveTier();
        if (!$tier->isControlPlane()) {
            return sprintf('ReconcileCmsOrdersTask skipped on tier %s.', $tier->value);
        }

        $cmsTier = AppTier::cms();
        $wsTier = AppTier::workspace();

        if ($this->syncService !== null) {
            if ($this->oneWayHub !== null) {
                $this->oneWayHub->drainTierOutbox($cmsTier, $wsTier, null, 50);
                $this->oneWayHub->drainTierOutbox($wsTier, $cmsTier, null, 50);
            }
            $stats = $this->syncService->reconcileOrdersBatch(100);
        } else {
            $pdo = $this->resolvePanelPdo();
            $hub = $this->oneWayHub ?? OneWayPanelSyncHubService::fromPanelPdo($pdo);
            $cmsOnDemand = (new TierResidencyPolicy($pdo))->isOnDemandTier($cmsTier, $pdo);
            $s2c = $hub->drainTierOutbox($cmsTier, $wsTier, null, 50);
            $c2s = $cmsOnDemand
                ? ['acked' => 0]
                : $hub->drainTierOutbox($wsTier, $cmsTier, null, 50);
            $reconciled = $cmsOnDemand
                ? ['shop_to_crm' => 0, 'crm_to_shop' => 0]
                : CmsOrderWorkspaceSyncService::createFromPdo($pdo)->reconcileOrdersBatch(100);
            $stats = [
                'shop_to_crm' => $s2c['acked'] + $reconciled['shop_to_crm'],
                'crm_to_shop' => $c2s['acked'] + $reconciled['crm_to_shop'],
            ];
        }
        $durationMs = (int) round((microtime(true) - $started) * 1000);

        return sprintf(
            'ReconcileCmsOrdersTask completed in %d ms (shop_to_crm=%d, crm_to_shop=%d).',
            $durationMs,
            $stats['shop_to_crm'],
            $stats['crm_to_shop']
        );
    }

    private function resolvePanelPdo(): PDO
    {
        $dbConfig = InstallerConfigLoader::resolveTierDbConfig(AppTier::from('panel'));
        $hasTierCredentials = trim((string) ($dbConfig['username'] ?? $dbConfig['user'] ?? '')) !== '';
        $pdo = $hasTierCredentials
            ? (new MultiDbRouter(['default' => $dbConfig]))->getConnection('default')
            : FallbackPdoResolver::resolveDefaultConnection();
        if ($pdo === null) {
            throw new LogicException('Unable to resolve Panel database connection for ReconcileCmsOrdersTask.');
        }

        return $pdo;
    }
}
