<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Exception thrown when an uploaded file extension is not permitted.
 *
 * @package App\Modules\Workspace\Desk\Documents\Domain\Exception
 */
final class InvalidExtensionException extends InvalidArgumentException
{
    /**
     * Creates exception for an unpermitted file extension.
     *
     * @param string        $extension Rejected file extension.
     * @param array<string> $allowed   List of permitted extensions.
     * @return self New instance.
     */
    public static function forExtension(string $extension, array $allowed): self
    {
        $allowedList = implode(', ', array_slice($allowed, 0, 15));
        if (count($allowed) > 15) {
            $allowedList .= '...';
        }

        return new self("File extension '.{$extension}' is not allowed. Permitted: {$allowedList}");
    }
}
