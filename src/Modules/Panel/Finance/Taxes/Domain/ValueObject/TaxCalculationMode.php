<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enumeration representing the calculation mode of a tax rate.
 */
enum TaxCalculationMode: string
{
    case EXCLUSIVE = 'exclusive';
    case INCLUSIVE = 'inclusive';
    case MARGIN = 'margin';
    case WHT = 'wht';

    /**
     * Get human-readable label for calculation mode.
     */
    public function label(): string
    {
        return match ($this) {
            self::EXCLUSIVE => 'Exclusive (Net + Tax)',
            self::INCLUSIVE => 'Inclusive (Gross included)',
            self::MARGIN => 'Margin Scheme (Tax on margin)',
            self::WHT => 'Withholding Tax (Deduction)',
        };
    }
}
