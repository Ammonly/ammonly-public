<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Format\Domain\Model\UserNumberFormatSettings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Context\DefaultContext;
use Brick\Money\Money;
use Brick\Money\SplitMode;

/**
 * Enterprise Financial & Monetary Calculation Service.
 *
 * Employs arbitrary-precision decimal arithmetic (brick/math & brick/money) to eliminate
 * IEEE 754 floating-point rounding errors in tax, discount, quote, and invoice rollups.
 *
 * @package App\Core\Format\Application\Service
 */
final readonly class FinancialCalculationService
{
    private const int STANDARD_SCALE = 2;

    /**
     * Adds two monetary or decimal amounts.
     *
     * @param string|float|int $a First operand.
     * @param string|float|int $b Second operand.
     * @return string Normalized sum with 2 decimal places.
     */
    public static function add(string|float|int $a, string|float|int $b): string
    {
        $decA = BigDecimal::of((string) $a);
        $decB = BigDecimal::of((string) $b);

        return (string) $decA->plus($decB)->toScale(self::STANDARD_SCALE, RoundingMode::HalfUp);
    }

    /**
     * Normalizes a monetary or decimal string representation to fixed scale without floating-point errors.
     *
     * @param string|float|int              $amount   Input numeric or formatted monetary string.
     * @param int                           $scale    Target scale precision (default 2).
     * @param UserNumberFormatSettings|null $settings Optional locale settings for ambiguous separators.
     * @return string Normalized decimal string.
     */
    public static function normalize(
        string|float|int $amount,
        int $scale = 2,
        ?UserNumberFormatSettings $settings = null
    ): string {
        $safeScale = max(0, $scale);
        $rawCanonical = match (true) {
            is_int($amount) || is_float($amount) => (string) $amount,
            trim($amount) !== '' && preg_match('/^[+-]?\d+(?:\.\d+)?$/', trim($amount)) === 1 => trim($amount),
            default => (new NumberCanonicalParser())->parseToCanonical($amount, $settings),
        };
        if ($rawCanonical === null) {
            return $safeScale === 0 ? '0' : '0.' . str_repeat('0', $safeScale);
        }

        return (string) BigDecimal::of($rawCanonical)->toScale($safeScale, RoundingMode::HalfUp);
    }


    /**
     * Subtracts subtrahend from minuend.
     *
     * @param string|float|int $minuend Starting amount.
     * @param string|float|int $subtrahend Amount to deduct.
     * @return string Normalized difference with 2 decimal places.
     */
    public static function subtract(string|float|int $minuend, string|float|int $subtrahend): string
    {
        $decA = BigDecimal::of((string) $minuend);
        $decB = BigDecimal::of((string) $subtrahend);

        return (string) $decA->minus($decB)->toScale(self::STANDARD_SCALE, RoundingMode::HalfUp);
    }

    /**
     * Multiplies an amount by a quantity or factor.
     *
     * @param string|float|int $amount Base amount.
     * @param string|float|int $factor Multiplier.
     * @param int              $scale Result scale (default 2).
     * @return string Normalized product string.
     */
    public static function multiply(string|float|int $amount, string|float|int $factor, int $scale = 2): string
    {
        $decAmount = BigDecimal::of((string) $amount);
        $decFactor = BigDecimal::of((string) $factor);

        return (string) $decAmount->multipliedBy($decFactor)->toScale($scale, RoundingMode::HalfUp);
    }

    /**
     * Calculates tax amount and total gross from net amount and percentage tax rate.
     *
     * @param string|float|int $netAmount Net currency amount.
     * @param string|float|int $taxRatePercent Tax percentage (e.g. 23 for 23% VAT).
     * @return array{tax: string, gross: string} Tax amount and gross amount.
     */
    public static function calculateTax(string|float|int $netAmount, string|float|int $taxRatePercent): array
    {
        $net = BigDecimal::of((string) $netAmount);
        $rate = BigDecimal::of((string) $taxRatePercent);

        $hundred = BigDecimal::of(100);
        $tax = $net->multipliedBy($rate)->dividedBy($hundred, self::STANDARD_SCALE, RoundingMode::HalfUp);
        $gross = $net->plus($tax)->toScale(self::STANDARD_SCALE, RoundingMode::HalfUp);

        return [
            'tax'   => (string) $tax,
            'gross' => (string) $gross,
        ];
    }

    /**
     * Calculates discount deduction and net remainder from base amount and discount percentage.
     *
     * @param string|float|int $baseAmount Starting base amount.
     * @param string|float|int $discountPercent Discount percentage (e.g. 15 for 15%).
     * @return array{discount: string, net: string} Discount amount and discounted remainder.
     */
    public static function calculateDiscount(string|float|int $baseAmount, string|float|int $discountPercent): array
    {
        $base = BigDecimal::of((string) $baseAmount);
        $rate = BigDecimal::of((string) $discountPercent);

        $hundred = BigDecimal::of(100);
        $discount = $base->multipliedBy($rate)->dividedBy($hundred, self::STANDARD_SCALE, RoundingMode::HalfUp);
        $net = $base->minus($discount)->toScale(self::STANDARD_SCALE, RoundingMode::HalfUp);

        return [
            'discount' => (string) $discount,
            'net'      => (string) $net,
        ];
    }

    /**
     * Evenly splits a monetary total across shares with zero penny-loss rounding.
     *
     * @param string|float|int $total Total amount to distribute.
     * @param int              $shares Number of split targets.
     * @param string           $currency Optional ISO-4217 currency code (uses standard 2-decimal split when empty).
     * @return list<string> List of allocated share amounts.
     */
    public static function split(string|float|int $total, int $shares, string $currency = ''): array
    {
        if ($shares <= 0) {
            return [];
        }
        $cleanCurrency = strtoupper(trim($currency));
        if ($cleanCurrency === '') {
            $scaledTotal = BigDecimal::of((string) $total)->toScale(self::STANDARD_SCALE, RoundingMode::HalfUp);
            $minorTotal = $scaledTotal->getUnscaledValue()->toInt();
            $sign = $minorTotal < 0 ? -1 : 1;
            $absMinor = abs($minorTotal);
            $baseMinor = intdiv($absMinor, $shares);
            $rem = $absMinor % $shares;
            $results = [];
            for ($i = 0; $i < $shares; $i++) {
                $shareMinor = $sign * ($baseMinor + ($i < $rem ? 1 : 0));
                $results[] = (string) BigDecimal::ofUnscaledValue($shareMinor, self::STANDARD_SCALE);
            }

            return $results;
        }

        $money = Money::of((string) $total, $cleanCurrency, new DefaultContext(), RoundingMode::HalfUp);
        $allocated = $money->split($shares, SplitMode::ToFirst);

        $results = [];
        foreach ($allocated as $share) {
            $results[] = (string) $share->getAmount();
        }

        return $results;
    }
}
