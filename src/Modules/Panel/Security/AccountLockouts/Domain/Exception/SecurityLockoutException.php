<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Base domain exception for security and lockout violations.
 */
class SecurityLockoutException extends RuntimeException
{
}
