<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Cart\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Commerce\Cart\Application\DTO\CmsB2bActionDto;
use App\Core\Commerce\Cart\Application\Service\CmsB2bCorporatePolicyService;
use App\Core\Commerce\Cart\Application\Service\CmsB2bQuotesAndSharedCartsService;
use App\Core\Commerce\Cart\Application\Service\CmsCartService;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Content\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Core\Content\Settings\Presentation\Service\CmsWebContextHelper;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Corporate B2B Self-Service Web Controller:
 * - `GET /shop/account/quotes` (CRM `#66 Quotes`, Cart Approvals, Shareable Carts, Company Orders & Trade Credit)
 * - `POST /shop/b2b/rfq`, `POST /shop/account/quotes/accept`
 * - `POST /shop/cart/share`, `GET /shop/cart/shared/{token}`
 * - `POST /shop/b2b/request-approval`, `POST /shop/b2b/decide-approval`
 */
final readonly class CmsB2bSelfServiceWebController
{
    private const string COOKIE_CART = 'ammonly_cart_id';
    private const string ROUTE_QUOTES = '/cms/account/quotes';
    private const string ROUTE_CART = '/cms/cart';
    private const string ROUTE_LOGIN = '/cms/login';

    public function __construct(
        private CmsB2bQuotesAndSharedCartsService $quotesService,
        private CmsB2bCorporatePolicyService $policyService,
        private CmsCartService $cartService,
        private CmsCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?CmsCustomerAccountService $customerService = null,
        private RequestValidationService $validationService = new RequestValidationService()
    ) {
    }

    public function quotesDashboard(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        if ($userId === null || $userId <= 0) {
            return $this->redirect(self::ROUTE_LOGIN);
        }
        $cart = CmsWebContextHelper::resolveActiveCart(
            $request, $this->cartService, $this->sessionManager, $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;
        $query = $request->getQueryParams();

        $customer = CmsWebContextHelper::resolveCustomer(
            $request, $this->sessionManager, $this->session, $this->customerService
        );
        $categories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            new \App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy(),
            CmsWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session, $customer)
        );
        $allQuotes = $this->quotesService->listCustomerQuotes($userId);
        $perPage = 15;
        $totalPages = max(1, (int) ceil(count($allQuotes) / $perPage));
        $page = min(max(1, (int) ($query['page'] ?? 1)), $totalPages);
        $pagedQuotes = array_slice($allQuotes, ($page - 1) * $perPage, $perPage);
        $html = $this->twig->render('cms/account/quotes.twig', [
            'page_title'         => 'B2B Quotes & Corporate Approvals',
            'active_nav'         => 'quotes',
            'quotes'             => $pagedQuotes,
            'quotes_total_count' => count($allQuotes),
            'current_page'       => $page,
            'total_pages'        => $totalPages,
            'approvals'          => $this->policyService->listCompanyApprovals($userId),
            'company_orders'    => $this->policyService->listCompanyOrders($userId),
            'blanket_contracts' => $this->policyService->listBlanketContracts($userId),
            'corporate_status'  => $this->policyService->evaluateCorporateStatus(
                $userId,
                $cart !== null ? $cart->totalGross : 0.0
            ),
            'currencies'        => $this->policyService->listActiveCurrencies(),
            'shared_token'      => (string) ($query['shared'] ?? ''),
            'rfq_created'       => (string) ($query['rfq'] ?? ''),
            'mini_cart'         => $cart,
            'cart_count'        => $cnt,
            'cart_items_count'  => $cnt,
            'categories'        => $categories,
            'customer'          => $customer,
            'shop_theme_mode'   => CmsThemeModeResolver::resolveThemeMode($request),
            'style_config'      => CmsThemeModeResolver::enrichStyleConfig($request, []),
            'current_path'      => $request->getUri()->getPath(),
        ]);

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200);
    }

    public function submitRfq(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $userId] = $this->resolveSessionAndUser($request);
        if ($userId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }
        $dto = $this->hydrateDto($request);
        $cart = $this->cartService->getOrCreateCart($token, $userId);
        try {
            $res = $this->quotesService->submitCartAsRfq($cart, $userId, $dto->notes);
            $dest = self::ROUTE_QUOTES . '?rfq=' . urlencode($res['quote_number']);
        } catch (InvalidArgumentException) {
            $dest = self::ROUTE_CART;
        }

        return $this->redirect($dest);
    }

    public function acceptQuote(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $userId] = $this->resolveSessionAndUser($request);
        if ($userId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }
        $dto = $this->hydrateDto($request);
        try {
            $cart = $this->quotesService->acceptQuoteIntoCart($dto->quoteId, $userId, $token);
            $lockedCur = strtoupper(trim((string) ($cart->items[0]->attributesSnapshot['locked_currency'] ?? '')));
            if ($lockedCur !== '') {
                $this->session?->set('storefront_currency', $lockedCur);
            }
            $response = $this->redirectWithCartCookie($request, '/cms/checkout', $cart->sessionToken);
        } catch (InvalidArgumentException) {
            $response = $this->redirect(self::ROUTE_QUOTES);
        }

        return $response;
    }

    public function createSharedCart(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $userId] = $this->resolveSessionAndUser($request);
        $cart = $this->cartService->resolveSafeViewCart($token, $userId);
        try {
            $shared = $this->quotesService->createShareableCartToken($cart, $userId, false);
            $base = $userId !== null ? self::ROUTE_QUOTES : self::ROUTE_CART;
            $dest = $base . '?shared=' . urlencode($shared);
        } catch (InvalidArgumentException) {
            $dest = self::ROUTE_CART;
        }

        return $this->redirect($dest);
    }

    public function previewSharedCart(ServerRequestInterface $request, string $sharedToken): ResponseInterface
    {
        $preview = $this->quotesService->previewShareableCart($sharedToken);
        if ($preview === null) {
            return $this->redirect(self::ROUTE_CART . '?error=shared_expired');
        }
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
        $html = $this->twig->render('cms/shared_cart_preview.twig', [
            'page_title'       => 'Shared Cart Preview',
            'shared_token'     => $sharedToken,
            'shared_preview'   => $preview,
            'mini_cart'        => $cart,
            'cart_count'       => $cnt,
            'cart_items_count' => $cnt,
            'categories'       => $categories,
            'customer'         => $customer,
            'shop_theme_mode'  => CmsThemeModeResolver::resolveThemeMode($request),
            'style_config'     => CmsThemeModeResolver::enrichStyleConfig($request, []),
            'current_path'     => $request->getUri()->getPath(),
        ]);

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200);
    }

    public function restoreSharedCart(ServerRequestInterface $request, string $sharedToken): ResponseInterface
    {
        [$token, $userId] = $this->resolveSessionAndUser($request);
        $restored = $this->quotesService->restoreShareableCart($sharedToken, $token, $userId);
        if ($restored === null) {
            return $this->redirect(self::ROUTE_CART . '?error=shared_expired');
        }

        return $this->redirectWithCartCookie($request, self::ROUTE_CART . '?restored=1', $restored->sessionToken);
    }

    public function requestApproval(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $userId] = $this->resolveSessionAndUser($request);
        if ($userId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }
        $dto = $this->hydrateDto($request);
        $cart = $this->cartService->resolveSafeViewCart($token, $userId);
        try {
            $this->policyService->submitCartForApproval($cart, $userId, $dto->notes);
            $dest = self::ROUTE_QUOTES;
        } catch (InvalidArgumentException) {
            $dest = self::ROUTE_CART;
        }

        return $this->redirect($dest);
    }

    public function decideApproval(ServerRequestInterface $request): ResponseInterface
    {
        [, $userId] = $this->resolveSessionAndUser($request);
        if ($userId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }
        $dto = $this->hydrateDto($request);
        if (in_array($dto->decision, ['approve', 'reject'], true)) {
            $this->policyService->decideCartApproval($dto->approvalId, $userId, $dto->decision === 'approve');
        }

        return $this->redirect(self::ROUTE_QUOTES);
    }

    public function loadApprovedCart(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $userId] = $this->resolveSessionAndUser($request);
        if ($userId === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }
        $dto = $this->hydrateDto($request);
        $row = $this->policyService->getApprovedCartRowForUser($dto->approvalId, $userId);
        if ($row === null) {
            return $this->redirect(self::ROUTE_QUOTES);
        }
        $cart = $this->cartService->clearCart($token, $userId);
        $items = \App\Shared\Utils\JsonArrayHelper::decode((string) ($row['items_json'] ?? '[]'));
        $response = null;
        try {
            foreach ($items as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $type = (string) ($it['item_type'] ?? 'product');
                $tid = $type === 'service' ? (int) ($it['service_id'] ?? 0) : (int) ($it['product_id'] ?? 0);
                $vid = isset($it['variant_id']) ? (int) $it['variant_id'] : null;
                $cpq = is_array($it['cpq'] ?? null) ? $it['cpq'] : [];
                if ($tid > 0) {
                    $qty = (int) ($it['quantity'] ?? 1);
                    $cart = $this->cartService->addItem($cart->sessionToken, $userId, $type, $tid, $vid, $qty, $cpq);
                }
            }
            $this->session?->set('approved_b2b_approval_id', $dto->approvalId);
            $response = $this->redirectWithCartCookie($request, '/cms/checkout', $cart->sessionToken);
        } catch (\App\Core\Commerce\Cart\Domain\Exception\CmsCartException) {
            $response = $this->redirect(self::ROUTE_QUOTES . '?error=items_unavailable');
        }

        return $response;
    }

    private function hydrateDto(ServerRequestInterface $request): CmsB2bActionDto
    {
        $val = $this->validationService->validateRequest($request, CmsB2bActionDto::class);

        return $val->dto instanceof CmsB2bActionDto ? $val->dto : new CmsB2bActionDto();
    }

    /** @return array{0: string, 1: ?int} */
    private function resolveSessionAndUser(ServerRequestInterface $request): array
    {
        $raw = (string) ($request->getCookieParams()[self::COOKIE_CART] ?? '');
        $tok = ($raw !== '' && preg_match('/^[a-f0-9]{32}$/', $raw) === 1) ? $raw : bin2hex(random_bytes(16));
        $uid = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);

        return [$tok, $uid];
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
