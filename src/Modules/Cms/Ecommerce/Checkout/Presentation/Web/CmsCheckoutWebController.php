<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsCurrencyService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Cart\Application\Support\CmsCartCookieToken;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Checkout\Application\DTO\CmsOrderRequestDto;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsCheckoutPriceCalculator;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsCheckoutService;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsOrderGraceWindowService;
use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsShippingMatrixAndPaymentService;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Exception\CmsCheckoutException;
use App\Modules\Cms\Ecommerce\Checkout\Presentation\Service\CmsCheckoutViewContextBuilder;
use App\Modules\Cms\Ecommerce\Customer\Application\DTO\CmsCustomerRegisterDto;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerRegistrationMailerService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterSubscribeDto;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterService;
use App\Modules\Cms\Start\Settings\Presentation\Dispatcher\CmsPluginBlockRegistrar;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Modules\Cms\Ecommerce\Tax\Application\Service\CmsTaxDeterminationService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use RuntimeException;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Web controller managing the checkout funnel, order submission, and order confirmation displays. */
final readonly class CmsCheckoutWebController
{
    use ApiResponseTrait;

    private const string COOKIE_NAME = 'ammonly_cart_id';
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private RequestValidationService $validationService;
    private CmsCheckoutPriceCalculator $calculator;
    private CmsCheckoutViewContextBuilder $viewBuilder;

    public function __construct(
        private CmsCheckoutService $checkoutService,
        private CmsCartService $cartService,
        private CmsCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?CmsCustomerAccountService $accountService = null,
        private ?SessionInterface $session = null,
        private ?CmsTaxDeterminationService $taxService = null,
        ?RequestValidationService $validationService = null,
        ?CmsCheckoutPriceCalculator $calculator = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        private ?CmsConfigService $configService = null,
        private ?CmsNewsletterService $newsletterService = null,
        private ?CmsCustomerRegistrationMailerService $registrationMailer = null,
        private ?CmsCapabilityGateService $capabilityGate = null
    ) {
        $pdo = $this->checkoutService->getPdo();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->calculator = $calculator ?? new CmsCheckoutPriceCalculator(
            $this->taxService, $this->configService, null, null,
            $this->checkoutService->getMethodRepository(), new CmsCurrencyService($pdo, $this->configService),
            $pdo
        );
        $this->viewBuilder = new CmsCheckoutViewContextBuilder(
            $pdo, $this->catalogService, $this->templateResolver, $this->configService,
            $this->session, CmsPluginBlockRegistrar::resolveTranslator($this->twig)
        );
    }

    public function index(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        $token = $this->resolveCartToken($request);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $cart = $this->cartService->getOrCreateCart($token, $customerId);
        if ($cart->isEmpty()) {
            return $this->responseFactory->createResponse(302)->withHeader('Location', '/cms/cart');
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
        $body = RequestValidationService::extractBody($request);
        if (empty($body['currency'])) {
            $body['currency'] = (string) ($request->getAttribute('storefront_currency') ?? '');
        }
        $logistics = (new CmsShippingMatrixAndPaymentService($this->checkoutService->getPdo()))
            ->evaluateCartLogistics($cart);
        $payload = $this->calculator->recalculate($cart, $body, $logistics['locker_price_gross']);

        return $this->buildJsonResponse($this->responseFactory, $payload);
    }

    public function placeOrder(ServerRequestInterface $request): ResponseInterface
    {
        $token = $this->resolveCartToken($request);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $gate = \App\Modules\Cms\Start\Settings\Application\Security\CmsCapabilityGateService::fromPdo(
            $this->checkoutService->getPdo()
        );
        if ($gate !== null && !$gate->isActionPermitted($request, $customerId, 'cms.place_order', 'cms_orders')) {
            return $this->responseFactory->createResponse(403);
        }
        $cart = $this->cartService->getOrCreateCart($token, $customerId);
        if ($cart->isEmpty()) {
            return $this->responseFactory->createResponse(302)->withHeader('Location', '/cms/cart');
        }
        $rawFormData = RequestValidationService::extractBody($request);
        $rawFormData['requires_physical_shipping'] = $cart->hasPhysicalItems();
        if (empty($rawFormData['country']) && empty($rawFormData['shipping_country'])) {
            $rawFormData['default_country'] = (string) (
                $request->getAttribute('storefront_country') ?? $this->configService?->defaultCountry() ?? ''
            );
        }
        if (empty($rawFormData['currency'])) {
            $rawFormData['currency'] = (string) ($request->getAttribute('storefront_currency') ?? '');
        }
        $formData = CmsOrderRequestDto::normalizeRequestData($rawFormData);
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
            $request->withParsedBody($formData), CmsOrderRequestDto::class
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
            $this->session?->remove('approved_b2b_approval_id');
            $accessKey = $this->checkoutService->generateAccessKey($order->orderNumber, $effectiveToken);
            $redirectUrl = '/cms/order/confirmation/' . urlencode($order->orderNumber)
                . '?key=' . urlencode($accessKey);
            return $this->attachCartCookie($request, $this->responseFactory->createResponse(303), $effectiveToken)
                ->withHeader('Location', $redirectUrl);
        } catch (InvalidArgumentException | CmsCheckoutException $e) {
            return $this->renderErrorResponse($request, $cart, $formData, [$e->getMessage()], $customerId);
        } catch (RuntimeException $e) {
            error_log('[CmsCheckoutWebController] Order placement failed: ' . $e->getMessage());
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
        $dto = new CmsNewsletterSubscribeDto(
            email: $email, firstName: (string) ($formData['first_name'] ?? ''),
            lastName: (string) ($formData['last_name'] ?? ''), source: 'cms_checkout'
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
                || $this->capabilityGate->isViewPermitted($request, null, 'cms_orders', $providedKey));
        if (!$isOwner && !$hasKey) {
            return $this->responseFactory->createResponse(302)->withHeader('Location', '/cms');
        }
        $order = $candidate;
        $shipEmail = (string) ($order->shippingAddress['email'] ?? '');
        $trackTok = (new CmsOrderGraceWindowService($this->checkoutService->getPdo()))
            ->generateTrackingToken($order->orderNumber, $shipEmail);
        $tplId = isset($queryParams['template_id']) ? (int) $queryParams['template_id'] : null;
        $resolved = $this->templateResolver?->resolveViewTemplate('cms_order_confirmation', $tplId);
        $styleCfg = CmsThemeModeResolver::enrichStyleConfig($request, $resolved['style_config'] ?? []);
        $methodRepo = $this->checkoutService->getMethodRepository();
        $visibleCategories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            new \App\Core\Security\Tier\Policy\CmsViewAccessPolicy(),
            ['is_authenticated' => $customer !== null, 'user_id' => $customer?->id]
        );
        $html = $this->twig->render($resolved['twig_template'] ?? 'cms/order_confirmation.twig', [
            'page_title' => 'Order Confirmation ' . $order->orderNumber, 'order' => $order,
            'payment_method_meta' => $methodRepo->findPaymentMethodByCode($order->paymentMethod),
            'shipping_method_meta' => $methodRepo->findShippingMethodByCode($order->shippingMethod),
            'tracking_token' => $trackTok, 'categories' => $visibleCategories,
            'customer' => $customer, 'cart_count' => 0, 'view_template' => $resolved,
            'shop_theme_mode' => CmsThemeModeResolver::resolveThemeMode($request),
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
            $regDto = CmsCustomerRegisterDto::fromArray([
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

    private function resolveCartToken(ServerRequestInterface $request): string
    {
        return CmsCartCookieToken::resolveFromRequest($request)[0];
    }

    private function attachCartCookie(
        ServerRequestInterface $request, ResponseInterface $response, string $token
    ): ResponseInterface {
        $existing = trim((string) ($request->getCookieParams()[self::COOKIE_NAME] ?? ''));
        if ($existing === $token || !CmsCartCookieToken::isValid($token)) {
            return $response;
        }

        return $response->withAddedHeader(
            'Set-Cookie', CmsCartCookieToken::buildSetCookieHeader($request, $token)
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
