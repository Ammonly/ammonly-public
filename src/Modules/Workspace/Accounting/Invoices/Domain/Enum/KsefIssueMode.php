<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * KSeF 2.0 structured invoice issuance modes.
 */
enum KsefIssueMode: string
{
    case OutsideKsef = 'outside_ksef';
    case Online = 'online';
    case Offline24 = 'offline24';
    case OfflineUnavailable = 'offline_unavailable';
    case Emergency = 'emergency';

    public function requiresOfflineDualQr(): bool
    {
        return in_array($this, [self::Offline24, self::OfflineUnavailable, self::Emergency], true);
    }
}
