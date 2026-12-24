<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical allowlist of operational (non-fiscal) columns that may remain mutable on finalized fiscal documents.
 */
final readonly class FiscalOperationalFieldAllowlist
{
    /** @var list<string> */
    public const array FIELDS = [
        'is_shared',
        'payment_status',
        'paid_amount',
        'remaining_amount',
        'paid_date',
        'ksef_sync_status',
        'ksef_number',
        'ksef_session_ref',
        'ksef_invoice_ref',
        'ksef_upo_ref',
        'ksef_qr_verification_url',
        'ksef_qr_certificate_url',
        'ksef_accepted_at',
        'co_owners',
        'owner',
    ];
}
