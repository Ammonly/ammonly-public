<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Synchronization state of a structured invoice with KSeF 2.0.
 */
enum KsefSyncStatus: string
{
    case NotApplicable = 'not_applicable';
    case Pending = 'pending';
    case Queued = 'queued';
    case Processing = 'processing';
    case OfflinePending = 'offline_pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';

    public function isAcceptedInKsef(): bool
    {
        return $this === self::Accepted;
    }
}
