<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Filter scope for comments stream.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Model
 */
enum CommentFilterScope: string
{
    case ALL = 'all';
    case MINE = 'mine';
    case PINNED = 'pinned';
    case VERIFIED = 'verified';

    /**
     * Resolves scope from raw input value with fallback to ALL.
     *
     * @param string|null $value Raw string scope.
     * @return self Resolved scope.
     */
    public static function fromValue(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::ALL;
        }

        return self::tryFrom(strtolower(trim($value))) ?? self::ALL;
    }
}
