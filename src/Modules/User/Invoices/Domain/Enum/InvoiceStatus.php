<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Five-stage invoice lifecycle workflow.
 */
enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Verification = 'verification';
    case PendingApproval = 'pending_approval';
    case Accepted = 'accepted';
    case Cancelled = 'cancelled';

    /**
     * Evaluates whether a status transition is legally and operationally permitted.
     */
    public function canTransitionTo(self $target, bool $hasEnteredLegalCirculation = false): bool
    {
        if ($this === $target) {
            return true;
        }

        $allowed = match ($this) {
            self::Draft => [self::Verification, self::PendingApproval, self::Accepted, self::Cancelled],
            self::Verification => [self::Draft, self::PendingApproval, self::Accepted, self::Cancelled],
            self::PendingApproval => [self::Verification, self::Accepted, self::Cancelled],
            self::Accepted => $hasEnteredLegalCirculation ? [] : [self::Cancelled],
            self::Cancelled => [],
        };

        return in_array($target, $allowed, true);
    }

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Verification;
    }
}
