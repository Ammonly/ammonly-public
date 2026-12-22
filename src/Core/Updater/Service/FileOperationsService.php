<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use Yiisoft\Files\FileHelper;
use ZipArchive;

/** Service managing atomic file extraction, verification, copy, and deletion for updates. */
final class FileOperationsService
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly ZipSecurityGuard $securityGuard = new ZipSecurityGuard(),
    ) {}

    /** @throws UpdaterException */
    public function extractToStaging(
        string $zipPath,
        string $stagingDir,
        bool $allowHotfixTransitions = false,
    ): void {
        $this->securityGuard->validateArchive($zipPath);
        if (is_link($stagingDir)) {
            throw new UpdaterException('Refusing to extract update archive into symlinked staging directory.');
        }
        FileHelper::ensureDirectory($stagingDir);
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new UpdaterException(sprintf('Failed to open archive for extraction: %s', $zipPath));
        }

        $maxTotalBytes = $this->securityGuard->getMaxTotalUncompressedBytes();
        $extractedBytes = 0;
        $numFiles = $zip->numFiles;
        try {
            for ($i = 0; $i < $numFiles; $i++) {
                $extractedBytes = $this->extractZipEntry(
                    $zip, $i, $stagingDir, $maxTotalBytes, $extractedBytes, $allowHotfixTransitions
                );
            }
        } finally {
            $zip->close();
        }
    }

    private function extractZipEntry(
        ZipArchive $zip, int $index, string $stagingDir, int $maxTotalBytes, int $extractedBytes,
        bool $allowHotfixTransitions = false,
    ): int {
        $entry = $zip->statIndex($index);
        if ($entry === false) {
            throw new UpdaterException(sprintf('Unable to inspect ZIP archive entry at index %d.', $index));
        }
        $entryName = $entry['name'];
        $this->securityGuard->assertNotSymlinkEntry($zip, $index, $entryName);
        if ($this->isIgnoredReleaseBootstrapEntry($entryName)) {
            return $extractedBytes;
        }
        $this->securityGuard->assertSafeEntryName($entryName, $allowHotfixTransitions);
        $targetPath = $this->securityGuard->assertSafePath($stagingDir, $entryName, $allowHotfixTransitions);
        if (str_ends_with(str_replace('\\', '/', $entryName), '/')) {
            AtomicFileWriter::ensureSafeDirectory($targetPath);

            return $extractedBytes;
        }

        if (is_link($targetPath)) {
            throw new UpdaterException(sprintf('Refusing to overwrite symlink in staging: %s', $entryName));
        }

        $stream = $zip->getStreamIndex($index);
        if ($stream === false) {
            throw new UpdaterException(sprintf('Cannot extract archive stream: %s', $entryName));
        }

        $remaining = max(0, $maxTotalBytes - $extractedBytes);
        $expectedSize = isset($entry['size']) ? (int) $entry['size'] : null;
        $expectedCrc32 = isset($entry['crc']) ? (int) $entry['crc'] : null;
        try {
            $copied = AtomicFileWriter::copyStreamAtomically(
                $stream, $targetPath, $remaining, 0644, $expectedSize, $expectedCrc32
            );
        } finally {
            fclose($stream);
        }

        return $extractedBytes + $copied;
    }

    /**
     * @param array<string, true> $activeHotfixMap
     * @return array{added_or_updated: int, deleted: int, skipped_unchanged: int, preserved_modified: list<string>}
     */
    public function applyChanges(
        string $stagingDir, UpdateManifestDto $manifest,
        ?UpdateManifestDto $previousManifest = null, array $activeHotfixMap = [],
    ): array {
        $addedOrUpdated = 0;
        $skippedUnchanged = 0;
        $preservedModified = [];
        $modGuard = new LocalCoreModificationGuard($this->projectRoot, $this->securityGuard);
        $prevMap = LocalCoreModificationGuard::buildBaselineChecksumMap($previousManifest);

        foreach ($manifest->filesAddOrUpdate as $fileItem) {
            $applied = $this->applySingleStagedFile(
                $stagingDir, $fileItem, $manifest, $modGuard, $prevMap, $activeHotfixMap, $preservedModified
            );
            $applied ? $addedOrUpdated++ : $skippedUnchanged++;
        }

        $orphans = $previousManifest !== null
            ? $this->computeOrphanedFiles($manifest, $previousManifest, $activeHotfixMap)
            : [];
        $filesToDelete = array_values(array_unique([...$manifest->filesDelete, ...$orphans]));
        $deleted = $this->deleteObsoleteFiles(
            $filesToDelete, $manifest->isHotfix(), $modGuard, $prevMap, $activeHotfixMap, $preservedModified
        );
        if (!$manifest->isHotfix()) {
            $this->syncRootReleaseManifest($stagingDir);
        }
        $this->refreshPrecompiledI18nBundleMtimes($manifest);
        sort($preservedModified);

        return [
            'added_or_updated' => $addedOrUpdated, 'deleted' => $deleted,
            'skipped_unchanged' => $skippedUnchanged,
            'preserved_modified' => array_values(array_unique($preservedModified)),
        ];
    }

    /**
     * @param array{target_path: string, sha256?: string|null, permissions?: string} $fileItem
     * @param array<string, string> $prevMap
     * @param array<string, true> $activeHotfixMap
     * @param list<string> $preservedModified
     */
    private function applySingleStagedFile(
        string $stagingDir, array $fileItem, UpdateManifestDto $manifest,
        LocalCoreModificationGuard $modGuard, array $prevMap, array $activeHotfixMap, array &$preservedModified,
    ): bool {
        $relPath = $fileItem['target_path'];
        $allowTransitions = $manifest->isHotfix() && ZipSecurityGuard::isEphemeralHotfixTransitionPath($relPath);
        if (
            (!$allowTransitions && $this->isProtectedRuntimeSettingsFile($relPath))
            || $this->isIgnoredReleaseBootstrapEntry($relPath)
        ) {
            return false;
        }
        $stagingFile = $this->resolveStagedFilePath($stagingDir, $relPath);
        if (is_link($stagingFile) || !file_exists($stagingFile)) {
            throw new UpdaterException(sprintf('Staged source file missing: %s', $relPath));
        }

        $expectedSha256 = isset($fileItem['sha256']) ? trim((string) $fileItem['sha256']) : '';
        if ($expectedSha256 === '' || !preg_match('/^[a-fA-F\d]{64}$/', $expectedSha256)) {
            throw new UpdaterException(
                sprintf('Missing or invalid mandatory SHA-256 checksum for staged file: %s', $relPath)
            );
        }
        if (!$this->securityGuard->verifyChecksum($stagingFile, $expectedSha256)) {
            throw new UpdaterException(sprintf('Integrity check failed for staged file: %s', $relPath));
        }
        if (isset($fileItem['permissions']) && trim($fileItem['permissions']) !== '') {
            AtomicFileWriter::parseValidatedOctalMode($fileItem['permissions']);
        }

        $destPath = $this->securityGuard->assertSafePath($this->projectRoot, $relPath, $allowTransitions);
        if (is_link($destPath)) {
            throw new UpdaterException(sprintf('Refusing to write update file through symlink: %s', $relPath));
        }
        $guardCtx = [
            'version' => $manifest->version, 'mod_guard' => $modGuard,
            'prev_map' => $prevMap, 'hotfix_map' => $activeHotfixMap,
        ];
        if ($this->shouldSkipDestSwap(
            $destPath, $stagingFile, $relPath, $expectedSha256, $guardCtx, $preservedModified
        )) {
            return false;
        }
        $parentDir = dirname($destPath);
        if (!SafeDirectory::ensureIfWritable($parentDir, 0755)) {
            FileHelper::ensureDirectory($parentDir, 0755);
        }
        $this->atomicSwapFile($stagingFile, $destPath, (string) ($fileItem['permissions'] ?? '0644'));

        return true;
    }

    /**
     * @param array{
     *     version: string, mod_guard: LocalCoreModificationGuard,
     *     prev_map: array<string, string>, hotfix_map: array<string, true>
     * } $guardCtx
     * @param list<string> $preservedModified
     */
    private function shouldSkipDestSwap(
        string $destPath,
        string $stagingFile,
        string $relPath,
        string $expectedSha256,
        array $guardCtx,
        array &$preservedModified,
    ): bool {
        if (is_file($destPath) && $this->securityGuard->verifyChecksum($destPath, $expectedSha256)) {
            return true;
        }
        $modGuard = $guardCtx['mod_guard'];
        if ($modGuard->shouldPreserveOnWrite(
            $relPath,
            $expectedSha256,
            $guardCtx['prev_map'],
            $guardCtx['hotfix_map']
        )) {
            $modGuard->saveIncomingReferenceCopy($stagingFile, $guardCtx['version'], $relPath);
            $preservedModified[] = ltrim(str_replace('\\', '/', $relPath), '/');

            return true;
        }

        return false;
    }

    private function atomicSwapFile(string $stagingFile, string $destPath, string $octalPermissions): void
    {
        $tmpDest = $destPath . '.upd_' . bin2hex(random_bytes(4)) . '.tmp';
        if (!@copy($stagingFile, $tmpDest)) {
            throw new UpdaterException(sprintf('Failed to stage temporary destination file: %s', $destPath));
        }

        $mode = preg_match('/\A0?[67][045][045]\z/', $octalPermissions) === 1
            ? (int) octdec($octalPermissions)
            : 0644;
        @chmod($tmpDest, $mode);

        if (!@rename($tmpDest, $destPath)) {
            @unlink($tmpDest);
            throw new UpdaterException(sprintf('Failed to atomically replace destination file: %s', $destPath));
        }

        clearstatcache(true, $destPath);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($destPath, true);
        }
    }

    /**
     * @param list<string>          $filesToDelete
     * @param array<string, string> $prevMap
     * @param array<string, true>   $activeHotfixMap
     * @param list<string>          $preservedModified
     */
    private function deleteObsoleteFiles(
        array $filesToDelete, bool $isHotfix, LocalCoreModificationGuard $modGuard,
        array $prevMap, array $activeHotfixMap, array &$preservedModified,
    ): int {
        $deleted = 0;
        foreach ($filesToDelete as $delRelPath) {
            $allowTrans = $isHotfix && ZipSecurityGuard::isEphemeralHotfixTransitionPath($delRelPath);
            if (!$allowTrans && $this->isProtectedRuntimeSettingsFile($delRelPath)) {
                continue;
            }
            if ($modGuard->shouldPreserveOnDelete($delRelPath, $prevMap, $activeHotfixMap)) {
                $preservedModified[] = ltrim(str_replace('\\', '/', $delRelPath), '/');
                continue;
            }
            $destPath = $this->securityGuard->assertSafePath($this->projectRoot, $delRelPath, $allowTrans);
            if (is_link($destPath)) {
                throw new UpdaterException(sprintf('Refusing to delete symlink target path: %s', $delRelPath));
            }
            if (file_exists($destPath) && is_file($destPath)) {
                FileHelper::unlink($destPath);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @param array<string, true> $activeHotfixMap
     * @return list<string>
     */
    public function computeOrphanedFiles(
        UpdateManifestDto $currentManifest,
        UpdateManifestDto $previousManifest,
        array $activeHotfixMap = [],
    ): array {
        /** @var array<string, bool> $currentPaths */
        $currentPaths = [];
        foreach ($currentManifest->filesAddOrUpdate as $item) {
            $norm = ltrim(str_replace('\\', '/', $item['target_path']), '/');
            if ($norm !== '') {
                $currentPaths[$norm] = true;
            }
        }
        $candidates = array_map(
            static fn(array $prevItem): string => ltrim(str_replace('\\', '/', $prevItem['target_path']), '/'),
            $previousManifest->filesAddOrUpdate
        );
        if (!$currentManifest->isHotfix()) {
            $candidates = [...$candidates, ...array_keys($activeHotfixMap)];
        }
        $orphaned = [];
        foreach ($candidates as $norm) {
            if (
                $norm !== ''
                && !isset($currentPaths[$norm])
                && !ZipSecurityGuard::isEphemeralHotfixTransitionPath($norm)
                && !$this->isProtectedRuntimeSettingsFile($norm)
                && !$this->isIgnoredReleaseBootstrapEntry($norm)
            ) {
                $orphaned[] = $norm;
            }
        }
        sort($orphaned);

        return array_values(array_unique($orphaned));
    }

    private function isIgnoredReleaseBootstrapEntry(string $entryName): bool
    {
        return ZipSecurityGuard::isBootstrapSkeletonEntry($entryName);
    }

    private function syncRootReleaseManifest(string $stagingDir): void
    {
        $stagedManifest = $this->resolveStagedFilePath($stagingDir, 'manifest.json');
        $destManifest = rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/manifest.json';
        if (!is_link($stagedManifest) && is_file($stagedManifest) && !is_link($destManifest)
            && is_writable(dirname($destManifest))
        ) {
            $this->atomicSwapFile($stagedManifest, $destManifest, '0644');
        }
    }

    private function resolveStagedFilePath(string $stagingDir, string $relPath): string
    {
        $cleanRel = ltrim(str_replace('\\', '/', $relPath), '/');
        $directPath = $stagingDir . '/' . $cleanRel;
        if (file_exists($directPath)) {
            return $directPath;
        }
        $prefixedPath = $stagingDir . '/ammonly/' . $cleanRel;

        return file_exists($prefixedPath) ? $prefixedPath : $directPath;
    }

    public function cleanStaging(string $stagingDir): void
    {
        if (!is_link($stagingDir) && is_dir($stagingDir)) {
            FileHelper::removeDirectory($stagingDir);
        }
    }

    private function isProtectedRuntimeSettingsFile(string $relPath): bool
    {
        return ZipSecurityGuard::isProtectedRuntimePath($relPath);
    }

    /**
     * Aligns precompiled `i18n-*.min.js` `mtime` after extracting `resources/translations/*` (`'r' > 'p'`)
     * so `JsTranslationCatalogBuilder` does not redundantly rebuild verified release bundles on first web hit.
     */
    private function refreshPrecompiledI18nBundleMtimes(UpdateManifestDto $manifest): void
    {
        $now = time();
        foreach ($manifest->filesAddOrUpdate as $item) {
            $rel = ltrim(str_replace('\\', '/', $item['target_path']), '/');
            if (preg_match('#\Apublic/assets/vendor/ammonly/i18n-[a-z0-9_-]+\.min\.js\z#', $rel) !== 1) {
                continue;
            }
            $expectedSha = isset($item['sha256']) ? trim((string) $item['sha256']) : '';
            $abs = rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/' . $rel;
            if (!is_link($abs) && is_file($abs) && is_writable($abs)
                && $expectedSha !== '' && $this->securityGuard->verifyChecksum($abs, $expectedSha)
            ) {
                AtomicFileWriter::invokeFilesystem(static fn(): bool => touch($abs, $now));
            }
        }
    }
}
