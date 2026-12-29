<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFile;

/**
 * Manages physical disk storage paths, folder creation, unique file naming, and safe file deletion.
 *
 * @package App\Modules\Workspace\Desk\Documents\Application\Service
 */
final readonly class DocumentDiskStorageManager
{
    public function __construct(
        private ?string $storagePath = null,
        private ?string $tier = null
    ) {
    }

    /**
     * Resolves absolute base storage directory for documents.
     *
     * @return string Absolute directory path.
     */
    public function resolveStorageBase(): string
    {
        if ($this->storagePath !== null) {
            return rtrim($this->storagePath, '/\\');
        }

        $tier = (new TierPrefixResolver())->resolveTier($this->tier);
        $base = (new TierStoragePathResolver())->getDocumentsPath(dirname(__DIR__, 7), null, $tier);
        SafeDirectory::ensure($base, 0755);

        return $base;
    }

    /**
     * Resolves or creates document storage subdirectory.
     *
     * @param int $documentId Document ID.
     * @return string Directory path on disk.
     */
    public function resolveStorageDir(int $documentId): string
    {
        if ($this->storagePath !== null) {
            $base = $this->resolveStorageBase();
            $dir = $base . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . $documentId;
            SafeDirectory::ensure($dir, 0755);
            return $dir;
        }

        $tier = (new TierPrefixResolver())->resolveTier($this->tier);
        $dir = (new TierStoragePathResolver())->getDocumentsPath(dirname(__DIR__, 7), $documentId, $tier);
        SafeDirectory::ensure($dir, 0755);

        return $dir;
    }

    /**
     * Generates a collision-resistant safe filename for disk storage.
     *
     * @param string $originalName Original filename.
     * @return string Normalized unique filename.
     */
    public function generateUniqueFileName(string $originalName): string
    {
        $hash = substr(hash('sha256', microtime() . $originalName . random_bytes(8)), 0, 12);
        $clean = preg_replace('/[^a-zA-Z0-9._-]/', '_', $originalName);

        return $hash . '_' . $clean;
    }

    /**
     * Moves or copies uploaded file safely into final location.
     *
     * @param string $source Temporary path.
     * @param string $dest   Destination path.
     */
    public function copyOrMoveFile(string $source, string $dest): void
    {
        $moved = is_uploaded_file($source) ? move_uploaded_file($source, $dest) : copy($source, $dest);
        if (!$moved) {
            throw new \UnexpectedValueException('Failed to store uploaded document file on disk.');
        }
    }

    /**
     * Resolves an existing file path safely within the tier-isolated document storage sandbox.
     */
    public function resolveExistingFilePath(string $relativePath): ?string
    {
        $baseDir = $this->resolveStorageBase();
        $stripped = str_starts_with($relativePath, 'documents/')
            ? substr($relativePath, strlen('documents/'))
            : $relativePath;
        $absPath = SafeStoragePathResolver::resolve($baseDir, $relativePath)
            ?? SafeStoragePathResolver::resolve($baseDir, $stripped);
        if ($absPath === null && $this->storagePath === null) {
            $tier = (new TierPrefixResolver())->resolveTier($this->tier);
            $legacyBase = dirname(__DIR__, 7) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . $tier->value;
            $absPath = SafeStoragePathResolver::resolve($legacyBase, $relativePath);
        }

        return $absPath;
    }

    /**
     * Deletes file from storage securely using SafeStoragePathResolver.
     *
     * @param string $relativePath Relative file path stored in database.
     * @return bool True if file existed and was unlinked or did not exist.
     */
    public function deleteFromDisk(string $relativePath): bool
    {
        $absPath = $this->resolveExistingFilePath($relativePath);
        if ($absPath !== null) {
            SafeFile::remove($absPath);
        }

        return true;
    }
}
