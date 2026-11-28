<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Access subject and target entity type classification.
 *
 * @package App\Core\Access\Domain\Model
 */
enum AccessSubjectType: string
{
    case USER = 'user';
    case STRUCTURE = 'structure';
    case ALL = 'all';

    /**
     * Returns human-readable label.
     *
     * @return string English label.
     */
    public function label(): string
    {
        return match ($this) {
            self::USER => 'User',
            self::STRUCTURE => 'Structure Unit',
            self::ALL => 'All',
        };
    }
}
