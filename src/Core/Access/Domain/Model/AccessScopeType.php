<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Access rule scope classification type.
 *
 * Defines relative or explicit targets from the perspective of the authenticated user.
 *
 * @package App\Core\Access\Domain\Model
 */
enum AccessScopeType: string
{
    case SUBORDINATES = 'subordinates';
    case MY_STRUCTURE = 'my_structure';
    case STRUCTURE = 'structure';
    case USER = 'user';
    case ALL = 'all';

    /**
     * Returns human-readable English label.
     *
     * @return string Label description.
     */
    public function label(): string
    {
        return match ($this) {
            self::SUBORDINATES => 'Subordinates (Reports-to hierarchy down)',
            self::MY_STRUCTURE => 'My Organization Unit (Same structure)',
            self::STRUCTURE => 'Target Organization Unit',
            self::USER => 'Target Specific User',
            self::ALL => 'All Module Records',
        };
    }
}
