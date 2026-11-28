<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Contract\PackageEnvelopeVerifierInterface;
use App\Core\Updater\Contract\UpdatePolicyInterface;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\PackageEnvelopeVerifier;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Validator\ManifestValidator;
use Error;
use Exception;
use PDO;

/**
 * High-level orchestrator coordinating atomic platform file replacement, declarative DB sync, rollback, and audit logs.
 *
 * @phpstan-type UpdateExecutionResult array{
 *     success: bool, record_id: int, from_version: ?string, to_version: string,
 *     files_updated: int, files_deleted: int, schema_changes: int, duration_ms: int, backup_path: string
 * }
 */
final class UpdateManagerService
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?FileOperationsService $fileOps = null,
        private readonly ?RollbackService $rollbackService = null,
        private readonly ?ManifestValidator $validator = null,
        private readonly ?ZipSecurityGuard $securityGuard = null,
        private readonly ?PackageEnvelopeVerifierInterface $envelopeVerifier = null,
        private readonly ?KeyRingInterface $keyRing = null,
        private readonly bool $requireSignature = true,
        private readonly ?PDO $pdo = null,
        private readonly ?DatabaseBackupService $dbBackupService = null,
        private readonly ?PostUpdateFinalizerService $postUpdateFinalizer = null,
        private readonly ?MaintenanceModeLockService $maintenanceLock = null,
        private readonly ?UpdatePolicyInterface $policy = null,
        private readonly bool $requireDetachedEnvelope = true,
        private readonly ?AppTier $targetTier = null,
        private readonly ?string $profile = null,
    ) {
    }

    /**
     * @param array<string, mixed> $auditContext
     * @return UpdateExecutionResult
     * @throws UpdaterException
     */
    public function update(
        string $zipPackagePath,
        ?callable $progress = null,
        ?string $signaturePath = null,
        array $auditContext = [],
    ): array {
        return $this->applyUpdate($zipPackagePath, $progress, $signaturePath, $auditContext);
    }

    /**
     * @return UpdateExecutionResult
     * @throws UpdaterException
     */
    public function applyStagedToken(
        string $stagingToken,
        int $actorId,
        string $appliedBy,
        ?callable $progress = null,
        ?AppTier $explicitTier = null,
    ): array {
        $effectiveTier = $explicitTier
            ?? $this->targetTier
            ?? ($this->profile !== null ? AppTier::tryFromProfile($this->profile) : null);
        $stateService = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $effectiveTier);
        $staged = $stateService->resolveStagedToken($stagingToken, $actorId);

        try {
            return $this->applyUpdate($staged['zip'], $progress, null, [
                'operation_type'   => 'manual_zip',
                'actor_id'         => $actorId,
                'applied_by'       => $appliedBy,
                'package_filename' => $staged['filename'],
                'target_tier'      => $stateService->getActiveTier()->value,
            ]);
        } finally {
            $stateService->cleanStagingForToken($staged['dir']);
        }
    }

    /**
     * @param array<string, mixed> $auditContext
     * @return UpdateExecutionResult
     * @throws UpdaterException
     */
    public function applyUpdate(
        string $zipPackagePath,
        ?callable $progress = null,
        ?string $signaturePath = null,
        array $auditContext = [],
    ): array {
        $startedNs = hrtime(true);
        /** @var list<array{step: string, message: string, timestamp: string}> $executionLog */
        $executionLog = [];
        $report = static function (string $step, string $msg) use ($progress, &$executionLog): void {
            $executionLog[] = ['step' => $step, 'message' => $msg, 'timestamp' => date('c')];
            if ($progress !== null) {
                $progress($step, $msg);
            }
        };

        $security = $this->securityGuard ?? new ZipSecurityGuard();
        $fileOps = $this->fileOps ?? new FileOperationsService($this->projectRoot, $security);
        $rollback = $this->rollbackService ?? new RollbackService($this->projectRoot, $security);
        $tierRaw = isset($auditContext['target_tier']) && is_string($auditContext['target_tier'])
            ? $auditContext['target_tier']
            : ($this->profile ?? '');
        $explicitTier = $tierRaw !== '' ? AppTier::tryFromProfile($tierRaw) : null;
        $stateService = new UpdateStatePersistenceService(
            $this->projectRoot,
            $this->pdo,
            null,
            $explicitTier ?? $this->targetTier
        );
        $activeTierName = $stateService->getActiveTier()->value;

        $snapshot = $stateService->createImmutableStagingSnapshot($zipPackagePath, $signaturePath);
        $immutableZip = $snapshot['zip'];
        $immutableSig = $snapshot['sig'];
        $stagingDir = $this->projectRoot . '/storage/updates/staging_' . bin2hex(random_bytes(8));

        try {
            $this->verifyDetachedEnvelope($immutableZip, $immutableSig, $report);

            $report('inspect', 'Validating update archive integrity and inspecting manifest...');
            $security->validateArchive($immutableZip);
            $manifest = $stateService->readManifestFromZip($immutableZip);

            $valMsg = sprintf('Validating target %s on tier "%s"...', $manifest->version, $activeTierName);
            $report('validate', $valMsg);
            $currentVersion = $stateService->resolveCurrentVersion();
            $currentEpoch = $stateService->resolveCurrentEpoch();
            $this->assertManifestValid($manifest, $currentVersion, $currentEpoch, $activeTierName);
            $this->verifyManifestPackageBindings($manifest, $immutableZip);

            $report('staging', 'Extracting update package to staging directory...');
            $fileOps->extractToStaging($immutableZip, $stagingDir);

            @ignore_user_abort(true);
            $lock = $this->maintenanceLock ?? new MaintenanceModeLockService($this->projectRoot);
            $lock->acquire($manifest->version);

            try {
                return $this->executeLockedMutation(
                    $manifest,
                    $fileOps,
                    $rollback,
                    $stateService,
                    $report,
                    $executionLog,
                    [
                        'zip'             => $immutableZip,
                        'staging_dir'     => $stagingDir,
                        'current_version' => $currentVersion,
                        'started_ns'      => $startedNs,
                        'audit_context'   => $auditContext,
                    ]
                );
            } finally {
                $lock->release();
            }
        } finally {
            $fileOps->cleanStaging($stagingDir);
            $fileOps->cleanStaging($snapshot['dir']);
        }
    }

    /**
     * @param list<array{step: string, message: string, timestamp: string}> $executionLog
     * @param array{
     *     zip:string, staging_dir:string, current_version:?string, started_ns:int, audit_context:array<string,mixed>
     * } $runCtx
     * @return UpdateExecutionResult
     */
    private function executeLockedMutation(
        UpdateManifestDto $manifest,
        FileOperationsService $fileOps,
        RollbackService $rollback,
        UpdateStatePersistenceService $stateService,
        callable $report,
        array &$executionLog,
        array $runCtx,
    ): array {
        [$immutableZip, $stagingDir, $currentVersion, $startedNs, $auditContext] = [
            $runCtx['zip'], $runCtx['staging_dir'], $runCtx['current_version'],
            $runCtx['started_ns'], $runCtx['audit_context'],
        ];
        $backupDir = $this->projectRoot . '/storage/backups';
        $previousManifest = $stateService->loadInstalledManifest();
        $orphanedFiles = $previousManifest !== null ? $fileOps->computeOrphanedFiles($manifest, $previousManifest) : [];

        $report('backup', 'Creating safety snapshot and pre-update backup of modified files...');
        $backupPath = $rollback->createPreUpdateBackup($manifest, $backupDir, $orphanedFiles, $previousManifest);

        $dbBackup = null;
        $sqlBackupPath = null;
        if ($this->pdo !== null || $this->dbBackupService !== null) {
            $report('db_backup', 'Creating pre-update database SQL snapshot...');
            $dbBackup = $this->dbBackupService ?? new DatabaseBackupService($this->pdo, $backupDir);
            $sqlBackupPath = $dbBackup->createBackup('pre_update_' . $manifest->version);
        }

        $packageHash = hash_file('sha256', $immutableZip) ?: null;
        $packageSize = max(0, (int) (@filesize($immutableZip) ?: 0));
        $baseMeta = $this->buildAuditMetadata($manifest, $currentVersion, $packageSize, $backupPath, $auditContext);

        try {
            $report('files_apply', 'Applying atomic file additions, replacements, and deletions...');
            $filesReport = $fileOps->applyChanges($stagingDir, $manifest, $previousManifest);

            $schemaChanges = 0;
            if ($this->postUpdateFinalizer !== null) {
                $report('db_schema_sync', 'Synchronizing declarative database schema and module assets...');
                $schemaChanges = $this->postUpdateFinalizer->finalize()['schema_applied'];
            }

            $report('cache_clear', 'Purging runtime cache and invalidating OPcache...');
            $report('completed', sprintf('System successfully updated to version %s.', $manifest->version));
            $durationMs = (int) round((hrtime(true) - $startedNs) / 1_000_000);

            $recordId = $stateService->persistVersionState(
                $manifest->version,
                $manifest->epoch,
                $packageHash,
                $stagingDir,
                array_merge($baseMeta, [
                    'status' => 'installed', 'files_updated' => $filesReport['added_or_updated'],
                    'files_deleted' => $filesReport['deleted'], 'schema_changes' => $schemaChanges,
                    'duration_ms' => $durationMs, 'execution_log' => $executionLog,
                ])
            );
            $stateService->purgeCache();

            return [
                'success' => true, 'record_id' => $recordId, 'from_version' => $currentVersion,
                'to_version' => $manifest->version, 'files_updated' => $filesReport['added_or_updated'],
                'files_deleted' => $filesReport['deleted'], 'schema_changes' => $schemaChanges,
                'duration_ms' => $durationMs, 'backup_path' => $backupPath,
            ];
        } catch (Exception|Error $e) {
            $report('error', 'Update encountered an error: ' . $e->getMessage() . '. Triggering atomic rollback...');
            $rollbackError = $this->executeRollback($rollback, $stateService, $backupPath, $dbBackup, $sqlBackupPath);
            $durationMs = (int) round((hrtime(true) - $startedNs) / 1_000_000);
            $stateService->persistVersionState($manifest->version, $manifest->epoch, $packageHash, null, array_merge(
                $baseMeta,
                ['status' => 'rolled_back', 'duration_ms' => $durationMs, 'execution_log' => $executionLog]
            ));
            if ($rollbackError !== null) {
                $msg = sprintf(
                    'Update failed (%s) AND rollback failed (%s). Manual recovery required.',
                    $e->getMessage(),
                    $rollbackError
                );
                throw new UpdaterException($msg, 0, $e);
            }

            throw new UpdaterException('Update failed and was rolled back: ' . $e->getMessage(), 0, $e);
        }
    }

    private function verifyManifestPackageBindings(UpdateManifestDto $manifest, string $immutableZip): void
    {
        if ($manifest->packageSha256 !== null) {
            $expectedSha = strtolower(trim($manifest->packageSha256));
            $actualSha = hash_file('sha256', $immutableZip);
            if (
                preg_match('/^[a-f0-9]{64}$/', $expectedSha) !== 1
                || $actualSha === false
                || !hash_equals($expectedSha, strtolower($actualSha))
            ) {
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

    private function assertManifestValid(
        UpdateManifestDto $manifest,
        ?string $currentVersion,
        int $currentEpoch,
        ?string $activeTier = null,
    ): void {
        $validator = $this->validator ?? new ManifestValidator(
            keyRing: $this->keyRing,
            policy: $this->policy,
            requireSignature: $this->requireSignature
        );
        $errors = $validator->validate($manifest, $currentVersion, $currentEpoch, $activeTier);
        if ($errors !== []) {
            throw new UpdaterException('Manifest validation failed: ' . implode('; ', $errors));
        }
    }

    /**
     * @param array<string, mixed> $auditContext
     * @return array<string, mixed>
     */
    private function buildAuditMetadata(
        UpdateManifestDto $manifest,
        ?string $currentVersion,
        int $packageSize,
        string $backupPath,
        array $auditContext,
    ): array {
        $signingKeyId = null;
        foreach ($manifest->signatures as $sig) {
            if (trim($sig->keyId) !== '') {
                $signingKeyId = trim($sig->keyId);
                break;
            }
        }

        return [
            'from_version'       => $currentVersion,
            'operation_type'     => (string) ($auditContext['operation_type'] ?? 'cli_zip'),
            'package_filename'   => $auditContext['package_filename'] ?? null,
            'package_size_bytes' => $packageSize > 0 ? $packageSize : null,
            'signing_key_id'     => $signingKeyId,
            'backup_reference'   => basename($backupPath),
            'actor_id'           => $auditContext['actor_id'] ?? null,
            'applied_by'         => (string) ($auditContext['applied_by'] ?? 'system:update'),
        ];
    }

    private function verifyDetachedEnvelope(string $immutableZip, ?string $immutableSig, callable $report): void
    {
        if ($immutableSig === null) {
            if ($this->requireSignature && $this->requireDetachedEnvelope) {
                throw new UpdaterException(
                    'Cryptographic package envelope signature (.sig) is mandatory for: ' . $immutableZip
                );
            }

            return;
        }

        if ($this->keyRing === null) {
            throw new UpdaterException('Envelope signature file found, but no trusted keyring configured.');
        }

        $report('envelope', 'Verifying package detached cryptographic envelope before extraction...');
        $verifier = $this->envelopeVerifier ?? new PackageEnvelopeVerifier();
        if (!$verifier->verifyEnvelope($immutableZip, $immutableSig, $this->keyRing)) {
            throw new UpdaterException('Package envelope cryptographic verification failed for update archive.');
        }
    }

    private function executeRollback(
        RollbackService $rollback,
        UpdateStatePersistenceService $stateService,
        string $backupPath,
        ?DatabaseBackupService $dbBackup = null,
        ?string $sqlBackupPath = null,
    ): ?string {
        try {
            $rollback->restoreFromBackup($backupPath);
            if ($dbBackup !== null && $sqlBackupPath !== null && is_file($sqlBackupPath)) {
                $dbBackup->restoreBackup($sqlBackupPath);
            }
            $stateService->purgeCache();

            return null;
        } catch (Exception|Error $rollbackException) {
            error_log('Critical: Rollback execution failed: ' . $rollbackException->getMessage());

            return $rollbackException->getMessage();
        }
    }
}
