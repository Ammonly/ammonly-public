<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\ZipSecurityGuard;
use Error;
use Exception;
use Yiisoft\Files\FileHelper;
use ZipArchive;

/**
 * Service managing pre-update file backups and rollback execution upon update failure.
 *
 * @package App\Core\Updater\Service
 */
final class RollbackService
{
    private const string ROLLBACK_MANIFEST_FILE = 'rollback_manifest.json';

    /**
     * RollbackService constructor.
     *
     * @param string $projectRoot Absolute path to application root.
     * @param ZipSecurityGuard $securityGuard Path security guard.
     */
    public function __construct(
        private readonly string $projectRoot,
        private readonly ZipSecurityGuard $securityGuard = new ZipSecurityGuard(),
    ) {
    }

    /**
     * Creates a rollback backup ZIP archive containing all files targeted for modification or deletion,
     * plus tracking newly introduced files (including manifest delta vs previousManifest) for removal on rollback.
     *
     * @param UpdateManifestDto $manifest Manifest describing update changes.
     * @param string $backupDir Directory where backup ZIP will be saved.
     * @param list<string> $extraFilesToDelete Additional orphaned files scheduled for deletion.
     * @param UpdateManifestDto|null $previousManifest Optional previously installed manifest for delta tracking.
     * @return string Path to the generated backup ZIP file.
     * @throws UpdaterException If backup archive cannot be written.
     */
    public function createPreUpdateBackup(
        UpdateManifestDto $manifest,
        string $backupDir,
        array $extraFilesToDelete = [],
        ?UpdateManifestDto $previousManifest = null,
    ): string {
        AtomicFileWriter::ensureSafeDirectory($backupDir, 0700);

        $backupFileName = sprintf(
            'pre_update_backup_%s_%s_%s.zip',
            preg_replace('/[^0-9A-Za-z._-]/', '_', $manifest->version),
            date('YmdHis'),
            bin2hex(random_bytes(4))
        );
        $backupPath = rtrim($backupDir, '/\\') . '/' . $backupFileName;
        AtomicFileWriter::createPrivateFile($backupPath, 0600);

        $previousUmask = umask(0077);
        $zip = new ZipArchive();
        $zipOpen = false;
        try {
            if ($zip->open($backupPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new UpdaterException(sprintf('Failed to create rollback backup archive at: %s', $backupPath));
            }
            $zipOpen = true;

            $uniqueFiles = $this->collectBackupTargets($manifest, $extraFilesToDelete);
            [$backedUpCount, $backedUpSet] = $this->addFilesToBackupArchive($zip, $uniqueFiles);

            $metaData = [
                'version' => $manifest->version,
                'created_at' => date('c'),
                'backed_up_count' => $backedUpCount,
                'files_to_remove_on_rollback' => $this->identifyNewFiles($manifest, $previousManifest, $backedUpSet),
            ];

            $metaJson = (string) json_encode($metaData, JSON_PRETTY_PRINT);
            if ($zip->addFromString(self::ROLLBACK_MANIFEST_FILE, $metaJson) !== true) {
                throw new UpdaterException('Failed to append rollback metadata manifest to backup archive.');
            }
            $zipOpen = false;
            if ($zip->close() !== true) {
                throw new UpdaterException(sprintf('Failed to finalize rollback backup archive: %s', $backupPath));
            }
        } catch (UpdaterException $e) {
            if ($zipOpen) {
                $zip->close();
            }
            AtomicFileWriter::unlinkQuietly($backupPath);
            throw $e;
        } finally {
            umask($previousUmask);
        }

        AtomicFileWriter::invokeFilesystem(static fn (): bool => chmod($backupPath, 0600));

        return $backupPath;
    }

    /**
     * Restores files from backup archive and cleans up newly introduced files so zero orphan files remain.
     *
     * @param string $backupPath Path to the pre-update backup ZIP.
     * @throws UpdaterException If archive cannot be opened or read.
     */
    public function restoreFromBackup(string $backupPath): void
    {
        if (is_link($backupPath) || !file_exists($backupPath) || !is_readable($backupPath)) {
            throw new UpdaterException(sprintf('Rollback backup archive not found: %s', $backupPath));
        }

        $zip = new ZipArchive();
        if ($zip->open($backupPath, ZipArchive::RDONLY) !== true) {
            throw new UpdaterException(sprintf('Failed to open rollback archive: %s', $backupPath));
        }

        $newFilesToRemove = [];
        try {
            $metaJson = $zip->getFromName(self::ROLLBACK_MANIFEST_FILE);
            if (is_string($metaJson) && trim($metaJson) !== '') {
                /** @var array{files_to_remove_on_rollback?: list<string>}|null $decoded */
                $decoded = json_decode($metaJson, true);
                if (is_array($decoded) && isset($decoded['files_to_remove_on_rollback'])) {
                    $newFilesToRemove = $decoded['files_to_remove_on_rollback'];
                }
            }

            $this->restoreArchiveEntries($zip);
        } finally {
            $zip->close();
        }

        $this->removeRollbackNewFiles($newFilesToRemove);
    }

    public function restoreUpdateSnapshot(
        string $backupPath,
        UpdateStatePersistenceService $stateService,
        ?DatabaseBackupService $dbBackup = null,
        ?string $sqlBackupPath = null,
    ): ?string {
        try {
            $this->restoreFromBackup($backupPath);
            if ($dbBackup !== null && $sqlBackupPath !== null && is_file($sqlBackupPath)) {
                $dbBackup->restoreBackup($sqlBackupPath);
            }
            $stateService->purgeCache();

            return null;
        } catch (Exception | Error $rollbackException) {
            error_log('Critical: Rollback execution failed: ' . $rollbackException->getMessage());

            return $rollbackException->getMessage();
        }
    }

    /**
     * @param list<string> $extraFilesToDelete
     * @return list<string>
     */
    private function collectBackupTargets(UpdateManifestDto $manifest, array $extraFilesToDelete): array
    {
        $filesToBackup = [];
        foreach ($manifest->filesAddOrUpdate as $item) {
            if (!ZipSecurityGuard::isProtectedRuntimePath($item['target_path'])) {
                $filesToBackup[] = $item['target_path'];
            }
        }
        foreach ($manifest->filesDelete as $delPath) {
            if (!ZipSecurityGuard::isProtectedRuntimePath($delPath)) {
                $filesToBackup[] = $delPath;
            }
        }
        foreach ($extraFilesToDelete as $extraDelPath) {
            if (!ZipSecurityGuard::isProtectedRuntimePath($extraDelPath)) {
                $filesToBackup[] = $extraDelPath;
            }
        }

        return array_values(array_unique($filesToBackup));
    }

    /**
     * @param list<string> $uniqueFiles
     * @return array{0: int, 1: array<string, bool>}
     * @throws UpdaterException
     */
    private function addFilesToBackupArchive(ZipArchive $zip, array $uniqueFiles): array
    {
        $backedUpCount = 0;
        /** @var array<string, bool> $backedUpSet */
        $backedUpSet = [];

        foreach ($uniqueFiles as $relPath) {
            $absPath = $this->securityGuard->assertSafePath($this->projectRoot, $relPath);
            if (!is_link($absPath) && file_exists($absPath) && is_file($absPath)) {
                $normRel = ltrim(str_replace('\\', '/', $relPath), '/');
                if ($zip->addFile($absPath, $normRel) !== true) {
                    throw new UpdaterException(sprintf('Failed to add file to rollback backup archive: %s', $relPath));
                }
                $backedUpSet[$normRel] = true;
                $backedUpCount++;
            }
        }

        return [$backedUpCount, $backedUpSet];
    }

    private function restoreArchiveEntries(ZipArchive $zip): void
    {
        $numFiles = $zip->numFiles;
        $maxTotalBytes = $this->securityGuard->getMaxTotalUncompressedBytes();
        $restoredBytes = 0;

        for ($i = 0; $i < $numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if ($entry === false) {
                throw new UpdaterException(sprintf('Unable to inspect rollback archive entry at index %d.', $i));
            }
            $entryName = $entry['name'];
            if ($entryName === self::ROLLBACK_MANIFEST_FILE) {
                continue;
            }

            $this->securityGuard->assertSafeEntryName($entryName);
            $this->securityGuard->assertNotSymlinkEntry($zip, $i, $entryName);

            if (str_ends_with(str_replace('\\', '/', $entryName), '/')) {
                continue;
            }

            $destPath = $this->securityGuard->assertSafePath($this->projectRoot, $entryName);
            if (is_link($destPath)) {
                throw new UpdaterException(sprintf('Refusing to restore backup over symlink: %s', $entryName));
            }

            $stream = $zip->getStreamIndex($i);
            if ($stream === false) {
                throw new UpdaterException(sprintf('Failed to open rollback stream for entry: %s', $entryName));
            }

            $remaining = max(0, $maxTotalBytes - $restoredBytes);
            $expectedSize = isset($entry['size']) ? (int) $entry['size'] : null;
            $expectedCrc32 = isset($entry['crc']) ? (int) $entry['crc'] : null;
            try {
                $restoredBytes += AtomicFileWriter::copyStreamAtomically(
                    $stream,
                    $destPath,
                    $remaining,
                    0644,
                    $expectedSize,
                    $expectedCrc32
                );
            } finally {
                fclose($stream);
            }
        }
    }

    /** @param list<string> $newFilesToRemove */
    private function removeRollbackNewFiles(array $newFilesToRemove): void
    {
        foreach ($newFilesToRemove as $newFile) {
            $absPath = $this->securityGuard->assertSafePath($this->projectRoot, $newFile);
            if (is_link($absPath)) {
                throw new UpdaterException(sprintf('Refusing to unlink symlink during rollback: %s', $newFile));
            }
            if (file_exists($absPath) && is_file($absPath)) {
                FileHelper::unlink($absPath);
            }
        }
    }

    /**
     * Identifies newly added files (absent before update, or added in $manifest minus $previousManifest
     * and not present in pre-update backup) so rollback removes every newly added file.
     *
     * @param array<string, bool> $backedUpSet
     * @return list<string>
     */
    private function identifyNewFiles(
        UpdateManifestDto $manifest,
        ?UpdateManifestDto $previousManifest,
        array $backedUpSet,
    ): array {
        /** @var array<string, bool> $previousPaths */
        $previousPaths = [];
        if ($previousManifest !== null) {
            foreach ($previousManifest->filesAddOrUpdate as $prevItem) {
                $normPrev = ltrim(str_replace('\\', '/', $prevItem['target_path']), '/');
                if ($normPrev !== '') {
                    $previousPaths[$normPrev] = true;
                }
            }
        }

        /** @var array<string, bool> $newFiles */
        $newFiles = [];
        foreach ($manifest->filesAddOrUpdate as $item) {
            $relPath = $item['target_path'];
            $normRel = ltrim(str_replace('\\', '/', $relPath), '/');
            if ($normRel === '' || ZipSecurityGuard::isProtectedRuntimePath($normRel)) {
                continue;
            }

            $absPath = $this->securityGuard->assertSafePath($this->projectRoot, $normRel);
            $absentOnDisk = !file_exists($absPath);
            $addedSincePrevious = $previousManifest !== null
                && !isset($previousPaths[$normRel])
                && !isset($backedUpSet[$normRel]);

            if ($absentOnDisk || $addedSincePrevious) {
                $newFiles[$normRel] = true;
            }
        }

        return array_keys($newFiles);
    }

    /**
     * Retains at most `$maxKeep` most recent file and SQL backup archives in `$backupDir`, deleting older ones.
     */
    public function pruneOldBackups(string $backupDir, int $maxKeep = 3): int
    {
        if ($maxKeep < 1 || is_link($backupDir) || !is_dir($backupDir)) {
            return 0;
        }
        $deleted = 0;
        foreach (['pre_update_backup_*.zip', 'db_backup_*.sql'] as $pattern) {
            $deleted += $this->pruneMatchingFamily(rtrim($backupDir, '/\\') . '/' . $pattern, $maxKeep);
        }

        return $deleted;
    }

    private function pruneMatchingFamily(string $globPattern, int $maxKeep): int
    {
        $matches = glob($globPattern) ?: [];
        $candidates = [];
        foreach ($matches as $path) {
            if (!is_link($path) && is_file($path)) {
                $candidates[] = ['path' => $path, 'mtime' => (int) (@filemtime($path) ?: 0)];
            }
        }
        if (count($candidates) <= $maxKeep) {
            return 0;
        }
        usort(
            $candidates,
            static fn(array $a, array $b): int => ($b['mtime'] <=> $a['mtime']) ?: strcmp($b['path'], $a['path'])
        );

        $removed = 0;
        foreach (array_slice($candidates, $maxKeep) as $old) {
            AtomicFileWriter::unlinkQuietly($old['path']);
            if (!file_exists($old['path'])) {
                $removed++;
            }
        }

        return $removed;
    }
}
