<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\MetadataCompilerService;
use App\Core\Installer\Service\{
    ExtensionOverlayProvisioner, MetadataCatalogSyncService, ModuleAssetPublisher, TierPhysicalTableSynchronizer
};
use App\Core\Tier\{Application\Service\TierStoragePathResolver, Domain\Model\AppTier, Domain\Service\TierRegistry};
use App\Core\Updater\{
    Dto\SchemaDriftItemDto, Dto\UpdateManifestDto, Exception\UpdaterException,
    Infrastructure\Repository\SqlSystemPatchRepository, Infrastructure\Repository\SqlSystemVersionRepository
};
use Exception;
use PDO;
use RuntimeException;

/**
 * Orchestrates post-update database schema self-healing, declarative metadata catalog repair,
 * multi-tier physical table synchronization, and module frontend asset publishing/pruning.
 */
final class PostUpdateFinalizerService
{
    private bool $isolateSubprocess = false;
    private ?string $dbAdminUser = null;
    private ?string $dbAdminPass = null;
    /** @var list<string> */
    private array $preservedRetiredTables = [];

    public function __construct(
        private readonly string $projectRoot,
        private readonly ?PDO $pdo = null,
        private readonly ?DeclarativeSchemaSynchronizer $schemaSynchronizer = null,
        private readonly ?TierPhysicalTableSynchronizer $tierSynchronizer = null,
        private readonly bool $publishModuleAssets = false,
        private readonly string $profile = 'panel',
        private readonly ?MetadataCatalogSyncService $metadataSyncService = null,
    ) {
    }

    public function withSubprocessIsolation(?string $dbAdminUser = null, ?string $dbAdminPass = null): self
    {
        class_exists(SubprocessFinalizerBridge::class);
        $clone = clone $this;
        $clone->isolateSubprocess = true;
        $clone->dbAdminUser = $dbAdminUser;
        $clone->dbAdminPass = $dbAdminPass;

        return $clone;
    }

    public function getSchemaSynchronizer(): ?DeclarativeSchemaSynchronizer
    {
        return $this->schemaSynchronizer
            ?? ($this->pdo !== null ? new DeclarativeSchemaSynchronizer($this->pdo, $this->projectRoot) : null);
    }

    /** @return array{0: ?DatabaseBackupService, 1: ?string} */
    public static function createFullTierBackup(
        ?PDO $pdo, ?DatabaseBackupService $explicitService, string $version, string $backupDir, callable $report,
    ): array {
        $pref = DatabaseBackupService::PREFIX_PRE_UPDATE;
        if ($explicitService !== null) {
            $report('db_backup', 'Creating pre-update database SQL snapshot...');
            return [$explicitService, $explicitService->createBackup($version, $pref)];
        }
        if ($pdo === null) { return [null, null]; }
        $report('db_backup', 'Creating full all-tier pre-update database SQL snapshot...');
        $dbBackup = new DatabaseBackupService($pdo, $backupDir);
        return [$dbBackup, $dbBackup->createBackup($version, $pref)];
    }

    /** @return array{0: ?DatabaseBackupService, 1: ?string} */
    public static function createSelectiveTierBackup(
        ?PDO $pdo, ?self $finalizer, ?DatabaseBackupService $explicitService,
        AppTier $tier, string $version, string $backupDir, callable $report,
    ): array {
        if ($explicitService !== null || $pdo === null) {
            return self::createFullTierBackup($pdo, $explicitService, $version, $backupDir, $report);
        }
        $tierTables = self::discoverAffectedTierTables($pdo, $finalizer, $tier);
        if ($tierTables === []) {
            if ($finalizer?->getSchemaSynchronizer() !== null) {
                $report('db_backup', 'Skipping SQL snapshot: 0 declarative DDL changes detected for active tier.');
            }
            return [null, null];
        }
        $report('db_backup', 'Creating selective tier SQL snapshot of affected tables...');
        $dbBackup = new DatabaseBackupService($pdo, $backupDir);
        $path = $dbBackup->createSelectiveBackup($tierTables, $version, DatabaseBackupService::PREFIX_PRE_UPDATE);
        return [$dbBackup, $path];
    }

    /** @return list<string> */
    private static function discoverAffectedTierTables(?PDO $pdo, ?self $finalizer, AppTier $tier): array
    {
        $sync = ($pdo !== null && $finalizer !== null) ? $finalizer->getSchemaSynchronizer() : null;
        if ($sync === null) {
            return [];
        }
        $tables = [];
        foreach ($sync->check() as $item) {
            if (str_starts_with($item->tableName, $tier->prefix())) {
                $tables[] = $item->tableName;
            }
        }

        return $tables;
    }

    public static function supersedeCoveredHotfixes(?PDO $pdo, UpdateManifestDto $manifest, AppTier $tier): void
    {
        if ($pdo === null) { return; }
        $paths = array_map(static fn(array $f): string => $f['target_path'], $manifest->filesAddOrUpdate);
        (new SqlSystemPatchRepository($pdo, $tier->prefix()))
            ->markSupersededByRelease($manifest->version, [...$paths, ...$manifest->filesDelete]);
    }

