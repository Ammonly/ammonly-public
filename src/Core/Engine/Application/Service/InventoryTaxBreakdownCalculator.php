<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use PDO;

/**
 * Calculator for inventory tax breakdown, currency aggregation, and multi-currency summary totals.
 */
final class InventoryTaxBreakdownCalculator
{
    private const string FALLBACK_CURRENCY = 'USD';

    public function __construct(
        private readonly ?string $defaultCurrency = null,
        private readonly ?PDO $pdo = null,
    ) {
    }

    /**
     * Appends line item amounts to tax breakdown accumulator, preserving fractional VAT rates.
     *
     * @param array<string, array{net: float, amount: float}> $taxBreakdown
     * @param float                                           $taxPercent
     * @param float                                           $baseNet
     * @param float                                           $baseTax
     */
    public function accumulateTaxRate(
        array &$taxBreakdown,
        float $taxPercent,
        float $baseNet,
        float $baseTax
    ): void {
        $taxRateKey = $this->formatTaxRateKey($taxPercent);
        if (!isset($taxBreakdown[$taxRateKey])) {
            $taxBreakdown[$taxRateKey] = ['net' => 0.0, 'amount' => 0.0];
        }
        $taxBreakdown[$taxRateKey]['net'] = round($taxBreakdown[$taxRateKey]['net'] + $baseNet, 2);
        $taxBreakdown[$taxRateKey]['amount'] = round($taxBreakdown[$taxRateKey]['amount'] + $baseTax, 2);
    }

    /**
     * Appends line item amounts to currency breakdown accumulator.
     *
     * @param array<string, array<string, mixed>> $currencyBreakdown
     * @param string                              $currency
     * @param float                               $rate
     * @param float                               $net
     * @param float                               $tax
     * @param float                               $gross
     * @param float                               $baseGross
     */
    public function accumulateCurrency(
        array &$currencyBreakdown,
        string $currency,
        float $rate,
        float $net,
        float $tax,
        float $gross,
        float $baseGross
    ): void {
        if (!isset($currencyBreakdown[$currency])) {
            $currencyBreakdown[$currency] = [
                'currency' => $currency,
                'rate' => $rate,
                'net' => 0.0,
                'tax' => 0.0,
                'gross' => 0.0,
                'base_gross' => 0.0,
            ];
        }
        $currencyBreakdown[$currency]['net'] = round($currencyBreakdown[$currency]['net'] + $net, 2);
        $currencyBreakdown[$currency]['tax'] = round($currencyBreakdown[$currency]['tax'] + $tax, 2);
        $currencyBreakdown[$currency]['gross'] = round($currencyBreakdown[$currency]['gross'] + $gross, 2);
        $currencyBreakdown[$currency]['base_gross'] = round(
            $currencyBreakdown[$currency]['base_gross'] + $baseGross,
            2
        );
    }

    /**
     * Calculates final header summary and margin statistics.
     *
     * @param array<string, float>                            $totals
     * @param array<string, float>                            $baseTotals
     * @param array<string, array<string, mixed>>             $currencyBreakdown
     * @param array<string, array{net: float, amount: float}> $taxBreakdown
     * @param string                                          $resolvedCurrency
     * @param float                                           $resolvedExchangeRate
     * @param string|null                                     $baseCurrency
     * @return array<string, mixed>
     */
    public function buildFinalSummary(
        array $totals,
        array $baseTotals,
        array $currencyBreakdown,
        array $taxBreakdown,
        string $resolvedCurrency,
        float $resolvedExchangeRate,
        ?string $baseCurrency = null
    ): array {
        $isMultiCurrency = count($currencyBreakdown) > 1;

        if ($isMultiCurrency) {
            $baseMargin = $baseTotals['margin'] ?? 0.0;
            $baseAfterDiscount = $baseTotals['after_discount'] ?? 0.0;
            $totalMarginAmount = round($baseMargin, 2);
            $totalMarginPercent = $baseAfterDiscount > 0.0
                ? round(($totalMarginAmount / $baseAfterDiscount) * 100.0, 2)
                : 0.0;

            $finalNet = round($baseTotals['net'] ?? 0.0, 2);
            $finalDiscount = round($baseTotals['discount'] ?? 0.0, 2);
            $finalAfterDiscount = round($baseAfterDiscount, 2);
            $finalPurchase = round($baseTotals['purchase'] ?? 0.0, 2);
            $finalTax = round($baseTotals['tax'] ?? 0.0, 2);
            $finalGross = round($baseTotals['gross'] ?? 0.0, 2);
            $finalCurrency = $this->resolveMultiCurrencyBaseCode($baseCurrency, $resolvedCurrency);
            $currencyGrossBase = $finalGross;
        } else {
            $afterDiscount = $totals['after_discount'] ?? 0.0;
            $purchase = $totals['purchase'] ?? 0.0;
            $totalMarginAmount = round($afterDiscount - $purchase, 2);
            $totalMarginPercent = $afterDiscount > 0.0
                ? round(($totalMarginAmount / $afterDiscount) * 100.0, 2)
                : 0.0;

            $finalNet = round($totals['net'] ?? 0.0, 2);
            $finalDiscount = round($totals['discount'] ?? 0.0, 2);
            $finalAfterDiscount = round($afterDiscount, 2);
            $finalPurchase = round($purchase, 2);
            $finalTax = round($totals['tax'] ?? 0.0, 2);
            $finalGross = round($totals['gross'] ?? 0.0, 2);
            $finalCurrency = !empty($currencyBreakdown)
                ? (string) array_key_first($currencyBreakdown)
                : $resolvedCurrency;
            $currencyGrossBase = round($baseTotals['gross'] ?? 0.0, 2);
        }

        return [
            'total_net' => $finalNet,
            'total_discount' => $finalDiscount,
            'total_after_discount' => $finalAfterDiscount,
            'total_purchase' => $finalPurchase,
            'total_margin_amount' => $totalMarginAmount,
            'total_margin_percent' => $totalMarginPercent,
            'total_tax' => $finalTax,
            'total_gross' => $finalGross,
            'tax_breakdown' => $taxBreakdown,
            'currency' => $finalCurrency,
            'exchange_rate' => $resolvedExchangeRate,
            'currency_gross_base' => $currencyGrossBase,
            'is_multi_currency' => $isMultiCurrency,
            'currency_breakdown' => $currencyBreakdown,
        ];
    }

    private function formatTaxRateKey(float $taxPercent): string
    {
        $formatted = rtrim(rtrim(number_format($taxPercent, 2, '.', ''), '0'), '.');
        if ($formatted === '' || $formatted === '-0') {
            $formatted = '0';
        }

        return $formatted . '%';
    }

    private function resolveMultiCurrencyBaseCode(?string $baseCurrency, string $resolvedCurrency): string
    {
        $candidates = [
            $baseCurrency,
            $this->defaultCurrency,
            RuntimeSettingResolver::getString('default_currency', $this->pdo, null, ''),
            $resolvedCurrency,
        ];

        foreach ($candidates as $candidate) {
            $trimmed = strtoupper(trim((string) ($candidate ?? '')));
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return self::FALLBACK_CURRENCY;
    }
}
