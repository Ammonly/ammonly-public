<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Categorization of the lockout trigger (OWASP ASVS 5.0 / NIST SP 800-63B).
 */
enum LockoutType: string
{
    case BRUTE_FORCE = 'brute_force';
    case IP_ABUSE = 'ip_abuse';
    case MANUAL_ADMIN = 'manual_admin';
}
