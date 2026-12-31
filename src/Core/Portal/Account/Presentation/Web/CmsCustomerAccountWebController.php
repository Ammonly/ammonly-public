<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Shared\Utils\JsonArrayHelper;
use App\Core\Content\Settings\Application\Security\CmsCapabilityGateService;
use App\Core\Commerce\Cart\Application\Service\CmsCartService;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Portal\Account\Application\DTO\CmsCustomerProfileUpdateDto;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Portal\Account\Application\Service\CmsOrderPdfService;
use App\Core\Portal\Account\Domain\Model\CmsCustomer;
use App\Core\Content\Forms\Application\Service\CmsNewsletterCustomerPreferenceService;
use App\Core\Content\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;
use Twig\Environment;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\Session\SessionInterface;

/**
 * Dedicated storefront Web controller for customer profile, order history, and self-service.
 *
 * Implements strict presentation isolation without any administrative panel dependencies.
 *
 * @package App\Core\Portal\Account\Presentation\Web
 */
final readonly class CmsCustomerAccountWebController
{
    private const string ROUTE_LOGIN = '/cms/login';
    private const string TEMPLATE_PROFILE = 'cms/account/profile.twig';

    public function __construct(
        private CmsCustomerAccountService $customerService,
        private CmsOrderPdfService $pdfService,
        private CmsCatalogService $catalogService,
        private CmsCartService $cartService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private CmsCustomerSessionManager $sessionManager = new CmsCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?CmsNewsletterCustomerPreferenceService $newsletterPrefService = null,
        private ?\App\Core\Portal\Account\Application\Service\CmsOrderKsefService $ksefService = null,
        private ?\App\Core\Content\Settings\Application\Service\CmsConfigService $configService = null,
        private ?CmsCapabilityGateService $capabilityGate = null,
        private ?ViewTemplateResolverService $templateResolver = null
    ) {
    }

    public function dashboard(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->requireAuth($request);
        if ($customerId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }

        $customer = $this->customerService->getCustomer($customerId);
        $canViewOrders = $this->canCustomerViewOrders($request, $customer);
        $recentOrders = $canViewOrders ? $this->customerService->getCustomerOrders($customerId, 5, 0) : [];
        $totalOrdersCount = $canViewOrders
            ? max(count($recentOrders), $this->customerService->countCustomerOrders($customerId)) : 0;
        $defaultAddress = $this->customerService->getDefaultCustomerAddress($customerId);
        if ($defaultAddress === null && $recentOrders !== [] && !empty($recentOrders[0]['shipping_address'])) {
            $decodedAddr = JsonArrayHelper::decode((string) $recentOrders[0]['shipping_address']);
            if (!empty($decodedAddr['street']) || !empty($decodedAddr['city'])) {
                $defaultAddress = $decodedAddr;
            }
        }
        $common = $this->loadCommonViewData($request, $customer, 'cms_account');

        $html = $this->twig->render($this->resolveAccountTwig($common, 'cms/account/dashboard.twig'), array_merge(
            $common,
            [
                'customer'           => $customer,
                'recent_orders'      => $recentOrders,
                'total_orders_count' => $totalOrdersCount,
                'default_address'    => $defaultAddress,
                'active_tab'         => 'dashboard',
            ]
        ));

        return $this->htmlResponse($html);
    }

    public function orders(ServerRequestInterface $request): ResponseInterface
    {
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderViewer($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }

        $perPage = max(1, $this->configService?->ordersPerPage() ?? 15);
        $requestedPage = max(1, (int) ($request->getQueryParams()['page'] ?? 1));
        $totalCount = $this->customerService->countCustomerOrders($customerId);
        $totalPages = max(1, (int) ceil($totalCount / $perPage));
        $page = min($requestedPage, $totalPages);
        $orders = $this->customerService->getCustomerOrders($customerId, $perPage, ($page - 1) * $perPage);
        $common = $this->loadCommonViewData($request, $customer, 'cms_orders');

        $html = $this->twig->render($this->resolveAccountTwig($common, 'cms/account/orders.twig'), array_merge(
            $common,
            [
                'customer'     => $customer,
                'orders'       => $orders,
                'current_page' => $page,
                'total_pages'  => $totalPages,
                'active_tab'   => 'orders',
            ]
        ));

        return $this->htmlResponse($html);
    }

    public function orderDetail(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [$customerId, $customer, $denied] = $this->requireVerifiedOrderViewer($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }

        $order = $this->customerService->getCustomerOrderDetail($customerId, $orderId);
        if ($order === null) {
            return $this->redirect('/cms/account/orders');
        }

        $common = $this->loadCommonViewData($request, $customer, 'cms_orders');
        $billing = JsonArrayHelper::decode((string) ($order['billing_address'] ?? '{}'));
        $shipping = JsonArrayHelper::decode((string) ($order['shipping_address'] ?? '{}'));

        $ksefInfo = null;
        if ($this->ksefService !== null) {
            try {
                $ksefInfo = $this->ksefService->buildPortalKsefContext($order);
            } catch (InvalidArgumentException) {
                $ksefInfo = null;
            }
        }

        $html = $this->twig->render('cms/account/order_detail.twig', array_merge($common, [
            'customer'   => $customer,
            'order'      => $order,
            'items'      => (array) ($order['items'] ?? []),
            'billing'    => $billing,
            'shipping'   => $shipping,
            'ksef_info'  => $ksefInfo,
            'active_tab' => 'orders',
        ]));

        return $this->htmlResponse($html);
    }

    public function downloadPdf(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [$customerId, , $denied] = $this->requireVerifiedOrderViewer($request);
        if ($denied !== null || $customerId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }

        try {
            $pdf = $this->pdfService->generateOrderPdf($orderId, $customerId);

            $response = $this->responseFactory->createResponse(200)
                ->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Disposition', ContentDispositionHeader::attachment((string) $pdf['filename']))
                ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('X-Frame-Options', 'DENY')
                ->withHeader('Cache-Control', 'private, max-age=0, must-revalidate');

            $response->getBody()->write($pdf['content']);

            return $response;
        } catch (Exception) {
            return $this->redirect('/cms/account/orders');
        }
    }

    public function profile(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->requireAuth($request);
        if ($customerId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }

        $customer = $this->customerService->getCustomer($customerId);
        $common = $this->loadCommonViewData($request, $customer);

        return $this->renderProfileView($customer, $common, null, null);
    }

    public function profileSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->requireAuth($request);
        if ($customerId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }

        $customer = $this->customerService->getCustomer($customerId);
        $valResult = $this->validationService->validateRequest($request, CmsCustomerProfileUpdateDto::class);
        $common = $this->loadCommonViewData($request, $customer);

        if (!$valResult->isValid) {
            $msg = $valResult->getFirstError() ?? 'Invalid data.';
            return $this->renderProfileView($customer, $common, null, $msg, 400);
        }

        /** @var CmsCustomerProfileUpdateDto $dto */
        $dto = $valResult->dto;

        return $this->executeProfileUpdate($request, $customerId, $dto, $customer, $common);
    }

    private function executeProfileUpdate(
        ServerRequestInterface $request,
        int $customerId,
        CmsCustomerProfileUpdateDto $dto,
        mixed $customer,
        array $common
    ): ResponseInterface {
        try {
            $keepToken = ($this->session !== null && $this->session->isActive()) ? $this->session->getId() : null;
            $clientIp = ClientIpResolver::fromEnvironment()->resolve($request);
            $ua = $request->getHeaderLine('User-Agent');
            $updated = $this->customerService->updateProfile($customerId, $dto, $keepToken, $clientIp, $ua);
            if ($customer instanceof CmsCustomer && strcasecmp($customer->email, $updated->email) !== 0) {
                $loc = strtolower(trim((string) ($request->getAttribute('storefront_locale') ?? 'en')));
                $allowedLocales = $this->configService?->allowedLocales() ?? ['en', 'pl'];
                $fallbackLocale = $allowedLocales[0] ?? 'en';
                $this->newsletterPrefService?->handleCustomerEmailChanged(
                    $customer->email,
                    $updated,
                    in_array($loc, $allowedLocales, true) ? $loc : $fallbackLocale,
                    $clientIp,
                    $request->getUri()->getHost()
                );
            }
            return $this->renderProfileView(
                $updated,
                $this->loadCommonViewData($request, $updated),
                'Profile details have been updated successfully.',
                null
            );
        } catch (InvalidArgumentException $e) {
            return $this->renderProfileView($customer, $common, null, $e->getMessage(), 400);
        }
    }

    private function renderProfileView(
        mixed $customer,
        array $common,
        ?string $successMsg,
        ?string $errorMsg,
        int $status = 200
    ): ResponseInterface {
        $html = $this->twig->render(self::TEMPLATE_PROFILE, array_merge($common, [
            'customer'    => $customer,
            'active_tab'  => 'profile',
            'success_msg' => $successMsg,
            'error_msg'   => $errorMsg,
        ]));

        return $this->htmlResponse($html, $status);
    }

    private function requireAuth(ServerRequestInterface $request): ?int
    {
        return $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
    }

    private function canCustomerViewOrders(ServerRequestInterface $request, ?CmsCustomer $customer): bool
    {
        if ($customer === null || !$customer->canAccessAuthenticatedAccount()) {
            return false;
        }
        if (!$customer->emailVerified) {
            return false;
        }

        return $this->capabilityGate === null
            || $this->capabilityGate->isVerifiedCustomerOrderViewPermitted($request, $customer);
    }

    /** @return array{0: ?int, 1: ?CmsCustomer, 2: ?ResponseInterface} */
    private function requireVerifiedOrderViewer(ServerRequestInterface $request): array
    {
        $customerId = $this->requireAuth($request);
        $customer = $customerId !== null ? $this->customerService->getCustomer($customerId) : null;
        if ($customer === null || !$customer->canAccessAuthenticatedAccount()) {
            return [null, null, $this->redirect(self::ROUTE_LOGIN)];
        }
        $denied = null;
        if (!$customer->emailVerified) {
            $denied = $this->redirect('/cms/account/profile?notice=verify_email_required');
        } elseif (!$this->canCustomerViewOrders($request, $customer)) {
            $denied = $this->htmlResponse('Forbidden: profile lacks order access.', 403);
        }

        return $denied !== null ? [null, $customer, $denied] : [$customer->id, $customer, null];
    }

    /** @param array<string, mixed> $common */
    private function resolveAccountTwig(array $common, string $fallback): string
    {
        $vt = is_array($common['view_template'] ?? null) ? $common['view_template'] : [];
        $cand = (string) ($vt['twig_template'] ?? '');

        return ($cand !== '' && $this->twig->getLoader()->exists($cand)) ? $cand : $fallback;
    }

    /** @return array<string, mixed> */
    private function loadCommonViewData(
        ServerRequestInterface $request,
        ?CmsCustomer $customer = null,
        string $viewType = 'cms_account'
    ): array {
        $sessionToken = (string) (($request->getCookieParams())['ammonly_cart_id'] ?? '');
        $customerId = $this->requireAuth($request);
        $cartCount = $this->cartService->getCartItemCount($sessionToken, $customerId);
        $categories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            new \App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy(),
            \App\Core\Content\Settings\Presentation\Service\CmsWebContextHelper::buildVisitorContext(
                $request, $this->sessionManager, $this->session, $customer
            )
        );
        $rawLoc = strtolower(substr(trim((string) ($request->getAttribute('storefront_locale') ?? '')), 0, 2));
        $allowed = $this->configService?->allowedLocales() ?? ['en', 'pl'];
        $locale = in_array($rawLoc, $allowed, true)
            ? $rawLoc
            : ($this->configService?->newsletterDefaultLanguage() ?? 'en');
        $newsletterSnap = ($customer !== null && $this->newsletterPrefService !== null)
            ? $this->newsletterPrefService->buildCustomerSnapshot($customer->email, $locale, $customer->id)
            : null;
        $resolvedTpl = $this->templateResolver?->resolveViewTemplate($viewType);
        $styleCfg = is_array($resolvedTpl['style_config'] ?? null) ? $resolvedTpl['style_config'] : [];

        return [
            'cart_items_count'    => $cartCount,
            'cart_count'          => $cartCount,
            'categories'          => $categories,
            'shop_theme_mode'     => CmsThemeModeResolver::resolveThemeMode($request),
            'current_path'        => $request->getUri()->getPath(),
            'newsletter_snapshot' => $newsletterSnap,
            'view_template'       => $resolvedTpl,
            'style_config'        => CmsThemeModeResolver::enrichStyleConfig($request, $styleCfg),
        ];
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    private function redirect(string $url): ResponseInterface
    {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $url);
    }
}
