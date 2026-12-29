<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Status of an adaptive account lockout record.
 */
enum LockoutStatus: string
{
    case ACTIVE = 'active';
    case EXPIRED = 'expired';
    case UNLOCKED_BY_ADMIN = 'unlocked_by_admin';
    case UNLOCKED_BY_USER = 'unlocked_by_user';
}
