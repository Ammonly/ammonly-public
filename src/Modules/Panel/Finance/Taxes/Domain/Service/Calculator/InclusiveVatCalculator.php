<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\LineTaxResult;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingMethod;

/**
 * Calculator for Inclusive Tax (B2C / Retail: Unit price is Gross, Tax is extracted).
 */
final readonly class InclusiveVatCalculator extends AbstractTaxCalculator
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
        $gross = $this->calculateBaseAmount($unitPrice, $quantity, $discountAmount, $roundingMethod);

        if (!$this->isStandardTaxableRate($taxRate)) {
            return $this->buildZeroTaxResult($taxRate, $gross);
        }

        $divisor = 1.0 + ($taxRate->ratePercent / 100.0);
        $net = $roundingMethod->round($gross / $divisor, 2);
        $tax = $roundingMethod->round($gross - $net, 2);

        return $this->buildResult($taxRate, $net, $tax, $gross);
    }
}
