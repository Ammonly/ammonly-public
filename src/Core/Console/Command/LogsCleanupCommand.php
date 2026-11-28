<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Files\FileHelper;

/**
 * Logs Cleanup Console Command.
 *
 * Rotates, archives, or purges old application and access logs based on retention days.
 *
 * @package App\Core\Console\Command
 */
final class LogsCleanupCommand extends Command
{
    /** @var string Command name identifier. */
    private const string COMMAND_NAME = 'logs:cleanup';

    /**
     * LogsCleanupCommand constructor.
     *
     * @param string $basePath Base application directory.
     */
    public function __construct(private readonly string $basePath)
    {
        parent::__construct(self::COMMAND_NAME);
    }

    /** {@inheritdoc} */
    protected function configure(): void
    {
        $this->setDescription('Purges or archives old log files according to retention policies.')
            ->addOption(
                'days',
                'd',
                InputOption::VALUE_OPTIONAL,
                'Retention window in days (logs older than this will be deleted)',
                '30'
            );
    }

    /** {@inheritdoc} */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawDays = $input->getOption('days');
        $daysString = is_scalar($rawDays) ? trim((string) $rawDays) : '';
        if (preg_match('/^\d+$/', $daysString) !== 1) {
            $output->writeln('<error>Option --days must be a non-negative integer.</error>');
            return Command::FAILURE;
        }

        $days = (int) $daysString;
        $cutoff = time() - ($days * 86400);
        $logsDir = $this->basePath . '/storage/logs';

        if (!is_dir($logsDir)) {
            $output->writeln('<comment>No logs directory found to clean.</comment>');
            return Command::SUCCESS;
        }

        $files = FileHelper::findFiles($logsDir, ['only' => ['*.log', '*.json']]);
        $deleted = 0;

        foreach ($files as $file) {
            if (filemtime($file) < $cutoff && basename($file) !== '.gitkeep' && $this->unlinkQuietly($file)) {
                $deleted++;
            }
        }

        $output->writeln(sprintf(
            '<info>Logs cleanup complete: %d log file(s) older than %d days removed.</info>',
            $deleted,
            $days
        ));

        return Command::SUCCESS;
    }

    private function unlinkQuietly(string $filePath): bool
    {
        set_error_handler(static fn(): bool => true);
        try {
            return unlink($filePath);
        } finally {
            restore_error_handler();
        }
    }
}
