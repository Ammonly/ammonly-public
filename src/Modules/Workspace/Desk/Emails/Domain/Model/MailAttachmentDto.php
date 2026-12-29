<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Mail Attachment Data Transfer Object.
 *
 * Represents an individual MIME attachment or inline content part.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailAttachmentDto
{
    /**
     * MailAttachmentDto constructor.
     *
     * @param string      $partId      MIME part identifier (e.g. '2' or '1.2').
     * @param string      $filename    Decoded attachment filename.
     * @param string      $mimeType    MIME content type (e.g. application/pdf).
     * @param int         $size        Attachment size in bytes.
     * @param string|null $contentId   Optional Content-ID for CID inline referencing.
     * @param bool        $isInline    Whether content disposition is inline.
     * @param string      $disposition Content disposition header value.
     * @param string|null $content     Optional raw/decoded attachment binary content.
     */
    public function __construct(
        public string $partId,
        public string $filename,
        public string $mimeType = 'application/octet-stream',
        public int $size = 0,
        public ?string $contentId = null,
        public bool $isInline = false,
        public string $disposition = 'attachment',
        public ?string $content = null
    ) {
    }

    /**
     * Formats attachment file size into human readable string.
     *
     * @return string Formatted size (e.g. "1.4 MB", "340 KB").
     */
    public function getFormattedSize(): string
    {
        if ($this->size < 1024) {
            return sprintf('%d B', $this->size);
        }
        if ($this->size < 1048576) {
            return sprintf('%.1f KB', $this->size / 1024);
        }
        return sprintf('%.1f MB', $this->size / 1048576);
    }
}
