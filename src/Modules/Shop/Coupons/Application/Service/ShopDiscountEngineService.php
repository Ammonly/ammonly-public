<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Cart\Domain\Model\CartItem;
use App\Modules\Shop\Coupons\Application\DTO\ShopCouponCalculationDto;
use App\Modules\Shop\Coupons\Domain\Model\Coupon;
use App\Modules\Shop\Coupons\Domain\Repository\ShopCouponRepositoryInterface;

/**
 * Promotional discount calculation engine supporting percentages, fixed values,
 * free shipping promotions, and conditional bundle discounts ("Buy X, get Y at discount").
 *
 * @package App\Modules\Shop\Coupons\Application\Service
 */
final readonly class ShopDiscountEngineService
{
    public function __construct(
        private ShopCouponValidationService $validationService,
        private ShopCouponRepositoryInterface $couponRepo
    ) {
    }

    /**
     * Evaluates a coupon code string against cart contents and produces a structured calculation result.
     *
     * @param string $code Promotional code.
     * @param float $cartGrossTotal Total cart value.
     * @param list<CartItem>|list<array<string, mixed>> $items Cart items.
     * @param int|null $customerId Optional customer ID.
     * @return ShopCouponCalculationDto
     */
    public function evaluateCode(
        string $code,
        float $cartGrossTotal,
        array $items = [],
        ?int $customerId = null,
        ?string $customerEmail = null,
        string $currencyCode = ''
    ): ShopCouponCalculationDto {
        try {
            $coupon = $this->validationService->validateCoupon(
                $code,
                $cartGrossTotal,
                $customerId,
                $customerEmail,
                $currencyCode
            );
        } catch (\InvalidArgumentException $e) {
            return ShopCouponCalculationDto::invalid($e->getMessage());
        }

        return $this->calculateDiscount($coupon, $cartGrossTotal, $items, $currencyCode);
    }

    /**
     * Calculates discount monetary impact for a validated Coupon instance.
     *
     * @param Coupon $coupon Validated coupon entity.
     * @param float $cartGrossTotal Total cart gross amount.
     * @param list<CartItem>|list<array<string, mixed>> $items Cart items.
     * @return ShopCouponCalculationDto
     */
    public function calculateDiscount(
        Coupon $coupon,
        float $cartGrossTotal,
        array $items = [],
        string $currencyCode = ''
    ): ShopCouponCalculationDto {
        [$eligibleGross, $eligibleItems, $exclusionError] = $this->resolveEligibleBasis(
            $coupon,
            $cartGrossTotal,
            $items
        );
        if ($exclusionError !== null) {
            return ShopCouponCalculationDto::invalid($exclusionError);
        }

        return match ($coupon->discountType) {
            Coupon::TYPE_PERCENTAGE    => $this->calculatePercentage($coupon, $eligibleGross),
            Coupon::TYPE_FIXED         => $this->calculateFixed($coupon, $eligibleGross, $currencyCode),
            Coupon::TYPE_FREE_SHIPPING => $this->calculateFreeShipping($coupon),
            Coupon::TYPE_BUY_X_GET_Y   => $this->calculateBuyXGetY($coupon, $eligibleItems, $currencyCode),
            default                    => ShopCouponCalculationDto::invalid('Unknown discount coupon type.'),
        };
    }

    /**
     * @param list<CartItem>|list<array<string, mixed>> $items
     * @return array{0: float, 1: list<CartItem>|list<array<string, mixed>>, 2: ?string}
     */
    private function resolveEligibleBasis(Coupon $coupon, float $cartGrossTotal, array $items): array
    {
        if (!$coupon->excludeDiscounted || $items === []) {
            return [$cartGrossTotal, $items, null];
        }

        $eligibleItems = [];
        $eligibleGross = 0.0;
        foreach ($items as $item) {
            if (!$this->isItemAlreadyDiscounted($item)) {
                $eligibleItems[] = $item;
                $eligibleGross += $this->resolveItemGrossTotal($item);
            }
        }

        $eligibleGross = round($eligibleGross, 2);
        $error = null;
        if ($eligibleItems === [] || $eligibleGross <= 0.0) {
            $error = 'This coupon cannot be combined with already discounted items.';
        } elseif ($coupon->minOrderAmount > 0.0 && $eligibleGross < $coupon->minOrderAmount) {
            $error = 'Eligible non-discounted items do not meet the minimum order value for this coupon.';
        }

        return $error !== null ? [0.0, [], $error] : [$eligibleGross, $eligibleItems, null];
    }

    /** @param CartItem|array<string, mixed> $item */
    private function resolveItemGrossTotal(CartItem|array $item): float
    {
        if ($item instanceof CartItem) {
            return $item->totalGross;
        }
        $qty = max(1, (int) ($item['quantity'] ?? 1));
        $unitGross = (float) ($item['price_gross'] ?? $item['unit_price_gross'] ?? 0.0);

        return isset($item['total_gross']) ? (float) $item['total_gross'] : ($unitGross * $qty);
    }

    /**
     * @param CartItem|array<string, mixed> $item
     */
    private function isItemAlreadyDiscounted(CartItem|array $item): bool
    {
        if ($item instanceof CartItem) {
            $attrs = $item->attributesSnapshot;
            $compareAt = (float) ($attrs['compare_at_price'] ?? $attrs['regular_price_gross'] ?? 0.0);

            return !empty($attrs['is_discounted'])
                || ((float) ($attrs['discount_gross'] ?? 0.0)) > 0.0
                || $compareAt > $item->unitPriceGross;
        }

        $unitGross = (float) ($item['price_gross'] ?? $item['unit_price_gross'] ?? 0.0);
        $compareAt = (float) ($item['compare_at_price'] ?? $item['regular_price_gross'] ?? 0.0);

        return !empty($item['is_discounted'])
            || ((float) ($item['discount_gross'] ?? 0.0)) > 0.0
            || $compareAt > $unitGross;
    }

    /**
     * Records coupon usage in ledger and increments counter upon final checkout order placement.
     *
     * @param int $couponId
     * @param int|null $customerId
     * @param int|null $orderId
     * @param float $discountApplied
     */
    public function recordRedemption(
        int $couponId,
        ?int $customerId,
        ?int $orderId,
        float $discountApplied,
        ?string $customerEmail = null
    ): void {
        $this->couponRepo->recordUsage($couponId, $customerId, $orderId, $discountApplied, $customerEmail);
    }

    /**
     * Returns strictly public (`is_public = 1`), active, time-valid coupons with remaining usage.
     *
     * @return list<Coupon>
     */
    public function getAvailablePublicCoupons(int $limit = 4): array
    {
        $all = $this->couponRepo->findAll(max(1, $limit * 3), 0);
        $available = array_values(array_filter(
            $all,
            static fn(Coupon $c): bool => $c->isPublic
                && $c->isActive
                && $c->isWithinTimeWindow()
                && $c->hasRemainingUsage()
        ));

        return array_slice($available, 0, max(1, $limit));
    }

    private function calculatePercentage(Coupon $coupon, float $cartGross): ShopCouponCalculationDto
    {
        $pct = min(100.0, max(0.0, $coupon->discountValue));
        $discount = min(max(0.0, $cartGross), round(max(0.0, $cartGross) * ($pct / 100.0), 2));
        if ($coupon->maxDiscountAmount !== null && $discount > $coupon->maxDiscountAmount) {
            $discount = min(max(0.0, $cartGross), max(0.0, $coupon->maxDiscountAmount));
        }

        $message = sprintf('Applied %s%% discount.', number_format($pct, 0));
        return ShopCouponCalculationDto::valid(
            code: $coupon->code,
            discountType: $coupon->discountType,
            discountAmountGross: $discount,
            isFreeShipping: false,
            successMessage: $message,
            couponId: $coupon->id
        );
    }

    private function calculateFixed(
        Coupon $coupon,
        float $cartGross,
        string $currencyCode = ''
    ): ShopCouponCalculationDto {
        $discount = min($cartGross, $coupon->discountValue);
        $curSuffix = trim($currencyCode) !== '' ? ' ' . strtoupper(trim($currencyCode)) : '';
        $message = sprintf('Applied fixed discount of %s%s.', number_format($discount, 2, ',', ' '), $curSuffix);

        return ShopCouponCalculationDto::valid(
            code: $coupon->code,
            discountType: $coupon->discountType,
            discountAmountGross: $discount,
            isFreeShipping: false,
            successMessage: $message,
            couponId: $coupon->id
        );
    }

    private function calculateFreeShipping(Coupon $coupon): ShopCouponCalculationDto
    {
        return ShopCouponCalculationDto::valid(
            code: $coupon->code,
            discountType: $coupon->discountType,
            discountAmountGross: 0.0,
            isFreeShipping: true,
            successMessage: 'Coupon activates free shipping for your order.',
            couponId: $coupon->id
        );
    }

    /**
     * Computes conditional bundle promotion (e.g. "Buy 2, get 3rd at 50% discount").
     *
     * @param Coupon $coupon
     * @param list<CartItem>|list<array<string, mixed>> $items
     * @return ShopCouponCalculationDto
     */
    private function calculateBuyXGetY(
        Coupon $coupon,
        array $items,
        string $currencyCode = ''
    ): ShopCouponCalculationDto {
        $buyQty = max(1, isset($coupon->conditions['buy_qty']) ? (int) $coupon->conditions['buy_qty'] : 2);
        $rawPct = isset($coupon->conditions['discount_pct'])
            ? (float) $coupon->conditions['discount_pct']
            : $coupon->discountValue;
        $discountPct = min(100.0, max(0.0, $rawPct));

        $buckets = $this->collectEligibleBundlePriceBuckets($items, $coupon->conditions);
        $totalUnits = 0;
        foreach ($buckets as $bucket) {
            $totalUnits += $bucket['qty'];
        }
        $requiredThreshold = $buyQty + 1;
        if ($totalUnits < $requiredThreshold) {
            $msg = sprintf('Promotion requires purchasing at least %d item units.', $requiredThreshold);
            return ShopCouponCalculationDto::invalid($msg);
        }

        usort($buckets, static fn(array $a, array $b): int => $a['price'] <=> $b['price']);
        $discountedCount = max(1, intdiv($totalUnits, $requiredThreshold));
        $remaining = $discountedCount;
        $cheapestSum = 0.0;
        foreach ($buckets as $bucket) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, $bucket['qty']);
            $cheapestSum += $bucket['price'] * $take;
            $remaining -= $take;
        }
        $discount = round($cheapestSum * ($discountPct / 100.0), 2);
        if ($coupon->maxDiscountAmount !== null) {
            $discount = min($discount, max(0.0, $coupon->maxDiscountAmount));
        }

        $curSuffix = trim($currencyCode) !== '' ? ' ' . strtoupper(trim($currencyCode)) : '';
        $msg = sprintf(
            'Promotion "%s": applied %s%% discount across %d eligible unit(s) (%s%s).',
            $coupon->description ?? $coupon->code,
            number_format($discountPct, 0),
            $discountedCount,
            number_format($discount, 2, ',', ' '),
            $curSuffix
        );

        return ShopCouponCalculationDto::valid(
            code: $coupon->code,
            discountType: $coupon->discountType,
            discountAmountGross: $discount,
            isFreeShipping: false,
            successMessage: $msg,
            couponId: $coupon->id
        );
    }

    /**
     * @param CartItem|array<string, mixed> $item
     * @param array<string, mixed>          $conditions
     */
    private function matchesBundleConditions(CartItem|array $item, array $conditions): bool
    {
        $allowedProductIds = is_array($conditions['product_ids'] ?? null)
            ? array_values(array_map('intval', $conditions['product_ids']))
            : [];
        $allowedCategoryIds = is_array($conditions['category_ids'] ?? null)
            ? array_values(array_map('intval', $conditions['category_ids']))
            : [];
        $allowedSkus = is_array($conditions['skus'] ?? null)
            ? array_values(array_map(static fn(mixed $s): string => strtoupper(trim((string) $s)), $conditions['skus']))
            : [];
        if ($allowedProductIds === [] && $allowedCategoryIds === [] && $allowedSkus === []) {
            return true;
        }
        $pid = $item instanceof CartItem ? ($item->productId ?? 0) : (int) ($item['product_id'] ?? 0);
        $cid = $item instanceof CartItem
            ? (int) ($item->attributesSnapshot['category_id'] ?? 0)
            : (int) ($item['category_id'] ?? 0);
        $sku = strtoupper(trim((string) ($item instanceof CartItem ? ($item->sku ?? '') : ($item['sku'] ?? ''))));

        return ($allowedProductIds !== [] && in_array($pid, $allowedProductIds, true))
            || ($allowedCategoryIds !== [] && in_array($cid, $allowedCategoryIds, true))
            || ($allowedSkus !== [] && $sku !== '' && in_array($sku, $allowedSkus, true));
    }

    /**
     * @param list<CartItem>|list<array<string, mixed>> $items
     * @param array<string, mixed>                      $conditions
     * @return list<array{price: float, qty: int}>
     */
    private function collectEligibleBundlePriceBuckets(array $items, array $conditions): array
    {
        $buckets = [];
        foreach ($items as $item) {
            if (!$this->matchesBundleConditions($item, $conditions)) {
                continue;
            }
            $qty = max(0, $item instanceof CartItem ? $item->quantity : (int) ($item['quantity'] ?? 1));
            $rawPrice = $item instanceof CartItem ? $item->unitPriceGross : (float) ($item['price_gross'] ?? 0.0);
            $price = max(0.0, $rawPrice);
            if ($qty > 0) {
                $buckets[] = ['price' => $price, 'qty' => $qty];
            }
        }

        return $buckets;
    }
}
