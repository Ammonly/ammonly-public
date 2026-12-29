<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Exception thrown when an uploaded file exceeds the configured maximum file size.
 *
 * @package App\Modules\Workspace\Desk\Documents\Domain\Exception
 */
final class FileSizeExceededException extends InvalidArgumentException
{
    /**
     * Creates exception for an oversized file.
     *
     * @param int $fileSizeBytes Actual file size in bytes.
     * @param int $maxSizeMb     Configured maximum file size in megabytes.
     * @return self New instance.
     */
    public static function forSize(int $fileSizeBytes, int $maxSizeMb): self
    {
        $fileSizeMb = round($fileSizeBytes / 1048576, 2);

        return new self("File size ({$fileSizeMb} MB) exceeds maximum allowed size ({$maxSizeMb} MB).");
    }
}
