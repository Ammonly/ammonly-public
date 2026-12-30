<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Config\{ApiAuthConfigLoader, InstallerConfigLoader};
use Exception;
use PDO;
use App\Core\Installer\Dto\{TierInstallContext, TierInstallDefinition};
use App\Core\Cache\Service\RuntimeCachePurgerService;
use App\Core\Installer\Contract\ShellCommandRunnerInterface;
use App\Core\Installer\Infrastructure\NativeShellCommandRunner;
use App\Core\Installer\Orchestrator\BlueprintInstallationCoordinator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository;
use App\Core\Tier\Presentation\Cli\ClusterStatusConsoleCommand;

/** Runner orchestration service executing unattended, blueprint-driven, and interactive CLI installations. */
final class CliInstallerRunner
{
    private TierInstallCatalog $tierCatalog;
    private TierInstallationExecutorInterface $executor;
    private TierDatabasePrivilegeProvisioner $privilegeProvisioner;
    private CliOptionCredentialResolver $credentialResolver;
    private BlueprintInstallationCoordinator $blueprintCoordinator;
    private TierDatabasePurgeFinalizer $purgeFinalizer;
    private ShellCommandRunnerInterface $commandRunner;
    private bool $usesDefaultExecutor;

    public function __construct(
        private readonly string $rootDir, ?TierInstallCatalog $tierCatalog = null,
        ?TierInstallationExecutorInterface $executor = null,
        ?TierDatabasePrivilegeProvisioner $privilegeProvisioner = null,
        ?CliOptionCredentialResolver $credentialResolver = null,
        ?BlueprintInstallationCoordinator $blueprintCoordinator = null,
        ?TierDatabasePurgeFinalizer $purgeFinalizer = null,
    ) {
        $this->usesDefaultExecutor = ($executor === null);
        $this->tierCatalog = $tierCatalog ?? new TierInstallCatalog();
        $this->executor = $executor ?? new TierInstallationExecutor($this->rootDir);
        $this->privilegeProvisioner = $privilegeProvisioner ?? new TierDatabasePrivilegeProvisioner($this->rootDir);
        $this->credentialResolver = $credentialResolver ?? new CliOptionCredentialResolver();
        $this->blueprintCoordinator = $blueprintCoordinator ?? new BlueprintInstallationCoordinator($this->rootDir);
        $this->purgeFinalizer = $purgeFinalizer ?? new TierDatabasePurgeFinalizer($this->rootDir);
        $this->commandRunner = new NativeShellCommandRunner();
    }
    public function setCommandRunner(ShellCommandRunnerInterface $runner): void { $this->commandRunner = $runner; }

    /** @param array<string, mixed>|null $options */
    public function run(?array $options = null): int
    {
        TierRegistry::setRootDir($this->rootDir);
        /** @var array<string, mixed> $config */
        $config = InstallerConfigLoader::load();
        $dbConfig = (array) ($config['db'] ?? []);
        $allTierDefs = $this->tierCatalog->discover($this->rootDir);
        $availableTierNames = array_keys($allTierDefs);
        $options ??= $this->parseCliOptions($availableTierNames);
        $preExit = $this->dispatchUtilityCommand($options, $availableTierNames, $allTierDefs)
            ?? $this->checkCliSecretsAndModeExit($options, $availableTierNames);
        if ($preExit !== null) {
            return $preExit;
        }
        $cb = fn(array $o): int => $this->runDirectInstallation(
            $o, $config, $dbConfig, $allTierDefs, $availableTierNames
        );
        return (isset($options['wizard']) || isset($options['config']))
            ? $this->blueprintCoordinator->executeBlueprintFlow($options, $cb, null, $this->usesDefaultExecutor)
            : $cb($options);
    }

