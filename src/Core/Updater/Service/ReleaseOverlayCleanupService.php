<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Updater\Exception\UpdaterException;
use Yiisoft\Files\FileHelper;
use ZipArchive;

/**
 * Manages the lifecycle of ephemeral pre-release patches inside `extensions/release/`.
 *
 * Captures an atomic ZIP backup snapshot prior to versioned upgrades (`v{A} -> v{B}`), purges temporary
 * `extensions/release/` files (preserving `.gitkeep`) plus published `public/assets/release/` assets so
 * new core fixes take effect cleanly, and restores them 1:1 if an update rolls back.
 */
final readonly class ReleaseOverlayCleanupService
{
    private const string RELEASE_REL_DIR = 'extensions/release';
    private const string TRANSITIONS_SUBDIR = 'transitions';
    private const string PUBLIC_RELEASE_ASSETS_REL = 'public/assets/release';
    private const string GITKEEP_NAME = '.gitkeep';

    /**
     * Lists all active relative file paths inside `extensions/release/` (excluding `.gitkeep`).
     *
     * @return list<string>
     */
    public static function listPendingFiles(string $projectRoot): array
    {
        $releaseDir = self::resolveSafeDir($projectRoot, self::RELEASE_REL_DIR);
        if ($releaseDir === null) {
            return [];
        }

        $collected = [];
        self::collectFilesRecursive($releaseDir, self::RELEASE_REL_DIR, $collected);
        sort($collected);

        return $collected;
    }

    /**
     * Creates a `0600` ZIP archive of `extensions/release/` in `$backupDir` before cleanup, or null when empty.
     */
    public static function createBackupSnapshot(string $projectRoot, string $backupDir, string $toVersion): ?string
    {
        $pending = self::listPendingFiles($projectRoot);
        if ($pending === []) {
            return null;
        }

        AtomicFileWriter::ensureSafeDirectory($backupDir, 0700);
        $safeVer = (string) preg_replace('/[^\w.-]/', '_', trim($toVersion));
        $zipPath = rtrim(str_replace('\\', '/', $backupDir), '/') . sprintf(
            '/release_overlay_%s_%s_%s.zip',
            $safeVer !== '' ? $safeVer : 'next',
            date('YmdHis'),
            bin2hex(random_bytes(4))
        );
        AtomicFileWriter::createPrivateFile($zipPath, 0600);

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            AtomicFileWriter::unlinkQuietly($zipPath);
            throw new UpdaterException('Failed to open release overlay backup archive: ' . $zipPath);
        }

        $rootNorm = rtrim(str_replace('\\', '/', $projectRoot), '/');
        try {
            foreach ($pending as $relPath) {
                $absFile = $rootNorm . '/' . $relPath;
                if (!is_link($absFile) && is_file($absFile)) {
                    $zip->addFile($absFile, $relPath);
                }
            }
        } finally {
            $zip->close();
        }
        AtomicFileWriter::invokeFilesystem(static fn(): bool => chmod($zipPath, 0600));

        return $zipPath;
    }

    /**
     * Purges temporary files in `extensions/release/` (retaining `.gitkeep`) and `public/assets/release/`.
     * When `$preserveTransitions` is true, keeps `extensions/release/transitions/` until post-update finalization runs.
     */
    public static function purgeReleaseOverlay(string $projectRoot, bool $preserveTransitions = false): int
    {
        $releaseDir = self::resolveSafeDir($projectRoot, self::RELEASE_REL_DIR);
        if ($releaseDir === null) {
            return 0;
        }

        $removed = self::removeDirectoryChildrenExceptGitkeep($releaseDir, $preserveTransitions);
        $gitkeep = $releaseDir . '/' . self::GITKEEP_NAME;
        if (!is_link($gitkeep) && !file_exists($gitkeep)) {
            @file_put_contents($gitkeep, '');
        }

        $pubReleaseDir = self::resolveSafeDir($projectRoot, self::PUBLIC_RELEASE_ASSETS_REL);
        if ($pubReleaseDir !== null) {
            FileHelper::removeDirectory($pubReleaseDir);
        }

        ExtensionClassOverlayAutoloader::resetMemoryState();

        return $removed;
    }

    /**
     * Restores `extensions/release/` files from a snapshot archive upon update rollback.
     */
    public static function restoreSnapshot(string $projectRoot, ?string $snapshotZipPath): void
    {
        if ($snapshotZipPath === null || $snapshotZipPath === '' || is_link($snapshotZipPath)
            || !is_file($snapshotZipPath)
        ) {
            return;
        }

        $zip = new ZipArchive();
        if ($zip->open($snapshotZipPath, ZipArchive::RDONLY) !== true) {
            return;
        }

        $releaseBase = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/' . self::RELEASE_REL_DIR;
        FileHelper::ensureDirectory($releaseBase, 0755);
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                self::restoreSingleZipEntry($zip, $i, $releaseBase);
            }
        } finally {
            $zip->close();
        }
        ExtensionClassOverlayAutoloader::resetMemoryState();
    }

    private static function restoreSingleZipEntry(ZipArchive $zip, int $index, string $releaseBase): void
    {
        $stat = $zip->statIndex($index);
        $name = is_array($stat) ? ltrim(str_replace('\\', '/', $stat['name']), '/') : '';
        $prefix = self::RELEASE_REL_DIR . '/';
        $subRel = (str_starts_with($name, $prefix) && !str_ends_with($name, '/'))
            ? substr($name, strlen($prefix))
            : '';
        if (!self::isSafeSubpath($subRel)) {
            return;
        }

        $subDir = dirname($subRel);
        if ($subDir !== '.' && $subDir !== '') {
            FileHelper::ensureDirectory($releaseBase . '/' . $subDir, 0755);
        }
        $dest = SafeStoragePathResolver::resolveWritable($releaseBase, $subRel);
        $contents = $dest !== null ? $zip->getFromIndex($index) : false;
        if ($dest !== null && !is_link($dest) && is_string($contents)) {
            file_put_contents($dest, $contents);
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($dest, true);
            }
        }
    }

    private static function isSafeSubpath(string $rel): bool
    {
        if ($rel === '' || str_contains($rel, "\0") || str_contains($rel, ':')) {
            return false;
        }
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return false;
            }
        }

        return true;
    }

    private static function removeDirectoryChildrenExceptGitkeep(string $dir, bool $preserveTransitions = false): int
    {
        $removed = 0;
        foreach (scandir($dir) ?: [] as $entry) {
            if (self::shouldSkipOverlayEntry($entry, $preserveTransitions)) {
                continue;
            }
            $removed += self::removeSingleOverlayChild($dir . '/' . $entry);
        }

        return $removed;
    }

    private static function shouldSkipOverlayEntry(string $entry, bool $preserveTransitions): bool
    {
        return $entry === '.'
            || $entry === '..'
            || $entry === self::GITKEEP_NAME
            || ($preserveTransitions && $entry === self::TRANSITIONS_SUBDIR);
    }

    private static function removeSingleOverlayChild(string $full): int
    {
        $removed = 0;
        if (is_link($full)) {
            @unlink($full);
        } elseif (is_dir($full)) {
            $removed = self::countAndRemoveDirectory($full);
        } elseif (is_file($full) && @unlink($full)) {
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($full, true);
            }
            $removed = 1;
        }

        return $removed;
    }

    private static function countAndRemoveDirectory(string $dir): int
    {
        $files = [];
        self::collectFilesRecursive($dir, '', $files);
        FileHelper::removeDirectory($dir);

        return count($files);
    }

    /** @param list<string> $collected */
    private static function collectFilesRecursive(string $absDir, string $relPrefix, array &$collected): void
    {
        foreach (scandir($absDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $absDir . '/' . $entry;
            if (is_link($full)) {
                continue;
            }
            $rel = $relPrefix !== '' ? ($relPrefix . '/' . $entry) : $entry;
            if (is_dir($full)) {
                self::collectFilesRecursive($full, $rel, $collected);
            } elseif (is_file($full) && $entry !== self::GITKEEP_NAME) {
                $collected[] = $rel;
            }
        }
    }

    private static function resolveSafeDir(string $projectRoot, string $relDir): ?string
    {
        $rootNorm = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $candidate = $rootNorm . '/' . $relDir;
        $bothValid = !is_link($rootNorm) && is_dir($rootNorm) && !is_link($candidate) && is_dir($candidate);
        $realRoot = $bothValid ? realpath($rootNorm) : false;
        $realDir = $bothValid ? realpath($candidate) : false;
        if ($realRoot === false || $realDir === false) {
            return null;
        }
        $normRoot = rtrim(str_replace('\\', '/', $realRoot), '/');
        $normDir = str_replace('\\', '/', $realDir);
        if (DIRECTORY_SEPARATOR === '\\') {
            $normRoot = strtolower($normRoot);
            $normDir = strtolower($normDir);
        }

        return str_starts_with($normDir, $normRoot . '/') ? $realDir : null;
    }
}
