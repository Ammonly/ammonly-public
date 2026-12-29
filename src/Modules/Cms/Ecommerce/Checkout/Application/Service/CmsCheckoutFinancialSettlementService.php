<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsB2bCorporatePolicyService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsEwalletService;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Exception\CmsCheckoutException;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use App\Modules\Cms\Ecommerce\Tax\Application\DTO\CmsTaxCalculationResultDto;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDiscountAllocator;
use PDO;
use App\Modules\Cms\Ecommerce\Cart\Infrastructure\Repository\SqlCmsB2bCommercialRepository;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsCheckoutLogisticsRepository;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAddressBookService;

/**
 * Settles checkout `#89` default catalog discounts, pro-rata Multi-VAT totals,
 * B2B buyer spend approval gates, B2B Trade Credit (`deferred_invoice`), and eWallet / Loyalty Escrow.
 *
 * @package App\Modules\Cms\Ecommerce\Checkout\Application\Service
 */
final readonly class CmsCheckoutFinancialSettlementService
{
    private CmsB2bCorporatePolicyService $b2bPolicy;
    private CmsEwalletService $ewallet;
    private CmsConfigService $configService;

    public function __construct(
        private PDO $pdo,
        ?CmsB2bCorporatePolicyService $b2bPolicy = null,
        ?CmsEwalletService $ewallet = null,
        ?CmsConfigService $configService = null
    ) {
        $this->b2bPolicy = $b2bPolicy ?? new CmsB2bCorporatePolicyService($pdo);
        $this->ewallet = $ewallet ?? new CmsEwalletService($pdo);
        $this->configService = $configService ?? new CmsConfigService(new SqlCmsLayoutRepository($pdo));
    }

    /**
     * @return array{
     *     auto_promo: array{
     *         discount_gross: float, applied_label: ?string, applied_code: ?string, is_free_shipping: bool
     *     }
     * }
     */
    public function evaluateCartPromotions(Cart $cart): array
    {
        return [
            'auto_promo' => CmsTaxDiscountAllocator::evaluateDefaultCatalogDiscount($this->pdo, $cart->totalGross),
        ];
    }

    /**
     * @param array{discount_gross: float, applied_label: ?string, applied_code: ?string, is_free_shipping: bool} $auto
     * @return array{
     *     adjusted_tax: CmsTaxCalculationResultDto,
     *     discount_gross: float,
     *     applied_code: ?string,
     *     used_auto: bool
     * }
     */
    public function applyBestDiscountToTax(
        CmsTaxCalculationResultDto $taxCalc,
        array $auto
    ): array {
        $disc = (float) $auto['discount_gross'];
        $appliedCode = ($disc > 0.0 && $auto['applied_code'] !== null && $auto['applied_code'] !== '')
            ? strtoupper($auto['applied_code'])
            : null;

        return [
            'adjusted_tax'   => CmsTaxDiscountAllocator::applyDiscountToTaxResult($taxCalc, $disc),
            'discount_gross' => $disc,
            'applied_code'   => $appliedCode,
            'used_auto'      => $disc > 0.0,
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
            throw new CmsCheckoutException('eWallet balance cannot be combined with B2B Trade Credit.');
        }
        if ($userId === null || $userId <= 0) {
            if ($usesTradeCredit) {
                throw new CmsCheckoutException('B2B Trade Credit requires an authenticated B2B corporate account.');
            }
            return;
        }

        $corp = $this->b2bPolicy->evaluateCorporateStatus($userId, $payableGross);
        $approvalId = isset($formData['approved_approval_id']) ? (int) $formData['approved_approval_id'] : 0;
        $evalGross = $cart !== null ? $cart->totalGross : $payableGross;
        if ($corp['requires_approval']) {
            $valid = $this->b2bPolicy->isCartApprovalValidForCheckout($approvalId, $userId, $evalGross, $cart?->items);
            if (!$valid || !$this->b2bPolicy->consumeApprovedCart($approvalId, $userId)) {
                throw new CmsCheckoutException(
                    'Order exceeds your B2B buyer spend limit and requires manager approval.'
                );
            }
        }
        if ($usesTradeCredit) {
            $this->assertAndConsumeTradeCredit($corp, $payableGross);
        }
    }

    /** Atomically consumes server-tracked B2B quote IDs and price-locked shared cart tokens inside checkout tx. */
    public function consumeSourceQuotesAndLockedSharedCarts(Cart $cart, int $orderId): void
    {
        $quoteIds = [];
        $selectors = [];
        foreach ($cart->items as $item) {
            $qid = (int) ($item->attributesSnapshot['source_quote_id'] ?? 0);
            if ($qid > 0) {
                $quoteIds[$qid] = $qid;
            }
            $sel = trim((string) ($item->attributesSnapshot['shared_cart_selector'] ?? ''));
            if ($sel !== '') {
                $selectors[$sel] = $sel;
            }
        }
        if ($quoteIds === [] && $selectors === []) {
            return;
        }
        $b2bRepo = new SqlCmsB2bCommercialRepository($this->pdo);
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
        $outbox = new \App\Core\Sync\Application\Service\CmsSyncOutboxService(null, $this->pdo);
        foreach ($quoteIds as $qid) {
            if (!$b2bRepo->consumeQuoteForOrder($qid, $orderId, $now)) {
                throw new CmsCheckoutException('Quote has already been ordered or is no longer available.');
            }
            $outbox->enqueueImmediateSync('cms_quote', $qid, 'update');
        }
        foreach ($selectors as $sel) {
            if (!$b2bRepo->consumeLockedSharedCart($sel)) {
                throw new CmsCheckoutException('Shared cart link has already been used or is no longer available.');
            }
        }
    }

    /** @param array<string, mixed> $corp */
    private function assertAndConsumeTradeCredit(array $corp, float $payableGross): void
    {
        $companyId = isset($corp['company_id']) ? (int) $corp['company_id'] : 0;
        if (empty($corp['trade_credit_eligible']) || $companyId <= 0) {
            throw new CmsCheckoutException(
                'B2B Trade Credit is not available for this account or order amount.'
            );
        }
        if (!$this->b2bPolicy->consumeTradeCredit($companyId, $payableGross)) {
            throw new CmsCheckoutException('Insufficient available B2B Trade Credit limit.');
        }
    }

    /**
     * Finalizes optional eWallet debit and 14-day loyalty escrow reward.
     *
     * @return string Final payment status ('paid' when covered by eWallet, else 'pending').
     */
    public function finalizePostInsertSettlement(
        int $orderId,
        ?int $userId,
        float $totalGross,
        bool $useEwallet
    ): string {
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
        (new SqlCmsCheckoutLogisticsRepository($this->pdo))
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
        $addrBook = new CmsCustomerAddressBookService($this->pdo);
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
            'country_code'    => $cleanData['country'] ?? '',
            'locker_code'     => $cleanData['locker_code'] ?? null,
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
        $bridge = new \App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsPortalErpBridgeService($this->pdo);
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
     * Dispatches `CMS_ORDER_CONFIRMATION` (and `CMS_ORDER_PAID` + `#99 Digitals` when already paid).
     *
     * @param array<string, mixed> $cust
     */
    public function dispatchPostOrderNotificationsAndDigitals(
        \App\Modules\Cms\Ecommerce\Checkout\Domain\Model\Order $order,
        array $cust
    ): void {
        $email = trim((string) ($cust['email'] ?? ''));
        $fullName = trim(((string) ($cust['firstName'] ?? '')) . ' ' . ((string) ($cust['lastName'] ?? '')));
        $mailer = new \App\Modules\Cms\Start\Settings\Application\Service\CmsTransactionalMailerService($this->pdo);
        $wf401 = \App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsWorkflowConfigReader::resolve(
            $this->pdo,
            401,
            'CMS_ORDER_CONFIRMATION'
        );
        if ($email !== '' && $wf401['enabled']) {
            $trackingToken = '';
            try {
                $trackingToken = (new CmsOrderGraceWindowService($this->pdo))
                    ->generateTrackingToken($order->orderNumber, $email);
            } catch (\RuntimeException) {
                $trackingToken = '';
            }
            $trackUrl = '/cms/order-tracking?order_number=' . rawurlencode($order->orderNumber)
                . ($trackingToken !== '' ? '&token=' . rawurlencode($trackingToken) : '');
            $mailer->sendTemplate($wf401['template_code'], $email, $fullName, [
                'order_number' => $order->orderNumber,
                'total_gross'  => number_format($order->totalGross, 2, '.', ''),
                'currency'     => $order->currency,
                'tracking_url' => $trackUrl,
            ]);
        }
        if ($order->paymentStatus === 'paid') {
            (new \App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsPortalErpBridgeService($this->pdo))
                ->provisionPaidOrderDigitalDeliveries($order->id, $this->pdo);
            if ($email !== '') {
                $mailer->sendTemplate(
                    'CMS_ORDER_PAID', $email, $fullName, ['order_number' => $order->orderNumber]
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
