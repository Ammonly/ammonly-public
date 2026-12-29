<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Contract\UpdatePolicyInterface;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;
use App\Core\Updater\Dto\StagedUpdatePreviewDto;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\KeyRing\KeyRingRotationService;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Validator\ManifestValidator;
use Exception;
use PDO;
use Yiisoft\Files\FileHelper;
use ZipArchive;

/**
 * Performs non-destructive Step 1 inspection of manually uploaded or HTTPS-fetched ZIP update archives.
 *
 * Verifies pre-parser PKZIP EOCD envelope, TUF keyring rotation preview, dynamic disk space requirements,
 * and true SQL schema drift extracted directly from `.sql` files inside the candidate `.zip`.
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
     * Stages and inspects an archive for the active installation tier without mutating live files or DB.
     *
     * @throws UpdaterException When the archive violates structural or cryptographic envelope invariants.
     */
    public function inspectUploadedArchive(
        string $uploadedZipPath,
        string $clientFilename,
        int $actorId,
        ?AppTier $explicitTier = null,
        string $sourceType = 'manual_zip',
        ?string $sourceReference = null,
    ): StagedUpdatePreviewDto {
        $effectiveTier = $explicitTier
            ?? $this->targetTier
            ?? UpdateStatePersistenceService::detectInstalledTier($this->projectRoot);
        $stateService = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $effectiveTier);
        $security = $this->securityGuard ?? new ZipSecurityGuard();
        $staged = $stateService->stageUploadedZipForInspection(
            $uploadedZipPath,
            $clientFilename,
            $actorId,
            UpdateStatePersistenceService::DEFAULT_STAGING_TTL_SECONDS,
            $sourceType,
            $sourceReference,
            UpdateStatePersistenceService::KIND_RELEASE
        );

        try {
            $effectiveRing = (new KeyRingRotationService())->verifyEnvelopeAndRotateIfPresent(
                $staged['zip'],
                $this->keyRing,
                $security,
                [KeyRingEntryDto::ROLE_RELEASE],
                null,
                $this->requireSignature
            );
            $manifest = $stateService->readManifestFromZip($staged['zip']);
            $uncompressedBytes = $this->sumArchiveUncompressedBytes($staged['zip']);
        } catch (Exception $e) {
            $stateService->cleanStagingForToken($staged['dir']);
            if ($e instanceof UpdaterException) {
                throw $e;
            }
            throw new UpdaterException('Invalid update archive: ' . $e->getMessage(), 0, $e);
        }

        $currentVersion = $stateService->resolveCurrentVersion();
        $currentEpoch = $stateService->resolveCurrentEpoch();

        $validator = new ManifestValidator(
            keyRing: $effectiveRing,
            policy: $this->policy,
            requireSignature: $this->requireSignature
        );
        $validationErrors = $manifest->isHotfix()
            ? ['Hotfix packages do not carry a system version and must be installed via the Manual Hotfixes tab.']
            : [];
        if ($currentVersion === null || trim($currentVersion) === '') {
            $validationErrors[] = 'Currently installed system version could not be determined (anti-downgrade guard).';
        }
        $validationErrors = [...$validationErrors, ...$validator->validate(
            $manifest,
            $currentVersion,
            $currentEpoch,
            $effectiveTier->value,
            null,
            $stateService->resolveActiveHotfixIds()
        )];

        $requiredDiskBytes = PreUpdateCheckService::computeRequiredDiskBytes($staged['size_bytes'], $uncompressedBytes);
        $checker = $this->preUpdateCheck
            ?? $this->createDefaultPreUpdateChecker($manifest, $requiredDiskBytes, $staged['size_bytes']);
        $envReport = $checker->checkEnvironment();
        if (!$envReport['passed']) {
            $validationErrors[] = 'One or more pre-update server environment checks failed.';
            if ($this->hasReadOnlyCodeMountCheck($envReport['checks'])) {
                $validationErrors[] = 'Read-only container code mounts detected; finalize code apply on the host via '
                    . './install.sh --package=' . $staged['filename'] . '.';
            }
        }

        $schemaChanges = $this->estimateSchemaChangesCount($staged['zip'], $manifest, $staged['dir']);
        $previousManifest = $stateService->loadInstalledManifest();
        $hotfixMap = LocalCoreModificationGuard::resolveActiveHotfixFileMap($this->pdo, $effectiveTier);
        $preservedModified = (new LocalCoreModificationGuard($this->projectRoot, $security))
            ->detectConflicts($manifest, $previousManifest, $hotfixMap);
        $releaseOverlayFiles = ReleaseOverlayCleanupService::listPendingFiles($this->projectRoot);
        $rawHash = is_file($staged['zip']) ? hash_file('sha256', $staged['zip']) : false;
        $packageSha256 = is_string($rawHash) ? $rawHash : '';
        if ($validationErrors !== []) {
            $stateService->cleanStagingForToken($staged['dir']);
        }

        $effectiveUpdateItems = array_filter(
            $manifest->filesAddOrUpdate,
            static fn(array $f): bool => !ZipSecurityGuard::isBootstrapSkeletonEntry($f['target_path'])
                && !ZipSecurityGuard::isProtectedRuntimePath($f['target_path'])
        );
        $orphans = $previousManifest !== null
            ? (new FileOperationsService($this->projectRoot, $security))
                ->computeOrphanedFiles($manifest, $previousManifest)
            : [];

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
            filesToUpdateCount: count($effectiveUpdateItems),
            filesToDeleteCount: count(array_unique([...$manifest->filesDelete, ...$orphans])),
            schemaChangesCount: $schemaChanges,
            readyToInstall: $validationErrors === [],
            validationErrors: $validationErrors,
            environmentReport: $envReport,
            expiresAt: $staged['expires_at'],
            preservedModifiedFiles: $preservedModified,
            releaseOverlayFilesToClean: $releaseOverlayFiles,
            minUpgradeVersion: $manifest->minUpgradeVersion,
        );
    }

    private function sumArchiveUncompressedBytes(string $zipPath): int
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return 0;
        }
        $total = 0;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (is_array($stat) && isset($stat['size'])) {
                    $total += max(0, (int) $stat['size']);
                }
            }
        } finally {
            $zip->close();
        }

        return $total;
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

    private function estimateSchemaChangesCount(
        string $zipPath,
        UpdateManifestDto $manifest,
        string $stagedDir,
    ): int {
        if ($this->schemaSynchronizer !== null) {
            return $this->runInjectedSchemaCheck($this->schemaSynchronizer);
        }
        if ($this->pdo === null) {
            return 0;
        }

        $sqlPreviewDir = $stagedDir . '/sql_preview';
        $driftCount = 0;
        try {
            $effectiveSqlFiles = $this->buildOverlaySqlFileList($zipPath, $manifest, $sqlPreviewDir);
            $sync = new DeclarativeSchemaSynchronizer(
                $this->pdo,
                $this->projectRoot,
                explicitSqlFiles: $effectiveSqlFiles
            );
            $driftCount = count($sync->check());
        } catch (Exception $e) {
            error_log('[StagedPackageInspector] ZIP SQL preview skipped: ' . $e->getMessage());
        } finally {
            if (is_dir($sqlPreviewDir)) {
                FileHelper::removeDirectory($sqlPreviewDir);
            }
        }

        return $driftCount;
    }

    private function runInjectedSchemaCheck(DeclarativeSchemaSynchronizer $sync): int
    {
        try {
            return count($sync->check());
        } catch (Exception $e) {
            error_log('[StagedPackageInspector] Schema check skipped: ' . $e->getMessage());

            return 0;
        }
    }

    /** @return list<string> */
    private function buildOverlaySqlFileList(
        string $zipPath,
        UpdateManifestDto $manifest,
        string $sqlPreviewDir,
    ): array {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $baseFiles = $this->pdo !== null
            ? (new DeclarativeSchemaSynchronizer($this->pdo, $this->projectRoot))->discoverCanonicalSqlFiles()
            : [];
        $deletedRel = array_fill_keys(
            array_map(static fn (string $p): string => ltrim(str_replace('\\', '/', $p), '/'), $manifest->filesDelete),
            true
        );

        /** @var array<string, string> $byRelPath */
        $byRelPath = [];
        foreach ($baseFiles as $absFile) {
            $normAbs = str_replace('\\', '/', $absFile);
            $rel = str_starts_with($normAbs, $root . '/') ? substr($normAbs, strlen($root) + 1) : $normAbs;
            if (!isset($deletedRel[$rel])) {
                $byRelPath[$rel] = $absFile;
            }
        }

        foreach ($this->extractCanonicalSqlFromZip($zipPath, $manifest, $sqlPreviewDir) as $rel => $previewAbs) {
            $byRelPath[$rel] = $previewAbs;
        }

        $merged = array_values($byRelPath);
        sort($merged);

        return $merged;
    }

    /** @return array<string, string> */
    private function extractCanonicalSqlFromZip(
        string $zipPath,
        UpdateManifestDto $manifest,
        string $sqlPreviewDir,
    ): array {
        $sqlTargets = [];
        foreach ($manifest->filesAddOrUpdate as $item) {
            $rel = ltrim(str_replace('\\', '/', $item['target_path']), '/');
            if (str_ends_with(strtolower($rel), '.sql')) {
                $sqlTargets[] = $rel;
            }
        }
        if ($sqlTargets === []) {
            return [];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            return [];
        }
        FileHelper::ensureDirectory($sqlPreviewDir, 0700);
        $extracted = [];
        try {
            foreach ($sqlTargets as $idx => $rel) {
                $raw = $zip->getFromName($rel);
                if ($raw === false) {
                    $raw = $zip->getFromName('ammonly/' . $rel);
                }
                if (is_string($raw) && $this->isCanonicalDdlSql($rel, $raw)) {
                    $dest = $sqlPreviewDir . '/preview_' . $idx . '_' . basename($rel);
                    file_put_contents($dest, $raw);
                    $extracted[$rel] = $dest;
                }
            }
        } finally {
            $zip->close();
        }

        return $extracted;
    }

    private function isCanonicalDdlSql(string $relPath, string $sqlContents): bool
    {
        if (
            preg_match('#\Aprofiles/[^/]+/sql/(?:01_[^/]*|[^/]*schema[^/]*)\.sql\z#i', $relPath) === 1
            || preg_match('#\Asrc/Core/[^/]+/Infrastructure/Sql/[^/]+\.sql\z#i', $relPath) === 1
        ) {
            return true;
        }

        $hasDdlMarker = str_contains(strtolower(basename($relPath)), 'schema')
            || stripos($sqlContents, 'CREATE TABLE') !== false;

        return preg_match('#\Asrc/Modules/.+/Infrastructure/Sql/[^/]+\.sql\z#i', $relPath) === 1 && $hasDdlMarker;
    }

    private function createDefaultPreUpdateChecker(
        UpdateManifestDto $manifest,
        int $requiredDiskBytes,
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
            minFreeDiskBytes: $requiredDiskBytes,
            pdo: $this->pdo,
            archiveSizeBytes: $archiveSizeBytes
        );
    }

    /** @param list<array{name: string, passed: bool, current: string, required: string}> $checks */
    private function hasReadOnlyCodeMountCheck(array $checks): bool
    {
        foreach ($checks as $check) {
            if (
                in_array($check['name'], ['writable_src', 'writable_public', 'writable_bin', 'writable_vendor'], true)
                && !$check['passed']
                && $check['current'] === 'read-only'
            ) {
                return true;
            }
        }

        return false;
    }
}
