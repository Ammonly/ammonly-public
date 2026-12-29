<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Cms\Ecommerce\Cart\Application\DTO\CmsAddToCartRequestDto;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsAbandonedCartRecoveryService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartExtendedService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Cart\Application\Support\CmsCartCookieToken;
use App\Modules\Cms\Ecommerce\Cart\Domain\Exception\CmsCartException;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Cart\Presentation\Service\CmsCartPresentationHelper;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Web controller handling cart inspection, HTMX auto-update, undo, and mini-cart feedback. */
final readonly class CmsCartWebController
{
    private const string COOKIE_NAME = 'ammonly_cart_id';
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string ROUTE_CART = '/cms/cart';
    private RequestValidationService $validationService;
    private CmsViewAccessPolicy $accessPolicy;
    private CmsCartPresentationHelper $presentationHelper;

    public function __construct(
        private CmsCartService $cartService,
        private CmsCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        ?RequestValidationService $validationService = null,
        private ?CmsAbandonedCartRecoveryService $recoveryService = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?CmsCustomerAccountService $customerService = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        ?CmsViewAccessPolicy $accessPolicy = null,
        ?CmsCartExtendedService $extendedService = null
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->accessPolicy = $accessPolicy ?? new CmsViewAccessPolicy();
        $this->presentationHelper = new CmsCartPresentationHelper($catalogService, $extendedService);
    }

    public function index(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        [$token, $isNew] = $this->resolveCartToken($request);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $cart = $this->cartService->resolveSafeViewCart($token, $customerId);
        if ($cart->sessionToken !== $token) {
            $token = $cart->sessionToken;
            $isNew = true;
        }
        $params = $request->getQueryParams();
        $tplId = $templateIdOverride ?? (isset($params['template_id']) ? (int) $params['template_id'] : null);
        $resolved = $this->templateResolver?->resolveViewTemplate('cms_cart', $tplId);
        $html = $this->twig->render(
            $resolved['twig_template'] ?? 'cms/cart.twig',
            $this->presentationHelper->buildCartPageContext(
                $request,
                $cart,
                $customerId,
                $this->resolveCustomer($request, $customerId),
                $resolved,
                $params
            )
        );
        $response = $this->responseFactory->createResponse(200)->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $this->attachCookieIfNeeded($response, $token, $isNew, $request);
    }

    public function add(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $isNew] = $this->resolveCartToken($request);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        [$mutatedCart, $addDenied, $token, $isNew, $lastAdded] = $this->executeAddToCart(
            $request,
            $token,
            $isNew,
            $customerId
        );

        if ($this->isHtmx($request)) {
            return $this->renderHtmxMutationResponse(
                $request,
                $mutatedCart,
                $addDenied,
                $token,
                $isNew,
                $customerId,
                ['toast' => 'added', 'last_added' => $lastAdded]
            );
        }

        $targetLocation = self::ROUTE_CART . ($addDenied ? '?error=unavailable' : '');
        $response = $this->responseFactory->createResponse(303)->withHeader('Location', $targetLocation);

        return $this->attachCookieIfNeeded($response, $token, $isNew, $request);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $isNew] = $this->resolveCartToken($request);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $body = RequestValidationService::extractBody($request);
        $itemId = isset($body['item_id']) && is_numeric($body['item_id']) ? (int) $body['item_id'] : 0;
        $quantity = isset($body['quantity']) && is_numeric($body['quantity']) ? (int) $body['quantity'] : 1;
        $cart = null;
        $undoItem = null;

        if ($itemId > 0) {
            if ($quantity <= 0) {
                $before = $this->cartService->findExistingCart($token, $customerId)?->findItem($itemId);
                $undoItem = $before !== null ? $this->presentationHelper->buildUndoSnapshot($before) : null;
            }
            $cart = $this->cartService->updateQuantity($token, $itemId, max(0, $quantity), $customerId);
            if ($cart->sessionToken !== $token) {
                $token = $cart->sessionToken;
                $isNew = true;
            }
        }
        if ($this->isHtmx($request)) {
            return $this->renderHtmxMutationResponse($request, $cart, false, $token, $isNew, $customerId, [
                'undo'  => $undoItem,
                'toast' => $quantity <= 0 ? 'removed' : 'updated',
            ]);
        }

        $response = $this->responseFactory->createResponse(303)->withHeader('Location', self::ROUTE_CART);

        return $this->attachCookieIfNeeded($response, $token, $isNew, $request);
    }

    public function remove(ServerRequestInterface $request): ResponseInterface
    {
        [$token, $isNew] = $this->resolveCartToken($request);
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $body = RequestValidationService::extractBody($request);
        $query = $request->getQueryParams();
        $rawItemId = $body['item_id'] ?? ($query['item_id'] ?? 0);
        $itemId = is_numeric($rawItemId) ? (int) $rawItemId : 0;
        $cart = null;
        $undoItem = null;

        if ($itemId > 0) {
            $before = $this->cartService->findExistingCart($token, $customerId)?->findItem($itemId);
            $undoItem = $before !== null ? $this->presentationHelper->buildUndoSnapshot($before) : null;
            $cart = $this->cartService->removeItem($token, $itemId, $customerId);
            if ($cart->sessionToken !== $token) {
                $token = $cart->sessionToken;
                $isNew = true;
            }
        }
        if ($this->isHtmx($request)) {
            return $this->renderHtmxMutationResponse($request, $cart, false, $token, $isNew, $customerId, [
                'undo'  => $undoItem,
                'toast' => 'removed',
            ]);
        }

        $response = $this->responseFactory->createResponse(303)->withHeader('Location', self::ROUTE_CART);

        return $this->attachCookieIfNeeded($response, $token, $isNew, $request);
    }

    /** Restores abandoned cart using signed recovery token and re-establishes customer session cookie. */
    public function restore(ServerRequestInterface $request): ResponseInterface
    {
        $token = (string) ($request->getQueryParams()['token'] ?? '');
        $cart = $this->recoveryService?->restoreCartByToken($token);
        if ($cart === null) {
            return $this->responseFactory->createResponse(302)
                ->withHeader('Location', '/cms/cart?error=recovery_expired');
        }
        $customerId = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        if ($cart->userId !== null && $cart->userId !== $customerId) {
            return $this->responseFactory->createResponse(302)
                ->withHeader('Location', '/cms/login?notice=login_required');
        }
        $cookieHeader = CmsCartCookieToken::buildSetCookieHeader($request, $cart->sessionToken);

        return $this->responseFactory->createResponse(302)
            ->withHeader('Location', '/cms/cart?restored=1')
            ->withHeader('Set-Cookie', $cookieHeader);
    }

    /** @return array{0: ?Cart, 1: bool, 2: string, 3: bool, 4: ?array<string, mixed>} */
    private function executeAddToCart(
        ServerRequestInterface $request,
        string $token,
        bool $isNew,
        ?int $customerId
    ): array {
        $valResult = $this->validationService->validateRequest($request, CmsAddToCartRequestDto::class);
        if (!$valResult->isValid || !$valResult->dto instanceof CmsAddToCartRequestDto) {
            return [null, false, $token, $isNew, null];
        }
        $dto = $valResult->dto;
        $itemId = $dto->getItemId();
        if ($itemId <= 0 || !$this->isCatalogItemAccessible($dto->itemType, $itemId, $customerId)) {
            return [null, $itemId > 0, $token, $isNew, null];
        }

        return $this->performCartItemAddition($dto, $itemId, $token, $isNew, $customerId);
    }

    /** @return array{0: ?Cart, 1: bool, 2: string, 3: bool, 4: ?array<string, mixed>} */
    private function performCartItemAddition(
        CmsAddToCartRequestDto $dto,
        int $itemId,
        string $token,
        bool $isNew,
        ?int $customerId
    ): array {
        try {
            $mutatedCart = $this->cartService->addItem(
                sessionToken: $token,
                userId: $customerId,
                itemType: $dto->itemType,
                itemId: $itemId,
                variantId: $dto->variantId,
                quantity: $dto->quantity,
                customAttributes: $dto->cpqOptions
            );
            if ($mutatedCart->sessionToken !== $token) {
                $token = $mutatedCart->sessionToken;
                $isNew = true;
            }
            $snap = $this->presentationHelper->extractAddedItemSnapshot(
                $mutatedCart,
                $dto->itemType,
                $itemId,
                $dto->variantId
            );

            return [$mutatedCart, false, $token, $isNew, $snap];
        } catch (CmsCartException) {
            return [null, true, $token, $isNew, null];
        } catch (Exception $e) {
            error_log(sprintf('ShopCartAddError: %s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine()));

            return [null, true, $token, $isNew, null];
        }
    }

    /** @param array{undo?: ?array<string, mixed>, toast?: string, last_added?: ?array<string, mixed>} $opts */
    private function renderHtmxMutationResponse(
        ServerRequestInterface $request,
        ?Cart $mutatedCart,
        bool $addDenied,
        string $token,
        bool $isNew,
        ?int $customerId,
        array $opts = []
    ): ResponseInterface {
        if ($addDenied) {
            return $this->attachCookieIfNeeded(
                $this->responseFactory->createResponse(403)->withHeader('Content-Type', self::CONTENT_TYPE_HTML),
                $token,
                $isNew,
                $request
            );
        }
        $cart = $mutatedCart ?? $this->cartService->getOrCreateCart($token, $customerId);
        if ($cart->sessionToken !== $token) {
            $token = $cart->sessionToken;
            $isNew = true;
        }
        if ($this->isCartPageHtmxTarget($request)) {
            $resolved = $this->templateResolver?->resolveViewTemplate('cms_cart', null);
            $ctx = $this->presentationHelper->buildCartPageContext(
                $request,
                $cart,
                $customerId,
                $this->resolveCustomer($request, $customerId),
                $resolved,
                []
            );
            $ctx['undo_item'] = $opts['undo'] ?? null;
            $html = $this->twig->render('cms/partials/_cart_page_htmx.twig', $ctx);
            $trigger = 'cart-page-updated';
        } else {
            $html = $this->twig->render('cms/partials/cart_add_oob.twig', [
                'cart_count'          => $cart->totalQuantity(),
                'cart'                => $cart,
                'mini_cart'           => $cart,
                'undo_item'           => $opts['undo'] ?? null,
                'toast_action'        => $opts['toast'] ?? 'added',
                'last_added_item'     => $opts['last_added'] ?? null,
                'cross_sell_products' => $this->presentationHelper->resolveCrossSellProducts($cart),
            ]);
            $trigger = 'cart-updated';
        }
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML)
            ->withHeader('HX-Trigger', $trigger);
        $response->getBody()->write($html);

        return $this->attachCookieIfNeeded($response, $token, $isNew, $request);
    }

    private function isCatalogItemAccessible(string $itemType, int $itemId, ?int $customerId): bool
    {
        $isAuth = $customerId !== null && $customerId > 0;
        $visitorCtx = ['is_authenticated' => $isAuth, 'user_id' => $isAuth ? $customerId : null];
        if ($itemType === 'product') {
            $product = $this->catalogService->getProduct($itemId);
            if ($product === null || !$product->isAvailableForSale()) {
                return false;
            }

            return $this->catalogService->isCategoryIdAccessible(
                $product->categoryId,
                $this->catalogService->getAllCategories(),
                $this->accessPolicy,
                $visitorCtx
            );
        }

        return true;
    }

    private function isCartPageHtmxTarget(ServerRequestInterface $request): bool
    {
        if (strtolower(trim($request->getHeaderLine('HX-Target'))) === 'shop-cart-main') {
            return true;
        }
        $body = RequestValidationService::extractBody($request);

        return !empty($body['cart_page']);
    }

    /** @return array{0: string, 1: bool} */
    private function resolveCartToken(ServerRequestInterface $request): array
    {
        return CmsCartCookieToken::resolveFromRequest($request);
    }

    private function attachCookieIfNeeded(
        ResponseInterface $response,
        string $token,
        bool $isNew,
        ServerRequestInterface $request
    ): ResponseInterface {
        if (!$isNew) {
            return $response;
        }
        $secureSuffix = ClientIpResolver::isHttps($request) ? '; Secure' : '';
        $cookieHeader = sprintf(
            '%s=%s; Path=/; Max-Age=2592000; HttpOnly; SameSite=Lax%s',
            self::COOKIE_NAME,
            $token,
            $secureSuffix
        );

        return $response->withAddedHeader('Set-Cookie', $cookieHeader);
    }

    private function isHtmx(ServerRequestInterface $request): bool
    {
        return strtolower($request->getHeaderLine('HX-Request')) === 'true';
    }

    private function resolveCustomer(ServerRequestInterface $request, ?int $customerId): mixed
    {
        if ($customerId === null) {
            return null;
        }

        return $this->customerService !== null
            ? $this->customerService->getCustomer($customerId)
            : $this->sessionManager?->getCustomerSessionData($request, $this->session);
    }
}
