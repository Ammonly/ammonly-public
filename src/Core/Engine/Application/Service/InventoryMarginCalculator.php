<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Calculator for inventory line item margins, markups, discounts, and base currency conversions.
 */
final class InventoryMarginCalculator
{
    private const int SCALE_MONEY = 2;
    private const int SCALE_WORK = 8;

    /**
     * @param array<string, mixed>               $item
     * @param array<string, array<string, mixed>> $fieldRules
     */
    public static function assertValidLineItem(array $item, array $fieldRules = []): void
    {
        $qty = self::parseStrictField($item, 'quantity', BigDecimal::one());
        self::assertNumericRuleBound(
            $qty,
            $fieldRules['quantity'] ?? [],
            true,
            'Inventory line item quantity must be greater than zero.'
        );

        $unitPrice = self::parseStrictField($item, 'unit_price', BigDecimal::zero());
        self::assertNumericRuleBound(
            $unitPrice,
            $fieldRules['unit_price'] ?? [],
            false,
            'Inventory line item unit price cannot be negative.'
        );

        $discPct = self::parseStrictField($item, 'discount_percent', BigDecimal::zero());
        $discRules = $fieldRules['discount_percent'] ?? [];
        $minDisc = self::clampPercent(self::ruleDecimalOrDefault($discRules, 'min', BigDecimal::zero()));
        $maxDisc = self::clampPercent(self::ruleDecimalOrDefault($discRules, 'max', BigDecimal::of('100')));
        if ($discPct->isLessThan($minDisc) || $discPct->isGreaterThan($maxDisc)) {
            throw new InvalidArgumentException(sprintf(
                'Inventory line item discount percent must be between %s and %s.',
                $minDisc->__toString(),
                $maxDisc->__toString()
            ));
        }
    }

    /** @param array<string, mixed> $rules */
    private static function assertNumericRuleBound(
        BigDecimal $val,
        array $rules,
        bool $strictlyPositiveByDefault,
        string $defaultError,
    ): void {
        if (isset($rules['min']) && is_numeric($rules['min'])) {
            if ($val->isLessThan(BigDecimal::of((string) $rules['min']))) {
                throw new InvalidArgumentException($defaultError);
            }
        } elseif (empty($rules['allow_negative'])) {
            $violated = $strictlyPositiveByDefault
                ? !$val->isGreaterThan(BigDecimal::zero())
                : $val->isLessThan(BigDecimal::zero());
            if ($violated) {
                throw new InvalidArgumentException($defaultError);
            }
        }
        $exceedsMax = isset($rules['max']) && is_numeric($rules['max'])
            && $val->isGreaterThan(BigDecimal::of((string) $rules['max']));
        if ($exceedsMax) {
            throw new InvalidArgumentException('Inventory line item exceeds maximum allowed value.');
        }
    }

