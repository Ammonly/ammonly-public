<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Mail\MailReputation\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Effective and computed reputation states for sender domains and mail-server IPs.
 */
enum ReputationStatus: string
{
    case Trusted = 'trusted';
    case Neutral = 'neutral';
    case Untrusted = 'untrusted';
    case Blocked = 'blocked';

    public function allowsRemoteImages(): bool
    {
        return $this === self::Trusted;
    }
}
