<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Mail\MailReputation\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Administrator override modes managed from the Panel control plane (`p_`).
 */
enum ReputationOverrideMode: string
{
    case None = 'none';
    case TimestampedTrusted = 'timestamped_trusted';
    case PermanentTrusted = 'permanent_trusted';
    case ForceBlocked = 'force_blocked';
}