    public static function verifyArchivePackageBindings(UpdateManifestDto $manifest, string $immutableZip): void
    {
        if ($manifest->packageSha256 !== null) {
            $expectedSha = strtolower(trim($manifest->packageSha256));
            $actualSha = hash_file('sha256', $immutableZip);
            $validSha = preg_match('/^[a-f\d]{64}$/', $expectedSha) === 1
                && $actualSha !== false
                && hash_equals($expectedSha, strtolower($actualSha));
            if (!$validSha) {
                throw new UpdaterException('Manifest package_sha256 does not match the update archive digest.');
            }
        }
        if ($manifest->packageSize !== null) {
            $actualSize = filesize($immutableZip);
            if ($manifest->packageSize < 0 || $actualSize === false || $actualSize !== $manifest->packageSize) {
                throw new UpdaterException('Manifest package_size does not match the update archive size.');
            }
        }
    }

    /**
     * @return array{schema_applied: int, schema_failed: int, metadata_synced: bool, tiers_synced: bool,
     *     assets_published: int, gateway_config_updated: bool, compose_stack_updated?: bool,
     *     preserved_retired_tables?: list<string>}
     * @throws UpdaterException
     */
    public function finalize(): array
    {
        if ($this->shouldRunInIsolatedSubprocess()) {
            return $this->runIsolatedSubprocessFinalizer();
        }
        $this->assertManifestMinUpgradeFloor();
        $this->preservedRetiredTables = [];
        [$schemaApplied, $schemaFailed] = $this->runSchemaSynchronization();
        \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::resetCache();
        $metadataSynced = $this->runMetadataSynchronization();
        $tiersSynced = $this->runTierSynchronization($metadataSynced);
        $this->synchronizeRecordScopeIndexes();
        $this->synchronizeSearchIndexes();
        $this->runExtensionOverlayProvisioning();
        $this->recompileMetadataCaches();
        $assetsPublished = $this->publishModuleAssets
            ? ModuleAssetPublisher::publishAll($this->projectRoot, $this->profile)
            : 0;
        $gatewayUpdated = DockerGatewayConfigReconciler::reconcile($this->projectRoot);
        $composeUpdated = DockerComposeStackReconciler::reconcile($this->projectRoot);

        return [
            'schema_applied' => $schemaApplied,
            'schema_failed' => $schemaFailed,
            'metadata_synced' => $metadataSynced,
            'tiers_synced' => $tiersSynced,
            'assets_published' => $assetsPublished,
            'gateway_config_updated' => $gatewayUpdated,
            'compose_stack_updated' => $composeUpdated,
            'preserved_retired_tables' => $this->preservedRetiredTables,
        ];
    }

    private function assertManifestMinUpgradeFloor(): void
    {
        $manifestFile = rtrim($this->projectRoot, '/\\') . '/manifest.json';
        $canInspect = $this->pdo !== null && !is_link($manifestFile)
            && is_file($manifestFile) && is_readable($manifestFile);
        if (!$canInspect) {
            return;
        }
        $raw = (string) @file_get_contents($manifestFile);
        $data = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;
        $manifest = is_array($data) ? UpdateManifestDto::fromArray($data) : null;
        $minUpgrade = $manifest !== null ? ltrim(trim((string) $manifest->minUpgradeVersion), 'vV') : '';
        if ($manifest === null || $minUpgrade === '') {
            return;
        }
        $tier = AppTier::tryFromProfile($this->profile) ?? AppTier::from('panel');
        $installed = (new SqlSystemVersionRepository($this->pdo, $tier->prefix()))->findCurrentVersion();
        $normInstalled = ltrim(trim((string) $installed), 'vV');
        if ($normInstalled !== '' && version_compare($normInstalled, $minUpgrade, '<')) {
            throw new UpdaterException(sprintf(
                'In-place upgrade from version %s to %s is not supported (minimum upgrade baseline is %s; '
                . '0.0.x instances cannot be migrated). Perform a clean fresh installation of %s.',
                (string) $installed, $manifest->version, $minUpgrade, $manifest->version
            ));
        }
    }

    private function runExtensionOverlayProvisioning(): void
    {
        if ($this->pdo === null || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }
        try {
            $provisioner = new ExtensionOverlayProvisioner($this->projectRoot);
            if ($provisioner->shouldRun([])) {
                $tiers = array_values(TierRegistry::all($this->projectRoot));
                $provisioner->provision($this->pdo, $tiers);
            }
        } catch (Exception $e) {
            error_log('PostUpdateFinalizerService extension overlay notice: ' . $e->getMessage());
        }
    }

    private function shouldRunInIsolatedSubprocess(): bool
    {
        return $this->isolateSubprocess
            && PHP_SAPI === 'cli'
            && getenv(SubprocessFinalizerBridge::ENV_FINALIZE_ROOT) === false
            && $this->schemaSynchronizer === null
            && $this->metadataSyncService === null
            && $this->pdo !== null
            && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            && is_file($this->projectRoot . '/vendor/autoload.php');
    }

