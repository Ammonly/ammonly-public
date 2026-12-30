<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Settings\Application\Security\CmsCapabilityGateService;
use App\Core\Commerce\Cart\Application\Service\CmsCartService;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Portal\Account\Application\DTO\CmsPortalExtendedActionDto;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Portal\Account\Application\Service\CmsPortalAftersalesThreadService;
use App\Core\Portal\Account\Application\Service\CmsPortalErpBridgeService;
use App\Core\Content\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Core\Content\Settings\Presentation\Service\CmsWebContextHelper;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Customer Portal 2.0 Web Controller:
 * - `GET /shop/account/assets` & `/cms/account/downloads` (`#92 SoldItems`, `#99 Digitals`)
 * - `GET /shop/account/contracts` (`#51 Contracts`, `#75 Projects`, `#84 Calendar`, Shopping Lists)
 * - `POST /shop/account/appointments/book`, `POST /shop/account/lists/save`, `POST /shop/account/lists/load`
 * - `POST /shop/account/orders/{id}/reorder` (Smart 1-Click Reorder)
 * - `GET /shop/account/complaints/{id}` & `POST /shop/account/complaints/{id}/reply` (`#50/#2050` + `#85/#2085`)
 */
final readonly class CmsCustomerPortalErpWebController
{
    private const string COOKIE_CART = 'ammonly_cart_id';
    private const string ROUTE_LOGIN = '/cms/login';
    private const string ROUTE_CONTRACTS = '/cms/account/contracts';

    public function __construct(
        private CmsPortalErpBridgeService $erpBridge,
        private CmsPortalAftersalesThreadService $threadService,
        private CmsCartService $cartService,
        private CmsCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?CmsCustomerAccountService $customerService = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?\App\Core\Portal\Account\Application\Service\CmsOrderKsefService $ksefService = null,
        private ?CmsCapabilityGateService $capabilityGate = null
    ) {
    }

    public function assetsAndDownloads(ServerRequestInterface $request): ResponseInterface
    {
        [, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $allAssets = $this->erpBridge->listCustomerAssetsAndWarranties($userId);
        $perPage = 15;
        $totalPages = max(1, (int) ceil(count($allAssets) / $perPage));
        $page = min(max(1, (int) ($request->getQueryParams()['page'] ?? 1)), $totalPages);

        $html = $this->twig->render('cms/account/assets.twig', array_merge(
            $this->buildPortalBaseContext($request, 'assets'),
            [
                'page_title'         => 'Devices, Warranties & Digital Licenses',
                'sold_assets'        => array_slice($allAssets, ($page - 1) * $perPage, $perPage),
                'current_page'       => $page,
                'total_pages'        => $totalPages,
                'digital_deliveries' => $this->erpBridge->listDigitalDeliveries($userId),
            ]
        ));

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200);
    }

    public function invoicesList(ServerRequestInterface $request): ResponseInterface
    {
        [, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $requestedPage = max(1, (int) ($request->getQueryParams()['page'] ?? 1));
        $pageData = $this->erpBridge->listCustomerInvoicesPage($userId, $requestedPage, 15);

        $html = $this->twig->render('cms/account/invoices.twig', array_merge(
            $this->buildPortalBaseContext($request, 'invoices'),
            [
                'page_title'   => 'My Invoices & Tax Documents',
                'invoices'     => $pageData['items'],
                'current_page' => $pageData['page'],
                'total_pages'  => $pageData['total_pages'],
                'active_tab'   => 'invoices',
            ]
        ));

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200);
    }

    public function contractsAndServices(ServerRequestInterface $request): ResponseInterface
    {
        [, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $slaAndProjects = $this->erpBridge->listSlaContractsAndProjects($userId);
        $query = $request->getQueryParams();
        $allContracts = $slaAndProjects['contracts'];
        $perPage = 15;
        $totalPages = max(1, (int) ceil(count($allContracts) / $perPage));
        $page = min(max(1, (int) ($query['page'] ?? 1)), $totalPages);

        $html = $this->twig->render('cms/account/contracts.twig', array_merge(
            $this->buildPortalBaseContext($request, 'contracts'),
            [
                'page_title'       => 'SLA Contracts, Service Calendar & Shopping Lists',
                'sla_contracts'    => array_slice($allContracts, ($page - 1) * $perPage, $perPage),
                'current_page'     => $page,
                'total_pages'      => $totalPages,
                'crm_projects'     => $slaAndProjects['projects'],
                'appointments'     => $this->erpBridge->listUpcomingAppointments($userId),
                'shopping_lists'   => $this->threadService->listShoppingLists($userId),
                'booked_success'   => !empty($query['booked']),
                'booking_error'    => !empty($query['error']),
            ]
        ));

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200);
    }

    public function bookAppointment(ServerRequestInterface $request): ResponseInterface
    {
        [, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $dto = $this->hydrateDto($request);
        try {
            $this->erpBridge->bookServiceAppointment($userId, $dto->subject, $dto->slotStart, $dto->durationMinutes);
            $dest = self::ROUTE_CONTRACTS . '?booked=1';
        } catch (Exception) {
            $dest = self::ROUTE_CONTRACTS . '?error=slot';
        }

        return $this->redirect($dest);
    }

    public function saveShoppingList(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $dto = $this->hydrateDto($request);
        $cart = $this->cartService->resolveSafeViewCart($token, $userId);
        try {
            $this->threadService->saveCartAsShoppingList($userId, $dto->listName, $cart);
            $dest = self::ROUTE_CONTRACTS . '?list_saved=1';
        } catch (InvalidArgumentException) {
            $dest = '/cms/cart';
        }

        return $this->redirect($dest);
    }

    public function loadShoppingList(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $dto = $this->hydrateDto($request);
        try {
            $cart = $this->threadService->loadShoppingListIntoCart($dto->listId, $userId, $token, $this->cartService);
            $res = $this->redirectWithCartCookie($request, '/cms/cart', $cart->sessionToken);
        } catch (InvalidArgumentException) {
            $res = $this->redirect(self::ROUTE_CONTRACTS);
        }

        return $res;
    }

    public function reorderOrder(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [$token, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        try {
            $cart = $this->erpBridge->reorderIntoCart($orderId, $userId, $token, $this->cartService);
            $res = $this->redirectWithCartCookie($request, '/cms/cart?reordered=1', $cart->sessionToken);
        } catch (InvalidArgumentException) {
            $res = $this->redirect('/cms/account/orders');
        }

        return $res;
    }

    public function downloadKsefXml(ServerRequestInterface $request, int $orderId): ResponseInterface
    {
        [, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        try {
            $doc = $this->ksefService?->generateCustomerOrderFa3Xml($orderId, $userId);
        } catch (InvalidArgumentException) {
            $doc = null;
        }
        if ($doc === null) {
            return $this->redirect('/cms/account/orders/' . $orderId);
        }

        $res = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader(
                'Content-Disposition',
                \Yiisoft\Http\ContentDispositionHeader::attachment($doc['filename'])
            )
            ->withHeader('X-KSeF-SHA256', $doc['sha256'])
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY');
        $res->getBody()->write($doc['xml']);

        return $res;
    }

    public function complaintThread(ServerRequestInterface $request, int $complaintId): ResponseInterface
    {
        [, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $thread = $this->threadService->getComplaintWithThread($complaintId, $userId);
        if ($thread === null) {
            return $this->redirect('/cms/account/complaints');
        }

        $html = $this->twig->render('cms/account/complaint_thread.twig', array_merge(
            $this->buildPortalBaseContext($request, 'complaints'),
            [
                'page_title' => 'RMA Ticket Thread #' . (string) ($thread['complaint']['complaint_number'] ?? ''),
                'complaint'  => $thread['complaint'],
                'comments'   => $thread['comments'],
            ]
        ));

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200);
    }

    public function replyComplaint(ServerRequestInterface $request, int $complaintId): ResponseInterface
    {
        [, $userId, $denied] = $this->resolveVerifiedOrderSession($request);
        if ($denied !== null || $userId === null) {
            return $denied ?? $this->redirect(self::ROUTE_LOGIN);
        }
        $dto = $this->hydrateDto($request);
        $files = $request->getUploadedFiles();
        $photo = ($files['defect_photo'] ?? null) instanceof UploadedFileInterface ? $files['defect_photo'] : null;
        try {
            $this->threadService->postComplaintReply($complaintId, $userId, $dto->message, $photo);
        } catch (InvalidArgumentException) {
            return $this->redirect('/cms/account/complaints/' . $complaintId . '?error=1');
        }

        return $this->redirect('/cms/account/complaints/' . $complaintId);
    }

    /** @return array<string, mixed> */
    private function buildPortalBaseContext(ServerRequestInterface $request, string $activeNav): array
    {
        $cart = CmsWebContextHelper::resolveActiveCart(
            $request, $this->cartService, $this->sessionManager, $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;

        $customer = CmsWebContextHelper::resolveCustomer(
            $request, $this->sessionManager, $this->session, $this->customerService
        );
        $categories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            new \App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy(),
            CmsWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session, $customer)
        );

        return [
            'active_nav'       => $activeNav,
            'mini_cart'        => $cart,
            'cart_count'       => $cnt,
            'cart_items_count' => $cnt,
            'categories'       => $categories,
            'customer'         => $customer,
            'shop_theme_mode'  => CmsThemeModeResolver::resolveThemeMode($request),
            'style_config'     => CmsThemeModeResolver::enrichStyleConfig($request, []),
            'current_path'     => $request->getUri()->getPath(),
        ];
    }

    private function hydrateDto(ServerRequestInterface $request): CmsPortalExtendedActionDto
    {
        $val = $this->validationService->validateRequest($request, CmsPortalExtendedActionDto::class);

        return $val->dto instanceof CmsPortalExtendedActionDto ? $val->dto : new CmsPortalExtendedActionDto();
    }

    /** @return array{0: string, 1: ?int} */
    private function resolveSessionAndUser(ServerRequestInterface $request): array
    {
        $raw = (string) ($request->getCookieParams()[self::COOKIE_CART] ?? '');
        $tok = ($raw !== '' && preg_match('/^[a-f0-9]{32}$/', $raw) === 1) ? $raw : bin2hex(random_bytes(16));
        $uid = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);

        return [$tok, $uid];
    }

    /** @return array{0: string, 1: ?int, 2: ?ResponseInterface} */
    private function resolveVerifiedOrderSession(ServerRequestInterface $request, ?string $action = null): array
    {
        [$tok, $uid] = $this->resolveSessionAndUser($request);
        if ($uid === null) {
            return [$tok, null, $this->redirect(self::ROUTE_LOGIN)];
        }
        $denied = $this->customerService !== null ? $this->checkPortalOrderDenial($request, $uid, $action) : null;

        return $denied !== null ? [$tok, null, $denied] : [$tok, $uid, null];
    }

    private function checkPortalOrderDenial(
        ServerRequestInterface $request, int $uid, ?string $action
    ): ?ResponseInterface {
        $cust = $this->customerService?->getCustomer($uid);
        if ($cust === null || !$cust->canAccessAuthenticatedAccount()) {
            return $this->redirect(self::ROUTE_LOGIN);
        }
        if (!$cust->emailVerified) {
            return $this->redirect('/cms/account/profile?notice=verify_email_required');
        }
        $ok = $this->capabilityGate === null || ($action === null
            ? $this->capabilityGate->isVerifiedCustomerOrderViewPermitted($request, $cust)
            : $this->capabilityGate->isVerifiedCustomerOrderActionPermitted($request, $cust, $action));

        return $ok ? null : $this->renderForbiddenPortalResponse($request);
    }

    private function renderForbiddenPortalResponse(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->buildPortalBaseContext($request, 'dashboard');
        $body = $this->twig->getLoader()->exists('cms/account/access_denied.twig')
            ? $this->twig->render('cms/account/access_denied.twig', $ctx)
            : 'Forbidden: profile lacks permission.';

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $body, 403);
    }

    private function redirect(string $url): ResponseInterface
    {
        return $this->responseFactory->createResponse(303)->withHeader('Location', $url);
    }

    private function redirectWithCartCookie(
        ServerRequestInterface $request,
        string $url,
        string $token
    ): ResponseInterface {
        $isHttps = \App\Core\Security\Http\ClientIpResolver::isHttps($request);
        $cookie = sprintf(
            '%s=%s; Path=/; Max-Age=2592000; HttpOnly; SameSite=Lax%s',
            self::COOKIE_CART,
            $token,
            $isHttps ? '; Secure' : ''
        );

        return $this->redirect($url)->withAddedHeader('Set-Cookie', $cookie);
    }
}
