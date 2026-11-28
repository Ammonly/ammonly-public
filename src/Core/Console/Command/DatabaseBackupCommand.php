<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\MultiDbRouter;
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

        try {
            $pdo = $this->pdo ?? $this->resolvePdoConnection();
            $service = new DatabaseBackupService($pdo, $outputDir);
            $backupPath = $service->createBackup($label);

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
}
