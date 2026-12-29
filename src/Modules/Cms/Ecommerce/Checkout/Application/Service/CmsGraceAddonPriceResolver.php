<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Prices a Grace Window add-on line. Catalog prices, B2B spend limits and trade credit are kept in the storefront
 * base currency, while an order stores its totals in the checkout currency with the exchange rate frozen at
 * purchase (`foreign = base / exchange_rate`). The add-on therefore reuses the order's own frozen rate, so a base
 * price is never added verbatim to a foreign-currency order.
 */
final readonly class CmsGraceAddonPriceResolver
{
    /**
     * @param array<string, mixed> $order Locked order row (`exchange_rate`, `total_net`, `total_tax`).
     * @param array<string, mixed> $prod  Catalog product row with base-currency prices.
     * @return array{
     *     unit_net: float,
     *     unit_gross: float,
     *     tax_rate: float,
     *     line_net: float,
     *     line_gross: float,
     *     base_line_gross: float,
     *     exchange_rate: float
     * }
     */
    public static function resolve(array $order, array $prod, int $qty): array
    {
        $rate = self::orderExchangeRate($order);
        $productTax = (float) ($prod['tax_rate'] ?? 0.0);
        $taxRate = self::effectiveOrderTaxRate($order, $productTax);
        $baseNet = round((float) ($prod['sales_price_net'] ?? 0.0), 2);
        $baseGross = abs($taxRate - $productTax) < 0.01
            ? round((float) ($prod['sales_price_gross'] ?? 0.0), 2)
            : round($baseNet * (1.0 + ($taxRate / 100.0)), 2);
        $unitNet = round($baseNet / $rate, 2);
        $unitGross = round($baseGross / $rate, 2);

        return [
            'unit_net'        => $unitNet,
            'unit_gross'      => $unitGross,
            'tax_rate'        => $taxRate,
            'line_net'        => round($unitNet * $qty, 2),
            'line_gross'      => round($unitGross * $qty, 2),
            'base_line_gross' => round($baseGross * $qty, 2),
            'exchange_rate'   => $rate,
        ];
    }

    /** @param array<string, mixed> $order */
    public static function orderExchangeRate(array $order): float
    {
        $rate = (float) ($order['exchange_rate'] ?? 1.0);

        return $rate > 0.0 ? $rate : 1.0;
    }

    /** Converts an order-currency amount back to the base currency with the order's frozen rate. */
    public static function toBaseCurrency(float $orderAmount, float $exchangeRate): float
    {
        return round($orderAmount * ($exchangeRate > 0.0 ? $exchangeRate : 1.0), 2);
    }

    /**
     * A zero-tax order (reverse charge / export) keeps `0%` on add-ons; otherwise the product rate applies.
     *
     * @param array<string, mixed> $order
     */
    public static function effectiveOrderTaxRate(array $order, float $productTaxRate): float
    {
        return self::isZeroTaxOrder($order) ? 0.0 : $productTaxRate;
    }

    /** @param array<string, mixed> $order */
    public static function isZeroTaxOrder(array $order): bool
    {
        return (float) ($order['total_net'] ?? 0.0) > 0.0 && (float) ($order['total_tax'] ?? 0.0) <= 0.001;
    }
}
