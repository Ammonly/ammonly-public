<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Standard Security Audit Event Types.
 *
 * Covers NIST SP 800-53 AU-2 and OWASP ASVS V7.3 mandatory audit event categories.
 *
 * @package App\Core\Audit\Domain\Model
 */
enum SecurityEventType: string
{
    case RATE_LIMIT_EXCEEDED = 'RATE_LIMIT_EXCEEDED';
    case CSRF_VIOLATION      = 'CSRF_VIOLATION';
    case UNAUTHORIZED_ACCESS = 'UNAUTHORIZED_ACCESS';
    case PERMISSION_DENIED   = 'PERMISSION_DENIED';
    case AUTH_FAILURE        = 'AUTH_FAILURE';
    case AUTH_SUCCESS        = 'AUTH_SUCCESS';
    case CSP_VIOLATION       = 'CSP_VIOLATION';
    case SUSPICIOUS_INPUT    = 'SUSPICIOUS_INPUT';
    case API_KEY_EVENT       = 'API_KEY_EVENT';
    case SYSTEM_ERROR        = 'SYSTEM_ERROR';
    case USER_IMPERSONATION_START = 'USER_IMPERSONATION_START';
    case USER_IMPERSONATION_STOP  = 'USER_IMPERSONATION_STOP';
}
