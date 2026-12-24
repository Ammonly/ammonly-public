<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Cli;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Sync\Application\Service\OneWayPanelSyncHubService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Low-Latency Control-Plane Outbox & On-Demand Hydration Watcher (`~1-2 s` loop).
 *
 * Usage:
 *   php bin/yii sync:panel-watch-outbox --once
 *   php bin/yii sync:panel-watch-outbox --iterations=30 --interval-ms=1500
 *
 * @package App\Core\Sync\Presentation\Cli
 */
final class SyncPanelWatchOutboxConsoleCommand extends Command
{
    public function __construct(
        private readonly ?OneWayPanelSyncHubService $hubService = null,
        private readonly ?string $basePath = null,
    ) {
        parent::__construct('sync:panel-watch-outbox');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Watches On-Demand and Persistent tier outboxes from Panel with low-latency polling.')
            ->addOption('once', null, InputOption::VALUE_NONE, 'Execute a single drain cycle and exit')
            ->addOption('iterations', 'i', InputOption::VALUE_OPTIONAL, 'Maximum polling cycles', '30')
            ->addOption('interval-ms', 'm', InputOption::VALUE_OPTIONAL, 'Sleep interval in milliseconds', '1500')
            ->addOption('limit', 'l', InputOption::VALUE_OPTIONAL, 'Batch limit per cycle', '50')
            ->addOption('source-tier', null, InputOption::VALUE_OPTIONAL, 'Source tier code', 'shop')
            ->addOption('target-tier', null, InputOption::VALUE_OPTIONAL, 'Target tier code', 'crm');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hub = $this->resolveHubService();
        if ($hub === null) {
            $output->writeln('<error>[Sync Watcher] Unable to initialize Panel OneWayPanelSyncHubService.</error>');

            return Command::FAILURE;
        }

        $sourceTier = AppTier::from(strtolower(trim((string) $input->getOption('source-tier'))));
        $targetTier = AppTier::from(strtolower(trim((string) $input->getOption('target-tier'))));
        $once = (bool) $input->getOption('once');
        $maxIter = $once ? 1 : max(1, min(3600, (int) $input->getOption('iterations')));
        $sleepUs = max(100, min(60000, (int) $input->getOption('interval-ms'))) * 1000;
        $limit = max(1, min(100, (int) $input->getOption('limit')));

        [$pulledTotal, $ackedTotal, $failedTotal] = [0, 0, 0];
        for ($cycle = 1; $cycle <= $maxIter; $cycle++) {
            $stats = $hub->drainTierOutbox($sourceTier, $targetTier, null, $limit);
            $pulledTotal += $stats['pulled'];
            $ackedTotal += $stats['acked'];
            $failedTotal += $stats['failed'];
            if ($cycle < $maxIter && $stats['pulled'] === 0) {
                usleep($sleepUs);
            }
        }

        $output->writeln(sprintf(
            '<info>[Sync Watcher] Cycles: %d | Pulled: %d | Acked: %d | Failed: %d</info>',
            $maxIter,
            $pulledTotal,
            $ackedTotal,
            $failedTotal
        ));

        return Command::SUCCESS;
    }

    private function resolveHubService(): ?OneWayPanelSyncHubService
    {
        if ($this->hubService !== null) {
            return $this->hubService;
        }
        $pdo = $this->resolvePanelPdo();

        return $pdo !== null ? OneWayPanelSyncHubService::fromPanelPdo($pdo, $this->basePath) : null;
    }

    private function resolvePanelPdo(): ?PDO
    {
        $dbConfig = InstallerConfigLoader::resolveTierDbConfig(AppTier::panel());
        $hasCreds = trim((string) ($dbConfig['username'] ?? $dbConfig['user'] ?? '')) !== '';

        return $hasCreds
            ? (new MultiDbRouter(['default' => $dbConfig]))->getConnection('default')
            : FallbackPdoResolver::resolveDefaultConnection();
    }
}
