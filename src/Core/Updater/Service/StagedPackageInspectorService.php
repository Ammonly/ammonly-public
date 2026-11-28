<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Contract\UpdatePolicyInterface;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use App\Core\Updater\Dto\StagedUpdatePreviewDto;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Validator\ManifestValidator;
use Exception;
use PDO;

/**
 * Performs non-destructive Step 1 inspection of manually uploaded ZIP update archives for a specific tier installation.
 *
 * @package App\Core\Updater\Service
 */
final readonly class StagedPackageInspectorService
{
    public function __construct(
        private string $projectRoot,
        private ?KeyRingInterface $keyRing = null,
        private ?PDO $pdo = null,
        private bool $requireSignature = true,
        private ?UpdatePolicyInterface $policy = null,
        private ?PreUpdateCheckService $preUpdateCheck = null,
        private ?DeclarativeSchemaSynchronizer $schemaSynchronizer = null,
        private ?ZipSecurityGuard $securityGuard = null,
        private ?AppTier $targetTier = null,
    ) {
    }

    /**
     * Stages and inspects an uploaded `.zip` file for the active installation tier without mutating live files or DB.
     *
     * @throws UpdaterException When the archive violates structural security invariants.
     */
    public function inspectUploadedArchive(
        string $uploadedZipPath,
        string $clientFilename,
        int $actorId,
        ?AppTier $explicitTier = null,
    ): StagedUpdatePreviewDto {
        $effectiveTier = $explicitTier
            ?? $this->targetTier
            ?? UpdateStatePersistenceService::detectInstalledTier($this->projectRoot);
        $stateService = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $effectiveTier);
        $security = $this->securityGuard ?? new ZipSecurityGuard();
        $staged = $stateService->stageUploadedZipForInspection($uploadedZipPath, $clientFilename, $actorId);

        try {
            $security->validateArchive($staged['zip']);
            $manifest = $stateService->readManifestFromZip($staged['zip']);
        } catch (Exception $e) {
            $stateService->cleanStagingForToken($staged['dir']);
            if ($e instanceof UpdaterException) {
                throw $e;
            }
            throw new UpdaterException('Invalid update archive: ' . $e->getMessage(), 0, $e);
        }

        $currentVersion = $stateService->resolveCurrentVersion()
            ?? SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;
        $currentEpoch = $stateService->resolveCurrentEpoch();

        $validator = new ManifestValidator(
            keyRing: $this->keyRing,
            policy: $this->policy,
            requireSignature: $this->requireSignature
        );
        $validationErrors = $validator->validate($manifest, $currentVersion, $currentEpoch, $effectiveTier->value);

        $checker = $this->preUpdateCheck ?? $this->createDefaultPreUpdateChecker($manifest, $staged['size_bytes']);
        $envReport = $checker->checkEnvironment();
        if (!$envReport['passed']) {
            $validationErrors[] = 'One or more pre-update server environment checks failed.';
        }

        $rawHash = is_file($staged['zip']) ? hash_file('sha256', $staged['zip']) : false;
        $packageSha256 = is_string($rawHash) ? $rawHash : '';
        if ($validationErrors !== []) {
            $stateService->cleanStagingForToken($staged['dir']);
        }

        $fileOps = new FileOperationsService($this->projectRoot, $security);
        $prevManifest = $stateService->loadInstalledManifest();
        $orphaned = $prevManifest !== null ? $fileOps->computeOrphanedFiles($manifest, $prevManifest) : [];
        $deleteCount = count(array_unique(array_merge($manifest->filesDelete, $orphaned)));

        return new StagedUpdatePreviewDto(
            stagingToken: $validationErrors === [] ? $staged['token'] : '',
            activeTier: $effectiveTier->value,
            manifestTargetTier: $manifest->targetTier,
            packageFilename: $staged['filename'],
            packageSizeBytes: $staged['size_bytes'],
            packageSha256: $packageSha256,
            currentVersion: $currentVersion,
            targetVersion: $manifest->version,
            requiredFromVersion: $manifest->fromVersion,
            targetEpoch: $manifest->epoch,
            releaseDate: $manifest->releaseDate,
            phpMin: $manifest->phpMin,
            signingKeyId: $this->resolvePrimarySigningKeyId($manifest),
            filesToUpdateCount: count($manifest->filesAddOrUpdate),
            filesToDeleteCount: $deleteCount,
            schemaChangesCount: $this->estimateSchemaChangesCount(),
            readyToInstall: $validationErrors === [],
            validationErrors: $validationErrors,
            environmentReport: $envReport,
            expiresAt: $staged['expires_at'],
        );
    }

    private function resolvePrimarySigningKeyId(UpdateManifestDto $manifest): ?string
    {
        foreach ($manifest->signatures as $sig) {
            if (trim($sig->keyId) !== '') {
                return trim($sig->keyId);
            }
        }

        return null;
    }

    private function estimateSchemaChangesCount(): int
    {
        $sync = $this->schemaSynchronizer
            ?? ($this->pdo !== null ? new DeclarativeSchemaSynchronizer($this->pdo, $this->projectRoot) : null);
        if ($sync === null) {
            return 0;
        }

        try {
            return count($sync->check());
        } catch (Exception $e) {
            error_log('[StagedPackageInspector] Schema check skipped: ' . $e->getMessage());
            return 0;
        }
    }

    private function createDefaultPreUpdateChecker(
        UpdateManifestDto $manifest,
        int $archiveSizeBytes = 0,
    ): PreUpdateCheckService {
        $needsSodium = extension_loaded('sodium')
            || in_array('sodium', $manifest->requiredExtensions, true)
            || array_any($manifest->signatures, static fn($s): bool => strtolower($s->algorithm) === 'ed25519');
        $exts = $needsSodium
            ? ['pdo', 'pdo_mysql', 'json', 'mbstring', 'openssl', 'sodium', 'zip']
            : ['pdo', 'pdo_mysql', 'json', 'mbstring', 'openssl', 'zip'];

        return new PreUpdateCheckService(
            projectRoot: $this->projectRoot,
            minPhpVersion: $manifest->phpMin,
            requiredExtensions: $exts,
            pdo: $this->pdo,
            archiveSizeBytes: $archiveSizeBytes
        );
    }
}
