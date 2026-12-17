<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Domain\Event;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain event dispatched after a sales invoice is formally approved, numbered, and frozen in FA(3) XML.
 */
final readonly class InvoiceIssuedEvent
{
    public function __construct(
        public int $invoiceId,
        public string $invoiceNumber,
        public string $invoiceKind,
        public string $buyerEntityType,
        public string $currency,
        public string $grandTotal,
        public string $xmlSha256Hex,
        public int $actorUserId,
        public ?int $orderId = null,
    ) {
    }
}
