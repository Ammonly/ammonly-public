<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Mail MIME Part Data Transfer Object.
 *
 * Encapsulates raw content stream and metadata for an individual MIME body or attachment part.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailMimePartDto
{
    /**
     * MailMimePartDto constructor.
     *
     * @param string      $partId   MIME part identifier.
     * @param string      $mimeType Content type (e.g. application/pdf, text/html).
     * @param string      $content  Binary or decoded content payload.
     * @param int         $size     Payload size in bytes.
     * @param string|null $filename Suggested download filename if attachment.
     */
    public function __construct(
        public string $partId,
        public string $mimeType,
        public string $content,
        public int $size,
        public ?string $filename = null
    ) {
    }
}
