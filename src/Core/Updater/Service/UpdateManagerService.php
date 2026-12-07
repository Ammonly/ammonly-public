<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Contract\PackageEnvelopeVerifierInterface;
use App\Core\Updater\Contract\UpdatePolicyInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\KeyRing\KeyRingRotationService;
use App\Core\Updater\Security\PackageEnvelopeVerifier;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Validator\ManifestValidator;
use Error;
use Exception;
use PDO;

/**
 * High-level orchestrator coordinating atomic platform file replacement, selective tier DB sync, health probe,
 * rollback, and audit logs.
 *
 * @phpstan-type UpdateExecutionResult array{
 *     success: bool, record_id: int, from_version: ?string, to_version: string,
 *     files_updated: int, files_deleted: int, schema_changes: int, duration_ms: int, backup_path: string,
 *     preserved_modified_files?: list<string>, release_overlay_cleaned?: int, gateway_config_updated?: bool
 * }
 */
final class UpdateManagerService
{
    private ?SubprocessHealthProbeService $healthProbe = null;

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
    ) {}

    public function withHealthProbe(SubprocessHealthProbeService $probe): self
    {
        $clone = clone $this;
        $clone->healthProbe = $probe;

        return $clone;
    }

    /** @return UpdateExecutionResult */
    public function update(
        string $zipPackagePath,
        ?callable $progress = null,
        ?string $signaturePath = null,
        array $auditContext = [],
    ): array {
        return $this->applyUpdate($zipPackagePath, $progress, $signaturePath, $auditContext);
    }

    /** @return UpdateExecutionResult */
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
                'operation_type'   => $staged['source_type'] !== '' ? $staged['source_type'] : 'manual_zip',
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
        $stateService = new UpdateStatePersistenceService(
            $this->projectRoot,
            $this->pdo,
            null,
            ($tierRaw !== '' ? AppTier::tryFromProfile($tierRaw) : null) ?? $this->targetTier
        );
        $activeTierName = $stateService->getActiveTier()->value;
        $snapshot = $stateService->createImmutableStagingSnapshot($zipPackagePath, $signaturePath);
        $immutableZip = $snapshot['zip'];
        $stagingDir = $this->projectRoot . '/storage/updates/staging_' . bin2hex(random_bytes(8));

        try {
            $this->verifyDetachedEnvelope($immutableZip, $snapshot['sig'], $report);
            $report('inspect', 'Validating update archive integrity, TUF envelope, and manifest...');
            $effectiveRing = (new KeyRingRotationService())->verifyEnvelopeAndRotateIfPresent(
                $immutableZip,
                $this->keyRing,
                $security,
                [KeyRingEntryDto::ROLE_RELEASE],
                null
            );
            $manifest = $stateService->readManifestFromZip($immutableZip);
            $report('validate', sprintf('Validating target %s on tier "%s"...', $manifest->version, $activeTierName));
            $currentVersion = $stateService->resolveCurrentVersion();
            $allowJump = !empty($auditContext['allow_unsupported_jump']);
            $this->assertManifestValid(
                $manifest, $currentVersion, $stateService->resolveCurrentEpoch(),
                $activeTierName, $effectiveRing, $allowJump
            );
            PostUpdateFinalizerService::verifyArchivePackageBindings($manifest, $immutableZip);
            KeyRingRotationService::persistRotatedRing(
                $this->keyRing, $effectiveRing, $this->resolveWritableKeyringPath()
            );
            $report('staging', 'Extracting update package to staging directory...');
            $fileOps->extractToStaging($immutableZip, $stagingDir);

            @ignore_user_abort(true);
            $lock = $this->maintenanceLock ?? new MaintenanceModeLockService($this->projectRoot);
            $lock->acquire($manifest->version);
            try {
                return $this->executeLockedMutation(
                    $manifest, $fileOps, $rollback, $stateService, $report, $executionLog, [
                        'zip' => $immutableZip, 'staging_dir' => $stagingDir, 'lock' => $lock,
                        'current_version' => $currentVersion, 'started_ns' => $startedNs,
                        'audit_context' => $auditContext,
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
     *     zip:string, staging_dir:string, lock:MaintenanceModeLockService,
     *     current_version:?string, started_ns:int, audit_context:array<string,mixed>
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
        [$immutableZip, $stagingDir, $lock, $currentVersion, $startedNs, $auditContext] = [
            $runCtx['zip'], $runCtx['staging_dir'], $runCtx['lock'],
            $runCtx['current_version'], $runCtx['started_ns'], $runCtx['audit_context'],
        ];
        $backupDir = $this->projectRoot . '/storage/backups';
        $previousManifest = $stateService->loadInstalledManifest();
        $tier = $stateService->getActiveTier();

        $report('backup', 'Creating safety snapshot and pre-update backup of modified files...');
        $backupPath = $rollback->createPreUpdateBackup($manifest, $backupDir, [], $previousManifest);
        $relOverlaySnap = ReleaseOverlayCleanupService::createBackupSnapshot(
            $this->projectRoot, $backupDir, $manifest->version
        );
        $lock->refreshHeartbeat();
        [$dbBackup, $sqlBackupPath] = PostUpdateFinalizerService::createSelectiveTierBackup(
            $this->pdo, $this->postUpdateFinalizer, $this->dbBackupService, $tier, $manifest->version,
            $backupDir, $report
        );

        $packageHash = hash_file('sha256', $immutableZip) ?: null;
        $packageSize = max(0, (int) (@filesize($immutableZip) ?: 0));
        $baseMeta = $this->buildAuditMetadata($manifest, $currentVersion, $packageSize, $backupPath, $auditContext);
        $updatedPaths = array_map(static fn(array $f): string => $f['target_path'], $manifest->filesAddOrUpdate);
        $hotfixMap = LocalCoreModificationGuard::resolveActiveHotfixFileMap($this->pdo, $tier);

        try {
            $lock->refreshHeartbeat();
            $report('files_apply', 'Applying atomic file additions, replacements, and deletions...');
            $filesReport = $fileOps->applyChanges($stagingDir, $manifest, $previousManifest, $hotfixMap);
            $preserved = $filesReport['preserved_modified'];
            if ($preserved !== []) {
                $report('preserve_custom', sprintf('Preserved %d locally modified file(s).', count($preserved)));
            }
            $cleanedRelease = ReleaseOverlayCleanupService::purgeReleaseOverlay($this->projectRoot);
            if ($cleanedRelease > 0) {
                $msg = sprintf('Purged %d temporary extensions/release file(s).', $cleanedRelease);
                $report('clean_release_overlay', $msg);
            }

            $lock->refreshHeartbeat();
            $finalizerRes = $this->postUpdateFinalizer?->finalize();
            $schemaChanges = $finalizerRes['schema_applied'] ?? 0;
            $gatewayUpdated = (bool) ($finalizerRes['gateway_config_updated'] ?? false);
            if ($gatewayUpdated) {
                $report('docker_gateway', 'Updated nginx-gateway.generated.conf; reload ammonly_ingress.');
            }
            if ((bool) ($finalizerRes['compose_stack_updated'] ?? false)) {
                $report('docker_compose', 'Updated docker-compose.generated.yml; recreate ingress and gotenberg.');
            }

            $lock->refreshHeartbeat();
            $report('self_test', 'Running isolated subprocess health probe before committing release...');
            ($this->healthProbe ?? new SubprocessHealthProbeService($this->projectRoot))
                ->assertSystemHealthy($tier, $updatedPaths);

            $report('completed', sprintf('System successfully updated to version %s.', $manifest->version));
            $durationMs = (int) round((hrtime(true) - $startedNs) / 1_000_000);
            $meta = [
                ...$baseMeta,
                'status' => 'installed', 'files_updated' => $filesReport['added_or_updated'],
                'files_deleted' => $filesReport['deleted'], 'schema_changes' => $schemaChanges,
                'preserved_modified_files' => $preserved, 'release_overlay_cleaned' => $cleanedRelease,
                'duration_ms' => $durationMs, 'execution_log' => $executionLog,
            ];
            $recordId = $stateService->persistVersionState(
                $manifest->version, $manifest->epoch, $packageHash, $stagingDir, $meta
            );
            PostUpdateFinalizerService::supersedeCoveredHotfixes($this->pdo, $manifest, $tier);
            $rollback->pruneOldBackups($backupDir, 3);
            $stateService->purgeCache();

            return [
                'success' => true, 'record_id' => $recordId, 'from_version' => $currentVersion,
                'to_version' => $manifest->version, 'files_updated' => $filesReport['added_or_updated'],
                'files_deleted' => $filesReport['deleted'], 'schema_changes' => $schemaChanges,
                'duration_ms' => $durationMs, 'backup_path' => $backupPath,
                'preserved_modified_files' => $preserved, 'release_overlay_cleaned' => $cleanedRelease,
                'gateway_config_updated' => $gatewayUpdated,
            ];
        } catch (Exception | Error $e) {
            $report('error', 'Update encountered an error: ' . $e->getMessage() . '. Triggering atomic rollback...');
            $rollbackError = $rollback->restoreUpdateSnapshot($backupPath, $stateService, $dbBackup, $sqlBackupPath);
            ReleaseOverlayCleanupService::restoreSnapshot($this->projectRoot, $relOverlaySnap);
            $durationMs = (int) round((hrtime(true) - $startedNs) / 1_000_000);
            $stateService->persistVersionState($manifest->version, $manifest->epoch, $packageHash, null, [
                ...$baseMeta, 'status' => 'rolled_back', 'duration_ms' => $durationMs, 'execution_log' => $executionLog,
            ]);
            if ($rollbackError !== null) {
                throw new UpdaterException(
                    sprintf(
                        'Update failed (%s) AND rollback failed (%s). Manual recovery required.',
                        $e->getMessage(),
                        $rollbackError
                    ),
                    0,
                    $e
                );
            }
            throw new UpdaterException('Update failed and was rolled back: ' . $e->getMessage(), 0, $e);
        }
    }

    private function assertManifestValid(
        UpdateManifestDto $manifest,
        ?string $currentVersion,
        int $currentEpoch,
        ?string $activeTier,
        ?KeyRingInterface $effectiveRing,
        bool $allowUnsupportedJump = false,
    ): void {
        if ($manifest->isHotfix()) {
            throw new UpdaterException('Hotfix packages must be installed via HotfixManagerService.');
        }
        $validator = $this->validator ?? new ManifestValidator(
            keyRing: $effectiveRing,
            policy: $this->policy,
            requireSignature: $this->requireSignature,
            allowUnsupportedJump: $allowUnsupportedJump
        );
        $errors = $validator->validate($manifest, $currentVersion, $currentEpoch, $activeTier, $allowUnsupportedJump);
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

        $isJump = $manifest->fromVersion !== null && $currentVersion !== null
            && trim($currentVersion) !== trim($manifest->fromVersion)
            && trim($currentVersion) !== trim($manifest->version);

        return [
            'from_version'       => $currentVersion,
            'operation_type'     => (string) ($auditContext['operation_type'] ?? 'cli_zip'),
            'package_filename'   => $auditContext['package_filename'] ?? null,
            'package_size_bytes' => $packageSize > 0 ? $packageSize : null,
            'signing_key_id'     => $signingKeyId,
            'backup_reference'   => basename($backupPath),
            'actor_id'           => $auditContext['actor_id'] ?? null,
            'applied_by'         => (string) ($auditContext['applied_by'] ?? 'system:update'),
            ...($isJump ? ['unsupported_version_jump' => true] : []),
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

    private function resolveWritableKeyringPath(): ?string
    {
        $path = $this->projectRoot . '/config/updater/keyring.json';

        return is_file($path) && is_writable($path) && is_writable(dirname($path)) ? $path : null;
    }
}
