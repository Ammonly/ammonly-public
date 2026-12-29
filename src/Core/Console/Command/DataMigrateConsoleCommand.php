<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\DataExchange\Application\Service\ExternalMigrationPipelineRunner;
use App\Core\DataExchange\Domain\Contract\ExternalMigrationPluginInterface;
use App\Core\DataExchange\Domain\Model\MigrationPreflightReportDto;
use App\Core\DataExchange\Domain\Model\MigrationRunContextDto;
use App\Core\DataExchange\Domain\Model\MigrationStepResultDto;
use App\Core\DataExchange\Domain\Model\MigrationVerifyReportDto;
use App\Core\DataExchange\Infrastructure\Repository\SqlExternalIdMapRepository;
use App\Core\Installer\Service\ExtensionOverlayProvisioner;
use App\Core\Installer\Service\WorkspaceExtensionBridge;
use App\Core\Tier\Domain\Model\TierDescriptor;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Vendor-neutral console entrypoint executing extension-provided external data migration pipelines.
 *
 * Usage:
 *   php bin/yii data:migrate --source=<key> --preflight
 *   php bin/yii data:migrate --source=<key> --all [--verify]
 *   php bin/yii data:migrate --source=<key> --only=<step> [--truncate-target] [--sync-overlay]
 *   php bin/yii data:migrate --source=<key> --verify
 */
final class DataMigrateConsoleCommand extends Command
{
    /**
     * @param list<ExternalMigrationPluginInterface>|null $explicitPlugins
     */
    public function __construct(
        private readonly string $basePath,
        private readonly ?PDO $pdo = null,
        private readonly ?array $explicitPlugins = null,
    ) {
        parent::__construct('data:migrate');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Runs external data migration preflight, topological DAG steps, and reconciliation.')
            ->addOption('source', 's', InputOption::VALUE_REQUIRED, 'Registered external source system key', '')
            ->addOption('preflight', null, InputOption::VALUE_NONE, 'Run read-only source schema & access preflight')
            ->addOption(
                'audit-readiness',
                null,
                InputOption::VALUE_NONE,
                'Audit 1:1 source-to-target schema and module readiness'
            )
            ->addOption('all', null, InputOption::VALUE_NONE, 'Execute all registered DAG steps in topological order')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Execute a single migration step by key', '')
            ->addOption('truncate-target', null, InputOption::VALUE_NONE, 'Truncate target tables for selected step(s)')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Run post-migration reconciliation checks')
            ->addOption('sync-overlay', null, InputOption::VALUE_NONE, 'Synchronize extension overlays before running')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simulate step execution without persisting changes')
            ->addOption(
                'tiers',
                null,
                InputOption::VALUE_REQUIRED,
                'Comma-separated tiers for --sync-overlay',
                'panel,workspace'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pdo = $this->resolveTargetPdo();
        if ($pdo === null) {
            $io->error('Active schema-admin or default database connection is required.');

            return Command::FAILURE;
        }

        try {
            $exitCode = $this->dispatchConfiguredActions($input, $io, $pdo);
        } catch (Exception $e) {
            $io->error('External migration pipeline error: ' . $e->getMessage());
            $exitCode = Command::FAILURE;
        }

        return $exitCode;
    }

    private function dispatchConfiguredActions(InputInterface $input, SymfonyStyle $io, PDO $pdo): int
    {
        $syncOverlay = (bool) $input->getOption('sync-overlay');
        if ($syncOverlay) {
            $this->synchronizeOverlays($pdo, (string) $input->getOption('tiers'), $io);
        }
        $hasAction = (bool) $input->getOption('preflight')
            || (bool) $input->getOption('audit-readiness')
            || (bool) $input->getOption('all')
            || trim((string) $input->getOption('only')) !== ''
            || (bool) $input->getOption('verify');
        if (!$hasAction) {
            return $syncOverlay ? Command::SUCCESS : $this->failMissingAction($io);
        }

        return $this->runPipelineActions($input, $io, $pdo);
    }

    private function resolveTargetPdo(): ?PDO
    {
        return FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo)
            ?? FallbackPdoResolver::resolveDefaultConnection();
    }

    private function synchronizeOverlays(PDO $pdo, string $rawTiers, SymfonyStyle $io): void
    {
        $allDefs = TierRegistry::all($this->basePath);
        $subset = $this->resolveOverlayTierSubset($rawTiers, $allDefs);
        $summary = (new ExtensionOverlayProvisioner($this->basePath))->provision($pdo, $subset, [
            'with-extensions' => true,
        ]);
        $io->info(sprintf(
            'Overlay synchronized: %d DDL change(s), %d tier(s), %d SQL overlay file(s).',
            $summary['schema_applied'],
            $summary['tiers_provisioned'],
            $summary['sql_files_imported']
        ));
    }

    /**
     * @param array<string, TierDescriptor> $allDefs
     * @return list<TierDescriptor>
     */
    private function resolveOverlayTierSubset(string $rawTiers, array $allDefs): array
    {
        $selected = [];
        foreach (explode(',', strtolower($rawTiers)) as $part) {
            $name = trim($part);
            if ($name !== '' && isset($allDefs[$name])) {
                $selected[$name] = $allDefs[$name];
            }
        }

        return $selected !== [] ? array_values($selected) : array_values($allDefs);
    }

    private function failMissingAction(SymfonyStyle $io): int
    {
        $io->error(
            'Specify at least one action: --preflight, --audit-readiness, --all, --only=<step>, '
            . '--verify, or --sync-overlay.'
        );

        return Command::FAILURE;
    }

