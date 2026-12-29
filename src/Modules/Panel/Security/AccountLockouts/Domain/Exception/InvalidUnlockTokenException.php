<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Thrown when an account unlock token is missing, expired, consumed, or cryptographically invalid.
 */
final class InvalidUnlockTokenException extends SecurityLockoutException
{
    public function __construct(
        string $message = 'The account unlock link is invalid, expired, or has already been used.',
        int $code = 400
    ) {
        parent::__construct($message, $code);
    }
}
