<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Exception thrown when a requested comment cannot be found.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Exception
 */
final class CommentNotFoundException extends DomainException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Comment with ID %d was not found.', $id));
    }
}
