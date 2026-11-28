<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Cart\Domain\Model\CartItem;
use App\Modules\Shop\Coupons\Domain\Model\Coupon;
use App\Modules\Shop\Coupons\Infrastructure\Repository\SqlShopCouponRepository;
use App\Modules\Shop\Tax\Application\DTO\ShopTaxCalculationResultDto;
use DateTimeImmutable;
use PDO;

/**
 * 2-Phase Storefront Promotion Engine bridged with native `#89 Discounts` (`s_mod_discounts_records`),
 * codeless automatic cart rules (`is_auto_apply = 1` + campaign budgets), dynamic milestone progress bar,
 * and penny-exact proportional multi-VAT discount allocation.
 */
final readonly class ShopAutomaticPromotionService
{
    private const array EMPTY_PROMO = [
        'discount_gross'   => 0.0,
        'applied_label'    => null,
        'applied_code'     => null,
        'is_free_shipping' => false,
    ];

    private SqlShopCouponRepository $couponRepository;

    public function __construct(
        PDO $pdo,
        private ?ShopDiscountEngineService $discountEngine = null,
        ?SqlShopCouponRepository $couponRepository = null
    ) {
        $this->couponRepository = $couponRepository ?? new SqlShopCouponRepository($pdo);
    }

    /**
     * @param list<CartItem> $items
     * @return array{discount_gross: float, applied_label: ?string, applied_code: ?string, is_free_shipping: bool}
     */
    public function evaluateAutomaticCartPromotions(float $cartGross, array $items = []): array
    {
        if ($cartGross <= 0.0) {
            return self::EMPTY_PROMO;
        }

        $best = $this->resolveModule89DefaultDiscount($cartGross);
        $autoCoupon = $this->resolveAutoApplyCoupon($cartGross, $items);
        if ($autoCoupon['discount_gross'] > $best['discount_gross'] || $autoCoupon['is_free_shipping']) {
            $best = $autoCoupon;
        }

        return $best;
    }

    /**
     * Derives motivational cart progress milestones dynamically from `free_shipping_threshold`
     * and active `is_auto_apply = 1` coupons in `s_mod_coupons_records`.
     *
     * @return array{
     *   percent: int,
     *   next_label: string,
     *   remaining_gross: float,
     *   stages: list<array{threshold: float, code: string, reached: bool}>
     * }
     */
    public function resolveMotivationalProgressBar(float $cartGross, float $freeShipThreshold = 0.0): array
    {
        $milestones = [];
        if ($freeShipThreshold > 0.0) {
            $milestones[sprintf('%.2f', $freeShipThreshold)] = [
                'threshold' => round($freeShipThreshold, 2),
                'code'      => 'free_shipping',
            ];
        }
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        foreach ($this->couponRepository->fetchActiveAutoApplyCouponRows($now) as $row) {
            $minGross = round(max(0.0, (float) ($row['min_order_gross'] ?? 0.0)), 2);
            $code = trim((string) ($row['code'] ?? ''));
            if ($minGross <= 0.0 || $code === '') {
                continue;
            }
            $key = sprintf('%.2f', $minGross);
            $milestones[$key] ??= ['threshold' => $minGross, 'code' => $code];
        }
        usort($milestones, static fn(array $a, array $b): int => $a['threshold'] <=> $b['threshold']);

        if ($milestones === []) {
            return [
                'percent'         => 100,
                'next_label'      => 'all_rewards_unlocked',
                'remaining_gross' => 0.0,
                'stages'          => [],
            ];
        }

        $stages = [];
        $nextLabel = 'all_rewards_unlocked';
        $remaining = 0.0;
        foreach ($milestones as $m) {
            $reached = $cartGross >= $m['threshold'];
            $stages[] = ['threshold' => $m['threshold'], 'code' => $m['code'], 'reached' => $reached];
            if (!$reached && $nextLabel === 'all_rewards_unlocked') {
                $nextLabel = $m['code'];
                $remaining = round($m['threshold'] - $cartGross, 2);
            }
        }
        $topThreshold = max(0.01, (float) $stages[count($stages) - 1]['threshold']);
        $pct = (int) min(100, round(($cartGross / $topThreshold) * 100.0));

        return [
            'percent'         => max(0, $pct),
            'next_label'      => $nextLabel,
            'remaining_gross' => $remaining,
            'stages'          => $stages,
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

    public static function applyDiscountToTaxResult(
        ShopTaxCalculationResultDto $res,
        float $discountGross
    ): ShopTaxCalculationResultDto {
        $effDisc = max(0.0, round($discountGross, 2));
        if ($effDisc <= 0.0 || $res->totalGross <= 0.0) {
            return $res;
        }
        $itemsGrossBefore = max(0.0, round($res->totalGross - $res->shippingGross, 2));
        $itemDisc = min($itemsGrossBefore, $effDisc);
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
                'rate' => max(0.0, $inferredRate), 'net' => $res->subtotalNet,
                'tax' => round($itemsGrossBefore - $res->subtotalNet, 2), 'gross' => $itemsGrossBefore,
            ];
        }
        $allocated = self::allocateDiscountAcrossVatBuckets($buckets, $itemDisc);
        $subNet = 0.0;
        $itemsTax = 0.0;
        $itemsGross = 0.0;
        $newBreakdown = [];
        foreach ($allocated as $k => $row) {
            $subNet = round($subNet + $row['net'], 2);
            $itemsTax = round($itemsTax + $row['tax'], 2);
            $itemsGross = round($itemsGross + $row['gross'], 2);
            $origIdx = (int) substr($k, 2);
            $origNote = $res->taxBreakdown[$origIdx]['legal_note'] ?? $res->legalExemptionNote;
            $newBreakdown[] = [
                'rate_percent' => $row['rate'], 'net_amount' => $row['net'],
                'tax_amount' => $row['tax'], 'gross_amount' => $row['gross'], 'legal_note' => $origNote,
            ];
        }
        $remShipDisc = max(0.0, round($effDisc - $itemDisc, 2));
        $shipGross = max(0.0, round($res->shippingGross - $remShipDisc, 2));
        $shipRate = ($res->shippingNet > 0.0 && $res->shippingTax > 0.0)
            ? round(($res->shippingTax / $res->shippingNet) * 100.0, 2)
            : 0.0;
        $shipNet = $shipRate > 0.0 ? round($shipGross / (1.0 + ($shipRate / 100.0)), 2) : $shipGross;
        $shipTax = round($shipGross - $shipNet, 2);

        return new ShopTaxCalculationResultDto(
            subtotalNet: $subNet,
            totalTax: round($itemsTax + $shipTax, 2),
            totalGross: round($itemsGross + $shipGross, 2),
            shippingNet: $shipNet,
            shippingTax: $shipTax,
            shippingGross: $shipGross,
            isReverseCharge: $res->isReverseCharge,
            isExport: $res->isExport,
            legalExemptionNote: $res->legalExemptionNote,
            taxBreakdown: $newBreakdown
        );
    }

    public function recordAutoPromotionRedemption(?string $code, float $discountGross): void
    {
        $this->couponRepository->incrementAutoApplyRedemption(strtoupper(trim((string) $code)), $discountGross);
    }

    /**
     * @return array{discount_gross: float, applied_label: ?string, applied_code: ?string, is_free_shipping: bool}
     */
    private function resolveModule89DefaultDiscount(float $cartGross): array
    {
        $row = $this->couponRepository->fetchActiveDefaultDiscountRow();
        if ($row === null) {
            return self::EMPTY_PROMO;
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
        ] : self::EMPTY_PROMO;
    }

    /**
     * @param list<CartItem> $items
     * @return array{discount_gross: float, applied_label: ?string, applied_code: ?string, is_free_shipping: bool}
     */
    private function resolveAutoApplyCoupon(float $cartGross, array $items): array
    {
        if ($this->discountEngine === null) {
            return self::EMPTY_PROMO;
        }
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        foreach ($this->couponRepository->fetchActiveAutoApplyCouponRows($now) as $row) {
            $evaluated = $this->evaluateSingleAutoRow($row, $cartGross, $items);
            if ($evaluated !== null) {
                return $evaluated;
            }
        }

        return self::EMPTY_PROMO;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<CartItem> $items
     * @return ?array{discount_gross: float, applied_label: ?string, applied_code: ?string, is_free_shipping: bool}
     */
    private function evaluateSingleAutoRow(array $row, float $cartGross, array $items): ?array
    {
        $budgetLim = $row['budget_limit_gross'] !== null ? (float) $row['budget_limit_gross'] : null;
        $budgetUsed = (float) ($row['budget_used_gross'] ?? 0.0);
        $coupon = Coupon::fromRow($row);
        $ineligible = ($budgetLim !== null && $budgetUsed >= $budgetLim)
            || $cartGross < $coupon->minOrderAmount
            || !$coupon->hasRemainingUsage()
            || $this->discountEngine === null;
        if ($ineligible) {
            return null;
        }
        $calc = $this->discountEngine->calculateDiscount($coupon, $cartGross, $items);
        if (!$calc->isValid) {
            return null;
        }

        $disc = $budgetLim !== null
            ? min($calc->discountAmountGross, max(0.0, round($budgetLim - $budgetUsed, 2)))
            : $calc->discountAmountGross;

        return [
            'discount_gross'   => $disc,
            'applied_label'    => $coupon->description ?? $coupon->code,
            'applied_code'     => $coupon->code,
            'is_free_shipping' => $calc->isFreeShipping,
        ];
    }
}
