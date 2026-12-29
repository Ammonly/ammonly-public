<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Sync\Application\Service\OneWayPanelSyncHubService;
use App\Core\Sync\Application\Service\WorkflowNewsletterSyncService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use LogicException;
use PDO;
use UnexpectedValueException;

/**
 * Background CRON task reconciling CMS <-> Panel <-> Workspace form/newsletter subscriptions
 * and category dictionary values uniformly via `OneWayPanelSyncHubService`.
 */
final readonly class ReconcileCmsNewsletterTask implements CronTaskInterface
{
    public function __construct(
        private ?WorkflowNewsletterSyncService $syncService = null,
        private ?AppTier $activeTier = null,
        private ?OneWayPanelSyncHubService $oneWayHub = null,
    ) {
    }

    public function run(): string
    {
        $started = microtime(true);
        $tier = $this->activeTier ?? (new TierPrefixResolver())->resolveTier();
        if (!$tier->isControlPlane()) {
            return sprintf('ReconcileCmsNewsletterTask skipped on tier %s.', $tier->value);
        }

        if ($this->syncService !== null) {
            $stats = $this->syncService->reconcileNewsletterBatch(100);
        } else {
            $pdo = $this->resolvePanelPdo();
            $cmsTier = AppTier::cms();
            $wsTier = AppTier::workspace();
            $hub = $this->oneWayHub ?? OneWayPanelSyncHubService::fromPanelPdo($pdo);
            $s2c = $hub->drainTierOutbox($cmsTier, $wsTier, null, 50);
            $c2s = $hub->drainTierOutbox($wsTier, $cmsTier, null, 50);
            $reconciled = WorkflowNewsletterSyncService::createFromPdo($pdo)->reconcileNewsletterBatch(100);
            $failedOutbox = $s2c['failed'] + $c2s['failed'];
            $syncedTotal = $s2c['acked'] + $c2s['acked'] + $reconciled['shop_to_crm'] + $reconciled['crm_to_shop'];
            if ($failedOutbox > 0 && $syncedTotal === 0) {
                throw new UnexpectedValueException(sprintf(
                    'ReconcileCmsNewsletterTask failed: %d outbox item(s) failed '
                    . '(cms_to_workspace_failed=%d, workspace_to_cms_failed=%d).',
                    $failedOutbox,
                    $s2c['failed'],
                    $c2s['failed']
                ));
            }
            $stats = [
                'dictionary_values' => $reconciled['dictionary_values'],
                'shop_to_crm'       => $s2c['acked'] + $reconciled['shop_to_crm'],
                'crm_to_shop'       => $c2s['acked'] + $reconciled['crm_to_shop'],
            ];
        }
        $durationMs = (int) round((microtime(true) - $started) * 1000);

        return sprintf(
            'ReconcileCmsNewsletterTask completed in %d ms (dict=%d, shop_to_crm=%d, crm_to_shop=%d).',
            $durationMs,
            $stats['dictionary_values'],
            $stats['shop_to_crm'],
            $stats['crm_to_shop']
        );
    }

    private function resolvePanelPdo(): PDO
    {
        $dbConfig = InstallerConfigLoader::resolveTierDbConfig(AppTier::from('panel'));
        $hasCreds = trim((string) ($dbConfig['username'] ?? $dbConfig['user'] ?? '')) !== '';
        $pdo = $hasCreds
            ? (new MultiDbRouter(['default' => $dbConfig]))->getConnection('default')
            : FallbackPdoResolver::resolveDefaultConnection();
        if ($pdo === null) {
            throw new LogicException('Unable to resolve Panel database connection for ReconcileCmsNewsletterTask.');
        }

        return $pdo;
    }
}
