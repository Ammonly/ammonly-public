<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Tax\Domain\Service\Calculator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Tax\Domain\Model\TaxRate;
use App\Modules\Tax\Domain\ValueObject\LineTaxResult;
use App\Modules\Tax\Domain\ValueObject\RoundingMethod;

/**
 * Calculator for Exclusive Tax (Standard B2B: Unit price is Net, Tax is added on top).
 */
final readonly class ExclusiveVatCalculator extends AbstractTaxCalculator
{
    /**
     * @inheritDoc
     */
    public function calculate(
        float $unitPrice,
        float $quantity,
        float $discountAmount,
        TaxRate $taxRate,
        RoundingMethod $roundingMethod,
        ?float $costPrice = null,
    ): LineTaxResult {
        $net = $this->calculateBaseAmount($unitPrice, $quantity, $discountAmount, $roundingMethod);

        if (!$this->isStandardTaxableRate($taxRate)) {
            return $this->buildZeroTaxResult($taxRate, $net);
        }

        $rawTax = $net * ($taxRate->ratePercent / 100.0);
        $tax = $roundingMethod->round($rawTax, 2);
        $gross = $roundingMethod->round($net + $tax, 2);

        return $this->buildResult($taxRate, $net, $tax, $gross);
    }
}
