<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;
use ZipArchive;

/**
 * Security guard for verifying ZIP archives and preventing Zip Slip, symlink, and Zip Bomb attacks.
 *
 * @package App\Core\Updater\Security
 */
final class ZipSecurityGuard
{
    private const int UNIX_FILETYPE_MASK = 0170000;
    private const int UNIX_SYMLINK_MODE = 0120000;
    private const int UNIX_REGULAR_FILE_MODE = 0100000;
    private const int UNIX_DIRECTORY_MODE = 0040000;

    public function __construct(
        private readonly int $maxEntries = 25_000,
        private readonly int $maxTotalUncompressedBytes = 536_870_912,
    ) {
    }

    /**
     * Validates that archive exists, opens cleanly, respects entry/size limits, and contains no symlinks or Zip Slip.
     *
     * @param string $zipPath Absolute path to the ZIP archive file.
     * @throws UpdaterException If archive is invalid or contains potentially malicious entries.
     */
    public function validateArchive(string $zipPath): void
    {
        if (is_link($zipPath) || !file_exists($zipPath) || !is_readable($zipPath)) {
            throw new UpdaterException(sprintf('Update archive not found or unreadable at: %s', $zipPath));
        }

        $zip = new ZipArchive();
        $res = $zip->open($zipPath, ZipArchive::RDONLY);
        if ($res !== true) {
            throw new UpdaterException(sprintf('Failed to open ZIP archive (code %d): %s', $res, $zipPath));
        }

        try {
            $hasManifest = $this->validateArchiveEntries($zip);
        } finally {
            $zip->close();
        }

        if (!$hasManifest) {
            throw new UpdaterException('Archive validation failed: manifest.json is missing from root.');
        }
    }

    /** @throws UpdaterException */
    private function validateArchiveEntries(ZipArchive $zip): bool
    {
        $numFiles = $zip->numFiles;
        if ($numFiles > $this->maxEntries) {
            throw new UpdaterException(sprintf(
                'Archive exceeds maximum allowed entry count (%d > %d).',
                $numFiles,
                $this->maxEntries
            ));
        }

        $hasManifest = false;
        $totalUncompressed = 0;
        /** @var array<string, bool> $seenEntries */
        $seenEntries = [];

        for ($i = 0; $i < $numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                throw new UpdaterException(sprintf('Unable to inspect ZIP archive entry at index %d.', $i));
            }

            $entryName = $stat['name'];
            $this->assertSafeArchiveEntryName($entryName);
            $normalizedKey = $this->normalizeEntryKey($entryName);
            if (isset($seenEntries[$normalizedKey])) {
                throw new UpdaterException(sprintf('Duplicate ZIP archive entry detected: %s', $entryName));
            }
            $seenEntries[$normalizedKey] = true;

            $this->assertNotSymlinkEntry($zip, $i, $entryName);

            $entrySize = (int) ($stat['size'] ?? 0);
            if ($entrySize < 0 || ($totalUncompressed + $entrySize) > $this->maxTotalUncompressedBytes) {
                throw new UpdaterException(
                    'Archive exceeds maximum uncompressed byte limit (Zip Bomb protection).'
                );
            }
            $totalUncompressed += $entrySize;

            if ($normalizedKey === 'manifest.json' || $normalizedKey === 'ammonly/manifest.json') {
                $hasManifest = true;
            }
        }

