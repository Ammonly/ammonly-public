<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\LineTaxResult;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingMethod;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxStatus;

/**
 * Base abstract calculator providing shared base amount calculation, zero-tax resolution,
 * and result formatting for specialized tax calculation algorithms.
 */
abstract readonly class AbstractTaxCalculator implements TaxCalculatorInterface
{
    /**
     * Calculates rounded base amount after discount.
     */
    protected function calculateBaseAmount(
        float $unitPrice,
        float $quantity,
        float $discountAmount,
        RoundingMethod $roundingMethod
    ): float {
        $raw = max(0.0, ($unitPrice * $quantity) - $discountAmount);
        return $roundingMethod->round($raw, 2);
    }

    /**
     * Checks if given tax rate requires standard non-zero calculation.
     */
    protected function isStandardTaxableRate(TaxRate $taxRate): bool
    {
        return $taxRate->taxStatus === TaxStatus::STANDARD && $taxRate->ratePercent > 0.0;
    }

    /**
     * Builds standardized LineTaxResult.
     */
    protected function buildResult(
        TaxRate $taxRate,
        float $netAmount,
        float $taxAmount,
        float $grossAmount,
        float $whtAmount = 0.0,
        ?string $defaultLegalClause = null
    ): LineTaxResult {
        return new LineTaxResult(
            taxCode: $taxRate->taxCode,
            taxName: $taxRate->taxName,
            ratePercent: $taxRate->ratePercent,
            calculationMode: $taxRate->calculationMode,
            taxStatus: $taxRate->taxStatus,
            netAmount: $netAmount,
            taxAmount: $taxAmount,
            grossAmount: $grossAmount,
            whtAmount: $whtAmount,
            legalClause: $taxRate->legalExemptionNote ?? $defaultLegalClause,
            fiscalCode: $taxRate->fiscalCode,
        );
    }

    /**
     * Builds zero-tax LineTaxResult for exempt, reverse charge, or 0% rates.
     */
    protected function buildZeroTaxResult(
        TaxRate $taxRate,
        float $amount,
        ?string $defaultLegalClause = null
    ): LineTaxResult {
        return $this->buildResult(
            taxRate: $taxRate,
            netAmount: $amount,
            taxAmount: 0.0,
            grossAmount: $amount,
            whtAmount: 0.0,
            defaultLegalClause: $defaultLegalClause
        );
    }
}
