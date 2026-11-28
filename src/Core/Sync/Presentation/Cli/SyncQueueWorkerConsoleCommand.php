<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Cli;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\SyncQueueProcessor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Synchronization Queue Worker Console Command.
 *
 * Usage: php bin/console sync:process-queue [--limit=50]
 *
 * @package App\Core\Sync\Presentation\Cli
 */
final class SyncQueueWorkerConsoleCommand extends Command
{
    public function __construct(
        private ?SyncQueueProcessor $processor = null,
        private ?string $basePath = null,
    ) {
        parent::__construct('sync:process-queue');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Processes pending entity synchronization jobs with exponential backoff.')
            ->addOption('limit', 'l', InputOption::VALUE_OPTIONAL, 'Batch execution limit', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $processor = $this->resolveProcessor();
        if ($processor === null) {
            $output->writeln('<comment>[Sync Queue] No active queue processor configured.</comment>');
            return Command::SUCCESS;
        }

        $limit = max(1, (int) $input->getOption('limit'));
        $output->writeln("<info>[Sync Queue] Processing batch (limit: {$limit})...</info>");

        $summary = $processor->processBatch($limit);

        $output->writeln(sprintf(
            '<info>[Sync Queue] Processed: %d | Succeeded: %d | Failed: %d</info>',
            $summary['processed'],
            $summary['success'],
            $summary['failed']
        ));

        return Command::SUCCESS;
    }

    private function resolveProcessor(): ?SyncQueueProcessor
    {
        if ($this->processor !== null || $this->basePath === null || $this->basePath === '') {
            return $this->processor;
        }

        try {
            $container = (new \App\Core\Bootstrap\ApplicationBootstrap($this->basePath))->getContainer();
            $resolved = $container->has(SyncQueueProcessor::class) ? $container->get(SyncQueueProcessor::class) : null;

            return $resolved instanceof SyncQueueProcessor ? $resolved : null;
        } catch (\Exception $e) {
            error_log($e->getMessage());

            return null;
        }
    }
}
