<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Sync\Application\Service\OneWayPanelSyncHubService;
use App\Core\Sync\Application\Service\ShopOrderCrmSyncService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use LogicException;

/**
 * Background CRON task reconciling unsynchronized Shop orders and CRM <-> Shop order status drift.
 *
 * Runs every minute on the Panel Control Plane (`tier_id = 1`) as a self-healing safety net.
 *
 * @package App\Core\Sync\Application\Task
 */
final readonly class ReconcileShopOrdersTask implements CronTaskInterface
{
    public function __construct(
        private ?ShopOrderCrmSyncService $syncService = null,
        private ?AppTier $activeTier = null,
        private ?OneWayPanelSyncHubService $oneWayHub = null,
    ) {
    }

    public function run(): string
    {
        $started = microtime(true);
        $tier = $this->activeTier ?? (new TierPrefixResolver())->resolveTier();
        if (!$tier->isPanel()) {
            return sprintf('ReconcileShopOrdersTask skipped on tier %s.', $tier->value);
        }

        if ($this->oneWayHub !== null) {
            $this->oneWayHub->drainTierOutbox(AppTier::from('shop'), AppTier::from('crm'), null, 50);
            $this->oneWayHub->drainTierOutbox(AppTier::from('crm'), AppTier::from('shop'), null, 50);
        }
        $service = $this->syncService ?? $this->buildDefaultPanelService();
        $stats = $service->reconcileOrdersBatch(100);
        $durationMs = (int) round((microtime(true) - $started) * 1000);

        return sprintf(
            'ReconcileShopOrdersTask completed in %d ms (shop_to_crm=%d, crm_to_shop=%d).',
            $durationMs,
            $stats['shop_to_crm'],
            $stats['crm_to_shop']
        );
    }

    private function buildDefaultPanelService(): ShopOrderCrmSyncService
    {
        $dbConfig = InstallerConfigLoader::resolveTierDbConfig(AppTier::from('panel'));
        $hasTierCredentials = trim((string) ($dbConfig['username'] ?? $dbConfig['user'] ?? '')) !== '';
        $pdo = $hasTierCredentials
            ? (new MultiDbRouter(['default' => $dbConfig]))->getConnection('default')
            : FallbackPdoResolver::resolveDefaultConnection();
        if ($pdo === null) {
            throw new LogicException('Unable to resolve Panel database connection for ReconcileShopOrdersTask.');
        }

        return ShopOrderCrmSyncService::createFromPdo($pdo);
    }
}
