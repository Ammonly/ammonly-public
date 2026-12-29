<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\LineTaxResult;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingMethod;

/**
 * Calculator for Margin Scheme VAT (Special scheme: Tax is calculated only on positive gross margin).
 */
final readonly class MarginVatCalculator extends AbstractTaxCalculator
{
    private const string DEFAULT_MARGIN_CLAUSE = 'Special scheme - Margin procedure';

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
        $sellingTotal = $this->calculateBaseAmount($unitPrice, $quantity, $discountAmount, $roundingMethod);
        $totalCost = ($costPrice !== null) ? $roundingMethod->round($costPrice * $quantity, 2) : 0.0;
        $marginGross = max(0.0, $sellingTotal - $totalCost);

        if ($marginGross <= 0.0 || !$this->isStandardTaxableRate($taxRate)) {
            return $this->buildZeroTaxResult($taxRate, $sellingTotal, self::DEFAULT_MARGIN_CLAUSE);
        }

        $divisor = 1.0 + ($taxRate->ratePercent / 100.0);
        $marginNet = $roundingMethod->round($marginGross / $divisor, 2);
        $taxOnMargin = $roundingMethod->round($marginGross - $marginNet, 2);
        $effectiveNet = $roundingMethod->round($sellingTotal - $taxOnMargin, 2);

        return $this->buildResult(
            taxRate: $taxRate,
            netAmount: $effectiveNet,
            taxAmount: $taxOnMargin,
            grossAmount: $sellingTotal,
            whtAmount: 0.0,
            defaultLegalClause: self::DEFAULT_MARGIN_CLAUSE
        );
    }
}
