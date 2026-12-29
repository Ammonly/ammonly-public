<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Cli;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\SyncOrchestratorServiceInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Console Command for triggering manual programmatic entity synchronization.
 *
 * Usage: php bin/console sync:record --tier=workspace --module=tickets --id=123 [--profile=2] [--operation=update]
 *
 * @package App\Core\Sync\Presentation\Cli
 */
final class SyncRecordConsoleCommand extends Command
{
    public function __construct(
        private ?SyncOrchestratorServiceInterface $orchestrator = null,
        private ?string $basePath = null,
    ) {
        parent::__construct('sync:record');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Triggers REST API record synchronization across registered workload tiers.')
            ->addOption('tier', 't', InputOption::VALUE_OPTIONAL, 'Source tier slug', 'workspace')
            ->addOption('module', 'm', InputOption::VALUE_OPTIONAL, 'Module name', 'tickets')
            ->addOption('id', null, InputOption::VALUE_REQUIRED, 'Source Record ID')
            ->addOption('profile', 'p', InputOption::VALUE_OPTIONAL, 'Sync Profile ID', null)
            ->addOption('operation', 'o', InputOption::VALUE_OPTIONAL, 'Operation (create, update, delete)', 'update');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $orchestrator = $this->resolveOrchestrator();
        if ($orchestrator === null) {
            $output->writeln('<error>[Sync] Orchestrator service not configured.</error>');
            return Command::FAILURE;
        }
        if (!$this->validateCommandInput($input, $output)) {
            return Command::FAILURE;
        }

        $tier = (string) $input->getOption('tier');
        $module = (string) $input->getOption('module');
        $recordId = (int) $input->getOption('id');
        $profileOpt = $input->getOption('profile');
        $profileId = $profileOpt !== null ? (int) $profileOpt : null;
        $operation = (string) $input->getOption('operation');

        $output->writeln("<info>[Sync] Triggering sync for {$tier}.{$module}#{$recordId} (op: {$operation})...</info>");

        $res = $orchestrator->syncRecord($tier, $module, $recordId, $profileId, $operation);

        return $this->handleSyncResult($res, $output);
    }

    private function validateCommandInput(InputInterface $input, OutputInterface $output): bool
    {
        $recordId = (int) $input->getOption('id');
        if ($recordId <= 0) {
            $output->writeln('<error>[Sync] Option --id is required and must be a positive integer.</error>');
            return false;
        }

        return true;
    }

    private function resolveOrchestrator(): ?SyncOrchestratorServiceInterface
    {
        if ($this->orchestrator !== null || $this->basePath === null || $this->basePath === '') {
            return $this->orchestrator;
        }

        try {
            $container = (new \App\Core\Bootstrap\ApplicationBootstrap($this->basePath))->getContainer();
            $resolved = $container->has(SyncOrchestratorServiceInterface::class)
                ? $container->get(SyncOrchestratorServiceInterface::class)
                : null;

            return $resolved instanceof SyncOrchestratorServiceInterface ? $resolved : null;
        } catch (\Exception $e) {
            error_log($e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed> $res
     */
    private function handleSyncResult(array $res, OutputInterface $output): int
    {
        $status = (string) ($res['status'] ?? 'unknown');
        if ($status === 'success') {
            $output->writeln('<info>[Sync OK] Target ID: ' . ($res['target_record_id'] ?? 'N/A') . '</info>');
            return Command::SUCCESS;
        }

        if ($status === 'skipped') {
            $output->writeln('<comment>[Sync Skipped] Reason: ' . ($res['reason'] ?? 'N/A') . '</comment>');
            return Command::SUCCESS;
        }

        $output->writeln('<error>[Sync Failed] Error: ' . ($res['error'] ?? 'Unknown error') . '</error>');
        return Command::FAILURE;
    }
}
