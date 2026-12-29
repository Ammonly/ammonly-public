<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enumeration representing legal tax status for fiscal and accounting reporting.
 */
enum TaxStatus: string
{
    case STANDARD = 'standard';
    case ZERO_RATED = 'zero_rated';
    case EXEMPT = 'exempt';
    case REVERSE_CHARGE = 'reverse_charge';
    case OUT_OF_SCOPE = 'out_of_scope';

    /**
     * Get human-readable label for legal tax status.
     */
    public function label(): string
    {
        return match ($this) {
            self::STANDARD => 'Standard Rate',
            self::ZERO_RATED => 'Zero Rated (0%)',
            self::EXEMPT => 'Exempt (ZW)',
            self::REVERSE_CHARGE => 'Reverse Charge (NP/OO)',
            self::OUT_OF_SCOPE => 'Out of Scope',
        };
    }
}
