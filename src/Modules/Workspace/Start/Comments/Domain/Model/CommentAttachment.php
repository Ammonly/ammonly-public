<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use JsonSerializable;

/**
 * Domain entity representing a comment attachment.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Model
 */
final readonly class CommentAttachment implements JsonSerializable
{
    private const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];

    public string $downloadToken;

    /**
     * CommentAttachment constructor.
     */
    public function __construct(
        public int $id,
        public int $commentId,
        public string $fileName,
        public string $filePath,
        public int $fileSize,
        public string $fileExtension,
        public string $mimeType,
        public string $token,
        public int $createdBy,
        public string $createdAt,
        ?string $downloadToken = null
    ) {
        $this->downloadToken = $downloadToken ?? $this->token;
    }

    /**
     * Static factory creating entity from associative array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $token = (string) ($data['token'] ?? $data['download_token'] ?? '');
        return new self(
            id:            (int) ($data['id'] ?? 0),
            commentId:     (int) ($data['comment_id'] ?? 0),
            fileName:      (string) ($data['file_name'] ?? ''),
            filePath:      (string) ($data['file_path'] ?? ''),
            fileSize:      (int) ($data['file_size'] ?? 0),
            fileExtension: (string) ($data['file_extension']
                ?? pathinfo((string) ($data['file_name'] ?? ''), PATHINFO_EXTENSION)),
            mimeType:      (string) ($data['mime_type'] ?? 'application/octet-stream'),
            token:         $token,
            createdBy:     (int) ($data['created_by'] ?? 0),
            createdAt:     (string) ($data['created_at'] ?? date('Y-m-d H:i:s')),
            downloadToken: $token
        );
    }

    /**
     * Alias for getIconClass for Twig template convenience.
     */
    public function fileIconClass(): string
    {
        return $this->getIconClass();
    }

    /**
     * Alias for formatSize for Twig template convenience.
     */
    public function formattedSize(): string
    {
        return $this->formatSize();
    }

    /**
     * Checks if this attachment is an image supported for thumbnail preview.
     */
    public function isImage(): bool
    {
        return in_array(strtolower($this->fileExtension), self::IMAGE_EXTENSIONS, true);
    }

    /**
     * Formats bytes into human-readable size string.
     */
    public function formatSize(): string
    {
        if ($this->fileSize >= 1048576) {
            return round($this->fileSize / 1048576, 1) . ' MB';
        }
        if ($this->fileSize >= 1024) {
            return round($this->fileSize / 1024, 1) . ' KB';
        }

        return $this->fileSize . ' B';
    }

    /**
     * Resolves Bootstrap icon CSS class based on file extension.
     */
    public function getIconClass(): string
    {
        $ext = strtolower($this->fileExtension);

        return match ($ext) {
            'pdf' => 'bi bi-file-earmark-pdf text-danger',
            'doc', 'docx', 'odt', 'rtf' => 'bi bi-file-earmark-word text-primary',
            'xls', 'xlsx', 'ods', 'csv' => 'bi bi-file-earmark-excel text-success',
            'ppt', 'pptx', 'odp' => 'bi bi-file-earmark-ppt text-warning',
            'zip', 'rar', '7z', 'tar', 'gz' => 'bi bi-file-earmark-zip text-secondary',
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg' => 'bi bi-file-earmark-image text-info',
            'txt', 'json', 'xml', 'md' => 'bi bi-file-earmark-text text-body-secondary',
            default => 'bi bi-file-earmark text-secondary',
        };
    }

    /**
     * Exports entity state as associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'comment_id'     => $this->commentId,
            'file_name'      => $this->fileName,
            'file_path'      => $this->filePath,
            'file_size'      => $this->fileSize,
            'file_size_fmt'  => $this->formatSize(),
            'file_extension' => $this->fileExtension,
            'mime_type'      => $this->mimeType,
            'token'          => $this->token,
            'is_image'       => $this->isImage(),
            'icon_class'     => $this->getIconClass(),
            'created_by'     => $this->createdBy,
            'created_at'     => $this->createdAt,
        ];
    }

    /**
     * Serializes entity to JSON representation.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