    /** @param array<string, mixed> $rules */
    private static function ruleDecimalOrDefault(array $rules, string $key, BigDecimal $fallback): BigDecimal
    {
        return isset($rules[$key]) && is_numeric($rules[$key])
            ? BigDecimal::of((string) $rules[$key])
            : $fallback;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, float>
     */
    public function calculateItemFinancials(
        array $item,
        float $exchangeRate,
        bool $enableDiscounts = true,
        bool $enableTaxes = true
    ): array {
        $qty = self::decimal($item['quantity'] ?? '1');
        $unitPrice = self::decimal($item['unit_price'] ?? '0');

        $rawRate = self::decimal($exchangeRate);
        $safeRate = $rawRate->isGreaterThan(BigDecimal::zero()) ? $rawRate : BigDecimal::one();
        $rawDiscPct = $enableDiscounts ? self::decimal($item['discount_percent'] ?? '0') : BigDecimal::zero();
        $discountPct = self::clampPercent($rawDiscPct);
        $taxPct = $enableTaxes ? self::maxZero(self::decimal($item['tax_percent'] ?? '0')) : BigDecimal::zero();
        $purchaseCost = self::maxZero(self::decimal($item['purchase_cost'] ?? '0'));

        if ($qty->isZero()) {
            return $this->buildZeroQuantityFinancials($unitPrice, $discountPct, $taxPct, $purchaseCost);
        }

        $netAmount = $qty->multipliedBy($unitPrice)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
        if ($netAmount->isNegative()) {
            [$absDiscount, $discountPct] = $this->resolveDiscountValues(
                $item,
                $netAmount->abs(),
                $discountPct,
                $enableDiscounts
            );
            $discountAmount = $absDiscount->isZero() ? BigDecimal::zero() : $absDiscount->negated();
            $priceAfterDiscount = $netAmount->minus($discountAmount)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
        } else {
            [$discountAmount, $discountPct] = $this->resolveDiscountValues(
                $item,
                $netAmount,
                $discountPct,
                $enableDiscounts
            );
            $priceAfterDiscount = self::maxZero(
                $netAmount->minus($discountAmount)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp)
            );
        }
        $unitPriceAfterDiscount = $priceAfterDiscount->dividedBy($qty, self::SCALE_MONEY, RoundingMode::HalfUp);
        [$taxPct, $taxAmount] = $this->resolveTaxValues($item, $priceAfterDiscount, $taxPct, $enableTaxes);
        $grossAmount = $enableTaxes
            ? $priceAfterDiscount->plus($taxAmount)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp)
            : $priceAfterDiscount;

        $totalItemPurchase = $qty->multipliedBy($purchaseCost)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
        $marginAmount = $priceAfterDiscount
            ->minus($totalItemPurchase)
            ->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
        [$marginPercent, $markupPercent] = $this->calculateMarginAndMarkup(
            $marginAmount,
            $priceAfterDiscount,
            $totalItemPurchase
        );