    private function runIsolatedSubprocessFinalizer(): array
    {
        return SubprocessFinalizerBridge::runSubprocess(
            $this->projectRoot, $this->profile, $this->publishModuleAssets, $this->dbAdminUser, $this->dbAdminPass
        );
    }

    /**
     * @return array{0: int, 1: int}
     * @throws UpdaterException
     */
    private function runSchemaSynchronization(): array
    {
        $synchronizer = $this->schemaSynchronizer
            ?? ($this->pdo !== null ? new DeclarativeSchemaSynchronizer($this->pdo, $this->projectRoot) : null);

        if ($synchronizer === null) {
            return [0, 0];
        }

        $fixReport = $synchronizer->fix();
        if ($fixReport['failed'] > 0) {
            $details = [];
            foreach ($fixReport['items'] as $item) {
                if ($item->status === SchemaDriftItemDto::STATUS_FAILED && count($details) < 5) {
                    $details[] = sprintf(
                        '%s.%s (%s): %s',
                        $item->tableName,
                        $item->targetName,
                        $item->operation,
                        $item->errorMessage ?? 'failed'
                    );
                }
            }
            $suffix = $details !== [] ? ': ' . implode('; ', $details) : '.';
            throw new UpdaterException(sprintf(
                'Post-update database schema synchronization failed on %d item(s)%s',
                $fixReport['failed'],
                $suffix
            ));
        }

        return [$fixReport['applied'], $fixReport['failed']];
    }

    private function runMetadataSynchronization(): bool
    {
        if ($this->metadataSyncService !== null) {
            $this->metadataSyncService->sync(null, purgeCache: false);
            $this->preservedRetiredTables = $this->metadataSyncService->getLastPreservedRetiredTables();

            return true;
        }
        if ($this->pdo === null || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return false;
        }
        $synced = false;
        try {
            $sync = new MetadataCatalogSyncService($this->pdo, $this->projectRoot);
            $sync->sync(null, purgeCache: false);
            $this->preservedRetiredTables = $sync->getLastPreservedRetiredTables();
            $synced = true;
        } catch (RuntimeException $e) {
            error_log('PostUpdateFinalizerService metadata sync warning: ' . $e->getMessage());
        } catch (\Error $e) {
            throw new UpdaterException('Post-update metadata catalog sync crashed: ' . $e->getMessage(), 0, $e);
        }

        return $synced;
    }

    private function runTierSynchronization(bool $metadataSynced = false): bool
    {
        if ($this->pdo === null || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return false;
        }
        if ($this->tierSynchronizer !== null) {
            $this->tierSynchronizer->synchronize($this->pdo);
        } elseif (!$metadataSynced || $this->metadataSyncService !== null) {
            TierPhysicalTableSynchronizer::synchronize($this->pdo);
        }

        return true;
    }

    /** @return list<AppTier> */
    private function locallyHostedTiers(PDO $pdo): array
    {
        $explicitTier = ($this->profile !== '' && $this->profile !== 'panel')
            ? AppTier::tryFromProfile($this->profile)
            : null;

        return \App\Core\Tier\Application\Service\LocalHostingTierResolver::resolveLocallyHostedTiers(
            $pdo,
            $explicitTier,
            'core_module_records'
        );
    }

    /** Ensures isolated workload nodes without `p_*` tables receive `idx_scope_<hash>` indexes on update. */
    private function synchronizeRecordScopeIndexes(): void
    {
        if ($this->pdo === null || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return;
        }
        $schemaMap = \App\Core\Installer\Service\TierCatalogTableSyncHelper::loadTableColumnsMap($this->pdo, 'mysql');
        (new \App\Core\Installer\Service\RecordScopeIndexProvisioner($this->pdo))->synchronize($schemaMap);
    }

    /** Existing installations get the search indexes (B-tree and table-wide full-text) of every hosted tier. */
    private function synchronizeSearchIndexes(): void
    {
        if ($this->pdo === null || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }
        $optimizer = new \App\Core\Search\Application\Service\SearchIndexOptimizer($this->pdo);
        foreach ($this->locallyHostedTiers($this->pdo) as $tier) {
            $optimizer->synchronizeAllGlobalSearchIndexes($tier->prefix());
        }
    }

    private function recompileMetadataCaches(): void
    {
        if ($this->pdo === null || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }

        $pathResolver = new TierStoragePathResolver();
        foreach ($this->locallyHostedTiers($this->pdo) as $tier) {
            try {
                $cacheDir = $pathResolver->getRuntimeCachePath($this->projectRoot, $tier);
                (new MetadataCompilerService($this->pdo, $cacheDir, $tier->prefix()))->compile($tier->value);
            } catch (Exception $e) {
                $msg = strtolower($e->getMessage());
                $missing = (string) $e->getCode() === '42S02'
                    || str_contains($msg, "doesn't exist")
                    || str_contains($msg, 'no such table');
                if (!$missing) {
                    error_log('PostUpdateFinalizerService metadata compile notice: ' . $e->getMessage());
                }
            }
        }
    }
}
