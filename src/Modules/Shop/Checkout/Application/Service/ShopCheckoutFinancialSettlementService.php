<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopB2bCorporatePolicyService;
use App\Modules\Shop\Cart\Application\Service\ShopEwalletService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Checkout\Domain\Exception\ShopCheckoutException;
use App\Modules\Shop\Coupons\Application\DTO\ShopCouponCalculationDto;
use App\Modules\Shop\Coupons\Application\Service\ShopAutomaticPromotionService;
use App\Modules\Shop\Coupons\Application\Service\ShopDiscountEngineService;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Modules\Shop\Tax\Application\DTO\ShopTaxCalculationResultDto;
use PDO;

/**
 * Settles checkout discounts (manual coupon vs automatic promotions), pro-rata Multi-VAT totals,
 * B2B buyer spend approval gates, B2B Trade Credit (`deferred_invoice`), and eWallet / Loyalty Escrow.
 *
 * @package App\Modules\Shop\Checkout\Application\Service
 */
final readonly class ShopCheckoutFinancialSettlementService
{
    private ShopAutomaticPromotionService $autoPromo;
    private ShopB2bCorporatePolicyService $b2bPolicy;
    private ShopEwalletService $ewallet;
    private StorefrontConfigService $configService;

    public function __construct(
        private PDO $pdo,
        private ?ShopDiscountEngineService $discountEngine = null,
        ?ShopAutomaticPromotionService $autoPromo = null,
        ?ShopB2bCorporatePolicyService $b2bPolicy = null,
        ?ShopEwalletService $ewallet = null,
        ?StorefrontConfigService $configService = null
    ) {
        $this->autoPromo = $autoPromo ?? new ShopAutomaticPromotionService($pdo, $discountEngine);
        $this->b2bPolicy = $b2bPolicy ?? new ShopB2bCorporatePolicyService($pdo);
        $this->ewallet = $ewallet ?? new ShopEwalletService($pdo);
        $this->configService = $configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
    }

    /**
     * @return array{
     *     coupon_calc: ?ShopCouponCalculationDto,
     *     auto_promo: array{
     *         discount_gross: float, applied_label: ?string, applied_code: ?string, is_free_shipping: bool
     *     },
     *     effective_coupon_for_shipping: ?object
     * }
     */
    public function evaluateCartPromotions(
        Cart $cart,
        string $couponCode,
        ?int $userId,
        string $customerEmail
    ): array {
        $couponCalc = ($couponCode !== '' && $this->discountEngine !== null)
            ? $this->discountEngine->evaluateCode(
                $couponCode,
                $cart->totalGross,
                $cart->items,
                $userId,
                $customerEmail,
                $cart->currency
            )
            : null;
        $auto = $this->autoPromo->evaluateAutomaticCartPromotions($cart->totalGross, $cart->items);
        $effShipCoupon = !empty($auto['is_free_shipping'])
            ? (object) ['isValid' => true, 'isFreeShipping' => true]
            : $couponCalc;

        return [
            'coupon_calc'                   => $couponCalc,
            'auto_promo'                    => $auto,
            'effective_coupon_for_shipping' => $effShipCoupon,
        ];
    }

    /**
     * @param array{discount_gross: float, applied_label: ?string, applied_code: ?string, is_free_shipping: bool} $auto
     * @return array{
     *     adjusted_tax: ShopTaxCalculationResultDto,
     *     discount_gross: float,
     *     applied_code: ?string,
     *     used_auto: bool
     * }
     */
    public function applyBestDiscountToTax(
        ShopTaxCalculationResultDto $taxCalc,
        ?ShopCouponCalculationDto $couponCalc,
        string $rawCode,
        array $auto
    ): array {
        $manualDisc = ($couponCalc !== null && $couponCalc->isValid) ? $couponCalc->discountAmountGross : 0.0;
        $autoDisc = $auto['discount_gross'];
        $useAuto = $autoDisc > $manualDisc;
        $disc = $useAuto ? $autoDisc : $manualDisc;
        $appliedCode = null;
        if ($useAuto && $auto['applied_code'] !== null && $auto['applied_code'] !== '') {
            $appliedCode = strtoupper($auto['applied_code']);
        } elseif ($couponCalc !== null && $couponCalc->isValid && $rawCode !== '') {
            $appliedCode = strtoupper($rawCode);
        }

        return [
            'adjusted_tax'   => ShopAutomaticPromotionService::applyDiscountToTaxResult($taxCalc, $disc),
            'discount_gross' => $disc,
            'applied_code'   => $appliedCode,
            'used_auto'      => $useAuto,
        ];
    }

    /**
     * Enforces B2B buyer spend approval limits and `deferred_invoice` Trade Credit eligibility + deduction.
     *
     * @param array<string, mixed> $formData
     */
    public function enforceB2bPolicyAndCredit(
        ?int $userId,
        float $payableGross,
        string $paymentMethod,
        array $formData,
        ?Cart $cart = null,
        bool $isTradeCredit = false
    ): void {
        $usesTradeCredit = $isTradeCredit
            || in_array($paymentMethod, ['deferred_invoice', 'b2b_deferred', 'trade_credit'], true);
        if ($usesTradeCredit && (!empty($formData['use_ewallet']) || !empty($formData['useEwallet']))) {
            throw new ShopCheckoutException('eWallet balance cannot be combined with B2B Trade Credit.');
        }
        if ($userId === null || $userId <= 0) {
            if ($usesTradeCredit) {
                throw new ShopCheckoutException('B2B Trade Credit requires an authenticated B2B corporate account.');
            }
            return;
        }

        $corp = $this->b2bPolicy->evaluateCorporateStatus($userId, $payableGross);
        $approvalId = isset($formData['approved_approval_id']) ? (int) $formData['approved_approval_id'] : 0;
        $evalGross = $cart !== null ? $cart->totalGross : $payableGross;
        if ($corp['requires_approval']) {
            $valid = $this->b2bPolicy->isCartApprovalValidForCheckout($approvalId, $userId, $evalGross, $cart?->items);
            if (!$valid || !$this->b2bPolicy->consumeApprovedCart($approvalId, $userId)) {
                throw new ShopCheckoutException(
                    'Order exceeds your B2B buyer spend limit and requires manager approval.'
                );
            }
        }
        if ($usesTradeCredit) {
            $this->assertAndConsumeTradeCredit($corp, $payableGross);
        }
    }

    /** @param array<string, mixed> $corp */
    private function assertAndConsumeTradeCredit(array $corp, float $payableGross): void
    {
        $companyId = isset($corp['company_id']) ? (int) $corp['company_id'] : 0;
        if (empty($corp['trade_credit_eligible']) || $companyId <= 0) {
            throw new ShopCheckoutException(
                'B2B Trade Credit is not available for this account or order amount.'
            );
        }
        if (!$this->b2bPolicy->consumeTradeCredit($companyId, $payableGross)) {
            throw new ShopCheckoutException('Insufficient available B2B Trade Credit limit.');
        }
    }

    /**
     * Finalizes coupon/auto-promo redemptions, optional eWallet debit, and 14-day loyalty escrow reward.
     *
     * @param array{
     *     coupon_calc: ?ShopCouponCalculationDto,
     *     used_auto: bool,
     *     applied_code: ?string,
     *     discount_gross: float
     * } $promoSettlement
     * @return string Final payment status ('paid' when covered by eWallet, else 'pending').
     */
    public function finalizePostInsertSettlement(
        int $orderId,
        ?int $userId,
        string $email,
        float $totalGross,
        bool $useEwallet,
        array $promoSettlement
    ): string {
        $couponCalc = $promoSettlement['coupon_calc'];
        $discountGross = $promoSettlement['discount_gross'];
        if ($promoSettlement['used_auto']) {
            $this->autoPromo->recordAutoPromotionRedemption($promoSettlement['applied_code'], $discountGross);
        } elseif ($couponCalc !== null && $couponCalc->isValid && $couponCalc->couponId !== null) {
            $this->discountEngine?->recordRedemption(
                $couponCalc->couponId,
                $userId,
                $orderId,
                $discountGross,
                $email
            );
        }

        $ewalletUsed = 0.0;
        if ($useEwallet && $userId !== null && $userId > 0 && $totalGross > 0.0) {
            $ewalletUsed = $this->ewallet->debitAvailableBalance($userId, $totalGross, $orderId);
        }
        $minOrderGross = $this->configService->loyaltyMinOrderGross();
        $isLoyaltyOk = $this->configService->loyaltyEnabled() && $userId !== null && $userId > 0;
        if ($isLoyaltyOk && $totalGross >= $minOrderGross) {
            $divisor = max(0.01, $this->configService->loyaltyPointsDivisor());
            $pts = (int) floor($totalGross / $divisor);
            $cashback = round($totalGross * $this->configService->loyaltyCashbackRate(), 2);
            $escrowDays = $this->configService->ewalletEscrowDays();
            $this->ewallet->creditReward($userId, $cashback, $pts, 'loyalty_reward', $orderId, $escrowDays);
        }
        if ($ewalletUsed <= 0.0) {
            return 'pending';
        }
        $fullyCovered = $ewalletUsed >= round($totalGross - 0.01, 2);
        $pStatus = $fullyCovered ? 'paid' : 'pending';
        $oStatus = $fullyCovered ? 'paid' : 'new';
        (new \App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository($this->pdo))
            ->updateOrderEwalletSettlement($orderId, $ewalletUsed, $pStatus, $oStatus);

        return $pStatus;
    }

    /**
     * Saves the shipping address to `s_mod_customer_addresses_records` when an authenticated buyer
     * either opts in (`save_address_to_book`) or has no saved shipping address yet.
     *
     * @param array<string, mixed> $cleanData
     * @param array<string, mixed> $formData
     */
    public function persistAddressBookIfEligible(
        ?int $userId,
        bool $requiresPhysical,
        array $cleanData,
        array $formData
    ): void {
        $street = trim((string) ($cleanData['street'] ?? ''));
        $city = trim((string) ($cleanData['city'] ?? ''));
        if ($userId === null || $userId <= 0 || !$requiresPhysical || $street === '' || $city === '') {
            return;
        }
        $addrBook = new \App\Modules\Shop\Customer\Application\Service\ShopCustomerAddressBookService($this->pdo);
        $existing = $addrBook->listAddresses($userId);
        if ((empty($formData['save_address_to_book']) && $existing !== [])
            || $this->hasMatchingSavedAddress($existing, $street, $city)
        ) {
            return;
        }
        $addrBook->saveAddress($userId, [
            'label'           => $existing === [] ? 'Primary' : $city,
            'address_type'    => 'shipping',
            'first_name'      => $cleanData['first_name'] ?? '',
            'last_name'       => $cleanData['last_name'] ?? '',
            'phone'           => $cleanData['phone'] ?? '',
            'company_name'    => $cleanData['company_name'] ?? null,
            'vat_id'          => $cleanData['vat_id'] ?? null,
            'street'          => $street,
            'building_number' => $cleanData['building_number'] ?? null,
            'postal_code'     => $cleanData['postal_code'] ?? '',
            'city'            => $city,
            'country_code'    => $cleanData['country'] ?? 'PL',
            'paczkomat_code'  => $cleanData['paczkomat_code'] ?? null,
            'is_default'      => $existing === [] ? 1 : 0,
        ]);
    }

    /**
     * Books a 15-minute `#84 Calendar` checkout slot hold when a hybrid/service cart
     * specifies `appointment_slot_start`.
     *
     * @param array<string, mixed> $formData
     */
    public function bookHybridServiceSlotIfRequested(?int $userId, int $orderId, Cart $cart, array $formData): void
    {
        $slotRaw = trim((string) ($formData['appointment_slot_start'] ?? ''));
        if ($userId === null || $userId <= 0 || $slotRaw === '') {
            return;
        }
        $serviceItem = null;
        foreach ($cart->items as $item) {
            if ($item->itemType === 'service') {
                $serviceItem = $item;
                break;
            }
        }
        if ($serviceItem === null) {
            return;
        }
        $bridge = new \App\Modules\Shop\Customer\Application\Service\ShopPortalErpBridgeService($this->pdo);
        $bridge->bookServiceAppointment(
            $userId,
            $serviceItem->itemName,
            $slotRaw,
            $this->configService->defaultAppointmentDurationMinutes(),
            $orderId,
            $serviceItem->serviceId,
            true
        );
    }

    /**
     * Dispatches `SHOP_ORDER_CONFIRMATION` (and `SHOP_ORDER_PAID` + `#99 Digitals` when already paid).
     *
     * @param array<string, mixed> $cust
     */
    public function dispatchPostOrderNotificationsAndDigitals(
        \App\Modules\Shop\Checkout\Domain\Model\Order $order,
        array $cust
    ): void {
        $email = trim((string) ($cust['email'] ?? ''));
        $fullName = trim(((string) ($cust['firstName'] ?? '')) . ' ' . ((string) ($cust['lastName'] ?? '')));
        $mailer = new \App\Modules\Shop\Application\Service\ShopTransactionalMailerService($this->pdo);
        $wf401 = \App\Modules\Shop\Infrastructure\Repository\SqlShopWorkflowConfigReader::resolve(
            $this->pdo,
            401,
            'SHOP_ORDER_CONFIRMATION'
        );
        if ($email !== '' && $wf401['enabled']) {
            $trackingToken = '';
            try {
                $trackingToken = (new ShopOrderGraceWindowService($this->pdo))
                    ->generateTrackingToken($order->orderNumber, $email);
            } catch (\RuntimeException) {
                $trackingToken = '';
            }
            $trackUrl = '/shop/order-tracking?order_number=' . rawurlencode($order->orderNumber)
                . ($trackingToken !== '' ? '&token=' . rawurlencode($trackingToken) : '');
            $mailer->sendTemplate($wf401['template_code'], $email, $fullName, [
                'order_number' => $order->orderNumber,
                'total_gross'  => number_format($order->totalGross, 2, '.', ''),
                'currency'     => $order->currency,
                'tracking_url' => $trackUrl,
            ]);
        }
        if ($order->paymentStatus === 'paid') {
            (new \App\Modules\Shop\Customer\Application\Service\ShopPortalErpBridgeService($this->pdo))
                ->provisionPaidOrderDigitalDeliveries($order->id, $this->pdo);
            if ($email !== '') {
                $mailer->sendTemplate(
                    'SHOP_ORDER_PAID', $email, $fullName, ['order_number' => $order->orderNumber]
                );
            }
        }
    }

    /** @param list<array<string, mixed>> $existing */
    private function hasMatchingSavedAddress(array $existing, string $street, string $city): bool
    {
        foreach ($existing as $row) {
            if (
                strcasecmp((string) ($row['street'] ?? ''), $street) === 0
                && strcasecmp((string) ($row['city'] ?? ''), $city) === 0
            ) {
                return true;
            }
        }

        return false;
    }
}