        return $hasManifest;
    }

    /**
     * Rejects ZIP entries carrying UNIX symlink or special non-regular/non-directory file mode attributes.
     *
     * @throws UpdaterException
     */
    public function assertNotSymlinkEntry(ZipArchive $zip, int $index, string $entryName): void
    {
        $opsys = 0;
        $externalAttr = 0;
        if (!$zip->getExternalAttributesIndex($index, $opsys, $externalAttr)) {
            return;
        }

        $fileType = ($externalAttr >> 16) & self::UNIX_FILETYPE_MASK;
        if ($fileType === self::UNIX_SYMLINK_MODE) {
            throw new UpdaterException(sprintf('Malicious symlink entry detected in ZIP archive: %s', $entryName));
        }

        if (
            $opsys === ZipArchive::OPSYS_UNIX
            && $fileType !== 0
            && $fileType !== self::UNIX_REGULAR_FILE_MODE
            && $fileType !== self::UNIX_DIRECTORY_MODE
        ) {
            throw new UpdaterException(
                sprintf('Disallowed special UNIX file type (0%o) detected in ZIP archive: %s', $fileType, $entryName)
            );
        }
    }

    /**
     * Asserts that an archive entry name does not contain path traversal vectors.
     *
     * @throws UpdaterException If entry is dangerous or invalid.
     */
    public function assertSafeEntryName(string $name): void
    {
        if (str_contains($name, "\0")) {
            throw new UpdaterException(sprintf('Malicious ZIP entry with null-byte detected: %s', $name));
        }

        $normalized = str_replace('\\', '/', $name);
        $segments = explode('/', $normalized);

        if (
            $normalized === ''
            || str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:/', $normalized) === 1
            || in_array('.', $segments, true)
            || in_array('..', $segments, true)
            || str_contains($normalized, '../')
            || str_contains($normalized, '/..')
            || $normalized === '..'
        ) {
            throw new UpdaterException(sprintf('Malicious Zip Slip entry detected: %s', $name));
        }

        $this->assertNotProtectedSystemPath($normalized, $name, false);
    }

    /**
     * Validates an archive entry during read-only ZIP inspection, allowing canonical `config/updater/keyring.json`
     * inside full standalone release packages (which `FileOperationsService` skips and never extracts/overwrites).
     *
     * @throws UpdaterException
     */
    private function assertSafeArchiveEntryName(string $name): void
    {
        if (str_contains($name, "\0")) {
            throw new UpdaterException(sprintf('Malicious ZIP entry with null-byte detected: %s', $name));
        }

        $normalized = str_replace('\\', '/', $name);
        $segments = explode('/', $normalized);
        if (
            $normalized === ''
            || str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:/', $normalized) === 1
            || in_array('.', $segments, true)
            || in_array('..', $segments, true)
            || str_contains($normalized, '../')
            || str_contains($normalized, '/..')
            || $normalized === '..'
        ) {
            throw new UpdaterException(sprintf('Malicious Zip Slip entry detected: %s', $name));
        }

        $this->assertNotProtectedSystemPath($normalized, $name, true);
    }

    /**
     * Checks whether a relative target path is a protected runtime, secret, or root-of-trust path
     * that must never be extracted, backed up, overwritten, or deleted during in-place updates.
     */
    public static function isProtectedRuntimePath(string $rawPath): bool
    {
        $rel = strtolower((string) preg_replace('#/+#', '/', trim(str_replace('\\', '/', $rawPath), '/')));
        $rel = str_starts_with($rel, 'ammonly/') ? substr($rel, 8) : $rel;
        $isAlwaysProtected = $rel !== '' && (
            $rel === 'keyring.json'
            || str_ends_with($rel, '/keyring.json')
            || $rel === 'storage'
            || str_starts_with($rel, 'storage/')
            || $rel === 'extensions'
            || str_starts_with($rel, 'extensions/')
            || $rel === 'public/assets/custom'
            || str_starts_with($rel, 'public/assets/custom/')
            || $rel === '.env'
            || str_starts_with($rel, '.env.')
            || str_contains($rel, '/.env')
            || $rel === '.git'
            || str_starts_with($rel, '.git/')
        );
        if ($isAlwaysProtected) {
            return true;
        }
        $base = basename($rel);

        return str_starts_with($rel, 'config/settings/')
            && $rel !== 'config/settings'
            && !in_array($base, ['.htaccess', 'web.config', 'index.php'], true)
            && !str_ends_with($base, '.example.php');
    }

    private function normalizeEntryKey(string $entryName): string
    {
        $normalized = str_replace('\\', '/', $entryName);

        return rtrim((string) preg_replace('#/+#', '/', $normalized), '/');
    }

    /**
     * Blocks modification or deletion of root-of-trust keyrings, runtime storage, environment secrets, and VCS dirs.
     *
     * @throws UpdaterException
     */
    private function assertNotProtectedSystemPath(
        string $normalized,
        string $originalName,
        bool $allowIgnoredReleaseKeyring = false,
    ): void {
        $rel = strtolower((string) preg_replace('#/+#', '/', trim($normalized, '/')));
        if (str_starts_with($rel, 'ammonly/')) {
            $rel = substr($rel, 8);
        }

        $isSkeleton = preg_match('#^storage/(?:logs|cache|uploads|temp|documents)(?:/\.gitkeep)?$#', $rel) === 1
            || preg_match('#^extensions(?:/(?:custom|release)(?:/\.gitkeep)?)?$#', $rel) === 1;
        if ($rel === '' || $isSkeleton || ($allowIgnoredReleaseKeyring && $rel === 'config/updater/keyring.json')) {
            return;
        }

        if (self::isProtectedRuntimePath($rel)) {
            throw new UpdaterException(
                sprintf('Protected system path cannot be modified by update package: %s', $originalName)
            );
        }
    }

    /**
     * Computes safe target path, ensuring it remains inside target directory and traverses no symlinks.
     *
     * @param string $targetBaseDir Base directory where files will be unpacked.
     * @param string $relativePath Relative path from the manifest/archive.
     * @return string Canonical safe absolute path.
     * @throws UpdaterException If resolved path escapes target directory or hits a symlink.
     */
    public function assertSafePath(string $targetBaseDir, string $relativePath): string
    {
        $this->assertSafeEntryName($relativePath);
        if (is_link($targetBaseDir)) {
            throw new UpdaterException('Refusing to operate on symlinked base directory.');
        }

        $baseReal = realpath($targetBaseDir);
        $base = $baseReal !== false ? $baseReal : rtrim(str_replace('\\', '/', $targetBaseDir), '/');

        $cleanRel = ltrim(str_replace('\\', '/', $relativePath), '/');
        $resolved = $base . '/' . $cleanRel;

        $normalizedBase = str_replace('\\', '/', $base);
        $normalizedResolved = str_replace('\\', '/', $resolved);

        if (!str_starts_with($normalizedResolved, $normalizedBase . '/')) {
            throw new UpdaterException(sprintf('Path traversal detected: %s escapes %s', $relativePath, $base));
        }

        $cursor = $base;
        foreach (explode('/', $cleanRel) as $segment) {
            if ($segment === '') {
                continue;
            }
            $cursor .= '/' . $segment;
            if (is_link($cursor)) {
                throw new UpdaterException(sprintf('Symlink target path rejected: %s', $relativePath));
            }
        }

        return $resolved;
    }

    /**
     * Verifies SHA-256 checksum of a physical file against expected hash.
     */
    public function verifyChecksum(string $filePath, string $expectedSha256): bool
    {
        if (is_link($filePath) || !file_exists($filePath)) {
            return false;
        }

        $calculated = hash_file('sha256', $filePath);
        if ($calculated === false) {
            return false;
        }

        return hash_equals(strtolower($expectedSha256), strtolower($calculated));
    }

    public function getMaxTotalUncompressedBytes(): int
    {
        return $this->maxTotalUncompressedBytes;
    }
}
