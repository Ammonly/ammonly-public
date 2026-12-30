<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use Symfony\Component\Console\{
    Command\Command, Input\InputArgument, Input\InputInterface, Input\InputOption, Output\OutputInterface,
    Style\SymfonyStyle,
};
use App\Core\Database\FallbackPdoResolver;
use App\Core\Installer\Service\{MetadataCatalogSyncService, TierPhysicalTableSynchronizer};
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\KeyRing\JsonFileKeyRing;
use App\Core\Updater\Service\{
    DeclarativeSchemaSynchronizer, ManifestMinUpgradeFloorGuard, PostUpdateFinalizerService, PreUpdateCheckService,
    UpdateManagerService, UpdateStatePersistenceService
};

/** Console command for applying platform updates and auditing/healing database schema drift. */
final class SystemUpdateConsoleCommand extends Command
{
    public function __construct(
        private readonly string $projectRoot, private readonly ?UpdateManagerService $updateManager = null,
        private readonly ?DeclarativeSchemaSynchronizer $schemaSynchronizer = null,
        private readonly ?PreUpdateCheckService $preUpdateCheck = null, private readonly ?PDO $pdo = null,
    ) {
        parent::__construct('system:update');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Applies platform updates and audits/heals declarative database schema drift.')
            ->addArgument('package', InputArgument::OPTIONAL, 'Path to the update ZIP package', '')
            ->addOption('profile', 'p', InputOption::VALUE_REQUIRED, 'Target profile (panel, workspace, cms)', 'panel')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Execute update without interactive confirmation')
            ->addOption('check-schema', null, InputOption::VALUE_NONE, 'Audit live DB schema against base SQL files')
            ->addOption('fix-schema', null, InputOption::VALUE_NONE, 'Apply missing DDL from base SQL files to DB')
            ->addOption('sync-metadata', null, InputOption::VALUE_NONE, 'Sync metadata and repair system fields')
            ->addOption('precheck', null, InputOption::VALUE_NONE, 'Run pre-update environment readiness check')
            ->addOption('db-admin-user', null, InputOption::VALUE_REQUIRED, 'Optional privileged DB username', '')
            ->addOption(
                'db-admin-pass', null, InputOption::VALUE_REQUIRED,
                'Refused unless --insecure-cli-secrets is set (use AMMONLY_DB_ADMIN_PASS env var)', ''
            )
            ->addOption(
                'insecure-cli-secrets', null, InputOption::VALUE_NONE,
                'Allow deprecated --db-admin-pass CLI flag at operator risk'
            )
            ->addOption(
                'allow-unsupported-jump', null, InputOption::VALUE_NONE,
                'Bypass from_version baseline check for multi-version jumps at operator risk'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $hasCliPass = trim((string) $input->getOption('db-admin-pass')) !== '';
        if ($hasCliPass && !(bool) $input->getOption('insecure-cli-secrets')) {
            $io->error(
                'Passing --db-admin-pass on the command line is refused because CLI arguments are visible in '
                . 'process lists. Set AMMONLY_DB_ADMIN_PASS, use the interactive hidden prompt, or pass '
                . '--insecure-cli-secrets.'
            );
            return Command::FAILURE;
        }
        $specialActionResult = $this->handleDiagnosticOptions($input, $io);
        if ($specialActionResult !== null) {
            return $specialActionResult;
        }

        return $this->runPackageUpdate($input, $io);
    }

    private function runPackageUpdate(InputInterface $input, SymfonyStyle $io): int
    {
        $packageArg = trim((string) $input->getArgument('package'));
        if ($packageArg === '') {
            $io->error('Update package path argument is required.');
            return Command::FAILURE;
        }

        $profile = (string) $input->getOption('profile');
        $force = (bool) $input->getOption('force');
        $allowJump = (bool) $input->getOption('allow-unsupported-jump');
        $adminUser = trim((string) $input->getOption('db-admin-user'));
        $adminPass = $this->resolveDbAdminPassword($input, $io, $adminUser, $force);
        $packagePath = $this->resolvePackagePath($packageArg);
        if ($allowJump) {
            $io->warning(
                'Multi-version jump override (--allow-unsupported-jump) enabled: bypassing sequential from_version '
                . 'baseline guard without upstream compatibility guarantee.'
            );
        }
        $checkResult = $this->validateAndConfirm($io, $packagePath, $profile, $force);
        if ($checkResult !== null) {
            return $checkResult;
        }

        return $this->performUpdate(
            $packagePath, $profile, $io, $adminUser !== '' ? $adminUser : null, $adminPass, $allowJump
        );
    }

    private function handleDiagnosticOptions(InputInterface $input, SymfonyStyle $io): ?int
    {
        return match (true) {
            (bool) $input->getOption('precheck')      => $this->runPrecheck($io),
            (bool) $input->getOption('check-schema')  => $this->runSchemaCheck($input, $io),
            (bool) $input->getOption('fix-schema')    => $this->runSchemaFix($input, $io),
            (bool) $input->getOption('sync-metadata') => $this->runMetadataSync($input, $io),
            default                                   => null,
        };
    }

    private function runPrecheck(SymfonyStyle $io): int
    {
        $report = ($this->preUpdateCheck ?? new PreUpdateCheckService($this->projectRoot))->checkEnvironment();
        $rows = array_map(
            static fn(array $c): array => [$c['name'], $c['passed'] ? 'PASS' : 'FAIL', $c['current'], $c['required']],
            $report['checks']
        );
        $io->table(['Check', 'Status', 'Current', 'Required'], $rows);
        if ($report['passed']) {
            $io->success('Environment passed all pre-update readiness checks.');
            return Command::SUCCESS;
        }
        $io->error('Environment failed one or more pre-update readiness checks.');

        return Command::FAILURE;
    }

    private function resolveSchemaSynchronizer(InputInterface $input): ?DeclarativeSchemaSynchronizer
    {
        if ($this->schemaSynchronizer !== null) {
            return $this->schemaSynchronizer;
        }

        $adminUser = trim((string) $input->getOption('db-admin-user'));
        $adminPass = (string) $input->getOption('db-admin-pass');
        $pdo = FallbackPdoResolver::resolveSchemaAdminConnection(
            $this->pdo, $adminUser !== '' ? $adminUser : null, $adminPass !== '' ? $adminPass : null
        ) ?? FallbackPdoResolver::resolveDefaultConnection();

        return $pdo !== null ? new DeclarativeSchemaSynchronizer($pdo, $this->projectRoot) : null;
    }

    private function runSchemaCheck(InputInterface $input, SymfonyStyle $io): int
    {
        if (($synchronizer = $this->resolveSchemaSynchronizer($input)) === null) {
            $io->error('DeclarativeSchemaSynchronizer is not configured with a database connection.');
            return Command::FAILURE;
        }
        if (($driftItems = $synchronizer->check()) === []) {
            $io->success('Database schema is 100% in sync with canonical base SQL files.');
            return Command::SUCCESS;
        }
        $rows = array_map(
            static fn($i): array => [$i->operation, $i->tableName, $i->targetName, $i->fixSql], $driftItems
        );
        $io->table(['Operation', 'Table', 'Target', 'Fix SQL'], $rows);
        $io->warning(sprintf('Detected %d schema drift item(s). Run with --fix-schema to heal.', count($driftItems)));
        return Command::FAILURE;
    }

    private function runSchemaFix(InputInterface $input, SymfonyStyle $io): int
    {
        $synchronizer = $this->resolveSchemaSynchronizer($input);
        if ($synchronizer === null) {
            $io->error('DeclarativeSchemaSynchronizer is not configured with a database connection.');
            return Command::FAILURE;
        }
        $profile = trim((string) $input->getOption('profile'));
        if (!$this->assertDatabaseMeetsManifestFloor($synchronizer->getPdo(), $profile, $io)) {
            return Command::FAILURE;
        }
        $result = $synchronizer->fix();
        $failed = $result['failed'] > 0;
        if ($failed) {
            $io->error(sprintf(
                'Schema self-healing finished with %d applied and %d failed statement(s).',
                $result['applied'], $result['failed']
            ));
        } else {
            $io->success(sprintf('Successfully applied %d schema self-healing statement(s).', $result['applied']));
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    private function runMetadataSync(InputInterface $input, SymfonyStyle $io): int
    {
        $adminUser = trim((string) $input->getOption('db-admin-user'));
        $adminPass = $this->resolveDbAdminPassword($input, $io, $adminUser, (bool) $input->getOption('force'));
        $pdo = FallbackPdoResolver::resolveSchemaAdminConnection(
            $this->pdo, $adminUser !== '' ? $adminUser : null, $adminPass
        ) ?? FallbackPdoResolver::resolveDefaultConnection();
        if ($pdo === null) {
            $io->error('MetadataCatalogSyncService requires an active database connection.');
            return Command::FAILURE;
        }
        $profile = trim((string) $input->getOption('profile'));
        if (!$this->assertDatabaseMeetsManifestFloor($pdo, $profile, $io)) {
            return Command::FAILURE;
        }
        $report = (new MetadataCatalogSyncService($pdo, $this->projectRoot))
            ->sync($profile !== '' ? $profile : null, purgeCache: true);
        $io->success(sprintf(
            'Metadata sync completed: %d tier(s), %d insert(s), %d repair(s), %d cache file(s) cleared.',
            $report['tiers_synced'], $report['statements_applied'], $report['repairs_applied'], $report['cache_cleared']
        ));

        return Command::SUCCESS;
    }

    private function assertDatabaseMeetsManifestFloor(PDO $pdo, string $profile, SymfonyStyle $io): bool
    {
        try {
            (new ManifestMinUpgradeFloorGuard($pdo, $this->projectRoot, $profile !== '' ? $profile : 'panel'))
                ->assertSatisfied();
            return true;
        } catch (UpdaterException $e) {
            $io->error($e->getMessage());
            return false;
        }
    }

    private function resolveDbAdminPassword(
        InputInterface $input, SymfonyStyle $io, string $adminUser, bool $force,
    ): ?string {
        $cliPass = (string) $input->getOption('db-admin-pass');
        if ($cliPass !== '') {
            $io->warning(
                'Passing --db-admin-pass via CLI flag is deprecated and exposes credentials in process lists. '
                . 'Prefer the AMMONLY_DB_ADMIN_PASS environment variable or interactive hidden prompt.'
            );
        }
        $envPass = $this->readEnvString('AMMONLY_DB_ADMIN_PASS');
        $fallbackPass = $cliPass !== '' ? $cliPass : null;
        $resolved = $envPass !== '' ? $envPass : $fallbackPass;
        if ($resolved === null && $adminUser !== '' && $input->isInteractive() && !$force) {
            $prompted = $io->askHidden(
                sprintf('Enter password for privileged DB user "%s" (leave empty to skip)', $adminUser)
            );
            $resolved = (is_string($prompted) && $prompted !== '') ? $prompted : null;
        }
        return $resolved;
    }

    private function readEnvString(string $key): string
    {
        foreach ([$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key) ?: null] as $candidate) {
            if (is_string($candidate) && $candidate !== '') { return $candidate; }
        }
        return '';
    }

    private function resolvePackagePath(string $packageArg): string
    {
        return (str_starts_with($packageArg, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $packageArg))
            ? $packageArg : $this->projectRoot . '/' . ltrim($packageArg, '/\\');
    }

    private function validateAndConfirm(SymfonyStyle $io, string $packagePath, string $profile, bool $force): ?int
    {
        if (!is_file($packagePath)) {
            $io->error(sprintf('Update package file not found: %s', $packagePath));
            return Command::FAILURE;
        }
        $io->title('Ammonly Platform Updater');
        $io->text(sprintf('Package: <info>%s</info>', $packagePath));
        $io->text(sprintf('Profile: <comment>%s</comment>', $profile));
        if (!$force && !$io->confirm('Are you sure you want to apply this platform update?', true)) {
            $io->warning('Update cancelled by user.');
            return Command::SUCCESS;
        }
        return null;
    }

    private function performUpdate(
        string $packagePath, string $profile, SymfonyStyle $io,
        ?string $adminUser = null, ?string $adminPass = null, bool $allowUnsupportedJump = false,
    ): int {
        try {
            $manager = $this->updateManager ?? $this->createDefaultUpdateManager($profile, $adminUser, $adminPass);
            $auditCtx = $allowUnsupportedJump ? ['allow_unsupported_jump' => true] : [];
            $progress = static fn(string $s, string $m) => $io->writeln(
                sprintf('  <comment>[%s]</comment> %s', $s, $m)
            );
            $result = $manager->update($packagePath, $progress, null, $auditCtx);
            $io->newLine();
            $summary = [
                sprintf('Update to version %s completed successfully!', $result['to_version']),
                sprintf('Files updated: %d | Files deleted: %d', $result['files_updated'], $result['files_deleted']),
                sprintf('Safety backup archived at: %s', $result['backup_path']),
            ];
            $preserved = $result['preserved_modified_files'] ?? [];
            if ($preserved !== []) {
                $summary[] = sprintf('Preserved %d locally modified core file(s) untouched.', count($preserved));
            }
            $retired = $result['preserved_retired_tables'] ?? [];
            if ($retired !== []) {
                $summary[] = sprintf(
                    'Preserved %d non-empty retired table(s) for manual review: %s.',
                    count($retired),
                    implode(', ', $retired)
                );
            }
            $relCleaned = (int) ($result['release_overlay_cleaned'] ?? 0);
            if ($relCleaned > 0) {
                $summary[] = sprintf('Cleaned %d temporary file(s) from extensions/release/.', $relCleaned);
            }
            if (!empty($result['gateway_config_updated'])) {
                $summary[] = 'Docker Nginx config updated: run "docker restart ammonly_ingress" to apply new rules.';
            }
            $io->success($summary);

            return Command::SUCCESS;
        } catch (Exception $e) {
            $io->newLine();
            $errorLines = ['Update process failed!', $e->getMessage()];
            if (!str_contains($e->getMessage(), 'rollback failed')) {
                $errorLines[] = 'Any partial changes have been rolled back to safety backup.';
            }
            $io->error($errorLines);

            return Command::FAILURE;
        }
    }

    /** Creates default UpdateManagerService wired with database backup and post-update schema sync when available. */
    private function createDefaultUpdateManager(
        string $profile = 'panel',
        ?string $adminUser = null,
        ?string $adminPass = null
    ): UpdateManagerService {
        $keyRingPath = $this->projectRoot . '/config/updater/keyring.json';
        if (!is_file($keyRingPath) || !is_readable($keyRingPath)) {
            throw new UpdaterException(sprintf('Updater keyring file not found or unreadable: %s', $keyRingPath));
        }
        $keyRingData = json_decode((string) file_get_contents($keyRingPath), true);
        if (!is_array($keyRingData)) {
            throw new UpdaterException(sprintf('Invalid JSON in updater keyring file: %s', $keyRingPath));
        }
        $keyRing = JsonFileKeyRing::fromArray($keyRingData);
        if ($keyRing->getAllKeys() === []) {
            throw new UpdaterException('Updater keyring contains no trusted cryptographic keys.');
        }

        $pdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo, $adminUser, $adminPass)
            ?? FallbackPdoResolver::resolveDefaultConnection();
        $resolvedProfile = $profile !== '' ? $profile : 'panel';
        $targetTier = AppTier::tryFromProfile($resolvedProfile) ?? AppTier::from('panel');
        $baselineVersion = (new UpdateStatePersistenceService($this->projectRoot, $pdo, null, $targetTier))
            ->resolveCurrentVersion();
        if ($baselineVersion === null || trim($baselineVersion) === '') {
            throw new UpdaterException(
                'Cannot execute platform update: currently installed system version is unreadable from database '
                . 'and baseline manifest (anti-downgrade fail-close guard).'
            );
        }
        $tierSync = $pdo !== null ? new TierPhysicalTableSynchronizer() : null;
        $finalizer = ($pdo !== null || $this->schemaSynchronizer !== null)
            ? new PostUpdateFinalizerService(
                $this->projectRoot, $pdo, $this->schemaSynchronizer, $tierSync, true, $resolvedProfile
            )
            : null;
        if ($finalizer !== null && $this->pdo === null) {
            $finalizer = $finalizer->withSubprocessIsolation($adminUser, $adminPass);
        }

        return new UpdateManagerService(
            projectRoot: $this->projectRoot, keyRing: $keyRing, pdo: $pdo,
            postUpdateFinalizer: $finalizer, requireDetachedEnvelope: false, targetTier: $targetTier
        );
    }
}
