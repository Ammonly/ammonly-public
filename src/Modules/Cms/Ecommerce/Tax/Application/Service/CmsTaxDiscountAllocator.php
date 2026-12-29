<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Cart\Infrastructure\Repository\SqlCmsCartWalletAndSavedRepository;
use App\Modules\Cms\Ecommerce\Tax\Application\DTO\CmsTaxCalculationResultDto;
use PDO;

/**
 * Penny-exact multi-rate VAT pro-rata discount allocator, `#89 Discounts` (`s_mod_discounts_records`)
 * default catalog discount evaluator, and free-shipping threshold progress bar calculator.
 */
final readonly class CmsTaxDiscountAllocator
{
    public const array EMPTY_DISCOUNT = [
        'discount_gross'   => 0.0,
        'applied_label'    => null,
        'applied_code'     => null,
        'is_free_shipping' => false,
    ];

    /**
     * Evaluates active `#89 Discounts` (`s_mod_discounts_records` `is_default = 1`) catalog discount.
     *
     * @return array{discount_gross: float, applied_label: ?string, applied_code: ?string, is_free_shipping: bool}
     */
    public static function evaluateDefaultCatalogDiscount(
        PDO $pdo,
        float $cartGross,
        ?string $tablePrefix = null
    ): array {
        if ($cartGross <= 0.0) {
            return self::EMPTY_DISCOUNT;
        }
        $row = (new SqlCmsCartWalletAndSavedRepository($pdo, $tablePrefix))->fetchActiveDefaultDiscountRow();
        if ($row === null) {
            return self::EMPTY_DISCOUNT;
        }
        $val = (float) $row['discount_value'];
        $disc = $row['discount_type'] === 'percent'
            ? round($cartGross * ($val / 100.0), 2)
            : min($cartGross, round($val, 2));

        return $disc > 0.0 ? [
            'discount_gross'   => $disc,
            'applied_label'    => (string) $row['discount_name'],
            'applied_code'     => (string) $row['discount_code'],
            'is_free_shipping' => false,
        ] : self::EMPTY_DISCOUNT;
    }

    /**
     * Builds the cart free-shipping progress bar summary from the configured `free_shipping_threshold`.
     *
     * @return array{
     *   percent: int,
     *   next_label: string,
     *   remaining_gross: float,
     *   stages: list<array{threshold: float, code: string, reached: bool}>
     * }
     */
    public static function resolveFreeShippingProgressBar(float $cartGross, float $freeShipThreshold = 0.0): array
    {
        if ($freeShipThreshold <= 0.0) {
            return [
                'percent'         => 100,
                'next_label'      => 'all_rewards_unlocked',
                'remaining_gross' => 0.0,
                'stages'          => [],
            ];
        }
        $threshold = round($freeShipThreshold, 2);
        $reached = $cartGross >= $threshold;
        $remaining = $reached ? 0.0 : round($threshold - max(0.0, $cartGross), 2);
        $pct = (int) min(100, max(0, round((max(0.0, $cartGross) / max(0.01, $threshold)) * 100.0)));

        return [
            'percent'         => $pct,
            'next_label'      => $reached ? 'all_rewards_unlocked' : 'free_shipping',
            'remaining_gross' => $remaining,
            'stages'          => [['threshold' => $threshold, 'code' => 'free_shipping', 'reached' => $reached]],
        ];
    }

    /**
     * @param array<string, array{rate: float, net: float, tax: float, gross: float}> $vatBuckets
     * @return array<string, array{rate: float, net: float, tax: float, gross: float}>
     */
    public static function allocateDiscountAcrossVatBuckets(array $vatBuckets, float $discountGross): array
    {
        $totalGross = 0.0;
        foreach ($vatBuckets as $bucket) {
            $totalGross += $bucket['gross'];
        }
        $effectiveDiscount = min($totalGross, max(0.0, round($discountGross, 2)));
        if ($vatBuckets === [] || $totalGross <= 0.0 || $effectiveDiscount <= 0.0) {
            return $vatBuckets;
        }

        $targetTotalGross = round($totalGross - $effectiveDiscount, 2);
        $allocated = [];
        $runningGross = 0.0;
        $largestKey = null;
        $largestGross = -1.0;

        foreach ($vatBuckets as $key => $bucket) {
            $discPart = round($effectiveDiscount * ($bucket['gross'] / $totalGross), 2);
            $newGross = max(0.0, round($bucket['gross'] - $discPart, 2));
            $allocated[$key] = ['rate' => $bucket['rate'], 'gross' => $newGross, 'net' => 0.0, 'tax' => 0.0];
            $runningGross = round($runningGross + $newGross, 2);
            if ($bucket['gross'] > $largestGross) {
                $largestGross = $bucket['gross'];
                $largestKey = $key;
            }
        }

        $pennyDiff = round($targetTotalGross - $runningGross, 2);
        if ($largestKey !== null && abs($pennyDiff) >= 0.01) {
            $allocated[$largestKey]['gross'] = max(0.0, round($allocated[$largestKey]['gross'] + $pennyDiff, 2));
        }

        foreach ($allocated as $key => $row) {
            $rate = $row['rate'];
            $net = $rate > 0.0 ? round($row['gross'] / (1.0 + ($rate / 100.0)), 2) : $row['gross'];
            $allocated[$key]['net'] = $net;
            $allocated[$key]['tax'] = round($row['gross'] - $net, 2);
        }

        return $allocated;
    }

    /**
     * Applies an order-level gross discount to goods first (pro rata across VAT baskets) and any remainder to shipping,
     * detaching merged shipping from `taxBreakdown` before allocation so shipping is counted exactly once.
     */
    public static function applyDiscountToTaxResult(
        CmsTaxCalculationResultDto $res,
        float $discountGross
    ): CmsTaxCalculationResultDto {
        $effDisc = max(0.0, round($discountGross, 2));
        if ($effDisc <= 0.0 || $res->totalGross <= 0.0) {
            return $res;
        }
        $itemsGrossBefore = max(0.0, round($res->totalGross - $res->shippingGross, 2));
        $itemDisc = min($itemsGrossBefore, $effDisc);
        $shipRate = $res->shippingRatePercent ?? (($res->shippingNet > 0.0 && $res->shippingTax > 0.0)
            ? round(($res->shippingTax / $res->shippingNet) * 100.0, 2)
            : 0.0);
        $buckets = self::extractTaxBreakdownBuckets($res, $itemsGrossBefore);
        $shipKey = self::detachShippingFromBuckets($buckets, $res, $itemsGrossBefore, $shipRate);
        $allocated = self::allocateDiscountAcrossVatBuckets($buckets, $itemDisc);

        $remShipDisc = max(0.0, round($effDisc - $itemDisc, 2));
        $shipGross = max(0.0, round($res->shippingGross - $remShipDisc, 2));
        $shipNet = $shipRate > 0.0 ? round($shipGross / (1.0 + ($shipRate / 100.0)), 2) : $shipGross;
        $shipTax = round($shipGross - $shipNet, 2);

        $subNet = 0.0;
        $itemsTax = 0.0;
        $itemsGross = 0.0;
        $newBreakdown = [];
        foreach ($allocated as $k => $row) {
            $subNet = round($subNet + $row['net'], 2);
            $itemsTax = round($itemsTax + $row['tax'], 2);
            $itemsGross = round($itemsGross + $row['gross'], 2);
            $withShipping = $k === $shipKey;
            $origIdx = (int) substr($k, 2);
            $origNote = $res->taxBreakdown[$origIdx]['legal_note'] ?? $res->legalExemptionNote;
            $newBreakdown[] = [
                'rate_percent' => $row['rate'],
                'net_amount'   => $withShipping ? round($row['net'] + $shipNet, 2) : $row['net'],
                'tax_amount'   => $withShipping ? round($row['tax'] + $shipTax, 2) : $row['tax'],
                'gross_amount' => $withShipping ? round($row['gross'] + $shipGross, 2) : $row['gross'],
                'legal_note'   => $origNote,
            ];
        }

        return new CmsTaxCalculationResultDto(
            subtotalNet: $subNet,
            totalTax: round($itemsTax + $shipTax, 2),
            totalGross: round($itemsGross + $shipGross, 2),
            shippingNet: $shipNet,
            shippingTax: $shipTax,
            shippingGross: $shipGross,
            isReverseCharge: $res->isReverseCharge,
            isExport: $res->isExport,
            legalExemptionNote: $res->legalExemptionNote,
            taxBreakdown: $newBreakdown,
            shippingRatePercent: $res->shippingRatePercent
        );
    }

    /**
     * @param array<string, array{rate: float, net: float, tax: float, gross: float}> $buckets
     */
    private static function detachShippingFromBuckets(
        array &$buckets,
        CmsTaxCalculationResultDto $res,
        float $itemsGrossBefore,
        float $shipRate
    ): ?string {
        if ($res->shippingGross <= 0.0 || $buckets === []) {
            return null;
        }
        $sumGross = 0.0;
        foreach ($buckets as $bucket) {
            $sumGross = round($sumGross + $bucket['gross'], 2);
        }
        if (abs($sumGross - $res->totalGross) >= abs($sumGross - $itemsGrossBefore)) {
            return null;
        }

        $shipKey = array_key_first($buckets);
        foreach ($buckets as $key => $bucket) {
            if (abs($bucket['rate'] - $shipRate) < abs($buckets[$shipKey]['rate'] - $shipRate)) {
                $shipKey = $key;
            }
        }
        $shipBucket = $buckets[$shipKey];
        $buckets[$shipKey] = [
            'rate'  => $shipBucket['rate'],
            'net'   => max(0.0, round($shipBucket['net'] - $res->shippingNet, 2)),
            'tax'   => max(0.0, round($shipBucket['tax'] - $res->shippingTax, 2)),
            'gross' => max(0.0, round($shipBucket['gross'] - $res->shippingGross, 2)),
        ];

        return $shipKey;
    }

    /**
     * @return array<string, array{rate: float, net: float, tax: float, gross: float}>
     */
    private static function extractTaxBreakdownBuckets(
        CmsTaxCalculationResultDto $res,
        float $itemsGrossBefore
    ): array {
        $buckets = [];
        foreach ($res->taxBreakdown as $idx => $b) {
            $buckets['b_' . $idx] = [
                'rate'  => (float) ($b['rate_percent'] ?? 0.0),
                'net'   => (float) ($b['net_amount'] ?? 0.0),
                'tax'   => (float) ($b['tax_amount'] ?? 0.0),
                'gross' => (float) ($b['gross_amount'] ?? 0.0),
            ];
        }
        if ($buckets === [] && $itemsGrossBefore > 0.0) {
            $inferredRate = $res->subtotalNet > 0.0
                ? round((($itemsGrossBefore / $res->subtotalNet) - 1.0) * 100.0, 2)
                : 0.0;
            $buckets['b_0'] = [
                'rate'  => max(0.0, $inferredRate),
                'net'   => $res->subtotalNet,
                'tax'   => round($itemsGrossBefore - $res->subtotalNet, 2),
                'gross' => $itemsGrossBefore,
            ];
        }

        return $buckets;
    }
}
