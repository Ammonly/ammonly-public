<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Five-stage invoice lifecycle workflow.
 *
 * Record-level edit locks and status irreversibility are governed declaratively via `#19 system_picklists`
 * (`locks_record_edit`, `is_lock_irreversible`, `unlock_action`) and external KSeF circulation checks.
 */
enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Verification = 'verification';
    case PendingApproval = 'pending_approval';
    case Accepted = 'accepted';
    case Cancelled = 'cancelled';

    /**
     * Evaluates whether a target status belongs to the invoice workflow graph before picklist lock evaluation.
     */
    public function canTransitionTo(self $target): bool
    {
        return in_array($target, self::cases(), true);
    }

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Verification;
    }
}
