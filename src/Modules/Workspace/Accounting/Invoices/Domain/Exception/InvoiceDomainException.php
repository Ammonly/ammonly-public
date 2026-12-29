<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Domain exception raised when fiscal, lifecycle, or FA(3) invariants are violated.
 */
final class InvoiceDomainException extends DomainException
{
    /**
     * @param list<string> $errors
     */
    public function __construct(
        string $message,
        public readonly array $errors = [],
        int $code = 422,
    ) {
        parent::__construct($message, $code);
    }

    public static function immutableRecord(string $invoiceNumber): self
    {
        return new self(
            sprintf(
                'Invoice "%s" is already accepted and immutable. Issue a correction invoice (KOR) instead.',
                $invoiceNumber
            ),
            ['invoice_immutable'],
            409
        );
    }

    public static function invalidStatusTransition(string $from, string $to): self
    {
        return new self(
            sprintf('Cannot transition invoice status from "%s" to "%s".', $from, $to),
            ['invalid_status_transition'],
            409
        );
    }

    /**
     * @param list<string> $violations
     */
    public static function validationFailed(array $violations): self
    {
        return new self(
            'Invoice failed FA(3) pre-flight or XSD schema validation: ' . implode('; ', $violations),
            $violations,
            422
        );
    }
}
