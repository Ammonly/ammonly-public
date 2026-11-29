<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Service\FileIntegrityVerifierService;
use PDO;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI command verifying SHA-256 on-disk integrity against the installed release manifest (`system:verify-integrity`).
 *
 * @package App\Core\Updater\Command
 */
final class SystemVerifyIntegrityConsoleCommand extends Command
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?PDO $pdo = null,
    ) {
        parent::__construct('system:verify-integrity');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Verifies SHA-256 integrity of installed release files and active manual hotfixes.')
            ->addOption(
                'profile',
                'p',
                InputOption::VALUE_REQUIRED,
                'Target tier (panel, helpdesk, crm, shop)',
                'panel'
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output machine-readable JSON integrity report');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawProfile = strtolower(trim((string) $input->getOption('profile')));
        $tier = AppTier::tryFromProfile($rawProfile) ?? AppTier::from('panel');
        $effectivePdo = $this->pdo
            ?? FallbackPdoResolver::resolveSchemaAdminConnection()
            ?? FallbackPdoResolver::resolveConnection($tier->value)
            ?? FallbackPdoResolver::resolveDefaultConnection();

        $verifier = new FileIntegrityVerifierService($this->projectRoot, $effectivePdo);
        $report = $verifier->verify($tier);

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $report['healthy'] ? Command::SUCCESS : Command::FAILURE;
        }

        if (!$report['baseline_available']) {
            $output->writeln(sprintf(
                '[INTEGRITY SKIP] No installed_manifest found yet for tier "%s" (version: %s).',
                $report['tier'],
                $report['baseline_version'] ?? 'unknown'
            ));

            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            '[INTEGRITY %s] Tier "%s" (v%s): verified=%d, hotfix_overrides=%d, modified=%d, missing=%d',
            $report['healthy'] ? 'OK' : 'DRIFT',
            $report['tier'],
            (string) $report['baseline_version'],
            $report['verified_files'],
            count($report['overridden_by_hotfix']),
            count($report['modified_files']),
            count($report['missing_files'])
        ));
        foreach ($report['modified_files'] as $modPath) {
            $output->writeln('  ! MODIFIED: ' . $modPath);
        }
        foreach ($report['missing_files'] as $missPath) {
            $output->writeln('  ! MISSING:  ' . $missPath);
        }

        return $report['healthy'] ? Command::SUCCESS : Command::FAILURE;
    }
}
