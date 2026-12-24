<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Validated, magic-byte-verified multimodal or text attachment for an AI Copilot chat turn.
 *
 * @package App\Core\Assistant\Domain\Model
 */
final readonly class LlmChatAttachment
{
    public const string KIND_IMAGE = 'image';
    public const string KIND_PDF = 'pdf';
    public const string KIND_TEXT = 'text';

    public function __construct(
        public string $name,
        public string $mimeType,
        public string $kind,
        public int $sizeBytes,
        public string $base64Data = '',
        public string $textContent = '',
    ) {
    }

    public function isImage(): bool
    {
        return $this->kind === self::KIND_IMAGE && $this->base64Data !== '';
    }

    public function isPdf(): bool
    {
        return $this->kind === self::KIND_PDF && $this->base64Data !== '';
    }

    public function isBinary(): bool
    {
        return $this->isImage() || $this->isPdf();
    }

    /**
     * Lightweight metadata persisted in `turns_json` (never stores raw binary base64 in MariaDB).
     *
     * @return array{name: string, mime_type: string, kind: string, size_bytes: int}
     */
    public function toMetaArray(): array
    {
        return [
            'name'       => $this->name,
            'mime_type'  => $this->mimeType,
            'kind'       => $this->kind,
            'size_bytes' => $this->sizeBytes,
        ];
    }
}
