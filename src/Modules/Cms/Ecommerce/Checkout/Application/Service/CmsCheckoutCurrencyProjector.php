<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Application\Service\CmsCurrencyService;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Tax\Application\DTO\CmsTaxCalculationRequestDto;
use App\Modules\Cms\Ecommerce\Tax\Application\DTO\CmsTaxCalculationResultDto;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDeterminationService;

/**
 * Deep checkout currency projector converting base-catalog Cart, shipping/payment catalogs,
 * and order tax settlements into the visitor's selected active currency while
 * preserving exact snapshot metadata (`exchange_rate`, `rate_table_no`, `effective_date`).
 */
final readonly class CmsCheckoutCurrencyProjector
{
    public function __construct(
        private CmsCurrencyService $currencyService
    ) {
    }

    /**
     * @param ?array<string, mixed> $auto
     * @return array{0: Cart, 1: float, 2: float, 3: ?array<string, mixed>, 4: string}
     */
    public function projectCalculationInputs(
        Cart $cart,
        string $rawCurrency,
        float $ship,
        float $surcharge,
        ?array $auto
    ): array {
        if (trim($rawCurrency) === '') {
            return [$cart, $ship, $surcharge, $auto, $cart->currency];
        }
        $snap = $this->currencyService->resolveCurrencySnapshot($rawCurrency);
        if ($snap['is_base']) {
            return [$cart, $ship, $surcharge, $auto, $snap['code']];
        }
        $target = $snap['code'];
        $convCart = $this->currencyService->projectCartToCurrency($cart, $target);
        $convAuto = $this->convertAutoPromo($auto, $target);

        return [
            $convCart,
            $this->currencyService->convertFromBase($ship, $target),
            $this->currencyService->convertFromBase($surcharge, $target),
            $convAuto,
            $target,
        ];
    }

    /**
     * @param array{
     *     requested_currency: string,
     *     country: string,
     *     order_type: string,
     *     vat_id: string,
     *     base_shipping_total: float,
     *     promos: array<string, mixed>,
     *     base_disc: array<string, mixed>
     * } $ctx
     * @return array{
     *     cart: Cart,
     *     snapshot: array{
     *         code: string,
     *         symbol: string,
     *         rate: float,
     *         is_base: bool,
     *         rate_table_no: ?string,
     *         effective_date: ?string
     *     },
     *     shipping_cost: float,
     *     discount_result: array<string, mixed>,
     *     adjusted_tax: CmsTaxCalculationResultDto
     * }
     */
    public function projectOrderSettlement(
        Cart $cart,
        CmsTaxDeterminationService $taxService,
        CmsCheckoutPriceCalculator $priceCalc,
        CmsCheckoutFinancialSettlementService $settlement,
        array $ctx
    ): array {
        $reqCurr = trim($ctx['requested_currency']);
        $snap = $this->currencyService->resolveCurrencySnapshot($reqCurr !== '' ? $reqCurr : $cart->currency);
        if ($snap['is_base']) {
            $baseCart = $this->currencyService->projectCartToCurrency($cart, $snap['code']);

            return [
                'cart'            => $baseCart,
                'snapshot'        => $snap,
                'shipping_cost'   => $ctx['base_shipping_total'],
                'discount_result' => $ctx['base_disc'],
                'adjusted_tax'    => $ctx['base_disc']['adjusted_tax'],
            ];
        }

        $target = $snap['code'];
        $orderCart = $this->currencyService->projectCartToCurrency($cart, $target);
        $convShip = $this->currencyService->convertFromBase($ctx['base_shipping_total'], $target);
        $convTax = $taxService->calculate(new CmsTaxCalculationRequestDto(
            countryCode: $ctx['country'],
            customerType: $ctx['order_type'],
            vatId: $ctx['vat_id'],
            items: $priceCalc->mapCartItemsToTaxPayload($orderCart),
            shippingCostGross: $convShip
        ));
        $defaultAuto = [
            'discount_gross' => 0.0, 'applied_label' => null, 'applied_code' => null, 'is_free_shipping' => false,
        ];
        $rawAuto = is_array($ctx['promos']['auto_promo'] ?? null) ? $ctx['promos']['auto_promo'] : [];
        $convAuto = array_merge($defaultAuto, $this->convertAutoPromo($rawAuto, $target) ?? []);
        $convDisc = $settlement->applyBestDiscountToTax($convTax, $convAuto);

        return [
            'cart'            => $orderCart,
            'snapshot'        => $snap,
            'shipping_cost'   => $convShip,
            'discount_result' => $convDisc,
            'adjusted_tax'    => $convDisc['adjusted_tax'],
        ];
    }

    /**
     * @param list<array<string, mixed>>         $shipMethods
     * @param list<array<string, mixed>>         $payMethods
     * @param array<string, mixed>               $logistics
     * @param array{code: string, is_base: bool} $snap
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    public function projectCheckoutCatalogs(
        array $shipMethods,
        array $payMethods,
        array $logistics,
        array $snap
    ): array {
        if ($snap['is_base']) {
            return [$shipMethods, $payMethods, $logistics];
        }
        $code = $snap['code'];
        $projectedShip = array_map(
            fn(array $row): array => $this->convertNumericKeys(
                $row, ['price_gross', 'base_price_gross', 'free_from_gross'], $code
            ),
            $shipMethods
        );
        $projectedPay = array_map(
            fn(array $row): array => $this->convertNumericKeys(
                $row, ['surcharge_fee_gross', 'fee_gross', 'min_order_gross', 'max_order_gross'], $code
            ),
            $payMethods
        );
        if (isset($logistics['locker_price_gross']) && is_numeric($logistics['locker_price_gross'])) {
            $logistics['locker_price_gross'] = $this->currencyService->convertFromBase(
                (float) $logistics['locker_price_gross'],
                $code
            );
        }

        return [$projectedShip, $projectedPay, $logistics];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $keys
     * @return array<string, mixed>
     */
    private function convertNumericKeys(array $row, array $keys, string $targetCode): array
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && is_numeric($row[$key])) {
                $row[$key] = $this->currencyService->convertFromBase((float) $row[$key], $targetCode);
            }
        }

        return $row;
    }

    /**
     * @param ?array<string, mixed> $auto
     * @return ?array<string, mixed>
     */
    private function convertAutoPromo(?array $auto, string $targetCode): ?array
    {
        if (!is_array($auto) || empty($auto['discount_gross'])) {
            return $auto;
        }
        $auto['discount_gross'] = $this->currencyService->convertFromBase((float) $auto['discount_gross'], $targetCode);

        return $auto;
    }

    /** @return list<array<string, mixed>> */
    public static function mapCartItemsForCrmFallback(Cart $cart): array
    {
        return array_values(array_map(static fn($item): array => [
            'item_type' => $item->itemType, 'product_id' => $item->productId, 'service_id' => $item->serviceId,
            'sku' => $item->sku, 'name' => $item->itemName, 'unit_price_net' => $item->unitPriceNet,
            'unit_price_gross' => $item->unitPriceGross, 'tax_rate' => $item->taxRate,
            'quantity' => $item->quantity, 'total_gross' => $item->totalGross,
            'attributes' => $item->attributesSnapshot,
        ], $cart->items));
    }
}
