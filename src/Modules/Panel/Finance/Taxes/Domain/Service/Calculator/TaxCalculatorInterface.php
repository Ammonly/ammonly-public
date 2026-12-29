<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\LineTaxResult;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingMethod;

/**
 * Strategy interface for calculating tax on a specific line item.
 */
interface TaxCalculatorInterface
{
    /**
     * Calculate line item tax for the given base price, quantity, discount and tax rate.
     *
     * @param float $unitPrice Base unit price
     * @param float $quantity Number of units
     * @param float $discountAmount Total discount deduction on this line
     * @param TaxRate $taxRate Target tax rate
     * @param RoundingMethod $roundingMethod Mathematical rounding method
     * @param float|null $costPrice Optional purchase/cost price (for margin scheme calculations)
     * @return LineTaxResult
     */
    public function calculate(
        float $unitPrice,
        float $quantity,
        float $discountAmount,
        TaxRate $taxRate,
        RoundingMethod $roundingMethod,
        ?float $costPrice = null,
    ): LineTaxResult;
}
