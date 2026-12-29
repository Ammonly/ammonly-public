<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Authentication Failure and Success Status Codes.
 *
 * Defines integer codes representing authentication attempt outcomes
 * and maps them to human-readable message keys.
 *
 * @package App\Modules\Workspace\Start\Users\Domain\Model
 */
enum AuthFailureReason: int
{
    case BLOCKED_IP = 0;
    case INVALID_LOGIN = 1;
    case INVALID_PASSWORD = 2;
    case INVALID_MFA = 3;
    case BLOCKED_ACCOUNT = 4;
    case SSO_DENIED = 5;
    case MFA_ENROLLMENT_REQUIRED = 6;
    case SUCCESS = 9;
    case REGISTERED_LOGIN = 10;
    case LOGOUT = 11;
    case SESSION_EXPIRED = 12;

    /**
     * Gets human-readable description message for failure reason code.
     *
     * @return string Description label.
     */
    public function label(): string
    {
        return match ($this) {
            self::BLOCKED_IP              => 'IP address blocked',
            self::INVALID_LOGIN           => 'Invalid login or user not found',
            self::INVALID_PASSWORD        => 'Invalid password',
            self::INVALID_MFA             => 'Invalid MFA code',
            self::BLOCKED_ACCOUNT         => 'Account temporarily locked due to multiple failed attempts',
            self::SSO_DENIED              => 'Single sign-on denied by identity provider',
            self::MFA_ENROLLMENT_REQUIRED => 'MFA enrollment required by profile policy',
            self::SUCCESS                 => 'Logged in successfully',
            self::REGISTERED_LOGIN        => 'Account registered and logged in',
            self::LOGOUT                  => 'Logged out',
            self::SESSION_EXPIRED         => 'Session expired',
        };
    }
}
