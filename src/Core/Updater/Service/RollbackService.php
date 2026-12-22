<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\ZipSecurityGuard;
use Error, Exception, ZipArchive;
use Yiisoft\Files\FileHelper;

/** Service managing pre-update file backups and rollback execution upon update failure. */
final class RollbackService
{
    private const string ROLLBACK_MANIFEST_FILE = 'rollback_manifest.json';
    private const string REL_LIVE_KEYRING = 'config/updater/keyring.json';
    private const string REL_ROOT_MANIFEST = 'manifest.json';

    public function __construct(
        private readonly string $projectRoot,
        private readonly ZipSecurityGuard $securityGuard = new ZipSecurityGuard(),
    ) {}

    /** @param list<string> $extraFilesToDelete @throws UpdaterException */
    public function createPreUpdateBackup(
        UpdateManifestDto $manifest, string $backupDir,
        array $extraFilesToDelete = [], ?UpdateManifestDto $previousManifest = null,
    ): string {
        AtomicFileWriter::ensureSafeDirectory($backupDir, 0700);
        $safeVer = preg_replace('/[^0-9A-Za-z._-]/', '_', $manifest->version);
        $backupFileName = sprintf('pre_update_backup_%s_%s_%s.zip', $safeVer, date('YmdHis'), bin2hex(random_bytes(4)));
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
            $keyringSha = $this->backupLiveKeyringIfPresent($zip, $backedUpCount);
            $metaJson = (string) json_encode([
                'version' => $manifest->version, 'created_at' => date('c'),
                'backed_up_count' => $backedUpCount, 'keyring_sha256' => $keyringSha,
                'files_to_remove_on_rollback' => $this->identifyNewFiles($manifest, $previousManifest, $backedUpSet),
            ], JSON_PRETTY_PRINT);
            if ($zip->addFromString(self::ROLLBACK_MANIFEST_FILE, $metaJson) !== true) {
                throw new UpdaterException('Failed to append rollback metadata manifest to backup archive.');
            }
            $zipOpen = false;
            if ($zip->close() !== true) {
                throw new UpdaterException(sprintf('Failed to finalize rollback backup archive: %s', $backupPath));
            }
        } catch (UpdaterException $e) {
            if ($zipOpen) { $zip->close(); }
            AtomicFileWriter::unlinkQuietly($backupPath);
            throw $e;
        } finally {
            umask($previousUmask);
        }
        AtomicFileWriter::invokeFilesystem(static fn (): bool => chmod($backupPath, 0600));

