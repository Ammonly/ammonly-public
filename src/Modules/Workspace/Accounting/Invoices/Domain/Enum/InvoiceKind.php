<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical KSeF FA(3) `TRodzajFaktury` statutory sales invoice classification.
 *
 * Non-accounting commercial proformas reside in dedicated module `#73 proforma_invoices`.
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

    public function isStructuredFa3(): bool
    {
        return true;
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

    public function requiresP15Zk(): bool
    {
        return $this === self::AdvanceCorrection || $this === self::SettlementCorrection;
    }

    public function seriesPrefixCode(): string
    {
        return match ($this) {
            self::Vat => 'FV',
            self::Advance => 'FZAL',
            self::Settlement => 'FROZ',
            self::Simplified => 'FUPR',
            self::Correction, self::AdvanceCorrection, self::SettlementCorrection => 'FKOR',
        };
    }
}
