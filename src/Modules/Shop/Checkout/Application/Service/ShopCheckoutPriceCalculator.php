<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Application\Service\StorefrontCurrencyService;
use App\Modules\Shop\Cart\Application\Service\ShopItemPricingCascadeService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Domain\Model\CartItem;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Catalog\Domain\Model\ProductVariant;
use App\Modules\Shop\Catalog\Domain\Repository\ShopCatalogRepositoryInterface;
use App\Modules\Shop\Checkout\Domain\Exception\ShopCheckoutException;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlLiveCartCatalogRefresher;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Coupons\Application\DTO\ShopCouponCalculationDto;
use App\Modules\Shop\Coupons\Application\Service\ShopAutomaticPromotionService;
use App\Modules\Shop\Tax\Application\DTO\ShopTaxCalculationRequestDto;
use App\Modules\Shop\Tax\Application\DTO\ShopTaxCalculationResultDto;
use App\Modules\Shop\Tax\Application\Service\ShopTaxDeterminationService;
use PDO;

/** Service calculating shipping costs, cart tax projections, and discount payload aggregation for checkout. */
final readonly class ShopCheckoutPriceCalculator
{
    private StorefrontViewAccessPolicy $accessPolicy;
    private SqlLiveCartCatalogRefresher $sqlRefresher;
    private SqlShopShippingAndPaymentMethodRepository $methodRepository;

    public function __construct(
        private ?ShopTaxDeterminationService $taxService = null,
        private ?StorefrontConfigService $configService = null,
        ?StorefrontViewAccessPolicy $accessPolicy = null,
        private ?ShopAutomaticPromotionService $autoPromo = null,
        ?SqlLiveCartCatalogRefresher $sqlRefresher = null,
        ?SqlShopShippingAndPaymentMethodRepository $methodRepository = null,
        private ?StorefrontCurrencyService $currencyService = null
    ) {
        $this->accessPolicy = $accessPolicy ?? new StorefrontViewAccessPolicy();
        $this->sqlRefresher = $sqlRefresher ?? new SqlLiveCartCatalogRefresher($this->accessPolicy);
        $this->methodRepository = $methodRepository ?? new SqlShopShippingAndPaymentMethodRepository();
    }

    /** Re-verifies live catalog availability, sale windows, category access, and unit prices before order creation. */
    public function refreshLiveCartItems(
        Cart $cart,
        PDO $pdo,
        ?ShopCatalogRepositoryInterface $catalogRepo = null,
        ?int $userId = null
    ): void {
        $effectiveUserId = ($userId !== null && $userId > 0) ? $userId : $cart->userId;
        $isAuth = $effectiveUserId !== null && $effectiveUserId > 0;
        $visitorCtx = ['is_authenticated' => $isAuth, 'user_id' => $isAuth ? $effectiveUserId : null];
        $cascade = new ShopItemPricingCascadeService($pdo);
        foreach ($cart->items as $item) {
            if ($catalogRepo !== null) {
                $this->refreshItemViaCatalogRepo($item, $catalogRepo, $visitorCtx, $cascade);
            } else {
                $this->sqlRefresher->refreshItem($item, $pdo, $visitorCtx, $cascade);
            }
        }
        $cart->recalculateTotals();
    }

    /** @param array<string, mixed> $visitorCtx */
    private function refreshItemViaCatalogRepo(
        CartItem $item,
        ShopCatalogRepositoryInterface $catalogRepo,
        array $visitorCtx,
        ShopItemPricingCascadeService $cascade
    ): void {
        if ($item->itemType === 'product' && $item->productId !== null) {
            $this->refreshProductViaRepo($item, $catalogRepo, $visitorCtx, $cascade);
            return;
        }
        if ($item->itemType !== 'service' || $item->serviceId === null) {
            return;
        }
        $svc = $catalogRepo->findServiceById($item->serviceId);
        if (
            $svc === null
            || !$svc->isAvailableForSale()
            || !$this->isCategoryAccessibleViaRepo($svc->categoryId, $catalogRepo, $visitorCtx)
        ) {
            throw new ShopCheckoutException('Service is no longer available: ' . $item->itemName);
        }
        if ((string) ($item->attributesSnapshot['price_locked'] ?? '') !== '1') {
            $this->applyItemPrice($item, $svc->salesPriceGross, $svc->salesPriceNet, $svc->taxRate);
        }
    }

    /** @param array<string, mixed> $visitorCtx */
    private function refreshProductViaRepo(
        CartItem $item,
        ShopCatalogRepositoryInterface $catalogRepo,
        array $visitorCtx,
        ShopItemPricingCascadeService $cascade
    ): void {
        $product = $catalogRepo->findProductById((int) $item->productId);
        if (
            $product === null
            || !$product->isAvailableForSale()
            || !$this->isCategoryAccessibleViaRepo($product->categoryId, $catalogRepo, $visitorCtx)
        ) {
            throw new ShopCheckoutException('Product is no longer available: ' . $item->itemName);
        }
        $baseGross = $product->salesPriceGross;
        $baseNet = $product->salesPriceNet;
        if ($item->variantId !== null) {
            $vid = $item->variantId;
            $variant = array_find(
                $product->variants,
                static fn(ProductVariant $v): bool => $v->id === $vid && $v->productId === $product->id
            );
            if ($variant === null || !$variant->isInStock()) {
                throw new ShopCheckoutException('Selected product variant is unavailable: ' . $item->itemName);
            }
            $baseGross = $variant->priceOverrideGross ?? $baseGross;
            $baseNet = $variant->priceOverrideGross !== null
                ? ($variant->priceOverrideNet ?? round($baseGross / (1.0 + ($product->taxRate / 100.0)), 2))
                : $baseNet;
        }
        $uid = is_int($visitorCtx['user_id'] ?? null) ? $visitorCtx['user_id'] : null;
        [$effGross, $effNet] = $cascade->resolveProductUnitPrices(
            $product->id, $product->categoryId, $item->quantity,
            [
                'gross' => $baseGross, 'net' => $baseNet, 'tax_rate' => $product->taxRate,
                'locked_gross' => $item->unitPriceGross, 'locked_net' => $item->unitPriceNet,
            ],
            $uid, $item->attributesSnapshot
        );
        $this->applyItemPrice($item, $effGross, $effNet, $product->taxRate);
    }

    private function applyItemPrice(CartItem $item, float $gross, float $net, float $taxRate): void
    {
        $item->unitPriceGross = $gross;
        $item->unitPriceNet = $net;
        $item->taxRate = $taxRate;
        $item->recalculate();
    }

    /** @param array<string, mixed> $ctx */
    private function isCategoryAccessibleViaRepo(?int $catId, ShopCatalogRepositoryInterface $repo, array $ctx): bool
    {
        if ($catId === null || $catId <= 0) {
            return true;
        }
        $indexed = $this->indexRepoCategories($repo->findCategories());
        if ($indexed === []) {
            return true;
        }
        $cursor = $indexed[$catId] ?? null;
        $accessible = $cursor !== null;
        $visited = [];
        while ($cursor !== null && !isset($visited[$cursor->id])) {
            $visited[$cursor->id] = true;
            $allowed = $this->accessPolicy->canAccess(
                $cursor->viewAccess, $ctx, ['owner' => $cursor->owner, 'co_owners' => $cursor->coOwners]
            );
            if (!$cursor->isActive || $cursor->specialAccess !== 1 || !$allowed) {
                $accessible = false;
                break;
            }
            $cursor = $cursor->parentId !== null ? ($indexed[$cursor->parentId] ?? null) : null;
        }

        return $accessible;
    }

    /**
     * @param array<int, Category> $categories
     * @return array<int, Category>
     */
    private function indexRepoCategories(array $categories): array
    {
        $indexed = [];
        $stack = $categories;
        while ($stack !== []) {
            $cat = array_pop($stack);
            $indexed[$cat->id] = $cat;
            array_push($stack, ...$cat->children);
        }

        return $indexed;
    }

    /** @param ShopCouponCalculationDto|object|null $couponResult */
    public function calculateShippingCost(
        string $shippingMethod,
        ?object $couponResult = null,
        float $cartGross = 0.0,
        ?float $lockerPriceOverride = null
    ): float {
        $hasFreeCoupon = $couponResult !== null
            && !empty($couponResult->isValid)
            && !empty($couponResult->isFreeShipping);
        $method = $this->methodRepository->findShippingMethodByCode($shippingMethod)
            ?? ($this->methodRepository->findActiveShippingMethods(true)[0] ?? null);
        $delivType = is_array($method) ? (string) ($method['delivery_type'] ?? '') : '';
        $rawFree = is_array($method) ? ($method['free_from_gross'] ?? null) : null;
        $threshold = $rawFree !== null && (float) $rawFree > 0.0 ? (float) $rawFree : 0.0;
        $freeEligible = is_array($method) && !empty($method['free_shipping_eligible']);
        if (
            $delivType === 'electronic'
            || $hasFreeCoupon
            || ($threshold > 0.0 && $cartGross >= $threshold && $freeEligible)
        ) {
            return 0.0;
        }
        if ($delivType === 'locker' && $lockerPriceOverride !== null) {
            return round(max(0.0, $lockerPriceOverride), 2);
        }

        return is_array($method)
            ? round(max(0.0, (float) ($method['price_gross'] ?? $method['base_price_gross'] ?? 0.0)), 2)
            : 0.0;
    }

    public function calculatePaymentSurcharge(string $paymentMethod): float
    {
        $method = $this->methodRepository->findPaymentMethodByCode($paymentMethod);

        return is_array($method) ? round(max(0.0, (float) ($method['surcharge_fee_gross'] ?? 0.0)), 2) : 0.0;
    }

    /** @return list<array<string, mixed>> */
    public function mapCartItemsToTaxPayload(Cart $cart): array
    {
        return array_values(array_map(static function (CartItem $ci): array {
            $row = [
                'sku' => $ci->sku, 'name' => $ci->itemName, 'item_type' => $ci->itemType,
                'unit_price_net' => $ci->unitPriceNet, 'unit_price_gross' => $ci->unitPriceGross,
                'tax_rate' => $ci->taxRate, 'quantity' => $ci->quantity,
            ];
            if (!empty($ci->attributesSnapshot['tax_calc_mode'])) {
                $row['calculation_mode'] = (string) $ci->attributesSnapshot['tax_calc_mode'];
            }

            return $row;
        }, $cart->items));
    }

    /**
     * @param ShopCouponCalculationDto|object|null $cRes
     * @return array<string, mixed>
     */
    public function buildRecalculatePayload(
        ShopTaxCalculationResultDto $res,
        ?object $cRes,
        string $code,
        ?array $autoPromo = null
    ): array {
        $isValid = $cRes !== null && !empty($cRes->isValid);
        $isFreeShip = $cRes !== null && !empty($cRes->isFreeShipping);
        $manualDisc = $isValid ? (float) ($cRes->discountAmountGross ?? 0.0) : 0.0;
        $autoDisc = (float) ($autoPromo['discount_gross'] ?? 0.0);
        $useAuto = $autoDisc > $manualDisc;
        $disc = $useAuto ? $autoDisc : $manualDisc;
        $adjusted = ShopAutomaticPromotionService::applyDiscountToTaxResult($res, $disc);
        $msg = null;
        if ($useAuto && !empty($autoPromo['applied_label'])) {
            $msg = (string) $autoPromo['applied_label'];
        } elseif ($cRes !== null) {
            $msg = $isValid ? ($cRes->successMessage ?? null) : ($cRes->errorMessage ?? null);
        }
        $fallbackCode = $code !== '' ? $code : null;
        $resolvedCode = $useAuto ? ($autoPromo['applied_code'] ?? $fallbackCode) : ($cRes->code ?? $fallbackCode);

        return [
            'subtotal_net'         => $adjusted->subtotalNet,
            'total_net'            => round($adjusted->totalGross - $adjusted->totalTax, 2),
            'total_tax'            => $adjusted->totalTax,
            'total_gross'          => $adjusted->totalGross,
            'original_gross'       => $res->totalGross,
            'shipping_net'         => $adjusted->shippingNet,
            'shipping_tax'         => $adjusted->shippingTax,
            'shipping_gross'       => $adjusted->shippingGross,
            'is_reverse_charge'    => $adjusted->isReverseCharge,
            'is_export'            => $adjusted->isExport,
            'legal_exemption_note' => $adjusted->legalExemptionNote,
            'tax_breakdown'        => $adjusted->taxBreakdown,
            'coupon_code'          => $resolvedCode,
            'coupon_valid'         => $isValid || $useAuto,
            'coupon_discount'      => $disc,
            'coupon_message'       => $msg,
            'is_free_shipping'     => ($isValid && $isFreeShip)
                || !empty($autoPromo['is_free_shipping'])
                || $adjusted->shippingGross <= 0.0,
        ];
    }

    /**
     * @param array<string, mixed>                 $body
     * @param ShopCouponCalculationDto|object|null $couponResult
     * @return array<string, mixed>
     */
    public function calculate(
        Cart $cart,
        array $body = [],
        ?object $couponResult = null,
        string $couponCode = ''
    ): array {
        return $this->recalculate($cart, $body, $couponResult, $couponCode);
    }

    /**
     * @param array<string, mixed>                 $body
     * @param ShopCouponCalculationDto|object|null $couponResult
     * @return array<string, mixed>
     */
    public function recalculate(
        Cart $cart,
        array $body = [],
        ?object $couponResult = null,
        string $couponCode = '',
        ?float $serverLockerPriceGross = null
    ): array {
        $primaryPhysical = (string) ($this->methodRepository->findActiveShippingMethods(true)[0]['code'] ?? '');
        $defaultMethod = (!$cart->isEmpty() && !$cart->hasPhysicalItems()) ? 'electronic' : $primaryPhysical;
        $reqMethod = !$cart->isEmpty() && !$cart->hasPhysicalItems()
            ? 'electronic'
            : (string) ($body['shipping_method'] ?? $defaultMethod);
        $auto = $this->autoPromo?->evaluateAutomaticCartPromotions($cart->totalGross, $cart->items);
        $effCouponForShip = !empty($auto['is_free_shipping'])
            ? (object) ['isValid' => true, 'isFreeShipping' => true]
            : $couponResult;
        $ship = $this->calculateShippingCost(
            $reqMethod, $effCouponForShip, $cart->totalGross, $serverLockerPriceGross
        );
        $defaultPayment = (string) ($this->methodRepository->findActivePaymentMethods()[0]['code'] ?? 'transfer');
        $paymentSurcharge = $this->calculatePaymentSurcharge((string) ($body['payment_method'] ?? $defaultPayment));
        $defaultCountry = $this->configService?->defaultCountry() ?? '';
        $rawCountry = (string) ($body['country'] ?? $body['shipping_country'] ?? $defaultCountry);
        $type = strtolower(trim((string) ($body['order_type'] ?? '')));
        if (!in_array($type, ['b2c', 'b2b'], true)) {
            $type = (!empty($body['is_b2b']) || !empty($body['vat_id'])) ? 'b2b' : 'b2c';
        }
        [$taxCart, $shipConv, $surchargeConv, $couponConv, $autoConv, $currCode] = $this->currencyService !== null
            ? (new StorefrontCheckoutCurrencyProjector($this->currencyService))->projectCalculationInputs(
                $cart, (string) ($body['currency'] ?? ''), $ship, $paymentSurcharge, $couponResult, $auto
            )
            : [$cart, $ship, $paymentSurcharge, $couponResult, $auto, $cart->currency];
        $taxDto = new ShopTaxCalculationRequestDto(
            strtoupper(trim($rawCountry)),
            $type,
            trim((string) ($body['vat_id'] ?? '')),
            $this->mapCartItemsToTaxPayload($taxCart),
            round($shipConv + $surchargeConv, 2)
        );
        $payload = $this->buildRecalculatePayload(
            ($this->taxService ?? new ShopTaxDeterminationService())->calculate($taxDto),
            $couponConv,
            $couponCode,
            $autoConv
        );
        $payload['payment_surcharge_gross'] = $surchargeConv;
        $payload['base_shipping_gross'] = $shipConv;
        $payload['currency'] = $currCode;

        return $payload;
    }
}
