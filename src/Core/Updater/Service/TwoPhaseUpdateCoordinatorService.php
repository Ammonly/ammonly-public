<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Infrastructure\Repository\SqlSystemVersionRepository;
use App\Core\Updater\Security\KeyRing\JsonFileKeyRing;
use App\Core\Updater\Security\KeyRing\TufKeyringPersistenceHelper;
use App\Core\Updater\Security\ZipSecurityGuard;
use Error;
use Exception;
use PDO;

/**
 * Coordinates two-phase atomic web updates (Phase A file swap + Phase B isolated schema finalization).
 */
final readonly class TwoPhaseUpdateCoordinatorService
{
    public const int FINALIZE_TTL_SECONDS = 600;
    private const string FINALIZE_FILE_PREFIX = 'pending_finalize_';
    private const string JSON_EXT = '.json';
    private const string TOKEN_REGEX = '/\A[a-f0-9]{32}\z/';

    public function __construct(
        private string $projectRoot,
        private ?KeyRingInterface $keyRing = null,
        private bool $requireSignature = true,
        private ?PDO $pdo = null,
        private ?PostUpdateFinalizerService $postUpdateFinalizer = null,
        private ?MaintenanceModeLockService $maintenanceLock = null,
        private ?SubprocessHealthProbeService $healthProbe = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function prepareAndSwapFiles(string $stagingToken, int $actorId, string $appliedBy, AppTier $tier): array
    {
        @set_time_limit(300);
        @ignore_user_abort(true);
        $startedMs = (int) round(hrtime(true) / 1_000_000);
        $executionLog = [];
        $log = static function (string $step, string $msg) use (&$executionLog): void {
            $executionLog[] = ['step' => $step, 'message' => $msg, 'timestamp' => date('c')];
        };

        $stateService = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $tier);
        $staged = $stateService->resolveStagedToken(
            $stagingToken, $actorId, UpdateStatePersistenceService::KIND_RELEASE
        );
        $snapshot = $stateService->createImmutableStagingSnapshot($staged['zip']);
        $security = new ZipSecurityGuard();
        $fileOps = new FileOperationsService($this->projectRoot, $security);
        $rollback = new RollbackService($this->projectRoot, $security);
        $stagingDir = $this->projectRoot . '/storage/updates/staging_' . bin2hex(random_bytes(8));

        try {
            $verified = (new StagedReleasePackageVerifier(
                $this->projectRoot, $this->keyRing, $this->requireSignature
            ))->verifyReleaseArchive($snapshot['zip'], $snapshot['sig'], $stateService, $security, $log);
            $manifest = $verified['manifest'];
            $currentVersion = $verified['current_version'];

            $log('staging', 'Extracting verified archive to isolated staging directory...');
            $fileOps->extractToStaging($snapshot['zip'], $stagingDir);

            $lock = $this->maintenanceLock ?? new MaintenanceModeLockService($this->projectRoot);
            $lock->acquire($manifest->version);

            return $this->executeLockedFilePhase($manifest, $fileOps, $rollback, $stateService, $lock, $log, [
                'staged' => $staged, 'staging_dir' => $stagingDir, 'current_version' => $currentVersion,
                'started_ms' => $startedMs, 'actor_id' => $actorId, 'applied_by' => $appliedBy,
                'tier' => $tier, 'log_entries' => &$executionLog, 'effective_ring' => $verified['effective_ring'],
            ]);
        } finally {
            $fileOps->cleanStaging($stagingDir);
            $fileOps->cleanStaging($snapshot['dir']);
            $stateService->cleanStagingForToken($staged['dir']);
        }
    }

    /** @return array<string, mixed> */
    public function finalizePendingUpdate(string $finalizeToken, int $actorId, AppTier $tier): array
    {
        @set_time_limit(300);
        @ignore_user_abort(true);
        $cleanToken = strtolower(trim($finalizeToken));
        if ($actorId <= 0 || preg_match(self::TOKEN_REGEX, $cleanToken) !== 1) {
            throw new UpdaterException('Invalid or malformed update finalization token.');
        }

        $tokenFile = $this->resolveFinalizeStateFile($cleanToken);
        $this->assertFinalizeTokenPrecheck($tokenFile, $actorId, $tier);
        $lock = $this->maintenanceLock ?? new MaintenanceModeLockService($this->projectRoot);
        $stateService = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $tier);
        $rollback = new RollbackService($this->projectRoot, new ZipSecurityGuard());
        $lock->acquire('finalize:' . $tier->value, null, null, true);
        $claimedFile = $tokenFile . '.claiming';
        $claimed = !is_link($tokenFile) && is_file($tokenFile)
            && AtomicFileWriter::invokeFilesystem(static fn(): bool => rename($tokenFile, $claimedFile));
        if (!$claimed) {
            $lock->release();
            throw new UpdaterException('Pending update finalization token was not found or has already completed.');
        }
        $state = null; $log = [];
        try {
            $state = $this->loadAndValidateFinalizeState($claimedFile, $actorId, $tier);
            $log = is_array($state['execution_log'] ?? null) ? $state['execution_log'] : [];
            $log[] = ['step' => 'db_schema_sync', 'message' => 'Synchronizing schema...', 'timestamp' => date('c')];
            $finalizerRes = $this->postUpdateFinalizer?->finalize();
            $cleanedRel = (int) ($state['release_overlay_cleaned'] ?? 0)
                + ReleaseOverlayCleanupService::purgeReleaseOverlay($this->projectRoot, false);
            $diag = TwoPhasePendingStateHelper::appendFinalizerDiagnostics($finalizerRes, $log, $cleanedRel);
            $schemaChanges = $diag['schema_changes'];
            $updatedPaths = is_array($state['updated_paths'] ?? null) ? $state['updated_paths'] : [];
            $log[] = ['step' => 'self_test', 'message' => 'Running health probe...', 'timestamp' => date('c')];
            ($this->healthProbe ?? new SubprocessHealthProbeService($this->projectRoot))
                ->assertSystemHealthy($tier, $updatedPaths);
            $toVer = (string) $state['to_version'];
            $log[] = ['step' => 'completed', 'message' => "Updated to version {$toVer}.", 'timestamp' => date('c')];

            $nowMs = (int) round(hrtime(true) / 1_000_000);
            $durationMs = max(1, $nowMs - (int) ($state['started_ms'] ?? $nowMs));
            $rotRing = is_array($state['rotated_keyring'] ?? null)
                ? JsonFileKeyRing::fromArray($state['rotated_keyring'])
                : null;
            TufKeyringPersistenceHelper::persistCommittedRotation($this->projectRoot, $this->keyRing, $rotRing);
            TwoPhasePendingStateHelper::commitPendingManifestCopy($this->projectRoot, $state, $tier, $this->pdo);
            $recordId = $this->recordFinalizedVersion($stateService, $tier, $state, $schemaChanges, $durationMs, $log);
            $installedManifest = $stateService->loadInstalledManifest();
            if ($installedManifest !== null) {
                PostUpdateFinalizerService::supersedeCoveredHotfixes($this->pdo, $installedManifest, $tier);
            }
            $stateService->purgeCache();
            AtomicFileWriter::unlinkQuietly($claimedFile);

            return [
                'success' => true, 'status' => 'installed', 'record_id' => $recordId, 'tier' => $tier->value,
                'from_version' => $state['from_version'] ?? null, 'to_version' => $toVer,
                'files_updated' => (int) ($state['files_updated'] ?? 0),
                'files_deleted' => (int) ($state['files_deleted'] ?? 0),
                'schema_changes' => $schemaChanges, 'duration_ms' => $durationMs,
                'backup_path' => (string) ($state['backup_path'] ?? ''),
                'preserved_modified_files' => is_array($state['preserved_modified_files'] ?? null)
                    ? $state['preserved_modified_files']
                    : [],
                'preserved_retired_tables' => $diag['preserved_retired_tables'],
                'release_overlay_cleaned' => $cleanedRel,
                'gateway_config_updated' => $diag['gateway_config_updated'],
            ];
        } catch (Exception|Error $e) {
            $this->handleFinalizeFailure($e, $claimedFile, $tokenFile, $state, $log, $rollback, $stateService);
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    private function executeLockedFilePhase(
        UpdateManifestDto $manifest, FileOperationsService $fileOps, RollbackService $rollback,
        UpdateStatePersistenceService $stateService, MaintenanceModeLockService $lock, callable $log, array $ctx,
    ): array {
        $backupDir = $this->projectRoot . '/storage/backups';
        $prevManifest = $stateService->loadInstalledManifest();
        $hotfixMap = LocalCoreModificationGuard::resolveActiveHotfixFileMap($this->pdo, $ctx['tier']);
        $orphaned = $prevManifest !== null ? $fileOps->computeOrphanedFiles($manifest, $prevManifest, $hotfixMap) : [];
        $backupPath = '';
        $sqlBackupPath = null;
        $relOverlaySnap = null;

        try {
            $log('backup', 'Creating pre-update file backup archive...');
            $backupPath = $rollback->createPreUpdateBackup($manifest, $backupDir, $orphaned, $prevManifest);
            $relOverlaySnap = ReleaseOverlayCleanupService::createBackupSnapshot(
                $this->projectRoot, $backupDir, $manifest->version
            );
            if ($this->pdo !== null) {
                $log('db_backup', 'Creating consistent pre-update SQL database snapshot...');
                $sqlBackupPath = (new DatabaseBackupService($this->pdo, $backupDir))
                    ->createBackup($manifest->version, DatabaseBackupService::PREFIX_PRE_UPDATE);
            }

            $log('files_apply', 'Applying atomic file replacements and orphan cleanup...');
            foreach ([TwoPhasePendingStateHelper::class, AtomicFileWriter::class, JsonFileKeyRing::class] as $cls) {
                class_exists($cls);
            }
            $filesReport = $fileOps->applyChanges($ctx['staging_dir'], $manifest, $prevManifest, $hotfixMap);
            $cleanedRel = ReleaseOverlayCleanupService::purgeReleaseOverlay($this->projectRoot, true);
            $finalizeToken = bin2hex(random_bytes(16));
            $pendingManifestPath = TwoPhasePendingStateHelper::stagePendingManifestCopy(
                $this->projectRoot, $ctx['staging_dir'], $finalizeToken
            );
            $stateService->purgeCache();

            $stateFile = $this->resolveFinalizeStateFile($finalizeToken);
            AtomicFileWriter::ensureSafeDirectory(dirname($stateFile), null, 0700);
            $effRing = $ctx['effective_ring'] ?? null;
            $rotArr = ($effRing instanceof JsonFileKeyRing && $effRing !== $this->keyRing) ? $effRing->toArray() : null;
            AtomicFileWriter::writeAtomically($stateFile, (string) json_encode([
                'finalize_token' => $finalizeToken, 'actor_id' => $ctx['actor_id'], 'applied_by' => $ctx['applied_by'],
                'target_tier' => $ctx['tier']->value, 'manifest_tier' => $manifest->targetTier,
                'from_version' => $ctx['current_version'], 'to_version' => $manifest->version,
                'epoch' => $manifest->epoch, 'signing_key_id' => $manifest->signatures[0]->keyId ?? null,
                'package_filename' => $ctx['staged']['filename'], 'package_size_bytes' => $ctx['staged']['size_bytes'],
                'package_checksum' => hash_file('sha256', (string) $ctx['staged']['zip']) ?: null,
                'files_updated' => $filesReport['added_or_updated'], 'files_deleted' => $filesReport['deleted'],
                'preserved_modified_files' => $filesReport['preserved_modified'],
                'release_overlay_cleaned' => $cleanedRel, 'release_overlay_backup' => $relOverlaySnap,
                'backup_path' => $backupPath, 'sql_backup_path' => $sqlBackupPath, 'started_ms' => $ctx['started_ms'],
                'expires_at' => time() + self::FINALIZE_TTL_SECONDS, 'execution_log' => $ctx['log_entries'],
                'rotated_keyring' => $rotArr, 'pending_manifest_path' => $pendingManifestPath,
            'updated_paths' => array_map(
                static fn(array $f): string => $f['target_path'],
                $manifest->filesAddOrUpdate
            ),
        ], JSON_PRETTY_PRINT), 0600);
            $lock->holdForPhaseTransition(self::FINALIZE_TTL_SECONDS);

            return [
                'success' => true, 'status' => 'pending_finalize', 'finalize_token' => $finalizeToken,
                'tier' => $ctx['tier']->value, 'from_version' => $ctx['current_version'],
                'to_version' => $manifest->version, 'files_updated' => $filesReport['added_or_updated'],
                'files_deleted' => $filesReport['deleted'], 'backup_path' => $backupPath,
                'preserved_modified_files' => $filesReport['preserved_modified'],
                'release_overlay_cleaned' => $cleanedRel,
            ];
        } catch (Exception|Error $e) {
            if ($backupPath !== '' && is_file($backupPath)) {
                $this->restoreBackups($rollback, $stateService, [
                    'backup_path' => $backupPath, 'sql_backup_path' => $sqlBackupPath,
                    'release_overlay_backup' => $relOverlaySnap,
                ]);
            }
            $lock->release();
            throw $e instanceof UpdaterException
                ? $e
                : new UpdaterException('File update phase failed and was rolled back: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @param array<string, mixed> $state @param list<array<string, mixed>> $log */
    private function recordFinalizedVersion(
        UpdateStatePersistenceService $stateService, AppTier $tier, array $state,
        int $schemaChanges, int $durationMs, array $log,
    ): int {
        $entry = $this->buildHistoryRow($state, 'installed', $tier->value, $schemaChanges, $durationMs, $log);
        if ($this->pdo === null) {
            $csum = isset($state['package_checksum']) ? (string) $state['package_checksum'] : null;
            return $stateService->persistVersionState(
                (string) $state['to_version'], max(1, (int) ($state['epoch'] ?? 1)), $csum, null, $entry
            );
        }
        $mTier = strtolower(trim((string) ($state['manifest_tier'] ?? '')));
        $mirrors = ($mTier === '' || $mTier === 'all') ? $this->resolveLocallyInstalledSiblingPrefixes($tier) : [];

        return (new SqlSystemVersionRepository($this->pdo, $tier->prefix()))->recordEntry($entry, $mirrors);
    }

    /** @return list<string> */
    private function resolveLocallyInstalledSiblingPrefixes(AppTier $activeTier): array
    {
        $all = SystemVersionBaselineRepairService::resolveCoHostedTierPrefixes($this->pdo, $this->projectRoot);
        return array_values(array_filter($all, static fn(string $p): bool => $p !== $activeTier->prefix()));
    }

    private function assertFinalizeTokenPrecheck(string $tokenFile, int $actorId, AppTier $tier): void
    {
        if (is_link($tokenFile) || !is_file($tokenFile) || !is_readable($tokenFile)) {
            throw new UpdaterException('Pending update finalization token was not found or has already completed.');
        }
        $state = TwoPhasePendingStateHelper::readRawStateIgnoringExpiry($tokenFile);
        if (!is_array($state) || (int) ($state['actor_id'] ?? 0) !== $actorId) {
            throw new UpdaterException('Access denied: finalization token belongs to another administrator.');
        }
        if ((string) ($state['target_tier'] ?? '') !== $tier->value) {
            throw new UpdaterException('Finalization token tier mismatch.');
        }
    }

    /** @return array<string, mixed> */
    private function loadAndValidateFinalizeState(string $tokenFile, int $actorId, AppTier $tier): array
    {
        $this->assertFinalizeTokenPrecheck($tokenFile, $actorId, $tier);
        $state = TwoPhasePendingStateHelper::readRawStateIgnoringExpiry($tokenFile) ?? [];
        if ((int) ($state['expires_at'] ?? 0) < time()) {
            throw new UpdaterException('Update finalization token has expired.');
        }

        return $state;
    }

    /** @param array<string, mixed> $state */
    private function restoreBackups(RollbackService $rb, UpdateStatePersistenceService $svc, array $state): ?string
    {
        try {
            $backupPath = (string) ($state['backup_path'] ?? '');
            if ($backupPath !== '' && is_file($backupPath)) {
                $rb->restoreFromBackup($backupPath);
            }
            $sqlPath = isset($state['sql_backup_path']) ? (string) $state['sql_backup_path'] : '';
            if ($this->pdo !== null && $sqlPath !== '' && is_file($sqlPath)) {
                (new DatabaseBackupService($this->pdo, dirname($sqlPath)))->restoreBackup($sqlPath);
            }
            $relSnap = isset($state['release_overlay_backup']) ? (string) $state['release_overlay_backup'] : null;
            ReleaseOverlayCleanupService::restoreSnapshot($this->projectRoot, $relSnap);
            $svc->purgeCache();

            return null;
        } catch (Exception|Error $rbEx) {
            error_log('[TwoPhaseUpdateCoordinator] Rollback error: ' . $rbEx->getMessage());

            return $rbEx->getMessage();
        }
    }

    /** @param array<string, mixed> $state @param list<array<string, mixed>> $log */
    private function recordRolledBackState(UpdateStatePersistenceService $svc, array $state, array $log): void
    {
        $row = $this->buildHistoryRow($state, 'rolled_back', (string) ($state['target_tier'] ?? 'panel'), 0, 0, $log);
        $csum = isset($state['package_checksum']) ? (string) $state['package_checksum'] : null;
        $ver = (string) ($state['to_version'] ?? SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION);
        $svc->persistVersionState($ver, max(1, (int) ($state['epoch'] ?? 1)), $csum, null, $row);
    }

    /** @param array<string, mixed> $state @param list<array<string, mixed>> $log @return array<string, mixed> */
    private function buildHistoryRow(
        array $state, string $status, string $profile, int $schemaChanges, int $durationMs, array $log,
    ): array {
        $defVer = SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;
        return [
            'version' => (string) ($state['to_version'] ?? $defVer), 'from_version' => $state['from_version'] ?? null,
            'epoch' => max(1, (int) ($state['epoch'] ?? 1)), 'operation_type' => 'manual_zip', 'status' => $status,
            'profile' => $profile, 'package_filename' => $state['package_filename'] ?? null,
            'package_size_bytes' => $state['package_size_bytes'] ?? null,
            'package_checksum' => $state['package_checksum'] ?? null,
            'signing_key_id' => $state['signing_key_id'] ?? null,
            'files_updated' => (int) ($state['files_updated'] ?? 0),
            'files_deleted' => (int) ($state['files_deleted'] ?? 0),
            'schema_changes' => $schemaChanges, 'duration_ms' => $durationMs,
            'backup_reference' => isset($state['backup_path']) ? basename((string) $state['backup_path']) : null,
            'actor_id' => $state['actor_id'] ?? null,
            'applied_by' => (string) ($state['applied_by'] ?? 'panel:updater'), 'execution_log' => $log,
        ];
    }
    private function resolveFinalizeStateFile(string $token): string
    { return $this->projectRoot . '/storage/updates/' . self::FINALIZE_FILE_PREFIX . $token . self::JSON_EXT; }
    /**
     * @param array<string, mixed>|null   $state
     * @param list<array<string, string>> $log
     * @return never
     */
    private function handleFinalizeFailure(
        Exception|Error $e, string $claimedFile, string $tokenFile, ?array $state,
        array $log, RollbackService $rollback, UpdateStatePersistenceService $stateService,
    ): never {
        $isAuthErr = $e instanceof UpdaterException
            && (str_starts_with($e->getMessage(), 'Access denied:')
                || str_starts_with($e->getMessage(), 'Finalization token tier mismatch'));
        if ($isAuthErr) {
            AtomicFileWriter::invokeFilesystem(static fn(): bool => rename($claimedFile, $tokenFile));
            throw $e;
        }
        $fallbackState = $state ?? TwoPhasePendingStateHelper::readRawStateIgnoringExpiry($claimedFile);
        TwoPhasePendingStateHelper::cleanupPendingManifestCopy($fallbackState);
        AtomicFileWriter::unlinkQuietly($claimedFile);
        if ($fallbackState !== null) {
            $log[] = ['step' => 'error', 'message' => $e->getMessage(), 'timestamp' => date('c')];
            $rbErr = $this->restoreBackups($rollback, $stateService, $fallbackState);
            $this->recordRolledBackState($stateService, $fallbackState, $log);
            if ($rbErr !== null) {
                $msg = sprintf('Finalization failed (%s) AND rollback failed (%s).', $e->getMessage(), $rbErr);
                throw new UpdaterException($msg, 0, $e);
            }
        }
        throw new UpdaterException('Update finalization failed and was rolled back: ' . $e->getMessage(), 0, $e);
    }
}
