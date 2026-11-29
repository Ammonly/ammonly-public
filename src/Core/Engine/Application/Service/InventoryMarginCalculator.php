<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Calculator for inventory line item margins, markups, discounts, and base currency conversions.
 */
final class InventoryMarginCalculator
{
    /**
     * Calculates financial values and margins for a single line item.
     *
     * @param array<string, mixed> $item
     * @param float                $exchangeRate
     * @param bool                 $enableDiscounts
     * @param bool                 $enableTaxes
     * @return array<string, float>
     */
    public function calculateItemFinancials(
        array $item,
        float $exchangeRate,
        bool $enableDiscounts = true,
        bool $enableTaxes = true
    ): array {
        $rawQty = (float) ($item['quantity'] ?? 1.0);
        $qty = $rawQty > 0.0 ? $rawQty : 1.0;
        $safeRate = $exchangeRate > 0.0 ? $exchangeRate : 1.0;
        $unitPrice = max(0.0, (float) ($item['unit_price'] ?? 0.0));
        $rawDiscountPercent = $enableDiscounts ? (float) ($item['discount_percent'] ?? 0.0) : 0.0;
        $discountPercent = min(100.0, max(0.0, $rawDiscountPercent));
        $taxPercent = $enableTaxes ? max(0.0, (float) ($item['tax_percent'] ?? 23.0)) : 0.0;
        $purchaseCost = max(0.0, (float) ($item['purchase_cost'] ?? 0.0));

        $netAmount = round($qty * $unitPrice, 2);
        [$discountAmount, $discountPercent] = $this->resolveDiscountValues(
            $item,
            $netAmount,
            $discountPercent,
            $enableDiscounts
        );

        $priceAfterDiscount = max(0.0, round($netAmount - $discountAmount, 2));
        $unitPriceAfterDiscount = round($priceAfterDiscount / $qty, 2);
        [$taxPercent, $taxAmount] = $this->resolveTaxValues($item, $priceAfterDiscount, $taxPercent, $enableTaxes);
        $grossAmount = $enableTaxes ? round($priceAfterDiscount + $taxAmount, 2) : $priceAfterDiscount;

        $totalItemPurchase = round($qty * $purchaseCost, 2);
        $marginAmount = round($priceAfterDiscount - $totalItemPurchase, 2);
        [$marginPercent, $markupPercent] = $this->calculateMarginAndMarkup(
            $marginAmount,
            $priceAfterDiscount,
            $totalItemPurchase
        );

        $baseNet = round($priceAfterDiscount * $safeRate, 2);
        $baseDiscount = round($discountAmount * $safeRate, 2);
        $baseTax = round($taxAmount * $safeRate, 2);
        $baseGross = round($grossAmount * $safeRate, 2);
        $basePurchase = round($totalItemPurchase * $safeRate, 2);
        $baseMargin = round($baseNet - $basePurchase, 2);

        return [
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'discount_percent' => $discountPercent,
            'discount_amount' => $discountAmount,
            'tax_percent' => $taxPercent,
            'tax_amount' => $taxAmount,
            'purchase_cost' => $purchaseCost,
            'net_amount' => $netAmount,
            'price_after_discount' => $priceAfterDiscount,
            'unit_price_after_discount' => $unitPriceAfterDiscount,
            'gross_amount' => $grossAmount,
            'total_purchase' => $totalItemPurchase,
            'margin_amount' => $marginAmount,
            'margin_percent' => $marginPercent,
            'markup_percent' => $markupPercent,
            'base_net' => $baseNet,
            'base_discount' => $baseDiscount,
            'base_tax' => $baseTax,
            'base_gross' => $baseGross,
            'base_purchase' => $basePurchase,
            'base_margin' => $baseMargin,
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array{0: float, 1: float}
     */
    private function resolveDiscountValues(
        array $item,
        float $netAmount,
        float $discountPercent,
        bool $enableDiscounts
    ): array {
        if (!$enableDiscounts) {
            return [0.0, 0.0];
        }

        $rawDiscountAmount = (float) ($item['discount_amount'] ?? 0.0);
        $boundedAmount = min($netAmount, max(0.0, $rawDiscountAmount));
        $discountMode = (string) ($item['discount_mode'] ?? '');

        if ($discountMode === 'percent' || ($discountPercent > 0.0 && $boundedAmount === 0.0)) {
            $amount = min($netAmount, max(0.0, round(($netAmount * $discountPercent) / 100.0, 2)));
            $percent = $discountPercent;
        } elseif ($boundedAmount > 0.0) {
            $amount = $boundedAmount;
            $computedPct = $netAmount > 0.0 ? round(($boundedAmount / $netAmount) * 100.0, 2) : 0.0;
            $percent = $discountPercent === 0.0 ? min(100.0, max(0.0, $computedPct)) : $discountPercent;
        } else {
            $amount = 0.0;
            $percent = $discountPercent;
        }

        return [$amount, $percent];
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function calculateMarginAndMarkup(
        float $marginAmount,
        float $priceAfterDiscount,
        float $totalItemPurchase
    ): array {
        $marginPercent = $priceAfterDiscount > 0.0
            ? round(($marginAmount / $priceAfterDiscount) * 100.0, 2)
            : 0.0;
        $markupPercent = $totalItemPurchase > 0.0
            ? round(($marginAmount / $totalItemPurchase) * 100.0, 2)
            : 0.0;

        return [$marginPercent, $markupPercent];
    }

    /**
     * Preserves historical stored tax amounts and JSON tax parameters when `tax_percent` is zero.
     *
     * @param array<string, mixed> $item
     * @return array{0: float, 1: float}
     */
    private function resolveTaxValues(
        array $item,
        float $priceAfterDiscount,
        float $taxPercent,
        bool $enableTaxes
    ): array {
        if (!$enableTaxes) {
            return [0.0, 0.0];
        }
        $effectivePct = ($taxPercent <= 0.0 && !empty($item['tax_param_json']))
            ? $this->extractTaxPercentFromJson($item['tax_param_json'])
            : $taxPercent;
        if ($effectivePct > 0.0) {
            return [$effectivePct, round(($priceAfterDiscount * $effectivePct) / 100.0, 2)];
        }
        $storedTax = max(0.0, (float) ($item['tax_amount'] ?? 0.0));
        $useStored = empty($item['_recalc']) && $storedTax > 0.0;
        $derivedPct = ($useStored && $priceAfterDiscount > 0.0)
            ? round(($storedTax / $priceAfterDiscount) * 100.0, 2)
            : 0.0;

        return $useStored ? [$derivedPct, round($storedTax, 2)] : [0.0, 0.0];
    }

    private function extractTaxPercentFromJson(mixed $raw): float
    {
        $decoded = null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
        } elseif (is_array($raw)) {
            $decoded = $raw;
        }
        if (!is_array($decoded)) {
            return 0.0;
        }
        foreach (['value', 'rate', 'tax_percent', 'groupTax', 'individualTax', 'globalTax'] as $key) {
            if (isset($decoded[$key]) && is_numeric($decoded[$key]) && (float) $decoded[$key] > 0.0) {
                return (float) $decoded[$key];
            }
        }

        return 0.0;
    }
}