    /** @param array<string, mixed> $options @param list<string> $availableTierNames */
    private function checkCliSecretsAndModeExit(array $options, array $availableTierNames): ?int
    {
        $forbidden = $this->credentialResolver->findForbiddenCliSecretFlags($options, $availableTierNames);
        if ($forbidden !== []) {
            $msg = 'Error: Refusing CLI password flags (%s). Use --pass-stdin, AMMONLY_ADMIN_PASS / '
                . "AMMONLY_DB_ADMIN_PASS, or pass --insecure-cli-secrets.\n";
            fwrite(STDERR, sprintf($msg, implode(', ', $forbidden)));
            return 1;
        }
        $modeDetector = new InstallationModeDetector($this->rootDir);
        $detection = $modeDetector->detect($options);
        if ($detection['mode'] === InstallationModeDetector::MODE_FRESH_INSTALL) {
            $unpackFailed = $detection['package_path'] !== null
                && !$modeDetector->unpackFreshPackage($detection['package_path'], isset($options['allow-unsigned']));
            return $unpackFailed ? 1 : null;
        }
        return isset($options['config']) ? null : $modeDetector->handleInstalledInstanceAction($detection, $options);
    }

    /** @param array<string, mixed> $options
     *  @param list<string> $availableTierNames @param array<string, TierInstallDefinition> $allTierDefs */
    private function dispatchUtilityCommand(array $options, array $availableTierNames, array $allTierDefs): ?int
    {
        $exitCode = null;
        if (isset($options['help'])) {
            echo $this->tierCatalog->formatHelpBanner($availableTierNames, $allTierDefs);
            $exitCode = 0;
        } elseif (isset($options['status'])) {
            $status = (new ClusterStatusConsoleCommand($this->rootDir))->renderStatusReport(isset($options['json']));
            echo $status['output'];
            $exitCode = $status['exitCode'];
        } elseif ((isset($options['check']) || isset($options['dry-run'])) && !isset($options['config'])) {
            $report = (new SystemRequirementsChecker($this->rootDir))->check();
            echo (new PreflightReportFormatter())->format($report);
            $exitCode = $report['passed'] ? 0 : 1;
        } elseif (isset($options['join-token'])) {
            $exitCode = $this->blueprintCoordinator->emitJoinToken($options);
        }
        return $exitCode;
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $config @param array<string, mixed> $dbConfig
     *  @param array<string, TierInstallDefinition> $allTierDefs @param list<string> $availableTierNames */
    private function runDirectInstallation(
        array $options, array $config, array $dbConfig, array $allTierDefs, array $availableTierNames,
    ): int {
        $isAgent = isset($options['agent']) || isset($options['agent_mode']);
        $detector = new InstallationModeDetector($this->rootDir);
        $detection = $detector->detect($options);
        if ($detection['mode'] !== InstallationModeDetector::MODE_FRESH_INSTALL) {
            return $detector->handleInstalledInstanceAction($detection, $options);
        }
        $tiersToRun = $this->resolveTiersToRun($options, $allTierDefs, $availableTierNames);
        $normalized = $tiersToRun !== null
            ? $this->credentialResolver->normalizeAndValidateCredentials(
                $options, $availableTierNames, $isAgent, $this->rootDir
            )
            : null;
        if ($tiersToRun === null || $normalized === null) {
            return 1;
        }
        $resolvedDb = $this->credentialResolver->resolveDatabaseConfig($dbConfig, $normalized);
        return $this->executeInstallation($normalized, $config, $resolvedDb, $allTierDefs, $tiersToRun);
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $config @param array<string, mixed> $dbConfig
     *  @param array<string, TierInstallDefinition> $allTierDefs @param list<TierInstallDefinition> $tiersToRun */
    private function executeInstallation(
        array $options, array $config, array $dbConfig, array $allTierDefs, array $tiersToRun,
    ): int {
        $logger = $this->prepareInstallLogger($options);
        $totalTimerStart = microtime(true);
        $sharedApiToken = ApiAuthConfigLoader::getSystemApiToken() ?: bin2hex(random_bytes(32));
        $isMultiDefault = $this->usesDefaultExecutor && count($tiersToRun) > 1;
        $withTest = (isset($options['with-test']) || isset($options['with-demo']))
            && !isset($options['without-test']) && !isset($options['without-demo']);
        $stageOpts = $isMultiDefault
            ? [...$options, '_defer_physical_sync' => true, '_defer_off_post_install' => $withTest]
            : $options;
        $context = new TierInstallContext(
            $stageOpts, $config, $dbConfig, $allTierDefs,
            new SqlDatasetImporter(null, $logger), $logger, $sharedApiToken
        );
        $tierResult = $this->installTiersSequentially($tiersToRun, $context, $logger);
        $lastPdo = $tierResult['pdo'];
        $lastDbName = $tierResult['installed'] ? (string) ($dbConfig['dbname'] ?? 'ammonly_dev') : null;
        $syncOk = $tierResult['ok']
            && $this->finalizeDeferredSyncAndPurge($isMultiDefault, $lastPdo, $tiersToRun, $options, $logger);
        $selectiveNames = $this->extractSelectiveTierScope($options, $tiersToRun);
        $privOk = $syncOk
            && $this->applyPostInstallDatabasePrivileges($lastPdo, $lastDbName, $dbConfig, $config, $selectiveNames);
        $offOk = !($isMultiDefault && $withTest) || $this->runIsolatedOffRepoPerTier($tiersToRun, $options, $lastPdo);
        if (!$privOk || !$offOk) {
            return 1;
        }
        RuntimeCachePurgerService::touchOpcacheResetFlag($this->rootDir);
        if (count($tiersToRun) > 1) {
            echo $this->tierCatalog->formatSummaryBanner($tiersToRun, microtime(true) - $totalTimerStart);
        }
        $this->runCleanupIfRequested($options);
        return 0;
    }

    /** @param array<string, mixed> $options */
    private function prepareInstallLogger(array $options): InstallerLogger
    {
        $logger = new InstallerLogger($this->rootDir, isset($options['verbose']) || isset($options['v']));
        $forceTruncate = isset($options['force']) || isset($options['f']);
        if ($forceTruncate || InstallerFileSystemHelper::safeFileSize($logger->getLogFilePath()) > 2_097_152) {
            $logger->truncate();
        }
        return $logger;
    }

    /** @param array<string, mixed> $options */
    private function runCleanupIfRequested(array $options): void
    {
        $cleanupScript = $this->rootDir . '/bin/post-install-cleanup.php';
        if (!empty($options['cleanup-installer']) && empty($options['no-cleanup']) && is_file($cleanupScript)) {
            $_SERVER['AMMONLY_CLEANUP_TARGET_DIR'] = $this->rootDir;
            try {
                require $cleanupScript;
            } finally {
                unset($_SERVER['AMMONLY_CLEANUP_TARGET_DIR']);
            }
        }
    }

    /** @param list<TierInstallDefinition> $tiersToRun @return array{ok: bool, installed: bool, pdo: ?PDO} */
    private function installTiersSequentially(
        array $tiersToRun, TierInstallContext $context, InstallerLogger $logger,
    ): array {
        $lastPdo = null;
        $installed = false;
        foreach ($tiersToRun as $tierIndex => $tierDef) {
            try {
                $lastPdo = $this->executor->installTier($tierIndex, $tierDef, $context);
                $installed = true;
                if ($tierDef->id === 1 && count($tiersToRun) > 1) {
                    $this->seedInstalledTiersInPanelCatalog($lastPdo, $tiersToRun, $logger);
                }
            } catch (Exception $e) {
                $logger->error('Installation failure: ' . $e->getMessage(), ['tier' => $tierDef->name]);
                fwrite(STDERR, "\n INSTALLATION ERROR: " . $e->getMessage() . "\n"
                    . ' Check installer log for details: ' . $logger->getLogFilePath() . "\n\n");
                return ['ok' => false, 'installed' => $installed, 'pdo' => $lastPdo];
            }
        }
        return ['ok' => true, 'installed' => $installed, 'pdo' => $lastPdo];
    }

    /** @param list<TierInstallDefinition> $tiersToRun */
    private function seedInstalledTiersInPanelCatalog(PDO $pdo, array $tiersToRun, InstallerLogger $logger): void
    {
        try {
            $fn = static fn(TierInstallDefinition $d): ?AppTier => AppTier::tryFromProfile($d->name);
            $appTiers = array_values(array_filter(array_map($fn, $tiersToRun)));
            (new SqlClusterTierRegistryRepository($pdo, $this->rootDir))->syncInstalledTiersTopology($appTiers);
        } catch (Exception $e) {
            $logger->info('Deferred topology seed notice: ' . $e->getMessage());
        }
    }

    /** @param list<TierInstallDefinition> $tiersToRun @param array<string, mixed> $options */
    private function finalizeDeferredSyncAndPurge(
        bool $isMultiDefault, ?PDO $lastPdo, array $tiersToRun, array $options, InstallerLogger $logger,
    ): bool {
        if ($lastPdo === null) {
            return true;
        }
        try {
            if ($isMultiDefault) {
                $this->runDeferredPhysicalSyncAndCron($lastPdo, $tiersToRun, $options, $logger);
            }
            if ($this->usesDefaultExecutor) {
                (new ExtensionOverlayProvisioner($this->rootDir))->provisionIfEnabled($lastPdo, $tiersToRun, $options);
            }
            $selectiveNames = $this->extractSelectiveTierScope($options, $tiersToRun);
            $shouldPurge = isset($options['tiers']) || isset($options['topology'])
                || (!isset($options['no-drop']) && !isset($options['keep-db']));
            if ($selectiveNames !== null && $shouldPurge) {
                $manifest = TopologyManifestWriter::load($this->rootDir) ?? [];
                /** @var array<string, array<string, string>> $tierUrls */
                $tierUrls = is_array($options['_tier_urls'] ?? null) && $options['_tier_urls'] !== []
                    ? $options['_tier_urls']
                    : TopologyManifestWriter::buildTierUrlsFromManifest($manifest);
                $this->purgeFinalizer->finalize($lastPdo, $selectiveNames, $tierUrls);
            }
            return true;
        } catch (Exception $e) {
            $logger->error('Post-install sync/purge failure: ' . $e->getMessage());
            fwrite(STDERR, "\n POST-INSTALL SYNC/PURGE ERROR: " . $e->getMessage() . "\n");
            return false;
        }
    }

    /** @param list<TierInstallDefinition> $tiersToRun @param array<string, mixed> $options */
    private function runDeferredPhysicalSyncAndCron(
        PDO $lastPdo, array $tiersToRun, array $options, InstallerLogger $logger,
    ): void {
        TierPhysicalTableSynchronizer::synchronize($lastPdo);
        if ($this->executor instanceof TierInstallationExecutor) {
            foreach ($tiersToRun as $tierDef) {
                $this->executor->recompileDeferredTierApi($lastPdo, $tierDef->name);
            }
        }
        $skipInitialCron = isset($options['skip-initial-cron']) && $options['skip-initial-cron'] !== '0';
        if ($skipInitialCron || !$this->executor instanceof TierInstallationExecutor) {
            return;
        }
        foreach ($tiersToRun as $tierDef) {
            $this->executor->runDeferredCron($lastPdo, $tierDef->prefix, $logger);
        }
    }

    /** @param array<string, mixed> $options @param list<TierInstallDefinition> $tiersToRun @return list<string>|null */
    private function extractSelectiveTierScope(array $options, array $tiersToRun): ?array
    {
        if (isset($options['tiers']) || isset($options['topology'])) {
            return array_values(array_map(static fn(TierInstallDefinition $d): string => $d->name, $tiersToRun));
        }
        $isFullMode = isset($options['default']) || isset($options['agent']) || isset($options['agent_mode']);
        $rawSingle = strtolower(trim((string) ($options['tier'] ?? $options['profile'] ?? $options['p'] ?? '')));
        if (!$isFullMode && $rawSingle !== '' && !in_array($rawSingle, ['default', 'agent'], true)) {
            return array_values(array_map(static fn(TierInstallDefinition $d): string => $d->name, $tiersToRun));
        }
        return null;
    }

    /** @param list<TierInstallDefinition> $tiersToRun @param array<string, mixed> $options */
    private function runIsolatedOffRepoPerTier(array $tiersToRun, array $options, ?PDO $fallbackPdo): bool
    {
        if (!WorkspaceExtensionBridge::ensureAutoloaded($this->rootDir)) {
            return true;
        }
        $cliProvisioner = WorkspaceExtensionBridge::resolveCliProvisionerScript($this->rootDir);
        $syncCrossTier = isset($options['sync-cross-tier']);
        foreach ($tiersToRun as $tierDef) {
            $tierName = $tierDef->name;
            echo "\n[DEMO ISOLATION] Seeding tier '{$tierName}' ({$tierDef->prefix}) in isolated process...\n";
            if ($cliProvisioner !== null) {
                $cmd = [PHP_BINARY, $cliProvisioner, '--tier=' . $tierName];
                if ($syncCrossTier) {
                    $cmd[] = '--sync-cross-tier';
                }
                $res = $this->commandRunner->run($cmd, [], $this->rootDir);
                echo $res['stdout'];
                if ($res['exitCode'] !== 0) {
                    fwrite(STDERR, $res['stderr'] . "\n DEMO SEEDING ERROR on tier '{$tierName}'"
                        . " (exit code {$res['exitCode']}).\n");
                    return false;
                }
            } elseif ($fallbackPdo !== null) {
                WorkspaceExtensionBridge::runPostInstall($fallbackPdo, $this->rootDir, $tierName, $tierDef->prefix, [
                    'with_test' => true, 'sync_cross_tier' => $syncCrossTier,
                ]);
                RuntimeCachePurgerService::purgeTier($this->rootDir, AppTier::fromProfile($tierName), true, false);
            }
        }
        return true;
    }

    /** @param array<string, mixed> $dbConfig @param array<string, mixed> $config
     *  @param list<string>|null $selectiveTiers */
    private function applyPostInstallDatabasePrivileges(
        ?PDO $pdo, ?string $dbname, array $dbConfig, array $config, ?array $selectiveTiers = null,
    ): bool {
        if ($pdo === null || $dbname === null) {
            return true;
        }
        try {
            $privSummary = $this->privilegeProvisioner->provision($pdo, $dbname, [], $selectiveTiers);
            if ($privSummary !== []) {
                echo "\nDatabase Least-Privilege Table Access Enforcement:\n";
                foreach ($privSummary as $tKey => $pInfo) {
                    printf("  - [%s] User '%s': %s\n", strtoupper($tKey), $pInfo['user'], $pInfo['status']);
                }
                $defaultMailPass = (string) (($config['mail'] ?? [])['default_password'] ?? '');
                $explicitHost = ($selectiveTiers !== null && count($selectiveTiers) === 1) ? $selectiveTiers[0] : null;
                $this->credentialResolver->persistTierRuntimeCredentials(
                    $this->rootDir, [...$dbConfig, 'dbname' => $dbname], $privSummary,
                    $defaultMailPass, new InstallerConfigFileGenerator(), $explicitHost
                );
            }
            return true;
        } catch (Exception $e) {
            fwrite(STDERR, "\n PRIVILEGE ENFORCEMENT ERROR: " . $e->getMessage() . "\n");
            return false;
        }
    }
    /** @param list<string> $names @return array<string, mixed> */
    private function parseCliOptions(array $names): array { return $this->credentialResolver->parseCliOptions($names); }
    /** @param array<string, mixed> $options @param array<string, TierInstallDefinition> $allTierDefs
     *  @param list<string> $availableTierNames @return list<TierInstallDefinition>|null */
    private function resolveTiersToRun(array $options, array $allTierDefs, array $availableTierNames): ?array
    {
        if (array_intersect_key($options, ['all' => 1, 'both' => 1, 'a' => 1, 'b' => 1]) !== []) {
            fwrite(STDERR, "Error: Flag --all is removed. Use --default, --tiers=..., or --agent.\n");
            return null;
        }
        $rawOpt = strtolower(trim((string) ($options['tier'] ?? $options['profile'] ?? $options['p'] ?? '')));
        if (is_string($options['tiers'] ?? null) && trim($options['tiers']) !== '') {
            return $this->tierCatalog->resolveSubset($options['tiers'], $allTierDefs, $availableTierNames);
        }
        if (isset($options['default']) || isset($options['agent']) || in_array($rawOpt, ['default', 'agent'], true)) {
            $result = array_values($allTierDefs);
        } else {
            $rawTier = $rawOpt !== '' ? $rawOpt : strtolower((string) ($availableTierNames[0] ?? 'panel'));
            $matched = $this->tierCatalog->get($this->rootDir, $rawTier);
            if ($matched === null) {
                $avail = implode(', ', $availableTierNames);
                fwrite(STDERR, sprintf("Error: Unknown tier '%s'. Available: %s\n", $rawTier, $avail));
            }
            $result = $matched !== null ? [$matched] : null;
        }
        return $result;
    }
}
