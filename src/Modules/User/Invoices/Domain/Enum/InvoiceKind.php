<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical FA(3) RodzajFaktury document classification plus internal Proforma.
 */
enum InvoiceKind: string
{
    case Vat = 'VAT';
    case Advance = 'ZAL';
    case Settlement = 'ROZ';
    case Simplified = 'UPR';
    case Correction = 'KOR';
    case AdvanceCorrection = 'KOR_ZAL';
    case SettlementCorrection = 'KOR_ROZ';
    case Proforma = 'PROFORMA';

    public function isStructuredFa3(): bool
    {
        return $this !== self::Proforma;
    }

    public function isCorrection(): bool
    {
        return in_array($this, [self::Correction, self::AdvanceCorrection, self::SettlementCorrection], true);
    }

    public function isAdvance(): bool
    {
        return $this === self::Advance || $this === self::AdvanceCorrection;
    }

    public function isSettlement(): bool
    {
        return $this === self::Settlement || $this === self::SettlementCorrection;
    }

    public function isSimplified(): bool
    {
        return $this === self::Simplified;
    }
}