        $baseNet = $priceAfterDiscount->multipliedBy($safeRate)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
        $baseDiscount = $discountAmount->multipliedBy($safeRate)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
        $baseTax = $taxAmount->multipliedBy($safeRate)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
        $baseGross = $grossAmount->multipliedBy($safeRate)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
        $basePurchase = $totalItemPurchase->multipliedBy($safeRate)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
        $baseMargin = $baseNet->minus($basePurchase)->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);

        return [
            'quantity' => self::toFloat($qty),
            'unit_price' => self::toFloat($unitPrice),
            'discount_percent' => self::toFloat($discountPct),
            'discount_amount' => self::toFloat($discountAmount),
            'tax_percent' => self::toFloat($taxPct),
            'tax_amount' => self::toFloat($taxAmount),
            'purchase_cost' => self::toFloat($purchaseCost),
            'net_amount' => self::toFloat($netAmount),
            'price_after_discount' => self::toFloat($priceAfterDiscount),
            'unit_price_after_discount' => self::toFloat($unitPriceAfterDiscount),
            'gross_amount' => self::toFloat($grossAmount),
            'total_purchase' => self::toFloat($totalItemPurchase),
            'margin_amount' => self::toFloat($marginAmount),
            'margin_percent' => self::toFloat($marginPercent),
            'markup_percent' => self::toFloat($markupPercent),
            'base_net' => self::toFloat($baseNet),
            'base_discount' => self::toFloat($baseDiscount),
            'base_tax' => self::toFloat($baseTax),
            'base_gross' => self::toFloat($baseGross),
            'base_purchase' => self::toFloat($basePurchase),
            'base_margin' => self::toFloat($baseMargin),
        ];
    }

    /**
     * @return array<string, float>
     */
    private function buildZeroQuantityFinancials(
        BigDecimal $unitPrice,
        BigDecimal $discountPct,
        BigDecimal $taxPct,
        BigDecimal $purchaseCost
    ): array {
        return [
            'quantity' => 0.0,
            'unit_price' => self::toFloat($unitPrice),
            'discount_percent' => self::toFloat($discountPct),
            'discount_amount' => 0.0,
            'tax_percent' => self::toFloat($taxPct),
            'tax_amount' => 0.0,
            'purchase_cost' => self::toFloat($purchaseCost),
            'net_amount' => 0.0,
            'price_after_discount' => 0.0,
            'unit_price_after_discount' => 0.0,
            'gross_amount' => 0.0,
            'total_purchase' => 0.0,
            'margin_amount' => 0.0,
            'margin_percent' => 0.0,
            'markup_percent' => 0.0,
            'base_net' => 0.0,
            'base_discount' => 0.0,
            'base_tax' => 0.0,
            'base_gross' => 0.0,
            'base_purchase' => 0.0,
            'base_margin' => 0.0,
        ];
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function parseStrictField(array $item, string $field, BigDecimal $defaultWhenOmitted): BigDecimal
    {
        if (!array_key_exists($field, $item) || $item[$field] === null || $item[$field] === '') {
            return $defaultWhenOmitted;
        }
        $raw = $item[$field];
        if (is_float($raw) && !is_finite($raw)) {
            throw new InvalidArgumentException(sprintf('Inventory line item %s must be a finite number.', $field));
        }
        if (!is_int($raw) && !is_float($raw) && (!is_string($raw) || !is_numeric(trim($raw)))) {
            throw new InvalidArgumentException(sprintf('Inventory line item %s must be numeric.', $field));
        }

        return self::decimal($raw);
    }

    /**
     * @param array<string, mixed> $item
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    private function resolveDiscountValues(
        array $item,
        BigDecimal $netAmount,
        BigDecimal $discountPercent,
        bool $enableDiscounts
    ): array {
        if (!$enableDiscounts) {
            return [BigDecimal::zero(), BigDecimal::zero()];
        }

        $rawDiscountAmount = self::decimal($item['discount_amount'] ?? '0')->abs();
        $boundedAmount = $rawDiscountAmount->isGreaterThan($netAmount) ? $netAmount : $rawDiscountAmount;
        $discountMode = (string) ($item['discount_mode'] ?? '');
        $hundred = BigDecimal::of('100');

        $amount = BigDecimal::zero();
        $percent = $discountPercent;
        if (
            $discountMode === 'percent'
            || ($discountPercent->isGreaterThan(BigDecimal::zero()) && $boundedAmount->isEqualTo(BigDecimal::zero()))
        ) {
            $computed = $netAmount
                ->multipliedBy($discountPercent)
                ->dividedBy($hundred, self::SCALE_MONEY, RoundingMode::HalfUp);
            $amount = $computed->isGreaterThan($netAmount) ? $netAmount : self::maxZero($computed);
        } elseif ($boundedAmount->isGreaterThan(BigDecimal::zero())) {
            $amount = $boundedAmount->toScale(self::SCALE_MONEY, RoundingMode::HalfUp);
            $computedPct = $netAmount->isGreaterThan(BigDecimal::zero())
                ? $amount->multipliedBy($hundred)->dividedBy($netAmount, self::SCALE_MONEY, RoundingMode::HalfUp)
                : BigDecimal::zero();
            $percent = $discountPercent->isEqualTo(BigDecimal::zero())
                ? self::clampPercent($computedPct)
                : $discountPercent;
        }

        return [$amount, $percent];
    }

    /**
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    private function calculateMarginAndMarkup(
        BigDecimal $marginAmount,
        BigDecimal $priceAfterDiscount,
        BigDecimal $totalItemPurchase
    ): array {
        $hundred = BigDecimal::of('100');
        $marginPercent = $priceAfterDiscount->isGreaterThan(BigDecimal::zero())
            ? $marginAmount
                ->multipliedBy($hundred)
                ->dividedBy($priceAfterDiscount, self::SCALE_MONEY, RoundingMode::HalfUp)
            : BigDecimal::zero();
        $markupPercent = $totalItemPurchase->isGreaterThan(BigDecimal::zero())
            ? $marginAmount
                ->multipliedBy($hundred)
                ->dividedBy($totalItemPurchase, self::SCALE_MONEY, RoundingMode::HalfUp)
            : BigDecimal::zero();

        return [$marginPercent, $markupPercent];
    }

    /**
     * Preserves historical stored tax amounts and JSON tax parameters when `tax_percent` is zero.
     *
     * @param array<string, mixed> $item
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    private function resolveTaxValues(
        array $item,
        BigDecimal $priceAfterDiscount,
        BigDecimal $taxPercent,
        bool $enableTaxes
    ): array {
        if (!$enableTaxes) {
            return [BigDecimal::zero(), BigDecimal::zero()];
        }
        $hundred = BigDecimal::of('100');
        $effectivePct = ($taxPercent->isLessThanOrEqualTo(BigDecimal::zero()) && !empty($item['tax_param_json']))
            ? $this->extractTaxPercentFromJson($item['tax_param_json'])
            : $taxPercent;
        if ($effectivePct->isGreaterThan(BigDecimal::zero())) {
            $taxAmt = $priceAfterDiscount
                ->multipliedBy($effectivePct)
                ->dividedBy($hundred, self::SCALE_MONEY, RoundingMode::HalfUp);

            return [$effectivePct, $taxAmt];
        }
        $storedTax = self::maxZero(self::decimal($item['tax_amount'] ?? '0'));
        $useStored = empty($item['_recalc']) && $storedTax->isGreaterThan(BigDecimal::zero());
        $derivedPct = ($useStored && $priceAfterDiscount->isGreaterThan(BigDecimal::zero()))
            ? $storedTax
                ->multipliedBy($hundred)
                ->dividedBy($priceAfterDiscount, self::SCALE_MONEY, RoundingMode::HalfUp)
            : BigDecimal::zero();

        return $useStored
            ? [$derivedPct, $storedTax->toScale(self::SCALE_MONEY, RoundingMode::HalfUp)]
            : [BigDecimal::zero(), BigDecimal::zero()];
    }

    private function extractTaxPercentFromJson(mixed $raw): BigDecimal
    {
        $decoded = null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
        } elseif (is_array($raw)) {
            $decoded = $raw;
        }
        if (!is_array($decoded)) {
            return BigDecimal::zero();
        }
        foreach (['value', 'rate', 'tax_percent', 'groupTax', 'individualTax', 'globalTax'] as $key) {
            if (isset($decoded[$key]) && is_numeric($decoded[$key]) && (float) $decoded[$key] > 0.0) {
                return self::decimal($decoded[$key]);
            }
        }

        return BigDecimal::zero();
    }

    private static function decimal(mixed $value): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value;
        }
        if (is_int($value)) {
            return BigDecimal::of($value);
        }
        if (is_float($value)) {
            $rawStr = is_finite($value)
                ? rtrim(rtrim(number_format($value, self::SCALE_WORK, '.', ''), '0'), '.')
                : '';
        } else {
            $rawStr = trim((string) $value);
        }

        return ($rawStr !== '' && is_numeric($rawStr)) ? BigDecimal::of($rawStr) : BigDecimal::zero();
    }

    private static function maxZero(BigDecimal $value): BigDecimal
    {
        return $value->isGreaterThan(BigDecimal::zero()) ? $value : BigDecimal::zero();
    }

    private static function clampPercent(BigDecimal $value): BigDecimal
    {
        $nonNeg = self::maxZero($value);
        $hundred = BigDecimal::of('100');

        return $nonNeg->isGreaterThan($hundred) ? $hundred : $nonNeg;
    }

    private static function toFloat(BigDecimal $value): float
    {
        return (float) $value->__toString();
    }
}
