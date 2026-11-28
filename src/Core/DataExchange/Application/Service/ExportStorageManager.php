<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Exception\DataExchangeException;
use App\Core\Security\Path\SafeStoragePathResolver;
use DirectoryIterator;

/**
 * Confines tabular export file creation, stale-file purging, and cleanup strictly within
 * `storage/runtime/exports` via SafeStoragePathResolver with symlink rejection.
 *
 * @package App\Core\DataExchange\Application\Service
 */
final readonly class ExportStorageManager
{
    public const int STALE_EXPORT_TTL_SECONDS = 3600;
    private const string ERR_STORAGE_UNAVAILABLE = 'Export storage directory is unavailable or not writable.';

    private string $baseExportsRoot;

    public function __construct(?string $baseExportsRoot = null)
    {
        $this->baseExportsRoot = ($baseExportsRoot !== null && trim($baseExportsRoot) !== '')
            ? rtrim($baseExportsRoot, '/\\')
            : dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . 'storage'
                . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'exports';
    }

    /**
     * Resolves and ensures the canonical export storage root without ever falling back to system temp directories.
     *
     * @throws DataExchangeException When export storage root is a symlink, missing, or unwritable.
     */
    public function resolveExportDirectory(): string
    {
        if (is_link($this->baseExportsRoot) || !$this->ensureDirectory($this->baseExportsRoot)) {
            throw new DataExchangeException(self::ERR_STORAGE_UNAVAILABLE);
        }

        $realDir = realpath($this->baseExportsRoot);
        if ($realDir === false || is_link($realDir) || !is_dir($realDir) || !is_writable($realDir)) {
            throw new DataExchangeException(self::ERR_STORAGE_UNAVAILABLE);
        }

        return $realDir;
    }

    /**
     * Purges expired exports and allocates a new sandboxed writable export file path.
     *
     * @throws DataExchangeException When export storage or target path cannot be safely resolved.
     */
    public function allocateExportFilePath(string $moduleName, string $format): string
    {
        $dir = $this->resolveExportDirectory();
        $this->purgeStaleExportFiles($dir);

        $safeMod = preg_replace('/[^\w-]/', '', $moduleName) ?: 'module';
        $safeExt = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $format) ?: 'bin');
        $fileName = sprintf('export_%s_%s.%s', $safeMod, bin2hex(random_bytes(6)), $safeExt);

        $resolved = SafeStoragePathResolver::resolveWritable($dir, $fileName);
        if ($resolved === null) {
            throw new DataExchangeException('Unable to resolve a safe writable export file path.');
        }

        return $resolved;
    }

    /**
     * Removes stale export artifacts inside the sandboxed export directory while ignoring symlinks.
     *
     * @return int Number of stale export files deleted.
     */
    public function purgeStaleExportFiles(
        ?string $directory = null,
        int $ttlSeconds = self::STALE_EXPORT_TTL_SECONDS
    ): int {
        $targetDir = $directory ?? $this->resolveExportDirectory();
        $realDir = realpath($targetDir);
        if ($realDir === false || is_link($targetDir) || !is_dir($realDir)) {
            return 0;
        }

        $cutoff = time() - max(0, $ttlSeconds);
        $deleted = 0;

        foreach (new DirectoryIterator($realDir) as $entry) {
            if ($this->shouldDeleteStaleEntry($entry, $realDir, $cutoff)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Safely deletes a single generated export file strictly within the export storage root.
     */
    public function deleteExportFile(string $filePath): bool
    {
        $trimmed = trim($filePath);
        $realDir = realpath($this->baseExportsRoot);
        if (
            $trimmed === ''
            || $realDir === false
            || is_link($this->baseExportsRoot)
            || is_link($trimmed)
            || realpath(dirname($trimmed)) !== $realDir
        ) {
            return false;
        }

        $safePath = SafeStoragePathResolver::resolve($realDir, basename($trimmed));
        if ($safePath === null || is_link($safePath)) {
            return false;
        }

        return $this->safeUnlink($safePath);
    }

    private function shouldDeleteStaleEntry(DirectoryIterator $entry, string $realDir, int $cutoff): bool
    {
        $name = $entry->getFilename();
        if ($entry->isDot() || $entry->isLink() || !$entry->isFile() || !str_starts_with($name, 'export_')) {
            return false;
        }

        $safePath = SafeStoragePathResolver::resolve($realDir, $name);
        $mtime = ($safePath !== null && !is_link($safePath)) ? $this->safeFileMtime($safePath) : null;

        return $safePath !== null && $mtime !== null && $mtime < $cutoff && $this->safeUnlink($safePath);
    }

    private function ensureDirectory(string $directory): bool
    {
        if (is_dir($directory)) {
            return true;
        }
        if (file_exists($directory) || is_link($directory)) {
            return false;
        }

        set_error_handler(static fn(): bool => true);
        try {
            $created = mkdir($directory, 0770, true);
        } finally {
            restore_error_handler();
        }

        return $created || is_dir($directory);
    }

    private function safeFileMtime(string $path): ?int
    {
        set_error_handler(static fn(): bool => true);
        try {
            $mtime = filemtime($path);
        } finally {
            restore_error_handler();
        }

        return $mtime !== false ? $mtime : null;
    }

    private function safeUnlink(string $path): bool
    {
        set_error_handler(static fn(): bool => true);
        try {
            return unlink($path);
        } finally {
            restore_error_handler();
        }
    }
}
