<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\LineTaxResult;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingMethod;

/**
 * Calculator for Withholding Tax (WHT: Deducted at source from payable amount).
 */
final readonly class WithholdingTaxCalculator extends AbstractTaxCalculator
{
    private const string DEFAULT_WHT_CLAUSE = 'Withholding tax deduction';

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
        $rawWht = $net * ($taxRate->ratePercent / 100.0);
        $wht = $roundingMethod->round($rawWht, 2);

        return $this->buildResult(
            taxRate: $taxRate,
            netAmount: $net,
            taxAmount: 0.0,
            grossAmount: $net,
            whtAmount: $wht,
            defaultLegalClause: self::DEFAULT_WHT_CLAUSE
        );
    }
}
