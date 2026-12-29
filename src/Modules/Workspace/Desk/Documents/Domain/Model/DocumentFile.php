<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain model representing an attached file belonging to a Document.
 *
 * @package App\Modules\Workspace\Desk\Documents\Domain\Model
 */
final readonly class DocumentFile
{
    /**
     * DocumentFile constructor.
     *
     * @param int      $id            Unique file attachment identifier.
     * @param int      $documentId    Parent document record identifier.
     * @param int|null $versionId     Optional document version identifier snapshot link.
     * @param string   $fileName      Original uploaded file name.
     * @param string   $filePath      Relative or absolute storage path on disk.
     * @param int      $fileSize      File size in bytes.
     * @param string   $fileExtension Lowercase file extension without leading dot.
     * @param string   $mimeType      MIME content type (e.g. application/pdf).
     * @param int      $sortOrder     Display ordering index.
     * @param int      $createdBy     User identifier who uploaded the file.
     * @param string   $createdAt     Upload creation timestamp.
     */
    public function __construct(
        public int $id,
        public int $documentId,
        public ?int $versionId,
        public string $fileName,
        public string $filePath,
        public int $fileSize,
        public string $fileExtension,
        public string $mimeType,
        public int $sortOrder = 10,
        public int $createdBy = 1,
        public string $createdAt = '',
    ) {
    }

    /**
     * Formats file size in human-readable units (B, KB, MB, GB).
     *
     * @return string Human-readable size string.
     */
    public function formatSize(): string
    {
        return match (true) {
            $this->fileSize >= 1073741824 => number_format($this->fileSize / 1073741824, 2) . ' GB',
            $this->fileSize >= 1048576 => number_format($this->fileSize / 1048576, 2) . ' MB',
            $this->fileSize >= 1024 => number_format($this->fileSize / 1024, 1) . ' KB',
            default => $this->fileSize . ' B',
        };
    }
}
