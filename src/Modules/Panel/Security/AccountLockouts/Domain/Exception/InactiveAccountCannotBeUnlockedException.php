<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Thrown when attempting to unlock an account whose user status is inactive.
 *
 * In accordance with security policy, deactivated accounts cannot be unlocked
 * until they are first reactivated by an administrator in the User Management module.
 */
final class InactiveAccountCannotBeUnlockedException extends SecurityLockoutException
{
    public function __construct(
        string $message = 'Cannot unlock an account that is marked as inactive. Please reactivate the account first.',
        int $code = 422
    ) {
        parent::__construct($message, $code);
    }
}
