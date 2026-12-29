<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiFieldProjectionGuard;
use App\Core\Api\Domain\Model\ActorCompiledManifest;
use App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Cart\Application\DTO\CmsAddToCartRequestDto;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Cart\Application\Support\CmsCartCookieToken;
use App\Modules\Cms\Ecommerce\Cart\Domain\Exception\CmsCartException;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\CartItem;
use App\Modules\Cms\Ecommerce\Checkout\Application\DTO\CmsOrderRequestDto;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsCheckoutService;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Exception\CmsCheckoutException;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Model\Order;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Model\OrderItem;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use RuntimeException;

/**
 * Dedicated Guest-Plane REST API controller (`/api/v1/cms/guest/*`).
 *
 * Security invariants:
 * - Executes strictly with `customerId = null` (`actorUserId = 0`, `PROFILE_STOREFRONT_GUEST`).
 * - Guests never inherit authenticated customer permissions or read user-bound order histories.
 * - `GET /api/v1/cms/guest/orders/{orderNumber}` strictly requires both the originating session cart cookie
 *   and a valid cryptographic `key` / `X-Order-Token` HMAC proof.
 *
 * @package App\Modules\Cms\Ecommerce\Checkout\Presentation\Api
 */
final readonly class CmsGuestCheckoutApiController
{
    use ApiResponseTrait;

    private const string MSG_NOT_FOUND = 'Order not found.';
    private RequestValidationService $validationService;

    public function __construct(
        private CmsCartService $cartService,
        private CmsCheckoutService $checkoutService,
        private ResponseFactoryInterface $responseFactory,
        ?RequestValidationService $validationService = null,
        private ?CmsConfigService $configService = null,
        private ?CmsCapabilityGateService $capabilityGate = null
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** GET /api/v1/cms/guest/cart/items */
    public function getGuestCartItems(ServerRequestInterface $request): ResponseInterface
    {
        [$token, ] = CmsCartCookieToken::resolveFromRequest($request);
        $cart = $this->cartService->resolveSafeViewCart($token, null);

        return $this->envelopeResponse(['success' => true, 'data' => $this->serializeCart($cart)], 200);
    }

    /** POST /api/v1/cms/guest/cart/items */
    public function addGuestCartItem(ServerRequestInterface $request): ResponseInterface
    {
        if (
            $this->capabilityGate !== null
            && !$this->capabilityGate->isActionPermitted($request, null, 'cms.manage_cart', 'carts')
        ) {
            return $this->envelopeError('FORBIDDEN', 'Guest profile lacks permission to manage cart items.', 403);
        }

        $valResult = $this->validationService->validateRequest($request, CmsAddToCartRequestDto::class);
        $dto = $valResult->dto instanceof CmsAddToCartRequestDto ? $valResult->dto : new CmsAddToCartRequestDto();
        [$token, $isNewToken] = CmsCartCookieToken::resolveFromRequest($request);

        try {
            if ($dto->getItemId() <= 0) {
                throw new InvalidArgumentException('Valid product_id or service_id is required.');
            }
            $cart = $this->cartService->addItem(
                $token,
                null,
                $dto->itemType,
                $dto->getItemId(),
                $dto->variantId,
                $dto->quantity,
                $dto->cpqOptions
            );
        } catch (CmsCartException | InvalidArgumentException $e) {
            $errCode = $dto->getItemId() <= 0 ? 'VALIDATION_FAILED' : 'CART_ITEM_REJECTED';

            return $this->envelopeError($errCode, $e->getMessage(), 422);
        }

        $res = $this->envelopeResponse(['success' => true, 'data' => $this->serializeCart($cart)], 200);
        $shouldSetCookie = $isNewToken || $cart->sessionToken !== $token;

        return $shouldSetCookie
            ? $res->withAddedHeader(
                'Set-Cookie', CmsCartCookieToken::buildSetCookieHeader($request, $cart->sessionToken)
            )
            : $res;
    }

    /** POST /api/v1/cms/guest/cart/checkout */
    public function guestCheckout(ServerRequestInterface $request): ResponseInterface
    {
        if (
            $this->capabilityGate !== null
            && !$this->capabilityGate->isActionPermitted($request, null, 'cms.place_order', 'orders')
        ) {
            return $this->envelopeError('FORBIDDEN', 'Guest profile lacks permission to place orders.', 403);
        }

        [$token, ] = CmsCartCookieToken::resolveFromRequest($request);
        $cart = $this->cartService->getOrCreateCart($token, null);
        [$errRes, $formData] = $this->validateGuestCheckout($request, $cart);
        if ($errRes !== null) {
            return $errRes;
        }

        try {
            $order = $this->checkoutService->placeOrder($token, $formData, null);
            $accessKey = $this->checkoutService->generateAccessKey($order->orderNumber, $token);
            $response = $this->envelopeResponse(
                ['success' => true, 'data' => $this->serializeOrder($order, $accessKey)], 201
            );
        } catch (InvalidArgumentException | CmsCheckoutException $e) {
            $response = $this->envelopeError('CHECKOUT_FAILED', $e->getMessage(), 400);
        } catch (RuntimeException $e) {
            error_log('[CmsGuestCheckoutApiController] guestCheckout failed: ' . $e->getMessage());
            $response = $this->envelopeError('CHECKOUT_ERROR', 'Order could not be completed.', 500);
        }

        return $response;
    }

    /** GET /api/v1/cms/guest/orders/{orderNumber} */
    public function trackGuestOrder(ServerRequestInterface $request, string $orderNumber): ResponseInterface
    {
        $cleanNo = trim(urldecode($orderNumber));
        $proofKey = $this->extractOrderProofKey($request);
        $canView = $cleanNo !== '' && $proofKey !== '' && (
            $this->capabilityGate === null
            || $this->capabilityGate->isViewPermitted($request, null, 'cms_orders', $proofKey)
        );
        if (!$canView) {
            return $this->envelopeError('NOT_FOUND', self::MSG_NOT_FOUND, 404);
        }

        [$token, ] = CmsCartCookieToken::resolveFromRequest($request);
        $order = $this->checkoutService->getOrderByNumber($cleanNo);
        if ($order === null || !$this->checkoutService->validateAccessKey($order->orderNumber, $token, $proofKey)) {
            return $this->envelopeError('NOT_FOUND', self::MSG_NOT_FOUND, 404);
        }

        $manifest = $request->getAttribute('actor_compiled_manifest');
        $projected = (new ApiFieldProjectionGuard())->projectRecord(
            'cms_orders',
            $this->serializeOrder($order),
            $manifest instanceof ActorCompiledManifest ? $manifest : null
        );

        return $this->envelopeResponse(['success' => true, 'data' => $projected], 200);
    }

    /** @return array{0: ?ResponseInterface, 1: array<string, mixed>} */
    private function validateGuestCheckout(ServerRequestInterface $request, Cart $cart): array
    {
        if ($cart->isEmpty()) {
            return [$this->envelopeError('EMPTY_CART', 'Cannot submit checkout for an empty cart.', 400), []];
        }
        $rawBody = $this->validationService->extractSanitizedBody($request);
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
            $request->withParsedBody($formData),
            CmsOrderRequestDto::class
        );
        $err = null;
        if (!$valResult->isValid) {
            $err = $this->envelopeError('VALIDATION_FAILED', 'Checkout validation failed.', 400, $valResult->errors);
        } elseif (($this->configService?->requireTermsAcceptance() ?? true) && empty($formData['termsAccepted'])) {
            $err = $this->envelopeError('TERMS_REQUIRED', 'Terms of Service acceptance is required.', 400);
        }

        return [$err, $err === null ? $formData : []];
    }

    private function extractOrderProofKey(ServerRequestInterface $request): string
    {
        $headerToken = trim($request->getHeaderLine('X-Order-Token'));

        return $headerToken !== '' ? $headerToken : trim((string) ($request->getQueryParams()['key'] ?? ''));
    }

    /** @return array<string, mixed> */
    private function serializeCart(Cart $cart): array
    {
        return [
            'items_count'                => $cart->totalQuantity(),
            'total_net'                  => $cart->totalNet,
            'total_gross'                => $cart->totalGross,
            'total_tax'                  => round($cart->totalGross - $cart->totalNet, 2),
            'currency'                   => $cart->currency,
            'requires_physical_shipping' => $cart->hasPhysicalItems(),
            'items'                      => array_map(static fn(CartItem $i): array => [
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

        return $this->buildJsonResponse($this->responseFactory, ['success' => false, 'error' => $err], $status);
    }

    /** @param array<string, mixed> $payload */
    private function envelopeResponse(array $payload, int $status): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, $payload, $status);
    }
}