        return $backupPath;
    }

    /** @throws UpdaterException */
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
        $keyringSha = null;
        $hasMeta = false;
        try {
            [$hasMeta, $newFilesToRemove, $keyringSha] = $this->readRollbackManifestMeta($zip);
            $this->restoreArchiveEntries($zip, $keyringSha);
        } finally {
            $zip->close();
        }

        $this->removeRollbackNewFiles($newFilesToRemove);
        if ($hasMeta && $keyringSha === null) {
            $this->removeNewlyCreatedLiveKeyringIfPresent();
        }
    }

    /** @return array{0: bool, 1: list<string>, 2: ?string} */
    private function readRollbackManifestMeta(ZipArchive $zip): array
    {
        $metaJson = $zip->getFromName(self::ROLLBACK_MANIFEST_FILE);
        $decoded = (is_string($metaJson) && trim($metaJson) !== '') ? json_decode($metaJson, true) : null;
        if (!is_array($decoded)) {
            return [false, [], null];
        }
        /** @var list<string> $filesToRemove */
        $filesToRemove = is_array($decoded['files_to_remove_on_rollback'] ?? null)
            ? $decoded['files_to_remove_on_rollback'] : [];
        $keyringSha = is_string($decoded['keyring_sha256'] ?? null) ? $decoded['keyring_sha256'] : null;

        return [true, $filesToRemove, $keyringSha];
    }

    public function restoreUpdateSnapshot(
        string $backupPath, UpdateStatePersistenceService $stateService,
        ?DatabaseBackupService $dbBackup = null, ?string $sqlBackupPath = null,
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

    /** @param list<string> $extraFilesToDelete @return list<string> */
    private function collectBackupTargets(UpdateManifestDto $manifest, array $extraFilesToDelete): array
    {
        $candidates = [
            self::REL_ROOT_MANIFEST,
            ...array_map(static fn(array $i): string => $i['target_path'], $manifest->filesAddOrUpdate),
            ...$manifest->filesDelete,
            ...$extraFilesToDelete,
        ];

        $allowTrans = $manifest->isHotfix();
        return array_values(array_unique(array_filter(
            $candidates,
            static fn(string $p): bool => !ZipSecurityGuard::isProtectedRuntimePath($p)
                || ($allowTrans && ZipSecurityGuard::isEphemeralHotfixTransitionPath($p))
        )));
    }

    /** @param list<string> $uniqueFiles @return array{0: int, 1: array<string, bool>} */
    private function addFilesToBackupArchive(ZipArchive $zip, array $uniqueFiles): array
    {
        $backedUpCount = 0;
        /** @var array<string, bool> $backedUpSet */
        $backedUpSet = [];

        foreach ($uniqueFiles as $relPath) {
            $allowTrans = ZipSecurityGuard::isEphemeralHotfixTransitionPath($relPath);
            $absPath = $this->securityGuard->assertSafePath($this->projectRoot, $relPath, $allowTrans);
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

    private function backupLiveKeyringIfPresent(ZipArchive $zip, int &$backedUpCount): ?string
    {
        $absPath = $this->resolveSafeLiveKeyringPath();
        if (!is_file($absPath) || !is_readable($absPath)) {
            return null;
        }
        if ($zip->addFile($absPath, self::REL_LIVE_KEYRING) !== true) {
            throw new UpdaterException('Failed to add live updater keyring to rollback backup archive.');
        }
        $backedUpCount++;
        $sha = hash_file('sha256', $absPath);

        return is_string($sha) ? strtolower($sha) : null;
    }

    private function resolveSafeLiveKeyringPath(): string
    {
        $updaterDir = $this->securityGuard->assertSafePath($this->projectRoot, 'config/updater');
        $keyringPath = $updaterDir . '/keyring.json';
        if (is_link($keyringPath)) {
            throw new UpdaterException('Refusing to operate on symlinked config/updater/keyring.json.');
        }

        return $keyringPath;
    }

    private function removeNewlyCreatedLiveKeyringIfPresent(): void
    {
        $absPath = $this->resolveSafeLiveKeyringPath();
        if (is_file($absPath)) {
            FileHelper::unlink($absPath);
        }
    }

    private function restoreArchiveEntries(ZipArchive $zip, ?string $expectedKeyringSha = null): void
    {
        $numFiles = $zip->numFiles;
        $maxTotalBytes = $this->securityGuard->getMaxTotalUncompressedBytes();
        $restoredBytes = 0;

        for ($i = 0; $i < $numFiles; $i++) {
            $entry = $zip->statIndex($i);
            if ($entry === false) {
                throw new UpdaterException(sprintf('Unable to inspect rollback archive entry at index %d.', $i));
            }
            $destPath = $this->resolveRestorableEntryDestination($zip, $i, $entry['name'], $expectedKeyringSha);
            if ($destPath === null) {
                continue;
            }
            $stream = $zip->getStreamIndex($i);
            if ($stream === false) {
                throw new UpdaterException(sprintf('Failed to open rollback stream for entry: %s', $entry['name']));
            }
            $remaining = max(0, $maxTotalBytes - $restoredBytes);
            $expectedSize = isset($entry['size']) ? (int) $entry['size'] : null;
            $expectedCrc32 = isset($entry['crc']) ? (int) $entry['crc'] : null;
            $mode = self::resolveRestoredFileMode($entry['name'], $destPath);
            try {
                $restoredBytes += AtomicFileWriter::copyStreamAtomically(
                    $stream, $destPath, $remaining, $mode, $expectedSize, $expectedCrc32
                );
            } finally {
                fclose($stream);
            }
        }
    }

    private static function resolveRestoredFileMode(string $entryName, string $destPath): int
    {
        $norm = ltrim(str_replace('\\', '/', $entryName), '/');
        $existingPerms = is_file($destPath)
            ? (int) AtomicFileWriter::invokeFilesystem(static fn(): int|false => fileperms($destPath))
            : 0;
        $isExec = $norm === 'install.sh'
            || (str_starts_with($norm, 'bin/') && !str_ends_with($norm, '.php'))
            || ($existingPerms & 0111) !== 0;

        return $isExec ? 0755 : 0644;
    }

    private function resolveRestorableEntryDestination(
        ZipArchive $zip, int $index, string $entryName, ?string $expectedKeyringSha
    ): ?string {
        if ($entryName === self::ROLLBACK_MANIFEST_FILE) {
            return null;
        }
        $normName = str_replace('\\', '/', $entryName);
        $isLiveKeyring = $normName === self::REL_LIVE_KEYRING;
        $allowTrans = ZipSecurityGuard::isEphemeralHotfixTransitionPath($normName);
        if (!$isLiveKeyring) {
            $this->securityGuard->assertSafeEntryName($entryName, $allowTrans);
        }
        $this->securityGuard->assertNotSymlinkEntry($zip, $index, $entryName);
        if (str_ends_with($normName, '/')) {
            return null;
        }
        $destPath = $isLiveKeyring
            ? $this->resolveSafeLiveKeyringPath()
            : $this->securityGuard->assertSafePath($this->projectRoot, $entryName, $allowTrans);
        if (is_link($destPath)) {
            throw new UpdaterException(sprintf('Refusing to restore backup over symlink: %s', $entryName));
        }

        return $this->isUnchangedLiveKeyring($isLiveKeyring, $expectedKeyringSha, $destPath) ? null : $destPath;
    }

    private function isUnchangedLiveKeyring(bool $isLiveKeyring, ?string $expectedSha, string $destPath): bool
    {
        if (!$isLiveKeyring || $expectedSha === null || !is_file($destPath)) {
            return false;
        }
        $currentSha = hash_file('sha256', $destPath);

        return is_string($currentSha) && hash_equals($expectedSha, strtolower($currentSha));
    }

    /** @param list<string> $newFilesToRemove */
    private function removeRollbackNewFiles(array $newFilesToRemove): void
    {
        foreach ($newFilesToRemove as $newFile) {
            $allowTrans = ZipSecurityGuard::isEphemeralHotfixTransitionPath($newFile);
            $absPath = $this->securityGuard->assertSafePath($this->projectRoot, $newFile, $allowTrans);
            if (is_link($absPath)) {
                throw new UpdaterException(sprintf('Refusing to unlink symlink during rollback: %s', $newFile));
            }
            if (file_exists($absPath) && is_file($absPath)) {
                FileHelper::unlink($absPath);
            }
        }
    }

    /** @param array<string, bool> $backedUpSet @return list<string> */
    private function identifyNewFiles(
        UpdateManifestDto $manifest, ?UpdateManifestDto $previousManifest, array $backedUpSet,
    ): array {
        $previousPaths = $this->collectPreviousManifestPaths($previousManifest);
        /** @var array<string, bool> $newFiles */
        $newFiles = [];
        foreach ($manifest->filesAddOrUpdate as $item) {
            $normRel = ltrim(str_replace('\\', '/', $item['target_path']), '/');
            if ($this->isNewRollbackCandidate($normRel, $manifest, $previousManifest, $previousPaths, $backedUpSet)) {
                $newFiles[$normRel] = true;
            }
        }
        if (!isset($backedUpSet[self::REL_ROOT_MANIFEST])
            && !file_exists($this->projectRoot . '/' . self::REL_ROOT_MANIFEST)
        ) {
            $newFiles[self::REL_ROOT_MANIFEST] = true;
        }

        return array_keys($newFiles);
    }

    /** @return array<string, bool> */
    private function collectPreviousManifestPaths(?UpdateManifestDto $previousManifest): array
    {
        $paths = [];
        foreach ($previousManifest !== null ? $previousManifest->filesAddOrUpdate : [] as $prevItem) {
            $norm = ltrim(str_replace('\\', '/', $prevItem['target_path']), '/');
            if ($norm !== '') {
                $paths[$norm] = true;
            }
        }

        return $paths;
    }

    /** @param array<string, bool> $previousPaths @param array<string, bool> $backedUpSet */
    private function isNewRollbackCandidate(
        string $normRel, UpdateManifestDto $manifest, ?UpdateManifestDto $previousManifest,
        array $previousPaths, array $backedUpSet,
    ): bool {
        $allowTrans = $manifest->isHotfix() && ZipSecurityGuard::isEphemeralHotfixTransitionPath($normRel);
        if ($normRel === '' || (!$allowTrans && ZipSecurityGuard::isProtectedRuntimePath($normRel))) {
            return false;
        }
        $absPath = $this->securityGuard->assertSafePath($this->projectRoot, $normRel, $allowTrans);
        $added = $previousManifest !== null && !isset($previousPaths[$normRel]) && !isset($backedUpSet[$normRel]);

        return !file_exists($absPath) || $added;
    }

    /** Retains at most `$maxKeep` most recent pre-update file and SQL backup archives in `$backupDir`. */
    public function pruneOldBackups(string $backupDir, int $maxKeep = 3): int
    {
        if ($maxKeep < 1 || is_link($backupDir) || !is_dir($backupDir)) {
            return 0;
        }
        $base = rtrim($backupDir, '/\\') . '/';
        return $this->pruneMatchingFamily($base . 'pre_update_backup_*.zip', $maxKeep)
            + $this->pruneMatchingFamily($base . 'pre_update_db_*.sql', $maxKeep);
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
