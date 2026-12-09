<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\{KeyRingInterface, UpdatePolicyInterface};
use App\Core\Updater\Domain\Repository\{SystemPatchRepositoryInterface, SystemVersionRepositoryInterface};
use App\Core\Updater\Dto\{KeyRingEntryDto, StagedHotfixPreviewDto, UpdateManifestDto};
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Infrastructure\Repository\SqlSystemPatchRepository;
use App\Core\Updater\Security\KeyRing\KeyRingRotationService;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Validator\ManifestValidator;
use Error;
use Exception;
use PDO;

/**
 * Orchestrates versionless manual hotfix inspection, atomic file application, and rollback on List 2.
 *
 * @phpstan-type HotfixExecutionResult array{
 *     success: bool, record_id: int, patch_id: string, title: string,
 *     system_version: string, version_unchanged: bool, files_updated: int,
 *     files_deleted: int, schema_changes: int, duration_ms: int, backup_path: string
 * }
 * @package App\Core\Updater\Service
 */
final readonly class HotfixManagerService
{
    public function __construct(
        private string $projectRoot,
        private ?KeyRingInterface $keyRing = null,
        private ?PDO $pdo = null,
        private bool $requireSignature = true,
        private ?UpdatePolicyInterface $policy = null,
        private ?FileOperationsService $fileOps = null,
        private ?RollbackService $rollbackService = null,
        private ?PostUpdateFinalizerService $postUpdateFinalizer = null,
        private ?MaintenanceModeLockService $maintenanceLock = null,
        private ?ZipSecurityGuard $securityGuard = null,
        private ?SystemPatchRepositoryInterface $patchRepository = null,
        private ?AppTier $targetTier = null,
        private ?SubprocessHealthProbeService $healthProbe = null,
    ) {
    }

    public function inspectArchive(
        string $sourceZipPath,
        string $clientFilename,
        int $actorId,
        string $sourceType = 'manual_zip',
        ?string $sourceReference = null,
        ?AppTier $explicitTier = null,
    ): StagedHotfixPreviewDto {
        $tier = $this->resolveEffectiveTier($explicitTier);
        $state = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $tier);
        $security = $this->securityGuard ?? new ZipSecurityGuard();
        $staged = $state->stageUploadedZipForInspection(
            $sourceZipPath, $clientFilename, $actorId,
            UpdateStatePersistenceService::DEFAULT_STAGING_TTL_SECONDS,
            $sourceType, $sourceReference, UpdateStatePersistenceService::KIND_HOTFIX
        );

        try {
            $effectiveRing = (new KeyRingRotationService())->verifyEnvelopeAndRotateIfPresent(
                $staged['zip'], $this->keyRing, $security,
                [KeyRingEntryDto::ROLE_RELEASE, KeyRingEntryDto::ROLE_HOTFIX], null, $this->requireSignature
            );
            $manifest = $state->readManifestFromZip($staged['zip']);
        } catch (Exception $e) {
            $state->cleanStagingForToken($staged['dir']);
            if ($e instanceof UpdaterException) {
                throw $e;
            }
            throw new UpdaterException('Invalid hotfix archive: ' . $e->getMessage(), 0, $e);
        }

        $installedVersion = $this->resolveInstalledBaseVersion($state);
        $currentVersion = $installedVersion ?? SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;
        $errors = !$manifest->isHotfix()
            ? ['Full release packages change the system version and must be installed via the System Releases tab.']
            : [];
        $validator = new ManifestValidator(
            keyRing: $effectiveRing,
            policy: $this->policy,
            requireSignature: $this->requireSignature
        );
        $errors = [...$errors, ...$validator->validate($manifest, $installedVersion, 0, $tier->value)];

        $updatePaths = $this->extractUpdatePaths($manifest);
        $deletePaths = array_values(array_unique($manifest->filesDelete));
        $writableInPlace = PreUpdateCheckService::areTargetPathsWritable(
            $this->projectRoot,
            [...$updatePaths, ...$deletePaths]
        );
        $rawHash = is_file($staged['zip']) ? hash_file('sha256', $staged['zip']) : false;
        $ready = $errors === [] && $writableInPlace;
        if ($errors !== []) {
            $state->cleanStagingForToken($staged['dir']);
        }
        $cliTarget = $sourceType === 'remote_url' && $sourceReference !== null && $sourceReference !== ''
            ? $sourceReference
            : $staged['filename'];
        $quotedTarget = "'" . str_replace("'", "'\\''", $cliTarget) . "'";

        return new StagedHotfixPreviewDto(
            stagingToken: $ready ? $staged['token'] : '',
            activeTier: $tier->value,
            manifestTargetTier: $manifest->targetTier,
            patchId: (string) ($manifest->patchId ?? 'hotfix'),
            title: (string) ($manifest->title ?? ''),
            sourceType: $sourceType,
            sourceReference: $staged['source_reference'],
            packageFilename: $staged['filename'],
            packageSizeBytes: $staged['size_bytes'],
            packageSha256: is_string($rawHash) ? $rawHash : '',
            currentSystemVersion: $currentVersion,
            requiresSchemaSync: $manifest->requiresSchemaSync,
            signingKeyId: $this->resolveSigningKeyId($manifest),
            filesToUpdate: $updatePaths,
            filesToDelete: $deletePaths,
            writableInPlace: $writableInPlace,
            dockerCliHint: sprintf('./install.sh --hotfix %s --tier=%s', $quotedTarget, $tier->value),
            readyToInstall: $ready,
            validationErrors: $errors,
            expiresAt: $staged['expires_at'],
        );
    }

    /** @return HotfixExecutionResult */
    public function applyStagedToken(
        string $stagingToken,
        int $actorId,
        string $appliedBy,
        ?AppTier $explicitTier = null,
    ): array {
        $tier = $this->resolveEffectiveTier($explicitTier);
        $state = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $tier);
        $staged = $state->resolveStagedToken($stagingToken, $actorId, UpdateStatePersistenceService::KIND_HOTFIX);

        try {
            return $this->applyHotfixArchive($staged['zip'], [
                'source_type' => $staged['source_type'],
                'source_reference' => $staged['source_reference'] ?? $staged['filename'],
                'actor_id' => $actorId, 'applied_by' => $appliedBy, 'target_tier' => $tier->value,
            ]);
        } finally {
            $state->cleanStagingForToken($staged['dir']);
        }
    }

    /**
     * @param array<string, mixed> $context
     * @return HotfixExecutionResult
     */
    public function applyHotfixArchive(
        string $zipPackagePath,
        array $context = [],
        ?callable $progress = null,
    ): array {
        $startedNs = hrtime(true);
        /** @var list<array{step: string, message: string, timestamp: string}> $log */
        $log = [];
        $report = static function (string $step, string $msg) use ($progress, &$log): void {
            $log[] = ['step' => $step, 'message' => $msg, 'timestamp' => date('c')];
            if ($progress !== null) {
                $progress($step, $msg);
            }
        };

        $tierRaw = isset($context['target_tier']) && is_string($context['target_tier']) ? $context['target_tier'] : '';
        $tier = $this->resolveEffectiveTier($tierRaw !== '' ? AppTier::tryFromProfile($tierRaw) : null);
        $state = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $tier);
        $security = $this->securityGuard ?? new ZipSecurityGuard();
        $fileOps = $this->fileOps ?? new FileOperationsService($this->projectRoot, $security);
        $rollback = $this->rollbackService ?? new RollbackService($this->projectRoot, $security);
        $snapshot = $state->createImmutableStagingSnapshot($zipPackagePath);
        $stagingDir = $this->projectRoot . '/storage/updates/hotfix_stg_' . bin2hex(random_bytes(8));

        try {
            $report('inspect', 'Validating hotfix archive, envelope, and manifest...');
            $keyringFile = $this->resolveWritableKeyringPath();
            $effectiveRing = (new KeyRingRotationService())->verifyEnvelopeAndRotateIfPresent(
                $snapshot['zip'], $this->keyRing, $security,
                [KeyRingEntryDto::ROLE_RELEASE, KeyRingEntryDto::ROLE_HOTFIX], null, $this->requireSignature
            );
            $manifest = $state->readManifestFromZip($snapshot['zip']);
            if (!$manifest->isHotfix()) {
                throw new UpdaterException(
                    'Full release packages change the system version and cannot be applied as a manual hotfix.'
                );
            }
            $installedVersion = $this->resolveInstalledBaseVersion($state);
            $currentVersion = $installedVersion ?? SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;
            $validator = new ManifestValidator(
                keyRing: $effectiveRing,
                policy: $this->policy,
                requireSignature: $this->requireSignature
            );
            $errors = $validator->validate($manifest, $installedVersion, 0, $tier->value);
            if ($errors !== []) {
                throw new UpdaterException('Hotfix manifest validation failed: ' . implode('; ', $errors));
            }
            KeyRingRotationService::persistRotatedRing($this->keyRing, $effectiveRing, $keyringFile);
            $report('staging', 'Extracting verified hotfix files to isolated staging directory...');
            $fileOps->extractToStaging($snapshot['zip'], $stagingDir);

            @ignore_user_abort(true);
            $lock = $this->maintenanceLock ?? new MaintenanceModeLockService($this->projectRoot);
            $lock->acquire('hotfix:' . ($manifest->patchId ?? 'patch'));
            try {
                return $this->executeLockedHotfix($manifest, $report, $log, [
                    'file_ops' => $fileOps, 'rollback' => $rollback, 'state' => $state, 'tier' => $tier,
                    'lock' => $lock, 'zip' => $snapshot['zip'], 'staging_dir' => $stagingDir,
                    'current_version' => $currentVersion, 'started_ns' => $startedNs, 'context' => $context,
                ]);
            } finally {
                $lock->release();
            }
        } finally {
            $fileOps->cleanStaging($stagingDir);
            $fileOps->cleanStaging($snapshot['dir']);
        }
    }

    /**
     * @param list<array{step: string, message: string, timestamp: string}> $log
     * @param array{
     *     file_ops:FileOperationsService, rollback:RollbackService, state:UpdateStatePersistenceService,
     *     tier:AppTier, lock:MaintenanceModeLockService, zip:string, staging_dir:string,
     *     current_version:string, started_ns:int, context:array<string,mixed>
     * } $runCtx
     * @return HotfixExecutionResult
     */
    private function executeLockedHotfix(
        UpdateManifestDto $manifest,
        callable $report,
        array &$log,
        array $runCtx,
    ): array {
        $patchId = (string) ($manifest->patchId ?? 'hotfix');
        $backupManifest = new UpdateManifestDto(
            version: 'hotfix_' . $patchId,
            filesAddOrUpdate: $manifest->filesAddOrUpdate,
            filesDelete: $manifest->filesDelete
        );
        $report('backup', 'Creating safety backup of targeted files before applying hotfix...');
        $backupsDir = $this->projectRoot . '/storage/backups';
        $backupPath = $runCtx['rollback']->createPreUpdateBackup($backupManifest, $backupsDir);
        [$dbBackup, $sqlBackupPath] = $manifest->requiresSchemaSync
            ? PostUpdateFinalizerService::createSelectiveTierBackup(
                $this->pdo, $this->postUpdateFinalizer, null, $runCtx['tier'],
                'hotfix_' . $patchId, $backupsDir, $report
            ) : [null, null];
        $packageHash = hash_file('sha256', $runCtx['zip']) ?: null;
        $rawSize = max(0, (int) (@filesize($runCtx['zip']) ?: 0));
        $packageSize = $rawSize > 0 ? $rawSize : null;
        $touchedPaths = array_values(array_unique([
            ...$this->extractUpdatePaths($manifest),
            ...$manifest->filesDelete,
        ]));
        $ctx = $runCtx['context'];
        $repo = $this->resolvePatchRepo($runCtx['tier']);

        try {
            $runCtx['lock']->refreshHeartbeat();
            $report('files_apply', 'Applying explicit hotfix file changes...');
            $filesReport = $runCtx['file_ops']->applyChanges($runCtx['staging_dir'], $manifest);
            $runCtx['lock']->refreshHeartbeat();
            $schemaChanges = ($manifest->requiresSchemaSync && $this->postUpdateFinalizer !== null)
                ? $this->postUpdateFinalizer->finalize()['schema_applied']
                : 0;
            $runCtx['lock']->refreshHeartbeat();
            $report('self_test', 'Running isolated subprocess health probe before committing hotfix...');
            $probe = $this->healthProbe ?? new SubprocessHealthProbeService($this->projectRoot);
            $probe->assertSystemHealthy($runCtx['tier'], $this->extractUpdatePaths($manifest));

            $doneMsg = sprintf('Hotfix %s applied (version stays v%s).', $patchId, $runCtx['current_version']);
            $report('completed', $doneMsg);
            $this->persistAppliedHotfixManifestCopy($runCtx['staging_dir'], $patchId);
            $durationMs = (int) round((hrtime(true) - $runCtx['started_ns']) / 1_000_000);

            $recordId = 0;
            if ($repo !== null) {
                $recordId = $repo->recordPatch([
                    'patch_id' => $patchId, 'title' => (string) ($manifest->title ?? ''),
                    'source_type' => (string) ($ctx['source_type'] ?? 'cli_zip'),
                    'source_reference' => $ctx['source_reference'] ?? basename($runCtx['zip']),
                    'package_size_bytes' => $packageSize, 'package_checksum' => $packageHash,
                    'signing_key_id' => $this->resolveSigningKeyId($manifest),
                    'applied_on_version' => $runCtx['current_version'], 'status' => 'active',
                    'profile' => $runCtx['tier']->value, 'files_updated' => $filesReport['added_or_updated'],
                    'files_deleted' => $filesReport['deleted'], 'schema_changes' => $schemaChanges,
                    'duration_ms' => $durationMs, 'touched_files' => $touchedPaths,
                    'backup_reference' => basename($backupPath), 'actor_id' => $ctx['actor_id'] ?? null,
                    'applied_by' => (string) ($ctx['applied_by'] ?? 'system:hotfix'), 'execution_log' => $log,
                ]);
            }
            $runCtx['rollback']->pruneOldBackups($backupsDir, 3);
            $runCtx['state']->purgeCache();

            return [
                'success' => true, 'record_id' => $recordId, 'patch_id' => $patchId,
                'title' => (string) ($manifest->title ?? ''), 'system_version' => $runCtx['current_version'],
                'version_unchanged' => true, 'files_updated' => $filesReport['added_or_updated'],
                'files_deleted' => $filesReport['deleted'], 'schema_changes' => $schemaChanges,
                'duration_ms' => $durationMs, 'backup_path' => $backupPath,
            ];
        } catch (Exception | Error $e) {
            $report('error', 'Hotfix failed: ' . $e->getMessage() . '. Restoring original files and schema...');
            $rbErr = $runCtx['rollback']->restoreUpdateSnapshot(
                $backupPath,
                $runCtx['state'],
                $dbBackup,
                $sqlBackupPath
            );
            if ($rbErr !== null) {
                throw new UpdaterException(
                    sprintf('Hotfix failed (%s) AND rollback failed (%s).', $e->getMessage(), $rbErr),
                    0,
                    $e
                );
            }
            throw new UpdaterException('Hotfix installation failed and was rolled back: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @return list<string> */
    private function extractUpdatePaths(UpdateManifestDto $manifest): array
    {
        $paths = [];
        foreach ($manifest->filesAddOrUpdate as $item) {
            $norm = ltrim(str_replace('\\', '/', $item['target_path']), '/');
            if ($norm !== '') {
                $paths[] = $norm;
            }
        }

        return array_values(array_unique($paths));
    }

    private function resolveSigningKeyId(UpdateManifestDto $manifest): ?string
    {
        foreach ($manifest->signatures as $sig) {
            if (trim($sig->keyId) !== '') {
                return trim($sig->keyId);
            }
        }

        return null;
    }

    private function resolveInstalledBaseVersion(UpdateStatePersistenceService $state): ?string
    {
        if ($this->pdo !== null) {
            return $state->resolveCurrentVersion();
        }
        $manifest = $state->loadInstalledManifest();

        return $manifest !== null ? $manifest->version : SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;
    }
    private function resolveEffectiveTier(?AppTier $explicitTier): AppTier
    {
        return $explicitTier ?? $this->targetTier
            ?? UpdateStatePersistenceService::detectInstalledTier($this->projectRoot);
    }
    private function resolvePatchRepo(AppTier $tier): ?SystemPatchRepositoryInterface
    {
        return $this->patchRepository
            ?? ($this->pdo !== null ? new SqlSystemPatchRepository($this->pdo, $tier->prefix()) : null);
    }
    private function persistAppliedHotfixManifestCopy(string $stagingDir, string $patchId): void
    {
        $src = is_file($stagingDir . '/manifest.json') ? $stagingDir . '/manifest.json' : null;
        $safeId = (string) preg_replace('/[^\w.-]/', '_', trim($patchId));
        if ($src === null || $safeId === '') {
            return;
        }
        $destDir = $this->projectRoot . '/storage/updates/hotfix_manifests';
        AtomicFileWriter::ensureSafeDirectory($destDir);
        @copy($src, $destDir . '/' . $safeId . '.json');
    }
    private function resolveWritableKeyringPath(): ?string
    {
        $path = $this->projectRoot . '/config/updater/keyring.json';
        return is_file($path) && is_writable($path) && is_writable(dirname($path)) ? $path : null;
    }
}