    private function runPipelineActions(InputInterface $input, SymfonyStyle $io, PDO $pdo): int
    {
        $plugins = $this->explicitPlugins ?? WorkspaceExtensionBridge::getMigrationSourcePlugins($pdo, $this->basePath);
        $runner = new ExternalMigrationPipelineRunner(new SqlExternalIdMapRepository($pdo));
        $plugin = $runner->resolvePlugin($plugins, (string) $input->getOption('source'));
        $onlyStep = trim((string) $input->getOption('only'));
        $auditReadiness = (bool) $input->getOption('audit-readiness');
        $context = new MigrationRunContextDto(
            sourceSystem: $plugin->getSourceSystemKey(),
            rootDir: $this->basePath,
            dryRun: (bool) $input->getOption('dry-run'),
            truncateTarget: (bool) $input->getOption('truncate-target'),
            onlyStep: $onlyStep !== '' ? $onlyStep : null,
            options: $auditReadiness ? ['audit_readiness' => true] : [],
        );

        $passed = true;
        if ((bool) $input->getOption('preflight')) {
            $passed = $this->executeAndRenderPreflight($runner, $plugin, $context, $io);
        }
        if ($passed && $auditReadiness) {
            $passed = $this->executeAndRenderReadinessAudit($runner, $plugin, $context, $io);
        }
        if ($passed && ((bool) $input->getOption('all') || $onlyStep !== '')) {
            $this->executeAndRenderSteps($runner, $plugin, $context, $io);
        }
        if ($passed && (bool) $input->getOption('verify')) {
            $passed = $this->executeAndRenderVerify($runner, $plugin, $context, $io);
        }

        return $passed ? Command::SUCCESS : Command::FAILURE;
    }

    private function executeAndRenderPreflight(
        ExternalMigrationPipelineRunner $runner,
        ExternalMigrationPluginInterface $plugin,
        MigrationRunContextDto $context,
        SymfonyStyle $io,
    ): bool {
        $report = $runner->runPreflight($plugin, $context);
        $this->renderPreflightReport($report, $io, 'External Source Preflight', 'Source preflight');

        return $report->passed;
    }

    private function executeAndRenderReadinessAudit(
        ExternalMigrationPipelineRunner $runner,
        ExternalMigrationPluginInterface $plugin,
        MigrationRunContextDto $context,
        SymfonyStyle $io,
    ): bool {
        $report = $runner->runReadinessAudit($plugin, $context);
        $this->renderPreflightReport($report, $io, 'Migration Readiness Audit', 'Migration readiness audit');

        return $report->passed;
    }

    private function renderPreflightReport(
        MigrationPreflightReportDto $report,
        SymfonyStyle $io,
        string $title = 'External Source Preflight',
        string $summaryLabel = 'Source preflight',
    ): void {
        $io->section(sprintf('%s [%s]', $title, $report->sourceSystem));
        $rows = [];
        foreach ($report->checks as $chk) {
            $rows[] = [$chk['passed'] ? 'PASS' : 'FAIL', $chk['check'], $chk['detail']];
        }
        if ($rows !== []) {
            $io->table(['Status', 'Check', 'Detail'], $rows);
        }
        foreach ($report->warnings as $warn) {
            $io->warning($warn);
        }
        $report->passed
            ? $io->success($summaryLabel . ' passed.')
            : $io->error($summaryLabel . ' failed.');
    }

    private function executeAndRenderSteps(
        ExternalMigrationPipelineRunner $runner,
        ExternalMigrationPluginInterface $plugin,
        MigrationRunContextDto $context,
        SymfonyStyle $io,
    ): void {
        $io->section(sprintf('Executing Migration Pipeline [%s]', $plugin->getSourceSystemKey()));
        $results = $runner->runSteps(
            $plugin,
            $context,
            static function (string $label, MigrationStepResultDto $res) use ($io): void {
                $io->writeln(sprintf(
                    '  <info>[%s]</info> %s — processed: %d, created: %d, updated: %d, skipped: %d (%.2fs)',
                    $res->stepKey,
                    $label,
                    $res->processedCount,
                    $res->createdCount,
                    $res->updatedCount,
                    $res->skippedCount,
                    $res->durationSeconds
                ));
            }
        );
        $io->success(sprintf('Completed %d migration step(s).', count($results)));
    }

    private function executeAndRenderVerify(
        ExternalMigrationPipelineRunner $runner,
        ExternalMigrationPluginInterface $plugin,
        MigrationRunContextDto $context,
        SymfonyStyle $io,
    ): bool {
        $report = $runner->runVerify($plugin, $context);
        $this->renderVerifyReport($report, $io);

        return $report->passed;
    }

    private function renderVerifyReport(MigrationVerifyReportDto $report, SymfonyStyle $io): void
    {
        $io->section(sprintf('Post-Migration Reconciliation [%s]', $report->sourceSystem));
        $rows = [];
        foreach ($report->reconciliations as $rec) {
            $rows[] = [
                $rec['passed'] ? 'PASS' : 'FAIL',
                $rec['entity'],
                (string) $rec['source_count'],
                (string) $rec['target_count'],
                (string) $rec['mapped_count'],
                $rec['detail'],
            ];
        }
        if ($rows !== []) {
            $io->table(['Status', 'Entity', 'Source', 'Target', 'Mapped', 'Detail'], $rows);
        }
        foreach ($report->warnings as $warn) {
            $io->warning($warn);
        }
        $report->passed
            ? $io->success('Post-migration verification passed with 100% reconciliation.')
            : $io->error('Post-migration verification detected reconciliation mismatches.');
    }
}
