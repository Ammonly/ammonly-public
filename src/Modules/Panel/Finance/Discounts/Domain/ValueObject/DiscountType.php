<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enumeration representing discount calculation types (percentage vs fixed amount).
 */
enum DiscountType: string
{
    case PERCENT = 'percent';
    case AMOUNT = 'amount';

    /**
     * Get human-readable label for discount type.
     */
    public function label(): string
    {
        return match ($this) {
            self::PERCENT => 'Percentage (%)',
            self::AMOUNT => 'Fixed Amount',
        };
    }
}
