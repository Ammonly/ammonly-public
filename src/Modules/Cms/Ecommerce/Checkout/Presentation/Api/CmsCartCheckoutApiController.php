<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Cart\Application\DTO\CmsAddToCartRequestDto;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Cart\Application\Support\CmsCartCookieToken;
use App\Modules\Cms\Ecommerce\Cart\Domain\Exception\CmsCartException;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\CartItem;
use App\Modules\Cms\Ecommerce\Checkout\Application\DTO\CmsOrderRequestDto;
use App\Modules\Cms\Ecommerce\Checkout\Application\DTO\CmsPaymentWebhookDto;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsCheckoutService;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsShippingMatrixAndPaymentService;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Exception\CmsCheckoutException;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Model\Order;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Model\OrderItem;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use RuntimeException;
use Yiisoft\Session\SessionInterface;

/**
 * REST API controller serving session cart items, cart additions, checkout submission, and anti-IDOR order tracking.
 */
final readonly class CmsCartCheckoutApiController
{
    use ApiResponseTrait;

    private const string MSG_AUTH_REQUIRED = 'Customer authentication is required.';
    private RequestValidationService $validationService;

    public function __construct(
        private CmsCartService $cartService,
        private CmsCheckoutService $checkoutService,
        private ResponseFactoryInterface $responseFactory,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        ?RequestValidationService $validationService = null,
        private ?CmsConfigService $configService = null,
        private ?CmsShippingMatrixAndPaymentService $paymentService = null,
        private ?CmsCapabilityGateService $capabilityGate = null,
        private ?CmsCustomerAccountService $customerService = null
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** POST /api/v1/cms/webhooks/payment */
    public function paymentWebhook(ServerRequestInterface $request): ResponseInterface
    {
        $val = $this->validationService->validateRequest($request, CmsPaymentWebhookDto::class);
        if ($this->paymentService === null || !$val->isValid || !$val->dto instanceof CmsPaymentWebhookDto) {
            return $this->paymentService === null
                ? $this->envelopeError('WEBHOOK_UNAVAILABLE', 'Payment webhook processor is unavailable.', 503)
                : $this->envelopeError('VALIDATION_FAILED', 'Invalid payment webhook payload.', 422, $val->errors);
        }
        $sig = trim($request->getHeaderLine('X-Shop-Webhook-Signature'));
        $dto = $val->dto;
        try {
            $result = $this->paymentService->processPaymentWebhook(
                $dto->orderNumber, $dto->paymentStatus, $dto->transactionId, $dto->amountGross, $sig
            );
            return $this->envelopeResponse(['success' => true, 'data' => $result], 200);
        } catch (InvalidArgumentException $e) {
            return $this->envelopeError('WEBHOOK_REJECTED', $e->getMessage(), 401);
        }
    }

    /** GET /api/v1/cms/cart/items */
    public function getCartItems(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->resolveCustomerId($request);
        if ($customerId === null || $customerId <= 0) {
            return $this->envelopeError('UNAUTHORIZED', self::MSG_AUTH_REQUIRED, 401);
        }
        [$token, ] = $this->resolveCartCookieToken($request);
        $cart = $this->cartService->resolveSafeViewCart($token, $customerId);
        return $this->envelopeResponse(['success' => true, 'data' => $this->serializeCart($cart)], 200);
    }

    /** POST /api/v1/cms/cart/items */
    public function addCartItem(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $authErr] = $this->assertCustomerCartAction($request, 'cms.manage_cart', 'carts');
        if ($authErr !== null || $customerId === null) {
            return $authErr ?? $this->envelopeError('UNAUTHORIZED', self::MSG_AUTH_REQUIRED, 401);
        }

        $dto = CmsAddToCartRequestDto::fromArray(RequestValidationService::extractBody($request));
        [$token, $isNewToken] = $this->resolveCartCookieToken($request);

        try {
            if ($dto->getItemId() <= 0) {
                throw new InvalidArgumentException('Valid product_id or service_id is required.');
            }
            $cart = $this->cartService->addItem(
                $token, $customerId, $dto->itemType, $dto->getItemId(),
                $dto->variantId, $dto->quantity, $dto->cpqOptions
            );
        } catch (CmsCartException | InvalidArgumentException $e) {
            $errCode = $dto->getItemId() <= 0 ? 'VALIDATION_FAILED' : 'CART_ITEM_REJECTED';
            return $this->envelopeError($errCode, $e->getMessage(), 422);
        }

        $res = $this->envelopeResponse(['success' => true, 'data' => $this->serializeCart($cart)], 200);
        $setCookie = $isNewToken || $cart->sessionToken !== $token;

        return $this->attachCartCookie($res, $cart->sessionToken, $setCookie, $request);
    }

    /** POST /api/v1/cms/cart/checkout */
    public function checkout(ServerRequestInterface $request): ResponseInterface
    {
        [$token, ] = $this->resolveCartCookieToken($request);
        [$customerId, $authErr] = $this->assertCustomerCartAction($request, 'cms.place_order', 'orders');
        if ($authErr !== null || $customerId === null) {
            return $authErr ?? $this->envelopeError('UNAUTHORIZED', self::MSG_AUTH_REQUIRED, 401);
        }
        $cart = $this->cartService->getOrCreateCart($token, $customerId);
        [$errRes, $formData] = $this->validateCheckoutSubmission($request, $cart);
        if ($errRes !== null) {
            return $errRes;
        }

        try {
            $order = $this->checkoutService->placeOrder($token, $formData, $customerId);
            $accessKey = $this->checkoutService->generateAccessKey($order->orderNumber, $token);
            $response = $this->envelopeResponse(
                ['success' => true, 'data' => $this->serializeOrder($order, $accessKey)], 201
            );
        } catch (InvalidArgumentException | CmsCheckoutException $e) {
            $response = $this->envelopeError('CHECKOUT_FAILED', $e->getMessage(), 400);
        } catch (RuntimeException $e) {
            error_log('[CmsCartCheckoutApiController] checkout failed: ' . $e->getMessage());
            $response = $this->envelopeError('CHECKOUT_ERROR', 'Order could not be completed.', 500);
        }
        return $response;
    }

    /** @return array{0: ?ResponseInterface, 1: array<string, mixed>} */
    private function validateCheckoutSubmission(ServerRequestInterface $request, Cart $cart): array
    {
        if ($cart->isEmpty()) {
            return [$this->envelopeError('EMPTY_CART', 'Cannot submit checkout for an empty cart.', 400), []];
        }
        $rawBody = RequestValidationService::extractBody($request);
        $rawBody['requires_physical_shipping'] = $cart->hasPhysicalItems();
        if (empty($rawBody['country']) && empty($rawBody['shipping_country'])) {
            $rawBody['default_country'] = (string) (
                $request->getAttribute('storefront_country') ?? $this->configService?->defaultCountry() ?? ''
            );
        }
        if (empty($rawBody['currency'])) {
            $rawBody['currency'] = (string) ($request->getAttribute('storefront_currency') ?? '');
        }
        $formData = CmsOrderRequestDto::normalizeRequestData($rawBody);
        $valResult = $this->validationService->validateRequest(
            $request->withParsedBody($formData), CmsOrderRequestDto::class
        );
        $err = null;
        if (!$valResult->isValid) {
            $err = $this->envelopeError('VALIDATION_FAILED', 'Checkout validation failed.', 400, $valResult->errors);
        } elseif (($this->configService?->requireTermsAcceptance() ?? true) && empty($formData['termsAccepted'])) {
            $err = $this->envelopeError('TERMS_REQUIRED', 'Terms of Service acceptance is required.', 400);
        }

        return [$err, $err === null ? $formData : []];
    }

    /** GET /api/v1/cms/orders/{orderNumber} — Strictly authenticated + verified customer order endpoint. */
    public function trackOrder(ServerRequestInterface $request, string $orderNumber): ResponseInterface
    {
        $cleanNo = trim(urldecode($orderNumber));
        [$customerId, $denied] = $this->assertVerifiedCustomerOrderGate($request, null);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->envelopeError('UNAUTHORIZED', 'Authentication is required.', 401);
        }
        $order = $cleanNo !== '' ? $this->checkoutService->getOrderByNumber($cleanNo) : null;
        if ($order === null || !$this->isOrderAccessibleToCustomer($order, $customerId)) {
            return $this->envelopeError('NOT_FOUND', 'Order not found.', 404);
        }

        $manifest = $request->getAttribute('actor_compiled_manifest');
        $projected = (new \App\Core\Api\Application\Security\ApiFieldProjectionGuard())->projectRecord(
            'cms_orders',
            $this->serializeOrder($order),
            $manifest instanceof \App\Core\Api\Domain\Model\ActorCompiledManifest ? $manifest : null
        );

        return $this->envelopeResponse(['success' => true, 'data' => $projected], 200);
    }

    /** PUT /api/v1/cms/orders/{orderNumber} — Governed strictly by verified customer profile `can_edit`. */
    public function updateOrder(ServerRequestInterface $request, string $orderNumber): ResponseInterface
    {
        unset($orderNumber);
        [, $denied] = $this->assertVerifiedCustomerOrderGate($request, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        return $this->envelopeError(
            'METHOD_NOT_ALLOWED',
            'Direct order updates via REST API are not supported; use grace-window endpoints.',
            405
        );
    }

    /** DELETE /api/v1/cms/orders/{orderNumber} — Governed strictly by verified customer profile `can_delete`. */
    public function deleteOrder(ServerRequestInterface $request, string $orderNumber): ResponseInterface
    {
        unset($orderNumber);
        [, $denied] = $this->assertVerifiedCustomerOrderGate($request, 'delete');
        if ($denied !== null) {
            return $denied;
        }

        return $this->envelopeError(
            'METHOD_NOT_ALLOWED',
            'Direct order deletion via REST API is not supported; use customer cancellation.',
            405
        );
    }

    private function isOrderAccessibleToCustomer(Order $order, int $customerId): bool
    {
        if ($order->userId !== null && $order->userId === $customerId) {
            return true;
        }

        return $this->customerService !== null
            && $order->id > 0
            && $this->customerService->getCustomerOrderDetail($customerId, $order->id) !== null;
    }

    /** @return array{0: ?int, 1: ?ResponseInterface} */
    private function assertVerifiedCustomerOrderGate(
        ServerRequestInterface $request, ?string $mutation
    ): array {
        $customerId = $this->resolveCustomerId($request);
        if ($customerId === null || $customerId <= 0) {
            return [null, $this->envelopeError('UNAUTHORIZED', 'Authentication is required to access orders.', 401)];
        }
        $denial = $this->verifyCustomerAccountState($customerId);
        if ($denial === null && $this->capabilityGate !== null
            && !$this->isOrderCapabilityAllowed($request, $customerId, $mutation)
        ) {
            $denial = $this->envelopeError('FORBIDDEN', 'Profile lacks permission on cms_orders.', 403);
        }

        return $denial !== null ? [null, $denial] : [$customerId, null];
    }

    /** @return array{0: ?int, 1: ?ResponseInterface} */
    private function assertCustomerCartAction(
        ServerRequestInterface $request, string $action, string $module
    ): array {
        $customerId = $this->resolveCustomerId($request);
        if ($customerId === null || $customerId <= 0) {
            return [null, $this->envelopeError('UNAUTHORIZED', self::MSG_AUTH_REQUIRED, 401)];
        }
        if (
            $this->capabilityGate !== null
            && !$this->capabilityGate->isActionPermitted($request, $customerId, $action, $module)
        ) {
            return [null, $this->envelopeError('FORBIDDEN', 'Profile lacks permission for ' . $action . '.', 403)];
        }

        return [$customerId, null];
    }

    private function verifyCustomerAccountState(int $customerId): ?ResponseInterface
    {
        if ($this->customerService === null) {
            return null;
        }
        $cust = $this->customerService->getCustomer($customerId);
        if ($cust === null || !$cust->canAccessAuthenticatedAccount()) {
            return $this->envelopeError('UNAUTHORIZED', 'Customer account is unavailable.', 401);
        }

        return !$cust->emailVerified
            ? $this->envelopeError('EMAIL_UNVERIFIED', 'Verified email is required.', 403) : null;
    }

    private function isOrderCapabilityAllowed(
        ServerRequestInterface $request, int $customerId, ?string $mutation
    ): bool {
        if ($this->capabilityGate === null) {
            return true;
        }

        return $mutation === null
            ? ($this->capabilityGate->isViewPermitted($request, $customerId, 'cms_orders')
                || $this->capabilityGate->isViewPermitted($request, $customerId, 'orders'))
            : $this->capabilityGate->isRecordMutationPermitted($request, $customerId, $mutation, 'cms_orders');
    }

    private function resolveCustomerId(ServerRequestInterface $request): ?int
    {
        return ($this->sessionManager ?? new CmsCustomerSessionManager())
            ->getAuthenticatedCustomerId($request, $this->session);
    }

    /** @return array{0: string, 1: bool} */
    private function resolveCartCookieToken(ServerRequestInterface $request): array
    {
        return \App\Modules\Cms\Ecommerce\Cart\Application\Support\CmsCartCookieToken::resolveFromRequest($request);
    }

    private function attachCartCookie(
        ResponseInterface $res, string $token, bool $shouldSet, ServerRequestInterface $req
    ): ResponseInterface {
        if (!$shouldSet) {
            return $res;
        }

        $cookie = CmsCartCookieToken::buildSetCookieHeader($req, $token);
        return $res->withAddedHeader('Set-Cookie', $cookie);
    }

    /** @return array<string, mixed> */
    private function serializeCart(Cart $cart): array
    {
        return [
            'items_count' => $cart->totalQuantity(), 'total_net' => $cart->totalNet,
            'total_gross' => $cart->totalGross, 'total_tax' => round($cart->totalGross - $cart->totalNet, 2),
            'currency' => $cart->currency, 'requires_physical_shipping' => $cart->hasPhysicalItems(),
            'items' => array_map(static fn(CartItem $i): array => [
                'id' => $i->id, 'item_type' => $i->itemType, 'product_id' => $i->productId,
                'variant_id' => $i->variantId, 'service_id' => $i->serviceId, 'name' => $i->itemName,
                'sku' => $i->sku, 'quantity' => $i->quantity, 'unit_price_net' => $i->unitPriceNet,
                'unit_price_gross' => $i->unitPriceGross, 'tax_rate' => $i->taxRate,
                'total_gross' => $i->totalGross, 'attributes' => $i->attributesSnapshot,
            ], $cart->items),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeOrder(Order $order, ?string $accessKey = null): array
    {
        $payload = [
            'order_number' => $order->orderNumber, 'order_type' => $order->orderType, 'status' => $order->status,
            'payment_status' => $order->paymentStatus, 'payment_method' => $order->paymentMethod,
            'shipping_method' => $order->shippingMethod, 'shipping_cost_gross' => $order->shippingCostGross,
            'total_net' => $order->totalNet, 'total_tax' => $order->totalTax, 'total_gross' => $order->totalGross,
            'currency' => $order->currency, 'exchange_rate' => $order->exchangeRate,
            'currency_table_no' => $order->currencyTableNo, 'currency_rate_date' => $order->currencyRateDate,
            'created_at' => $order->createdAt->format('c'),
            'items' => array_map(static fn(OrderItem $i): array => [
                'name' => $i->name, 'sku' => $i->sku, 'quantity' => $i->quantity,
                'unit_price_gross' => $i->unitPriceGross, 'total_gross' => $i->totalGross,
            ], $order->items),
        ];
        if ($accessKey !== null) {
            $payload['access_key'] = $accessKey;
        }
        return $payload;
    }

    /** @param array<string, mixed> $details */
    private function envelopeError(
        string $code, string $message, int $status, array $details = []
    ): ResponseInterface {
        $err = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $err['details'] = $details;
        }

        return $this->envelopeResponse(['success' => false, 'error' => $err], $status);
    }

    /** @param array<string, mixed> $payload */
    private function envelopeResponse(array $payload, int $status): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, $payload, $status);
    }
}
