<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Shop\Application\Security\StorefrontCapabilityGateService;
use App\Modules\Shop\Application\Service\{StorefrontConfigService, StorefrontCurrencyService};
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Cart\Application\Support\ShopCartCookieToken;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Checkout\Application\DTO\ShopOrderRequestDto;
use App\Modules\Shop\Checkout\Application\Service\{
    ShopCheckoutPriceCalculator,
    ShopCheckoutService,
    ShopOrderGraceWindowService,
    ShopShippingMatrixAndPaymentService
};
use App\Modules\Shop\Checkout\Domain\Exception\ShopCheckoutException;
use App\Modules\Shop\Checkout\Presentation\Service\ShopCheckoutViewContextBuilder;
use App\Modules\Shop\Coupons\Application\DTO\ShopCouponCalculationDto;
use App\Modules\Shop\Coupons\Application\Service\{ShopAutomaticPromotionService, ShopDiscountEngineService};
use App\Modules\Shop\Customer\Application\DTO\ShopCustomerRegisterDto;
use App\Modules\Shop\Customer\Application\Service\{
    ShopCustomerAccountService, ShopCustomerRegistrationMailerService, ShopCustomerSessionManager
};
use App\Modules\Shop\Newsletter\Application\DTO\ShopNewsletterSubscribeDto;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterService;
use App\Modules\Shop\Presentation\Dispatcher\ShopPluginBlockRegistrar;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Tax\Application\Service\ShopTaxDeterminationService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use RuntimeException;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Web controller managing the checkout funnel, order submission, and order confirmation displays. */
final readonly class ShopCheckoutWebController
{
    private const string COOKIE_NAME = 'ammonly_cart_id';
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string CONTENT_TYPE_JSON = 'application/json';
    private RequestValidationService $validationService;
    private ShopCheckoutPriceCalculator $calculator;
    private ShopCheckoutViewContextBuilder $viewBuilder;

    public function __construct(
        private ShopCheckoutService $checkoutService,
        private ShopCartService $cartService,
        private ShopCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?ShopCustomerAccountService $accountService = null,
        private ?SessionInterface $session = null,
        private ?ShopTaxDeterminationService $taxService = null,
        ?RequestValidationService $validationService = null,
        private ?ShopDiscountEngineService $discountEngine = null,
        ?ShopCheckoutPriceCalculator $calculator = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        private ?StorefrontConfigService $configService = null,
        private ?ShopNewsletterService $newsletterService = null,
        private ?ShopCustomerRegistrationMailerService $registrationMailer = null,
        private ?StorefrontCapabilityGateService $capabilityGate = null
    ) {
        $pdo = $this->checkoutService->getPdo();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->calculator = $calculator ?? new ShopCheckoutPriceCalculator(
            $this->taxService, $this->configService, null,
            new ShopAutomaticPromotionService($pdo, $this->discountEngine), null,
            $this->checkoutService->getMethodRepository(), new StorefrontCurrencyService($pdo, $this->configService)
        );
        $this->viewBuilder = new ShopCheckoutViewContextBuilder(
            $pdo, $this->catalogService, $this->templateResolver, $this->configService,
            $this->discountEngine, $this->session, ShopPluginBlockRegistrar::resolveTranslator($this->twig)
        );
    }

    public function index(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        $token = $this->resolveCartToken($request);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $cart = $this->cartService->getOrCreateCart($token, $customerId);
        if ($cart->isEmpty()) {
            return $this->responseFactory->createResponse(302)->withHeader('Location', '/shop/cart');
        }
        $customer = $customerId !== null && $this->accountService !== null
            ? $this->accountService->getProfile($customerId) : null;
        $defCountry = (string) ($request->getAttribute('storefront_country') ?? '');
        [$twigPath, $viewParams] = $this->viewBuilder->build(
            $request, $cart, $customer,
            $this->viewBuilder->buildInitialFormData($customer, $cart, $defCountry),
            null, [], $templateIdOverride
        );
        $effToken = $cart->sessionToken !== '' ? $cart->sessionToken : $token;

        return $this->attachCartCookie(
            $request, $this->createHtmlResponse($this->twig->render($twigPath, $viewParams)), $effToken
        );
    }

    public function recalculate(ServerRequestInterface $request): ResponseInterface
    {
        $token = $this->resolveCartToken($request);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $cart = $this->cartService->getOrCreateCart($token, $customerId);
        $body = (array) $request->getParsedBody();
        if (empty($body['currency'])) {
            $body['currency'] = (string) ($request->getAttribute('storefront_currency') ?? '');
        }
        $couponCode = $this->viewBuilder->resolveEffectiveCouponCode((string) ($body['coupon_code'] ?? ''), $cart);
        $email = trim((string) ($body['email'] ?? $body['customer_email'] ?? '')) ?: null;
        $couponResult = $this->resolveAndPersistCoupon($couponCode, $cart, $customerId, $email);
        $logistics = (new ShopShippingMatrixAndPaymentService($this->checkoutService->getPdo()))
            ->evaluateCartLogistics($cart);
        $payload = $this->calculator->recalculate(
            $cart, $body, $couponResult, $couponCode, $logistics['locker_price_gross']
        );
        $resp = $this->responseFactory->createResponse(200)->withHeader('Content-Type', self::CONTENT_TYPE_JSON);
        $resp->getBody()->write((string) json_encode($payload));

        return $resp;
    }

    private function resolveAndPersistCoupon(
        string $couponCode, Cart $cart, ?int $customerId, ?string $customerEmail = null
    ): ?ShopCouponCalculationDto {
        $couponResult = $this->resolveCouponResult($couponCode, $cart, $customerId, $customerEmail);
        if ($couponResult !== null && $couponResult->isValid) {
            $this->session?->set('applied_coupon', $couponResult->code);
            $this->viewBuilder->persistCartCouponCode($cart->id, $couponResult->code);
        } elseif ($couponCode !== '') {
            $this->session?->remove('applied_coupon');
        }
        return $couponResult;
    }

    public function applyCoupon(ServerRequestInterface $request): ResponseInterface
    {
        return $this->recalculate($request);
    }

    public function placeOrder(ServerRequestInterface $request): ResponseInterface
    {
        $token = $this->resolveCartToken($request);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $cart = $this->cartService->getOrCreateCart($token, $customerId);
        if ($cart->isEmpty()) {
            return $this->responseFactory->createResponse(302)->withHeader('Location', '/shop/cart');
        }
        $rawFormData = (array) $request->getParsedBody();
        $rawFormData['requires_physical_shipping'] = $cart->hasPhysicalItems();
        if (empty($rawFormData['country']) && empty($rawFormData['shipping_country'])) {
            $rawFormData['default_country'] = (string) (
                $request->getAttribute('storefront_country') ?? $this->configService?->defaultCountry() ?? ''
            );
        }
        if (empty($rawFormData['currency'])) {
            $rawFormData['currency'] = (string) ($request->getAttribute('storefront_currency') ?? '');
        }
        $formData = ShopOrderRequestDto::normalizeRequestData($rawFormData);
        $effCoupon = $this->viewBuilder->resolveEffectiveCouponCode((string) ($formData['coupon_code'] ?? ''), $cart);
        if (empty($formData['coupon_code']) && $effCoupon !== '') {
            $formData['coupon_code'] = $effCoupon;
        }
        $approvedId = (int) ($this->session?->get('approved_b2b_approval_id') ?? 0);
        if ($approvedId > 0) {
            $formData['approved_approval_id'] = $approvedId;
        }
        $errors = $this->validateOrderFormData($request, $formData, $cart, $customerId);

        return $errors !== []
            ? $this->renderErrorResponse($request, $cart, $formData, $errors, $customerId)
            : $this->executeOrderPlacement($request, $token, $cart, $formData, $customerId);
    }

    /**
     * @param array<string, mixed> $formData
     * @return array<int|string, mixed>
     */
    private function validateOrderFormData(
        ServerRequestInterface $request, array $formData, Cart $cart, ?int $customerId = null
    ): array {
        $valResult = $this->validationService->validateRequest(
            $request->withParsedBody($formData), ShopOrderRequestDto::class
        );
        if (!$valResult->isValid) {
            return $valResult->errors;
        }
        if (($this->configService?->requireTermsAcceptance() ?? true) && empty($formData['termsAccepted'])) {
            return ['terms_accepted' => 'You must accept the Terms of Service to place an order.'];
        }
        $locale = (string) ($request->getAttribute('storefront_locale') ?? '');

        return $this->viewBuilder->validateDynamicCheckoutSelection($formData, $cart, $customerId, $locale);
    }

    /** @param array<string, mixed> $formData */
    private function executeOrderPlacement(
        ServerRequestInterface $request, string $token, Cart $cart, array $formData, ?int $customerId
    ): ResponseInterface {
        if ($customerId === null && !empty($formData['create_account']) && !empty($formData['account_password'])) {
            $customerId = $this->attemptAutoRegistration($request, $formData);
        }
        try {
            $effectiveToken = $cart->sessionToken !== '' ? $cart->sessionToken : $token;
            $order = $this->checkoutService->placeOrder($effectiveToken, $formData, $customerId);
            $this->maybeRequestNewsletter($request, $formData);
            $this->session?->remove('applied_coupon');
            $this->session?->remove('approved_b2b_approval_id');
            $this->viewBuilder->persistCartCouponCode($cart->id, null);
            $accessKey = $this->checkoutService->generateAccessKey($order->orderNumber, $effectiveToken);
            $redirectUrl = '/shop/order/confirmation/' . urlencode($order->orderNumber)
                . '?key=' . urlencode($accessKey);
            return $this->attachCartCookie($request, $this->responseFactory->createResponse(303), $effectiveToken)
                ->withHeader('Location', $redirectUrl);
        } catch (InvalidArgumentException | ShopCheckoutException $e) {
            return $this->renderErrorResponse($request, $cart, $formData, [$e->getMessage()], $customerId);
        } catch (RuntimeException $e) {
            error_log('[ShopCheckoutWebController] Order placement failed: ' . $e->getMessage());
            return $this->renderErrorResponse(
                $request, $cart, $formData, ['Order could not be completed. Please try again.'], $customerId
            );
        }
    }

    /** @param array<string, mixed> $formData */
    private function maybeRequestNewsletter(ServerRequestInterface $request, array $formData): void
    {
        if (empty($formData['newsletterOptIn']) || $this->newsletterService === null) {
            return;
        }
        $email = trim((string) ($formData['email'] ?? ''));
        if ($email === '') {
            return;
        }
        $allowedLocales = $this->configService?->allowedLocales() ?? ['en', 'pl'];
        $fallbackLocale = $this->configService?->defaultLocale() ?? ($allowedLocales[0] ?? 'en');
        $loc = strtolower(trim((string) ($request->getAttribute('storefront_locale') ?? $fallbackLocale)));
        $dto = new ShopNewsletterSubscribeDto(
            email: $email, firstName: (string) ($formData['first_name'] ?? ''),
            lastName: (string) ($formData['last_name'] ?? ''), source: 'shop_checkout'
        );
        $this->newsletterService->requestSubscription(
            $dto, in_array($loc, $allowedLocales, true) ? $loc : $fallbackLocale,
            ClientIpResolver::fromEnvironment()->resolve($request), $request->getUri()->getHost()
        );
    }

    public function confirmation(ServerRequestInterface $request, string $orderNumber): ResponseInterface
    {
        $token = $this->resolveCartToken($request);
        $queryParams = $request->getQueryParams();
        $providedKey = (string) ($queryParams['key'] ?? '');
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $candidate = $this->checkoutService->getOrderByNumber($orderNumber);
        $customer = $customerId !== null && $this->accountService !== null
            ? $this->accountService->getProfile($customerId) : null;
        $isOwner = $candidate !== null && $customer !== null && $customer->emailVerified
            && $candidate->userId === $customer->id
            && ($this->capabilityGate === null
                || $this->capabilityGate->isVerifiedCustomerOrderViewPermitted($request, $customer));
        $hasKey = $candidate !== null
            && $this->checkoutService->validateAccessKey($orderNumber, $token, $providedKey)
            && ($this->capabilityGate === null
                || $this->capabilityGate->isViewPermitted($request, null, 'shop_orders', $providedKey));
        if (!$isOwner && !$hasKey) {
            return $this->responseFactory->createResponse(302)->withHeader('Location', '/shop');
        }
        $order = $candidate;
        $shipEmail = (string) ($order->shippingAddress['email'] ?? '');
        $trackTok = (new ShopOrderGraceWindowService($this->checkoutService->getPdo()))
            ->generateTrackingToken($order->orderNumber, $shipEmail);
        $tplId = isset($queryParams['template_id']) ? (int) $queryParams['template_id'] : null;
        $resolved = $this->templateResolver?->resolveViewTemplate('shop_order_confirmation', $tplId);
        $styleCfg = StorefrontThemeModeResolver::enrichStyleConfig($request, $resolved['style_config'] ?? []);
        $methodRepo = $this->checkoutService->getMethodRepository();
        $html = $this->twig->render($resolved['twig_template'] ?? 'shop/order_confirmation.twig', [
            'page_title' => 'Order Confirmation ' . $order->orderNumber, 'order' => $order,
            'payment_method_meta' => $methodRepo->findPaymentMethodByCode($order->paymentMethod),
            'shipping_method_meta' => $methodRepo->findShippingMethodByCode($order->shippingMethod),
            'tracking_token' => $trackTok, 'categories' => $this->catalogService->getAllCategories(),
            'customer' => $customer, 'cart_count' => 0, 'view_template' => $resolved,
            'shop_theme_mode' => StorefrontThemeModeResolver::resolveThemeMode($request),
            'style_config' => $styleCfg, 'menu_route' => $request->getAttribute('resolved_menu_route'),
        ]);
        return $this->createHtmlResponse($html);
    }

    /** @param array<string, mixed> $formData */
    private function attemptAutoRegistration(ServerRequestInterface $request, array $formData): ?int
    {
        if ($this->accountService === null || $this->sessionManager === null || $this->session === null) {
            return null;
        }
        try {
            $regDto = ShopCustomerRegisterDto::fromArray([
                'email' => (string) ($formData['email'] ?? ''), 'firstName' => (string) ($formData['first_name'] ?? ''),
                'password' => (string) ($formData['account_password'] ?? ''),
                'lastName' => (string) ($formData['last_name'] ?? ''),
                'phone' => !empty($formData['phone']) ? (string) $formData['phone'] : '',
                'companyName' => !empty($formData['company_name']) ? (string) $formData['company_name'] : '',
                'vatId' => !empty($formData['vat_id']) ? (string) $formData['vat_id'] : '',
                'termsAccepted' => !empty($formData['termsAccepted']),
            ]);
            $newCust = $this->accountService->register($regDto);
            $loc = strtolower(substr(trim((string) ($request->getAttribute('storefront_locale') ?? 'en')), 0, 2));
            $this->registrationMailer?->sendWelcomeEmail($newCust, $loc ?: 'en', $request->getUri()->getHost());
            $this->sessionManager->login($this->session, $newCust);

            return $newCust->id;
        } catch (\Exception $e) {
            error_log('Customer registration during checkout failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed>     $formData
     * @param array<int|string, mixed> $errors
     */
    private function renderErrorResponse(
        ServerRequestInterface $request, Cart $cart, array $formData, array $errors, ?int $customerId = null
    ): ResponseInterface {
        unset($formData['account_password']);
        $firstError = array_first($errors);
        $errorMsg = is_array($firstError) ? (string) array_first($firstError) : (string) $firstError;
        $customer = $customerId !== null && $this->accountService !== null
            ? $this->accountService->getProfile($customerId) : null;
        [$twigPath, $viewParams] = $this->viewBuilder->build(
            $request, $cart, $customer, $formData,
            $errorMsg ?: 'Please correct the errors in the form.', $errors
        );

        return $this->createHtmlResponse($this->twig->render($twigPath, $viewParams), 422);
    }

    private function resolveCouponResult(
        string $code, Cart $cart, ?int $customerId, ?string $customerEmail = null
    ): ?ShopCouponCalculationDto {
        return ($code === '' || $this->discountEngine === null)
            ? null
            : $this->discountEngine->evaluateCode(
                $code, $cart->totalGross, $cart->items, $customerId, $customerEmail, $cart->currency
            );
    }

    private function resolveCartToken(ServerRequestInterface $request): string
    {
        return ShopCartCookieToken::resolveFromRequest($request)[0];
    }

    private function attachCartCookie(
        ServerRequestInterface $request, ResponseInterface $response, string $token
    ): ResponseInterface {
        $existing = trim((string) ($request->getCookieParams()[self::COOKIE_NAME] ?? ''));
        if ($existing === $token || !ShopCartCookieToken::isValid($token)) {
            return $response;
        }

        return $response->withAddedHeader(
            'Set-Cookie', ShopCartCookieToken::buildSetCookieHeader($request, $token)
        );
    }

    private function createHtmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }
}
