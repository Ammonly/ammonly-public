<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Catalog\Domain\Repository\ShopCatalogRepositoryInterface;
use App\Modules\Shop\Checkout\Application\DTO\ShopCrmOrderPayloadDto;
use App\Modules\Shop\Checkout\Domain\Exception\ShopCheckoutException;
use App\Modules\Shop\Checkout\Domain\Model\Order;
use App\Modules\Shop\Checkout\Domain\Repository\ShopOrderRepositoryInterface;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopOrderRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Coupons\Application\Service\ShopDiscountEngineService;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Modules\Shop\Tax\Application\DTO\ShopTaxCalculationRequestDto;
use App\Modules\Shop\Tax\Application\Service\ShopTaxDeterminationService;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Service orchestrating storefront checkout, customer entity resolution (B2B/B2C), and order creation.
 */
final readonly class ShopCheckoutService
{
    private ShopCrmOrderSyncService $crmSyncService;
    private ShopOrderEntityResolver $entityResolver;
    private ShopTaxDeterminationService $taxService;
    private ShopOrderRepositoryInterface $orderRepo;
    private SqlShopShippingAndPaymentMethodRepository $methodRepo;
    private StorefrontConfigService $effectiveConfig;

    public function __construct(
        private PDO $pdo,
        private ShopCartService $cartService,
        ?ShopCrmOrderSyncService $crmSyncService = null,
        ?ShopOrderEntityResolver $entityResolver = null,
        ?ShopTaxDeterminationService $taxService = null,
        ?ShopOrderRepositoryInterface $orderRepo = null,
        private ?ShopDiscountEngineService $discountEngine = null,
        private ?StorefrontConfigService $configService = null,
        private ?ShopCatalogRepositoryInterface $catalogRepo = null,
        ?SqlShopShippingAndPaymentMethodRepository $methodRepo = null
    ) {
        $this->crmSyncService = $crmSyncService ?? new ShopCrmOrderSyncService($pdo);
        $this->entityResolver = $entityResolver ?? new ShopOrderEntityResolver($pdo);
        $this->taxService = $taxService ?? new ShopTaxDeterminationService(pdo: $pdo);
        $this->orderRepo = $orderRepo ?? new SqlShopOrderRepository($pdo);
        $this->methodRepo = $methodRepo ?? new SqlShopShippingAndPaymentMethodRepository($pdo);
        $this->effectiveConfig = $configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
    }

    /** @param array<string, mixed> $formData */
    public function placeOrder(string $sessionToken, array $formData, ?int $userId = null): Order
    {
        $cart = $this->cartService->getOrCreateCart($sessionToken, $userId);
        if ($cart->isEmpty()) {
            throw new ShopCheckoutException('Cannot place order: cart is empty.');
        }

        $cust = $this->prepareCustomerData($formData);
        $hasPhysical = $cart->hasPhysicalItems();
        $matrix = new ShopShippingMatrixAndPaymentService(
            $this->pdo, '', null, null, $this->methodRepo, $this->effectiveConfig
        );
        $shippingMethod = $matrix->resolveEffectiveShippingMethod($hasPhysical, $formData);
        $logistics = $matrix->evaluateCartLogistics($cart);
        if (!empty($formData['cart_hash']) && !hash_equals($logistics['cart_hash'], (string) $formData['cart_hash'])) {
            throw new ShopCheckoutException('Cart contents changed in another tab. Please review your order.');
        }
        $matrix->assertValidShippingSelection($hasPhysical, $shippingMethod, $cust, $logistics);

        $this->pdo->beginTransaction();
        try {
            [$order, $crmPayload] = $this->executeOrderCreation($cart, $formData, $cust, $userId, $logistics, $matrix);
            $this->pdo->commit();
        } catch (PDOException | InvalidArgumentException | ShopCheckoutException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new ShopCheckoutException('Order could not be completed.', 0, $e);
        }

        $crmOrderId = $this->crmSyncService->syncOrderToCrm($crmPayload);
        if ($crmOrderId !== null) {
            $this->orderRepo->updateCrmOrderId($order->id, $crmOrderId);
            $order->crmOrderId = $crmOrderId;
        }
        (new ShopCheckoutFinancialSettlementService($this->pdo, $this->discountEngine))
            ->dispatchPostOrderNotificationsAndDigitals($order, $cust);

        return $order;
    }

    /** @return array<string, mixed> */
    private function prepareCustomerData(array $formData): array
    {
        $rawType = strtolower(trim((string) ($formData['order_type'] ?? '')));
        $fallbackType = (!empty($formData['is_b2b']) || !empty($formData['vat_id'])) ? 'b2b' : 'b2c';
        $orderType = in_array($rawType, ['b2c', 'b2b'], true) ? $rawType : $fallbackType;
        $rawCountry = trim((string) ($formData['country'] ?? $formData['shipping_country'] ?? ''));
        $countryCode = $rawCountry !== '' ? strtoupper($rawCountry) : 'PL';
        $allowedCountries = $this->effectiveConfig->shippableCountries();
        if (preg_match('/^[A-Z]{2}$/', $countryCode) !== 1 || !in_array($countryCode, $allowedCountries, true)) {
            throw new InvalidArgumentException('Shipping to the selected country is not supported.');
        }

        $email = ShopInputSanitizer::sanitizeEmail((string) ($formData['email'] ?? $formData['customer_email'] ?? ''));
        $rawFirst = (string) ($formData['first_name'] ?? $formData['customer_first_name'] ?? '');
        $rawLast = (string) ($formData['last_name'] ?? $formData['customer_last_name'] ?? '');
        $firstName = ShopInputSanitizer::sanitizeText($rawFirst, 64);
        $lastName = ShopInputSanitizer::sanitizeText($rawLast, 64);
        if ($firstName === '' && !empty($formData['name'])) {
            $parts = preg_split('/\s+/', trim((string) $formData['name']), 2);
            $firstName = ShopInputSanitizer::sanitizeText($parts[0] ?? '', 64);
            $lastName = ShopInputSanitizer::sanitizeText($parts[1] ?? ($parts[0] ?? ''), 64);
        }
        if ($firstName === '' || $lastName === '') {
            throw new InvalidArgumentException('Customer first and last name are required.');
        }

        $phone = ShopInputSanitizer::sanitizePhone((string) ($formData['phone'] ?? $formData['customer_phone'] ?? ''));
        $rawPaczkomat = strtoupper(trim((string) ($formData['paczkomat_code'] ?? '')));
        $cleanPaczkomat = preg_replace('/[^A-Z0-9]/', '', $rawPaczkomat) ?? '';

        return [
            'orderType' => $orderType, 'country' => $countryCode, 'email' => $email,
            'firstName' => $firstName, 'lastName' => $lastName, 'phone' => $phone,
            'cleanData' => [
                'email' => $email, 'first_name' => $firstName, 'last_name' => $lastName,
                'phone' => $phone, 'country' => $countryCode,
                'street' => ShopInputSanitizer::sanitizeText(
                    (string) ($formData['street'] ?? $formData['shipping_street'] ?? ''), 128
                ),
                'building_number' => ShopInputSanitizer::sanitizeText(
                    (string) ($formData['building_number'] ?? ''), 32
                ),
                'postal_code' => ShopInputSanitizer::sanitizePostalCode(
                    (string) ($formData['postal_code'] ?? $formData['shipping_postal_code'] ?? ''), $countryCode
                ),
                'city' => ShopInputSanitizer::sanitizeText(
                    (string) ($formData['city'] ?? $formData['shipping_city'] ?? ''), 64
                ),
                'paczkomat_code' => substr($cleanPaczkomat, 0, 16),
            ],
        ];
    }

    /** @return array{0: Order, 1: ShopCrmOrderPayloadDto} */
    private function executeOrderCreation(
        Cart $cart, array $formData, array $c, ?int $userId,
        array $logistics = [], ?ShopShippingMatrixAndPaymentService $matrix = null
    ): array {
        $matrix ??= new ShopShippingMatrixAndPaymentService(
            $this->pdo, '', null, null, $this->methodRepo, $this->effectiveConfig
        );
        $settlement = new ShopCheckoutFinancialSettlementService($this->pdo, $this->discountEngine);
        $priceCalc = new ShopCheckoutPriceCalculator(
            $this->taxService, $this->configService ?? $this->effectiveConfig, null, null, null, $this->methodRepo
        );
        $priceCalc->refreshLiveCartItems($cart, $this->pdo, $this->catalogRepo, $userId ?? $cart->userId);

        $cleanData = $c['cleanData'];
        $authUserId = $this->entityResolver->resolveShopUserId($userId);
        [$companyId, $crmCompanyId, $contactCompanyId, $vatId] = $this->resolveCompany(
            $c['orderType'], $formData, $cleanData, $authUserId, $c['email']
        );
        $crmContactId = $this->crmSyncService->resolveOrCreateCrmContact(
            $c['firstName'], $c['lastName'], $c['email'], $c['phone'], $crmCompanyId, $cleanData
        );
        $contactId = $this->entityResolver->resolveOrCreateShopContact(
            $c['firstName'], $c['lastName'], $c['email'], $c['phone'], $contactCompanyId, $crmContactId, $cleanData
        );

        $resolvedUserId = $this->entityResolver->resolveOrProvisionCheckoutUser(
            $authUserId, $c, $companyId, $contactId
        );
        $orderNumber = $this->generateOrderNumber();
        $shippingMethod = $matrix->resolveEffectiveShippingMethod($cart->hasPhysicalItems(), $formData);
        $shipMeta = $this->methodRepo->findShippingMethodByCode($shippingMethod) ?? [];
        $paymentMethod = strtolower(trim((string) ($formData['payment_method'] ?? 'paynow')));
        $payMeta = $matrix->assertAndResolvePaymentMethod($paymentMethod, $c['orderType'], $cart->totalGross);
        $couponCode = trim((string) ($formData['coupon_code'] ?? ''));
        $promos = $settlement->evaluateCartPromotions($cart, $couponCode, $authUserId, $c['email']);
        $lockerPrice = isset($logistics['locker_price_gross']) ? (float) $logistics['locker_price_gross'] : null;
        $baseShipCost = $priceCalc->calculateShippingCost(
            $shippingMethod, $promos['effective_coupon_for_shipping'], $cart->totalGross, $lockerPrice
        );
        $shippingCost = round($baseShipCost + (float) ($payMeta['surcharge_fee_gross'] ?? 0.0), 2);

        $taxCalc = $this->taxService->calculate(new ShopTaxCalculationRequestDto(
            countryCode: $c['country'], customerType: $c['orderType'], vatId: $vatId,
            items: $priceCalc->mapCartItemsToTaxPayload($cart), shippingCostGross: $shippingCost
        ));
        $discRes = $settlement->applyBestDiscountToTax(
            $taxCalc, $promos['coupon_calc'], $couponCode, $promos['auto_promo']
        );
        [$adjustedTax, $discountGross] = [$discRes['adjusted_tax'], $discRes['discount_gross']];
        [$totalGross, $totalTax] = [$adjustedTax->totalGross, $adjustedTax->totalTax];
        $totalNet = round($totalGross - $totalTax, 2);
        $baseOrderGross = round($totalGross - (float) ($payMeta['surcharge_fee_gross'] ?? 0.0), 2);
        $matrix->assertPaymentOrderBounds($payMeta, $baseOrderGross);

        $settlement->enforceB2bPolicyAndCredit(
            $authUserId, $totalGross, $paymentMethod, $formData, $cart,
            ($payMeta['gateway_driver'] ?? '') === 'trade_credit'
        );
        $isLocker = ($shipMeta['delivery_type'] ?? '') === 'locker'
            || !empty($shipMeta['requires_locker'])
            || $shippingMethod === 'paczkomat';
        $customerNote = $this->entityResolver->buildCustomerNote(
            $formData, $cleanData, $isLocker, $adjustedTax->legalExemptionNote, $cart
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
            'currency' => $cart->currency, 'customer_note' => $customerNote, 'terms_accepted_at' => $termsAt,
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
            $orderId, $cart->items, $adjustedTax->isReverseCharge || $adjustedTax->isExport
        );
        $payStatus = $settlement->finalizePostInsertSettlement(
            $orderId, $authUserId, $c['email'], $totalGross,
            $authUserId !== null && (!empty($formData['use_ewallet']) || !empty($formData['useEwallet'])),
            [
                'coupon_calc' => $promos['coupon_calc'], 'used_auto' => $discRes['used_auto'],
                'applied_code' => $discRes['applied_code'], 'discount_gross' => $discountGross,
            ]
        );
        $settlement->persistAddressBookIfEligible($authUserId, $cart->hasPhysicalItems(), $cleanData, $formData);
        $settlement->bookHybridServiceSlotIfRequested($authUserId, $orderId, $cart, $formData);

        $shipTaxRate = ($adjustedTax->isReverseCharge || $adjustedTax->isExport || $adjustedTax->shippingNet <= 0.0)
            ? 0.0 : round(($adjustedTax->shippingTax / $adjustedTax->shippingNet) * 100.0, 2);
        $crmPayload = new ShopCrmOrderPayloadDto(
            $orderNumber, $crmCompanyId, $crmContactId, $totalNet, $totalTax, $totalGross,
            $cart->currency, $customerNote, $orderId, $discountGross, $shippingMethod,
            $shippingCost, $paymentMethod, $this->mapCartItemsForCrmFallback($cart), $shipTaxRate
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
            currency: $cart->currency, crmOrderId: null,
            customerNote: $customerNote, createdAt: new DateTimeImmutable(), items: $orderItems
        ), $crmPayload];
    }

    /** @return list<array<string, mixed>> */
    private function mapCartItemsForCrmFallback(Cart $cart): array
    {
        return array_values(array_map(static fn($item): array => [
            'item_type' => $item->itemType, 'product_id' => $item->productId, 'service_id' => $item->serviceId,
            'sku' => $item->sku, 'name' => $item->itemName, 'unit_price_net' => $item->unitPriceNet,
            'unit_price_gross' => $item->unitPriceGross, 'tax_rate' => $item->taxRate,
            'quantity' => $item->quantity, 'total_gross' => $item->totalGross,
            'attributes' => $item->attributesSnapshot,
        ], $cart->items));
    }

    /**
     * @param array<string, mixed> $formData
     * @param array<string, mixed> $cleanData
     * @return array{0: ?int, 1: ?int, 2: ?int, 3: string}
     */
    private function resolveCompany(
        string $orderType,
        array $formData,
        array &$cleanData,
        ?int $userId,
        string $email
    ): array {
        if ($orderType !== 'b2b' && empty($formData['vat_id'])) {
            return [null, null, null, ''];
        }
        $compCountry = strtoupper(trim((string) ($formData['company_country'] ?? $cleanData['country'] ?? 'PL')));
        $compCountry = strlen($compCountry) === 2 ? $compCountry : 'PL';
        $vatId = ShopInputSanitizer::validateAndFormatVatId((string) ($formData['vat_id'] ?? ''), $compCountry) ?? '';
        $compName = ShopInputSanitizer::sanitizeText((string) ($formData['company_name'] ?? ''), 255);
        if ($vatId === '' || $compName === '') {
            throw new InvalidArgumentException('Tax ID (NIP) and company name are required for B2B orders.');
        }

        $cleanData = array_replace($cleanData, [
            'company_name' => $compName, 'vat_id' => $vatId, 'company_country' => $compCountry,
            'company_street' => ShopInputSanitizer::sanitizeText(
                (string) ($formData['company_street'] ?? $cleanData['street'] ?? ''), 128
            ),
            'company_building_number' => ShopInputSanitizer::sanitizeText(
                (string) ($formData['company_building_number'] ?? $cleanData['building_number'] ?? ''), 32
            ),
            'company_apartment_number' => ShopInputSanitizer::sanitizeText(
                (string) ($formData['company_apartment_number'] ?? ''), 32
            ),
            'company_postal_code' => ShopInputSanitizer::sanitizePostalCode(
                (string) ($formData['company_postal_code'] ?? $cleanData['postal_code'] ?? ''), $compCountry
            ),
            'company_city' => ShopInputSanitizer::sanitizeText(
                (string) ($formData['company_city'] ?? $cleanData['city'] ?? ''), 64
            ),
            'buyer_order_reference' => ShopInputSanitizer::sanitizeText(
                (string) ($formData['buyer_order_reference'] ?? ''), 64
            ),
        ]);

        $ctx = $this->entityResolver->resolveCheckoutCompanyContext(
            $compName, $vatId, $cleanData, $userId, $email, $this->crmSyncService
        );

        return [$ctx['company_id'], $ctx['crm_company_id'], $ctx['contact_company_id'], $vatId];
    }

    public function getPdo(): PDO { return $this->pdo; }
    public function getMethodRepository(): SqlShopShippingAndPaymentMethodRepository { return $this->methodRepo; }

    public function getOrderByNumber(string $orderNumber): ?Order
    {
        return $this->orderRepo->findByNumber($orderNumber);
    }

    public function generateOrderNumber(): string
    {
        return SqlShopCheckoutLogisticsRepository::allocateDocumentNumber($this->pdo, 'orders');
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
