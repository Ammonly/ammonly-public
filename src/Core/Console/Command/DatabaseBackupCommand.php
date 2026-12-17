<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\MultiDbRouter;
use App\Core\Updater\Service\AtomicFileWriter;
use App\Core\Updater\Service\DatabaseBackupService;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use Exception;
use PDO;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console command for creating a portable SQL backup of the application database.
 *
 * Usage: php bin/yii system:backup-db [--label=manual] [--output-dir=/path/to/backups]
 *
 * @package App\Core\Console\Command
 */
final class DatabaseBackupCommand extends Command
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?PDO $pdo = null
    ) {
        parent::__construct('system:backup-db');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Creates an SQL backup of the application database.')
            ->addOption('label', 'l', InputOption::VALUE_OPTIONAL, 'Optional backup filename label', 'manual')
            ->addOption(
                'keep',
                'k',
                InputOption::VALUE_OPTIONAL,
                'Optional maximum number of manual db_backup_*.sql files to retain (0 = unlimited)',
                '0'
            )
            ->addOption(
                'output-dir',
                'o',
                InputOption::VALUE_OPTIONAL,
                'Target backup directory',
                $this->projectRoot . '/storage/backups'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $label = (string) ($input->getOption('label') ?? 'manual');
        $outputDir = (string) ($input->getOption('output-dir') ?? ($this->projectRoot . '/storage/backups'));
        $keep = max(0, (int) ($input->getOption('keep') ?? 0));

        try {
            $pdo = $this->pdo ?? $this->resolvePdoConnection();
            $service = new DatabaseBackupService($pdo, $outputDir);
            $backupPath = $service->createBackup($label);
            if ($keep > 0) {
                $this->pruneManualBackups($outputDir, $keep);
            }

            $io->success(sprintf('Database backup created successfully: %s', $backupPath));

            return Command::SUCCESS;
        } catch (Exception $e) {
            $io->error('Database backup failed: ' . $e->getMessage());

            return Command::FAILURE;
        }
    }

    private function resolvePdoConnection(): PDO
    {
        $config = InstallerConfigLoader::load();
        $dbConfig = is_array($config['db'] ?? null) ? $config['db'] : [];
        $router = new MultiDbRouter(['default' => $dbConfig]);

        return $router->getConnection('default');
    }

    private function pruneManualBackups(string $backupDir, int $maxKeep): void
    {
        if ($maxKeep < 1 || is_link($backupDir) || !is_dir($backupDir)) {
            return;
        }
        $pattern = rtrim($backupDir, '/\\') . '/' . DatabaseBackupService::PREFIX_MANUAL . '*.sql';
        $candidates = [];
        foreach (glob($pattern) ?: [] as $path) {
            if (!is_link($path) && is_file($path)) {
                $candidates[] = ['path' => $path, 'mtime' => (int) (@filemtime($path) ?: 0)];
            }
        }
        if (count($candidates) <= $maxKeep) {
            return;
        }
        usort(
            $candidates,
            static fn(array $a, array $b): int => ($b['mtime'] <=> $a['mtime']) ?: strcmp($b['path'], $a['path'])
        );
        foreach (array_slice($candidates, $maxKeep) as $old) {
            AtomicFileWriter::unlinkQuietly($old['path']);
        }
    }
}
