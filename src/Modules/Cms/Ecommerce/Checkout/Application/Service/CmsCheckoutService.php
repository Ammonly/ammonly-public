<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsCurrencyService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Repository\CmsCatalogRepositoryInterface;
use App\Modules\Cms\Ecommerce\Checkout\Application\DTO\CmsOrderSyncPayloadDto;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Exception\CmsCheckoutException;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Model\Order;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Repository\CmsOrderRepositoryInterface;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsCheckoutLogisticsRepository;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsOrderRepository;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsShippingAndPaymentMethodRepository;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use App\Modules\Cms\Ecommerce\Tax\Application\DTO\CmsTaxCalculationRequestDto;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDeterminationService;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Service orchestrating storefront checkout, customer entity resolution (B2B/B2C),
 * server-side multi-currency order freezing, and order creation.
 */
final readonly class CmsCheckoutService
{
    private CmsOrderSyncService $crmSyncService;
    private CmsOrderEntityResolver $entityResolver;
    private CmsTaxDeterminationService $taxService;
    private CmsOrderRepositoryInterface $orderRepo;
    private SqlCmsShippingAndPaymentMethodRepository $methodRepo;
    private CmsConfigService $effectiveConfig;

    public function __construct(
        private PDO $pdo,
        private CmsCartService $cartService,
        ?CmsOrderSyncService $crmSyncService = null,
        ?CmsOrderEntityResolver $entityResolver = null,
        ?CmsTaxDeterminationService $taxService = null,
        ?CmsOrderRepositoryInterface $orderRepo = null,
        private ?CmsConfigService $configService = null,
        private ?CmsCatalogRepositoryInterface $catalogRepo = null,
        ?SqlCmsShippingAndPaymentMethodRepository $methodRepo = null
    ) {
        $this->crmSyncService = $crmSyncService ?? new CmsOrderSyncService($pdo);
        $this->entityResolver = $entityResolver ?? new CmsOrderEntityResolver($pdo);
        $this->taxService = $taxService ?? new CmsTaxDeterminationService(pdo: $pdo);
        $this->orderRepo = $orderRepo ?? new SqlCmsOrderRepository($pdo);
        $this->methodRepo = $methodRepo ?? new SqlCmsShippingAndPaymentMethodRepository($pdo);
        $this->effectiveConfig = $configService ?? new CmsConfigService(new SqlCmsLayoutRepository($pdo));
    }

    /** @param array<string, mixed> $formData */
    public function placeOrder(string $sessionToken, array $formData, ?int $userId = null): Order
    {
        $cart = $this->cartService->getOrCreateCart($sessionToken, $userId);
        if ($cart->isEmpty()) {
            throw new CmsCheckoutException('Cannot place order: cart is empty.');
        }

        $cust = $this->prepareCustomerData($formData);
        $hasPhysical = $cart->hasPhysicalItems();
        $matrix = new CmsShippingMatrixAndPaymentService(
            $this->pdo, '', null, null, $this->methodRepo, $this->effectiveConfig
        );
        $shippingMethod = $matrix->resolveEffectiveShippingMethod($hasPhysical, $formData);
        $logistics = $matrix->evaluateCartLogistics($cart);
        if (!empty($formData['cart_hash']) && !hash_equals($logistics['cart_hash'], (string) $formData['cart_hash'])) {
            throw new CmsCheckoutException('Cart contents changed in another tab. Please review your order.');
        }
        $matrix->assertValidShippingSelection($hasPhysical, $shippingMethod, $cust, $logistics);

        $this->pdo->beginTransaction();
        try {
            [$order, $crmPayload] = $this->executeOrderCreation($cart, $formData, $cust, $userId, $logistics, $matrix);
            $this->crmSyncService->enqueueOrderSync($crmPayload);
            $this->pdo->commit();
        } catch (PDOException | InvalidArgumentException | CmsCheckoutException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new CmsCheckoutException('Order could not be completed.', 0, $e);
        }

        (new CmsCheckoutFinancialSettlementService($this->pdo))
            ->dispatchPostOrderNotificationsAndDigitals($order, $cust);

        return $order;
    }

    /** @return array<string, mixed> */
    private function prepareCustomerData(array $formData): array
    {
        $rawType = strtolower(trim((string) ($formData['order_type'] ?? '')));
        $fallbackType = (!empty($formData['is_b2b']) || !empty($formData['vat_id'])) ? 'b2b' : 'b2c';
        $orderType = in_array($rawType, ['b2c', 'b2b'], true) ? $rawType : $fallbackType;
        $email = CmsInputSanitizer::sanitizeEmail((string) ($formData['email'] ?? $formData['customer_email'] ?? ''));
        [$firstName, $lastName] = $this->resolveValidatedCustomerNames($formData);
        $countryCode = $this->resolveValidatedCountryCode($formData);
        $phone = CmsInputSanitizer::sanitizePhone((string) ($formData['phone'] ?? $formData['customer_phone'] ?? ''));
        $rawLocker = strtoupper(trim((string) ($formData['locker_code'] ?? $formData['parcel_locker_code'] ?? '')));
        $cleanLocker = preg_replace('/[^A-Z0-9]/', '', $rawLocker) ?? '';
        $txt = static fn(string $v, int $len): string => CmsInputSanitizer::sanitizeText($v, $len);

        return [
            'orderType' => $orderType, 'country' => $countryCode, 'email' => $email,
            'firstName' => $firstName, 'lastName' => $lastName, 'phone' => $phone,
            'cleanData' => [
                'email' => $email, 'first_name' => $firstName, 'last_name' => $lastName,
                'phone' => $phone, 'country' => $countryCode,
                'street' => $txt((string) ($formData['street'] ?? $formData['shipping_street'] ?? ''), 128),
                'building_number' => $txt((string) ($formData['building_number'] ?? ''), 32),
                'postal_code' => CmsInputSanitizer::sanitizePostalCode(
                    (string) ($formData['postal_code'] ?? $formData['shipping_postal_code'] ?? ''), $countryCode
                ),
                'city' => $txt((string) ($formData['city'] ?? $formData['shipping_city'] ?? ''), 64),
                'locker_code' => substr($cleanLocker, 0, 16),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $formData
     * @return array{0: string, 1: string}
     */
    private function resolveValidatedCustomerNames(array $formData): array
    {
        $first = CmsInputSanitizer::sanitizeText(
            (string) ($formData['first_name'] ?? $formData['customer_first_name'] ?? ''), 64
        );
        $last = CmsInputSanitizer::sanitizeText(
            (string) ($formData['last_name'] ?? $formData['customer_last_name'] ?? ''), 64
        );
        if ($first === '' && !empty($formData['name'])) {
            $parts = preg_split('/\s+/', trim((string) $formData['name']), 2);
            $first = CmsInputSanitizer::sanitizeText($parts[0] ?? '', 64);
            $last = CmsInputSanitizer::sanitizeText($parts[1] ?? ($parts[0] ?? ''), 64);
        }
        if ($first === '' || $last === '') {
            throw new InvalidArgumentException('Customer first and last name are required.');
        }

        return [$first, $last];
    }

    /** @param array<string, mixed> $formData */
    private function resolveValidatedCountryCode(array $formData): string
    {
        $hasExplicit = array_key_exists('country', $formData) || array_key_exists('shipping_country', $formData);
        $raw = trim((string) ($formData['country'] ?? $formData['shipping_country'] ?? ''));
        $code = $raw !== '' ? strtoupper($raw) : $this->effectiveConfig->defaultCountry();
        $allowed = $this->effectiveConfig->shippableCountries();
        $invalid = preg_match('/^[A-Z]{2}$/', $code) !== 1 || !in_array($code, $allowed, true);
        if (($hasExplicit || $code !== '') && $invalid) {
            throw new InvalidArgumentException('Shipping to the selected country is not supported.');
        }

        return $code;
    }

    /** @return array{0: Order, 1: CmsOrderSyncPayloadDto} */
    private function executeOrderCreation(
        Cart $cart, array $formData, array $c, ?int $userId,
        array $logistics = [], ?CmsShippingMatrixAndPaymentService $matrix = null
    ): array {
        $matrix ??= new CmsShippingMatrixAndPaymentService(
            $this->pdo, '', null, null, $this->methodRepo, $this->effectiveConfig
        );
        $settlement = new CmsCheckoutFinancialSettlementService($this->pdo);
        $currencySvc = new CmsCurrencyService($this->pdo, $this->effectiveConfig);
        $priceCalc = new CmsCheckoutPriceCalculator(
            $this->taxService, $this->configService ?? $this->effectiveConfig,
            null, null, $this->methodRepo, $currencySvc, $this->pdo
        );
        $priceCalc->refreshLiveCartItems($cart, $this->pdo, $this->catalogRepo, $userId ?? $cart->userId);

        $cleanData = $c['cleanData'];
        $authUserId = $this->entityResolver->resolveShopUserId($userId);
        [$companyId, $contactCompanyId, $vatId] = $this->resolveCompany(
            $c['orderType'], $formData, $cleanData, $authUserId, $c['email']
        );
        $contactId = $this->entityResolver->resolveOrCreateShopContact(
            $c['firstName'], $c['lastName'], $c['email'], $c['phone'], $contactCompanyId, $cleanData
        );
        $resolvedUserId = $this->entityResolver->resolveOrProvisionCheckoutUser(
            $authUserId, $c, $companyId, $contactId
        );
        $shippingMethod = $matrix->resolveEffectiveShippingMethod($cart->hasPhysicalItems(), $formData);
        $shipMeta = $this->methodRepo->findShippingMethodByCode($shippingMethod) ?? [];
        $defaultPay = (string) ($this->methodRepo->findActivePaymentMethods($c['orderType'])[0]['code'] ?? 'transfer');
        $paymentMethod = strtolower(trim((string) ($formData['payment_method'] ?? $defaultPay)));
        $payMeta = $matrix->assertAndResolvePaymentMethod($paymentMethod, $c['orderType'], $cart->totalGross);
        $promos = $settlement->evaluateCartPromotions($cart);
        $lockerPrice = isset($logistics['locker_price_gross']) ? (float) $logistics['locker_price_gross'] : null;
        $baseShipCost = $priceCalc->calculateShippingCost(
            $shippingMethod, $cart->totalGross, $lockerPrice
        );
        $baseSurcharge = (float) ($payMeta['surcharge_fee_gross'] ?? 0.0);
        $baseShippingTotal = round($baseShipCost + $baseSurcharge, 2);
        $baseTaxCalc = $this->taxService->calculate(new CmsTaxCalculationRequestDto(
            countryCode: $c['country'], customerType: $c['orderType'], vatId: $vatId,
            items: $priceCalc->mapCartItemsToTaxPayload($cart), shippingCostGross: $baseShippingTotal
        ));
        $baseDisc = $settlement->applyBestDiscountToTax($baseTaxCalc, $promos['auto_promo']);
        $basePayableGross = $baseDisc['adjusted_tax']->totalGross;
        $matrix->assertPaymentOrderBounds($payMeta, round($basePayableGross - $baseSurcharge, 2));
        $settlement->enforceB2bPolicyAndCredit(
            $authUserId, $basePayableGross, $paymentMethod, $formData, $cart,
            ($payMeta['gateway_driver'] ?? '') === 'trade_credit'
        );
        $orderNumber = $this->generateOrderNumber();

        $projected = (new CmsCheckoutCurrencyProjector($currencySvc))->projectOrderSettlement(
            $cart, $this->taxService, $priceCalc, $settlement, [
                'requested_currency'  => (string) ($formData['currency'] ?? ''),
                'country'             => $c['country'],
                'order_type'          => $c['orderType'],
                'vat_id'              => $vatId,
                'base_shipping_total' => $baseShippingTotal,
                'promos'              => $promos,
                'base_disc'           => $baseDisc,
            ]
        );
        [$orderCart, $currSnap, $shippingCost, $discRes, $adjustedTax] = [
            $projected['cart'], $projected['snapshot'], $projected['shipping_cost'],
            $projected['discount_result'], $projected['adjusted_tax'],
        ];
        [$totalGross, $totalTax] = [$adjustedTax->totalGross, $adjustedTax->totalTax];
        $totalNet = round($totalGross - $totalTax, 2);
        $discountGross = $discRes['discount_gross'];
        $isLocker = ($shipMeta['delivery_type'] ?? '') === 'locker' || !empty($shipMeta['requires_locker']);
        $customerNote = $this->entityResolver->buildCustomerNote(
            $formData, $cleanData, $isLocker, $adjustedTax->legalExemptionNote, $orderCart
        );
        [$billingAddress, $shippingAddress] = $this->entityResolver->buildOrderAddresses($c, $cleanData, $formData);
        $termsAt = (!empty($formData['terms_accepted']) || !empty($formData['termsAccepted']))
            ? (new DateTimeImmutable())->format('Y-m-d H:i:s.u') : null;
        $reqDate = !empty($formData['requested_delivery_date']) ? (string) $formData['requested_delivery_date'] : null;
        $rawSplit = (string) ($formData['split_shipment_mode'] ?? 'complete');
        $splitMode = in_array($rawSplit, ['complete', 'partial_as_available'], true) ? $rawSplit : 'complete';

        $orderId = $this->orderRepo->insertOrder([
            'order_number' => $orderNumber, 'user_id' => $resolvedUserId, 'order_type' => $c['orderType'],
            'company_id' => $companyId, 'contact_id' => $contactId,
            'billing_address' => $billingAddress, 'shipping_address' => $shippingAddress,
            'shipping_method' => $shippingMethod, 'shipping_cost_gross' => $shippingCost,
            'payment_method' => $paymentMethod, 'total_net' => $totalNet,
            'total_tax' => $totalTax, 'total_gross' => $totalGross,
            'currency' => $currSnap['code'], 'exchange_rate' => $currSnap['rate'],
            'currency_table_no' => $currSnap['rate_table_no'], 'currency_rate_date' => $currSnap['effective_date'],
            'customer_note' => $customerNote, 'terms_accepted_at' => $termsAt,
            'coupon_code' => $discRes['applied_code'],
            'discount_gross' => $discountGross > 0.0 ? $discountGross : null,
            'requested_delivery_date' => $reqDate, 'split_shipment_mode' => $splitMode,
            'vies_consultation_number' => $adjustedTax->isReverseCharge
                ? $this->taxService->lastViesConsultationNumber() : null,
            'owner' => $resolvedUserId ?? 1, 'created_by' => $resolvedUserId ?? 1,
            'shared_with' => [['first_name' => $c['firstName'], 'last_name' => $c['lastName'], 'email' => $c['email']]],
        ]);

        $this->entityResolver->verifyAvailabilityAndDigitalConsent($cart, $c['orderType'], $formData);
        $orderItems = $this->orderRepo->insertOrderItems(
            $orderId, $orderCart->items, $adjustedTax->isReverseCharge || $adjustedTax->isExport
        );
        $settlement->consumeSourceQuotesAndLockedSharedCarts($cart, $orderId);
        $useEwallet = $currSnap['is_base']
            && $authUserId !== null
            && (!empty($formData['use_ewallet']) || !empty($formData['useEwallet']));
        $payStatus = $settlement->finalizePostInsertSettlement(
            $orderId, $authUserId, $basePayableGross, $useEwallet
        );
        $settlement->persistAddressBookIfEligible($authUserId, $cart->hasPhysicalItems(), $cleanData, $formData);
        $settlement->bookHybridServiceSlotIfRequested($authUserId, $orderId, $cart, $formData);

        $shipTaxRate = ($adjustedTax->isReverseCharge || $adjustedTax->isExport || $adjustedTax->shippingNet <= 0.0)
            ? 0.0 : round(($adjustedTax->shippingTax / $adjustedTax->shippingNet) * 100.0, 2);
        $crmItems = CmsCheckoutCurrencyProjector::mapCartItemsForCrmFallback($orderCart);
        $crmPayload = new CmsOrderSyncPayloadDto(
            $orderNumber, $totalNet, $totalTax, $totalGross,
            $currSnap['code'], $customerNote, $orderId, $discountGross, $shippingMethod,
            $shippingCost, $paymentMethod, $crmItems, $shipTaxRate
        );
        $this->cartService->completeCheckoutCart(
            $cart, $resolvedUserId, $contactId, $companyId, $c['email'], $c['firstName'], $c['lastName']
        );

        return [new Order(
            id: $orderId, orderNumber: $orderNumber, userId: $resolvedUserId, orderType: $c['orderType'],
            status: $payStatus === 'paid' ? 'paid' : 'new', companyId: $companyId, contactId: $contactId,
            billingAddress: $billingAddress, shippingAddress: $shippingAddress,
            shippingMethod: $shippingMethod, shippingCostGross: $shippingCost,
            paymentMethod: $paymentMethod, paymentStatus: $payStatus,
            totalNet: $totalNet, totalTax: $totalTax, totalGross: $totalGross,
            currency: $currSnap['code'],
            customerNote: $customerNote, createdAt: new DateTimeImmutable(), items: $orderItems,
            exchangeRate: $currSnap['rate'], currencyTableNo: $currSnap['rate_table_no'],
            currencyRateDate: $currSnap['effective_date']
        ), $crmPayload];
    }

    /**
     * @param array<string, mixed> $formData
     * @param array<string, mixed> $cleanData
     * @return array{0: ?int, 1: ?int, 2: string}
     */
    private function resolveCompany(
        string $orderType, array $formData, array &$cleanData, ?int $userId, string $email
    ): array {
        if ($orderType !== 'b2b' && empty($formData['vat_id'])) {
            return [null, null, ''];
        }
        $fallbackCc = (string) ($cleanData['country'] ?? $this->effectiveConfig->defaultCountry());
        $compCountry = strtoupper(trim((string) ($formData['company_country'] ?? $fallbackCc)));
        $compCountry = strlen($compCountry) === 2 ? $compCountry : $fallbackCc;
        $vatId = CmsInputSanitizer::validateAndFormatVatId((string) ($formData['vat_id'] ?? ''), $compCountry) ?? '';
        $compName = CmsInputSanitizer::sanitizeText((string) ($formData['company_name'] ?? ''), 255);
        if ($vatId === '' || $compName === '') {
            throw new InvalidArgumentException('Tax ID (NIP) and company name are required for B2B orders.');
        }
        $txt = static fn(string $v, int $len): string => CmsInputSanitizer::sanitizeText($v, $len);
        $cleanData = array_replace($cleanData, [
            'company_name' => $compName, 'vat_id' => $vatId, 'company_country' => $compCountry,
            'company_street' => $txt((string) ($formData['company_street'] ?? $cleanData['street'] ?? ''), 128),
            'company_building_number' => $txt(
                (string) ($formData['company_building_number'] ?? $cleanData['building_number'] ?? ''), 32
            ),
            'company_apartment_number' => $txt((string) ($formData['company_apartment_number'] ?? ''), 32),
            'company_postal_code' => CmsInputSanitizer::sanitizePostalCode(
                (string) ($formData['company_postal_code'] ?? $cleanData['postal_code'] ?? ''), $compCountry
            ),
            'company_city' => $txt((string) ($formData['company_city'] ?? $cleanData['city'] ?? ''), 64),
            'buyer_order_reference' => $txt((string) ($formData['buyer_order_reference'] ?? ''), 64),
        ]);
        $ctx = $this->entityResolver->resolveCheckoutCompanyContext($compName, $vatId, $cleanData, $userId, $email);

        return [$ctx['company_id'], $ctx['contact_company_id'], $vatId];
    }

    public function getPdo(): PDO { return $this->pdo; }
    public function getMethodRepository(): SqlCmsShippingAndPaymentMethodRepository { return $this->methodRepo; }

    public function getOrderByNumber(string $orderNumber): ?Order
    {
        return $this->orderRepo->findByNumber($orderNumber);
    }

    public function generateOrderNumber(): string
    {
        return SqlCmsCheckoutLogisticsRepository::allocateDocumentNumber($this->pdo, 'orders');
    }

    public function generateAccessKey(string $orderNumber, string $sessionToken): string
    {
        $err = 'Order access secret key is not configured and config/settings/security.php is missing.';
        $secret = AppSecretKeyResolver::resolveDomainSigningKey(
            'ammonly-shop-order-access-v1', ['AMMONLY_SHOP_ORDER_ACCESS_KEY'], null, $err, ['GATEKEEPER_SECRET']
        );

        return hash_hmac('sha256', $orderNumber . '|' . $sessionToken, $secret);
    }

    public function validateAccessKey(string $orderNumber, string $sessionToken, string $providedKey): bool
    {
        return hash_equals($this->generateAccessKey($orderNumber, $sessionToken), $providedKey);
    }
}
