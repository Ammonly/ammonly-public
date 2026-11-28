<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Security Event Severity Classification.
 *
 * Maps to NIST SP 800-53 / OWASP ASVS incident priority levels.
 *
 * @package App\Core\Audit\Domain\Model
 */
enum SecurityEventSeverity: string
{
    case LOW      = 'LOW';
    case MEDIUM   = 'MEDIUM';
    case HIGH     = 'HIGH';
    case CRITICAL = 'CRITICAL';
}
