<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * System Installation & Reset Console Command delegating to `bin/install`.
 *
 * @package App\Core\Console\Command
 */
final class InstallRunCommand extends Command
{
    /**
     * InstallRunCommand constructor.
     *
     * @param string $basePath Application base path.
     */
    public function __construct(private readonly string $basePath)
    {
        parent::__construct('install:run');
    }

    /** {@inheritdoc} */
    protected function configure(): void
    {
        $this->setDescription('Executes CLI database installation, schema deployment, and pre-flight checks.')
            ->addOption('default', null, InputOption::VALUE_NONE, 'Install all 4 tiers in production mode.')
            ->addOption('agent', null, InputOption::VALUE_NONE, 'Install all 4 tiers in isolated test/agent mode.')
            ->addOption('tier', 'p', InputOption::VALUE_REQUIRED, 'Install a single tier (panel, helpdesk, crm, shop).')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Initial Panel administrator email login.')
            ->addOption('pass', null, InputOption::VALUE_REQUIRED, 'Initial Panel administrator password.')
            ->addOption('db', 'd', InputOption::VALUE_REQUIRED, 'Target database name (default: ammonly_dev).')
            ->addOption('with-optional', 'o', InputOption::VALUE_NONE, 'Import optional reference dictionaries.')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Force clean schema recreation.')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Run pre-flight system requirements diagnostics.')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Alias for full 4-tier reinstallation reset.');
    }

    /** {@inheritdoc} */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<info>Triggering Ammonly App Admin Installer...</info>');

        $email = trim((string) ($input->getOption('email') ?? ''));
        $pass = (string) ($input->getOption('pass') ?? '');
        $args = $this->buildInstallerArguments($input, $email);

        $previousAdminPass = getenv('AMMONLY_ADMIN_PASS');
        if ($pass !== '') {
            putenv('AMMONLY_ADMIN_PASS=' . $pass);
        }

        try {
            passthru(implode(' ', $args), $returnCode);
        } finally {
            if ($pass !== '') {
                $restore = $previousAdminPass === false
                    ? 'AMMONLY_ADMIN_PASS'
                    : 'AMMONLY_ADMIN_PASS=' . $previousAdminPass;
                putenv($restore);
            }
        }

        return $returnCode === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return list<string>
     */
    private function buildInstallerArguments(InputInterface $input, string $email): array
    {
        $args = [
            escapeshellarg(PHP_BINARY),
            escapeshellarg($this->basePath . '/bin/install'),
        ];

        if ((bool) $input->getOption('check')) {
            $args[] = '--check';
        } elseif ((bool) $input->getOption('all')) {
            $args[] = $email !== '' ? '--default' : '--agent';
            $args[] = '--force';
        } else {
            $args = array_merge($args, $this->buildStandardModeFlags($input));
        }

        $db = trim((string) ($input->getOption('db') ?? ''));
        if ($db !== '') {
            $args[] = '--db=' . escapeshellarg($db);
        }
        if ((bool) $input->getOption('with-optional')) {
            $args[] = '--with-optional';
        }
        if ($email !== '') {
            $args[] = '--email=' . escapeshellarg($email);
        }

        return $args;
    }

    /**
     * @return list<string>
     */
    private function buildStandardModeFlags(InputInterface $input): array
    {
        $flags = [];
        if ((bool) $input->getOption('default')) {
            $flags[] = '--default';
        }
        if ((bool) $input->getOption('agent')) {
            $flags[] = '--agent';
        }
        $tier = trim((string) ($input->getOption('tier') ?? ''));
        if ($tier !== '') {
            $flags[] = '--tier=' . escapeshellarg($tier);
        }
        if ((bool) $input->getOption('force')) {
            $flags[] = '--force';
        }

        return $flags;
    }
}
