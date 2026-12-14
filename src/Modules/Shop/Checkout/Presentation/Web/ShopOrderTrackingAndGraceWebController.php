<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Security\StorefrontCapabilityGateService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Checkout\Application\DTO\ShopGraceWindowActionDto;
use App\Modules\Shop\Checkout\Application\Service\ShopOrderGraceWindowService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAddressBookService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Handles Post-Purchase 2.0 & Checkout 2.0 helper endpoints:
 * - `GET /shop/order-tracking` (cookie-independent tracking + 20-minute Grace Window)
 * - `POST /shop/order-tracking/update-address` & `POST /shop/order-tracking/add-accessory`
 * - `POST /shop/checkout/lookup-nip` (B2B company autofill from internal company directory)
 */
final readonly class ShopOrderTrackingAndGraceWebController
{
    use ApiResponseTrait;

    private const string ROUTE_TRACKING = '/shop/order-tracking';

    private ?StorefrontCapabilityGateService $capabilityGate;

    public function __construct(
        private ShopOrderGraceWindowService $graceService,
        private ShopCustomerAddressBookService $addressBookService,
        private ShopCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?ShopCartService $cartService = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?ShopCustomerAccountService $customerService = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        mixed ...$extraDeps,
    ) {
        $gate = $extraDeps['capabilityGate'] ?? null;
        $this->capabilityGate = $gate instanceof StorefrontCapabilityGateService ? $gate : null;
    }

    public function showTracking(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $orderNo = trim((string) ($query['order_number'] ?? ''));
        $token = trim((string) ($query['token'] ?? ''));
        $email = trim((string) ($query['email'] ?? ''));
        $customer = StorefrontWebContextHelper::resolveCustomer(
            $request, $this->sessionManager, $this->session, $this->customerService
        );
        $customerId = $this->resolveVerifiedCustomerId($request, $customer);
        $proofToken = $token;
        $canViewOrder = $this->capabilityGate === null
            || $this->capabilityGate->isViewPermitted($request, $customerId, 'shop_orders', $proofToken);
        $tracked = ($orderNo !== '' && $canViewOrder)
            ? $this->graceService->findTrackedOrder($orderNo, $token, $email)
            : null;
        $isAuth = $customerId !== null && $customerId > 0;
        $policy = new \App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy();
        $visitorCtx = ['is_authenticated' => $isAuth, 'user_id' => $isAuth ? $customerId : null];
        $allCategories = $this->catalogService->getAllCategories();
        $accessories = ($tracked !== null && !empty($tracked['grace_eligible']))
            ? $this->catalogService->filterProductsByCategoryAccess(
                $this->catalogService->getActiveProducts(limit: 4),
                $allCategories,
                $policy,
                $visitorCtx
            )
            : [];

        $cart = StorefrontWebContextHelper::resolveActiveCart(
            $request, $this->cartService, $this->sessionManager, $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;
        $visibleCategories = $this->catalogService->filterAccessibleCategories(
            $allCategories,
            $policy,
            $visitorCtx
        );
        $html = $this->twig->render('shop/order_tracking.twig', [
            'page_title'       => StorefrontWebContextHelper::translateLabel(
                $this->twig, 'order_tracking_title', 'Track Order'
            ),
            'tracked_order'    => $tracked,
            'query_order_no'   => $orderNo,
            'grace_updated'    => !empty($query['updated']),
            'grace_error'      => $this->resolveSafeGraceError((string) ($query['error'] ?? '')),
            'accessories'      => $accessories,
            'categories'       => $visibleCategories,
            'mini_cart'        => $cart,
            'cart_count'       => $cnt,
            'cart_items_count' => $cnt,
            'customer'         => $customer,
            'shop_theme_mode'  => StorefrontThemeModeResolver::resolveThemeMode($request),
            'style_config'     => StorefrontThemeModeResolver::enrichStyleConfig($request, []),
            'current_path'     => $request->getUri()->getPath(),
        ]);

        return StorefrontWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200);
    }

    public function updateAddress(ServerRequestInterface $request): ResponseInterface
    {
        $dto = $this->hydrateDto($request);
        if (!$this->isGraceMutationAllowed($request, $dto->token)) {
            return $this->redirectTracking($dto->orderNumber, $dto->token, '&error=capability_denied');
        }
        try {
            $this->graceService->updateAddressInGraceWindow($dto->orderNumber, $dto->token, [
                'street'       => $dto->street,
                'postal_code'  => $dto->postalCode,
                'city'         => $dto->city,
                'locker_code'  => $dto->lockerCode,
                'vat_id'       => $dto->vatId,
                'company_name' => $dto->companyName,
            ]);
            return $this->redirectTracking($dto->orderNumber, $dto->token, '&updated=1');
        } catch (InvalidArgumentException) {
            return $this->redirectTracking($dto->orderNumber, $dto->token, '&error=update_failed');
        }
    }

    public function addAccessory(ServerRequestInterface $request): ResponseInterface
    {
        $dto = $this->hydrateDto($request);
        if (!$this->isGraceMutationAllowed($request, $dto->token)) {
            return $this->redirectTracking($dto->orderNumber, $dto->token, '&error=capability_denied');
        }
        try {
            $this->graceService->appendAccessoryInGraceWindow(
                $dto->orderNumber,
                $dto->token,
                $dto->productId,
                max(1, $dto->quantity)
            );
            return $this->redirectTracking($dto->orderNumber, $dto->token, '&updated=1');
        } catch (InvalidArgumentException) {
            return $this->redirectTracking($dto->orderNumber, $dto->token, '&error=addon_failed');
        }
    }

    public function lookupNip(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null || $customerId <= 0) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        $throttled = \App\Core\Security\Http\WebRouteRateLimiter::checkOrReject(
            $request, $this->responseFactory, 'shop_nip_lookup', 15, 60, true
        );
        if ($throttled !== null) {
            return $throttled;
        }
        $dto = $this->hydrateDto($request);
        $found = $this->addressBookService->lookupCompanyByNip($dto->nip !== '' ? $dto->nip : $dto->vatId);
        $payload = $found === null ? ['found' => false] : ['found' => true, 'company' => $found];

        return $this->jsonSuccess($this->responseFactory, $payload);
    }

    private function resolveSafeGraceError(string $code): string
    {
        return match (trim($code)) {
            'capability_denied' => 'Action is not permitted for your account.',
            'update_failed'     => 'Could not update order details. The self-service edit window may have closed.',
            'addon_failed'      => 'Selected accessory could not be added to this order.',
            default             => '',
        };
    }

    private function isGraceMutationAllowed(ServerRequestInterface $request, string $token): bool
    {
        if (trim($token) === '') {
            return false;
        }
        if ($this->capabilityGate === null) {
            return true;
        }
        $customer = StorefrontWebContextHelper::resolveCustomer(
            $request, $this->sessionManager, $this->session, $this->customerService
        );
        $customerId = $this->resolveVerifiedCustomerId($request, $customer);

        return $this->capabilityGate->isRecordMutationPermitted($request, $customerId, 'edit', 'shop_orders', $token)
            || $this->capabilityGate->isActionPermitted(
                $request,
                $customerId,
                'shop.order_grace_update',
                'shop_orders'
            );
    }

    private function resolveVerifiedCustomerId(ServerRequestInterface $request, mixed $customer): ?int
    {
        $rawId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        if ($rawId === null && is_object($customer) && isset($customer->id)) {
            $rawId = (int) $customer->id;
        } elseif ($rawId === null && is_array($customer) && isset($customer['id'])) {
            $rawId = (int) $customer['id'];
        }
        if ($rawId === null || $rawId <= 0) {
            return null;
        }
        if ($this->customerService !== null) {
            $entity = $this->customerService->getCustomer($rawId);
            return ($entity !== null && $entity->isActive && $entity->emailVerified) ? $entity->id : null;
        }
        $isUnverifiedArray = is_array($customer)
            && array_key_exists('email_verified', $customer) && empty($customer['email_verified']);

        return $isUnverifiedArray ? null : $rawId;
    }

    private function hydrateDto(ServerRequestInterface $request): ShopGraceWindowActionDto
    {
        $val = $this->validationService->validateRequest($request, ShopGraceWindowActionDto::class);

        return $val->dto instanceof ShopGraceWindowActionDto ? $val->dto : new ShopGraceWindowActionDto();
    }

    private function redirectTracking(string $orderNo, string $token, string $extra = ''): ResponseInterface
    {
        $url = sprintf(
            '%s?order_number=%s&token=%s%s',
            self::ROUTE_TRACKING,
            urlencode($orderNo),
            urlencode($token),
            $extra
        );

        return $this->responseFactory->createResponse(303)->withHeader('Location', $url);
    }
}
