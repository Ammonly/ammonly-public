<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Exception\DataExchangeException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use DirectoryIterator;

/**
 * Confines tabular export file creation, stale-file purging, and cleanup strictly within
 * `storage/runtime/exports/{tier}/{userId}` via SafeStoragePathResolver with symlink rejection.
 *
 * @package App\Core\DataExchange\Application\Service
 */
final readonly class ExportStorageManager
{
    public const int STALE_EXPORT_TTL_SECONDS = 3600;
    private const int MAX_PURGE_DEPTH = 4;
    private const string ERR_STORAGE_UNAVAILABLE = 'Export storage directory is unavailable or not writable.';

    private string $baseExportsRoot;

    public function __construct(
        ?string $baseExportsRoot = null,
        private ?string $defaultTierCode = null,
    ) {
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
     * Resolves and ensures the tier- and actor-isolated export directory (`{root}/{tier}/{userId}`).
     * Falls back to `{root}/{tier}` when no authenticated user context is provided.
     *
     * @throws DataExchangeException When export directory is a symlink, missing, or unwritable.
     */
    public function resolveScopedExportDirectory(?PermissionContext $context = null): string
    {
        $realBase = $this->resolveExportDirectory();
        $tierSegment = $this->resolveTierSegment($context);
        $tierDir = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $tierSegment;
        $hasActor = $context !== null && $context->isAuthenticated() && $context->actorUserId > 0;
        $targetDir = $hasActor ? ($tierDir . DIRECTORY_SEPARATOR . $context->actorUserId) : $tierDir;
        if (is_link($tierDir) || is_link($targetDir) || !$this->ensureDirectory($targetDir)) {
            throw new DataExchangeException(self::ERR_STORAGE_UNAVAILABLE);
        }
        $realTarget = realpath($targetDir);
        if (
            $realTarget === false
            || is_link($realTarget)
            || !is_writable($realTarget)
            || !SafeStoragePathResolver::isWithinBoundary($realBase, $realTarget)
        ) {
            throw new DataExchangeException(self::ERR_STORAGE_UNAVAILABLE);
        }

        return $realTarget;
    }

    /**
     * Purges expired exports and allocates a new sandboxed writable export file path.
     *
     * @throws DataExchangeException When export storage or target path cannot be safely resolved.
     */
    public function allocateExportFilePath(
        string $moduleName,
        string $format,
        ?PermissionContext $context = null,
    ): string {
        $realBase = $this->resolveExportDirectory();
        $this->purgeStaleExportFiles($realBase);
        $dir = $this->resolveScopedExportDirectory($context);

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
     * Removes stale export artifacts recursively inside the sandboxed export directory while ignoring symlinks.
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

        return $this->purgeDirectoryRecursive($realDir, time() - max(0, $ttlSeconds), 0);
    }

    /**
     * Safely deletes a single generated export file strictly within the export storage root
     * (supporting nested `{tier}/{userId}` directories while rejecting symlinks).
     */
    public function deleteExportFile(string $filePath): bool
    {
        $trimmed = trim($filePath);
        $realBase = realpath($this->baseExportsRoot);
        $realDir = $trimmed !== '' ? realpath(dirname($trimmed)) : false;
        if (
            $trimmed === ''
            || $realBase === false
            || $realDir === false
            || is_link($this->baseExportsRoot)
            || is_link($trimmed)
            || !SafeStoragePathResolver::isWithinBoundary($realBase, $realDir)
        ) {
            return false;
        }

        $safePath = SafeStoragePathResolver::resolve($realDir, basename($trimmed));
        if ($safePath === null || is_link($safePath)) {
            return false;
        }

        return $this->safeUnlink($safePath);
    }

    private function purgeDirectoryRecursive(string $realDir, int $cutoff, int $depth): int
    {
        if ($depth > self::MAX_PURGE_DEPTH) {
            return 0;
        }

        $deleted = 0;
        foreach (new DirectoryIterator($realDir) as $entry) {
            if ($entry->isDot() || $entry->isLink()) {
                continue;
            }
            if ($entry->isDir()) {
                $subReal = realpath($entry->getPathname());
                if ($subReal !== false && SafeStoragePathResolver::isWithinBoundary($realDir, $subReal)) {
                    $deleted += $this->purgeDirectoryRecursive($subReal, $cutoff, $depth + 1);
                }
            } elseif ($this->shouldDeleteStaleEntry($entry, $realDir, $cutoff)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function resolveTierSegment(?PermissionContext $context): string
    {
        $tier = ($context !== null ? AppTier::tryFromTierId($context->actorTierId) : null)
            ?? ($this->defaultTierCode !== null ? AppTier::tryFrom($this->defaultTierCode) : null)
            ?? (new TierPrefixResolver())->resolveTier();

        return $tier->value;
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
