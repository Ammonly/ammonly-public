<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Exception thrown when comment input data validation fails.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Exception
 */
final class CommentValidationException extends DomainException
{
    public static function forEmptyContent(): self
    {
        return new self('Comment content cannot be empty.');
    }

    public static function forInvalidTarget(string $module, int $recordId): self
    {
        return new self(sprintf('Invalid target record: module "%s", ID %d.', $module, $recordId));
    }

    public static function forInvalidParent(int $parentId): self
    {
        return new self(sprintf('Parent comment #%d does not exist or belongs to a different record.', $parentId));
    }
}
