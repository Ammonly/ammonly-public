<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Exception thrown when a requested document cannot be located.
 *
 * @package App\Modules\Workspace\Desk\Documents\Domain\Exception
 */
final class DocumentNotFoundException extends RuntimeException
{
    /**
     * Creates exception for missing document ID.
     *
     * @param int $documentId Identifier of the missing document.
     * @return self New instance.
     */
    public static function forId(int $documentId): self
    {
        return new self("Document with ID {$documentId} was not found.");
    }
}
