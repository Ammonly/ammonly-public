<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Thrown when an administrative unlock is attempted by an account that lacks superuser privileges.
 */
final class UnauthorizedUnlockException extends SecurityLockoutException
{
    public function __construct(
        string $message = 'Administrative unlock requires superuser privileges.',
        int $code = 403
    ) {
        parent::__construct($message, $code);
    }
}
