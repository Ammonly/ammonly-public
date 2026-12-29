<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Exception thrown when file attachment validation or storage fails.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Exception
 */
final class CommentAttachmentException extends DomainException
{
    public static function forDisallowedExtension(string $ext): self
    {
        return new self(sprintf('File extension "%s" is not permitted for security reasons.', $ext));
    }

    public static function forExceededSize(int $size, int $maxMb): self
    {
        return new self(sprintf('File size (%d bytes) exceeds maximum permitted size of %d MB.', $size, $maxMb));
    }

    public static function forStorageFailure(string $reason): self
    {
        return new self(sprintf('Failed to securely store attachment: %s', $reason));
    }

    public static function forNotFound(string $tokenOrId): self
    {
        return new self(sprintf('Attachment "%s" was not found.', $tokenOrId));
    }
}
