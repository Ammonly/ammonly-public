<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Cli;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Sync\Application\Service\OneWayPanelSyncHubService;
use App\Core\Sync\Infrastructure\Factory\PanelOutboxWatchHubFactory;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Low-Latency Control-Plane Outbox & On-Demand Hydration Watcher (`< 1 s` loop).
 *
 * Usage:
 *   php bin/yii sync:panel-watch-outbox --once
 *   php bin/yii sync:panel-watch-outbox --duration=55 --interval-ms=1200
 *
 * @package App\Core\Sync\Presentation\Cli
 */
final class SyncPanelWatchOutboxConsoleCommand extends Command
{
    private const int ACTIVE_DRAIN_SLEEP_US = 400000;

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
            ->addOption('duration', 'd', InputOption::VALUE_OPTIONAL, 'Continuous watch duration in seconds', '0')
            ->addOption('bidirectional', 'b', InputOption::VALUE_NONE, 'Drain both source->target and target->source')
            ->addOption('iterations', 'i', InputOption::VALUE_OPTIONAL, 'Maximum polling cycles', '30')
            ->addOption('interval-ms', 'm', InputOption::VALUE_OPTIONAL, 'Idle sleep interval in milliseconds', '1200')
            ->addOption('limit', 'l', InputOption::VALUE_OPTIONAL, 'Batch limit per cycle', '50')
            ->addOption('source-tier', null, InputOption::VALUE_OPTIONAL, 'Source tier code', 'cms')
            ->addOption('target-tier', null, InputOption::VALUE_OPTIONAL, 'Target tier code', 'workspace');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hub = PanelOutboxWatchHubFactory::resolve($this->hubService, $this->basePath);
        if ($hub === null) {
            $output->writeln('<error>[Sync Watcher] Unable to initialize Panel OneWayPanelSyncHubService.</error>');

            return Command::FAILURE;
        }

        $durationSec = max(0, min(300, (int) $input->getOption('duration')));
        if ($durationSec > 0) {
            return $this->executeLockedDurationWindow($hub, $input, $output, $durationSec);
        }

        return $this->runDrainLoop($hub, $input, $output, 0);
    }

    private function executeLockedDurationWindow(
        OneWayPanelSyncHubService $hub,
        InputInterface $input,
        OutputInterface $output,
        int $durationSec,
    ): int {
        $root = rtrim($this->basePath ?? InstanceConfigPaths::rootDir(), '/\\');
        $lockDir = is_writable('/tmp') ? '/tmp/ammonly_sync_locks' : ($root . '/storage/panel/runtime/locks');
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0750, true);
        }
        $lockService = DistributedLockService::createFile($lockDir);
        $result = $lockService->tryExecute(
            'sync:panel-watch-outbox',
            fn(): int => $this->runDrainLoop($hub, $input, $output, $durationSec),
            0,
            null
        );
        if ($result === null) {
            $output->writeln('<comment>[Sync Watcher] Another watcher instance is already active; skipping.</comment>');

            return Command::SUCCESS;
        }

        return (int) $result;
    }

    private function runDrainLoop(
        OneWayPanelSyncHubService $hub,
        InputInterface $input,
        OutputInterface $output,
        int $durationSec,
    ): int {
        $sourceTier = AppTier::from(strtolower(trim((string) $input->getOption('source-tier'))));
        $targetTier = AppTier::from(strtolower(trim((string) $input->getOption('target-tier'))));
        $bidirectional = ($durationSec > 0 || (bool) $input->getOption('bidirectional')) && $sourceTier !== $targetTier;
        $maxIter = self::resolveMaxIterations((bool) $input->getOption('once'), $durationSec, $input);
        $idleSleepUs = max(100, min(60000, (int) $input->getOption('interval-ms'))) * 1000;
        $limit = max(1, min(100, (int) $input->getOption('limit')));
        $deadline = $durationSec > 0 ? (microtime(true) + (float) $durationSec) : null;

        [$cycles, $pulledTotal, $ackedTotal, $failedTotal] = [0, 0, 0, 0];
        for ($cycle = 1; $cycle <= $maxIter; $cycle++) {
            $cycles = $cycle;
            $stats = $this->executeDrainCycle($hub, $sourceTier, $targetTier, $limit, $bidirectional);
            $pulledTotal += $stats['pulled'];
            $ackedTotal += $stats['acked'];
            $failedTotal += $stats['failed'];
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }
            if ($cycle < $maxIter) {
                usleep($stats['pulled'] > 0 ? min(self::ACTIVE_DRAIN_SLEEP_US, $idleSleepUs) : $idleSleepUs);
            }
        }

        $output->writeln(sprintf(
            '<info>[Sync Watcher] Cycles: %d | Pulled: %d | Acked: %d | Failed: %d</info>',
            $cycles,
            $pulledTotal,
            $ackedTotal,
            $failedTotal
        ));

        return Command::SUCCESS;
    }

    private static function resolveMaxIterations(bool $once, int $durationSec, InputInterface $input): int
    {
        if ($once) {
            return 1;
        }
        if ($durationSec > 0) {
            return 720;
        }

        return max(1, min(3600, (int) $input->getOption('iterations')));
    }

    /**
     * @return array{pulled: int, acked: int, failed: int}
     */
    private function executeDrainCycle(
        OneWayPanelSyncHubService $hub,
        AppTier $sourceTier,
        AppTier $targetTier,
        int $limit,
        bool $bidirectional,
    ): array {
        $fwd = $hub->drainTierOutbox($sourceTier, $targetTier, null, $limit);
        if (!$bidirectional) {
            return $fwd;
        }
        $rev = $hub->drainTierOutbox($targetTier, $sourceTier, null, $limit);

        return [
            'pulled' => $fwd['pulled'] + $rev['pulled'],
            'acked'  => $fwd['acked'] + $rev['acked'],
            'failed' => $fwd['failed'] + $rev['failed'],
        ];
    }
}
