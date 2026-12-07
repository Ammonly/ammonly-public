<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Security\Http\WebRouteRateLimiter;
use App\Modules\Shop\Cart\Presentation\Web\ShopB2bSelfServiceWebController;
use App\Modules\Shop\Cart\Presentation\Web\ShopCartExtendedWebController;
use App\Modules\Shop\Catalog\Presentation\Htmx\ShopQuickViewHtmxController;
use App\Modules\Shop\Catalog\Presentation\Web\ShopAiAndComparisonFeedWebController;
use App\Modules\Shop\Catalog\Presentation\Web\ShopCatalogComparisonWebController;
use App\Modules\Shop\Catalog\Presentation\Web\ShopCatalogPdpActionWebController;
use App\Modules\Shop\Checkout\Presentation\Web\ShopOrderTrackingAndGraceWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerPortalErpWebController;
use App\Modules\Shop\Pages\Presentation\Web\ShopLegalComplianceWebController;
use App\Modules\Shop\Presentation\Web\StorefrontThemeAssetController;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Extended storefront route dispatcher for statutory compliance, comparison, PDP, Cart 2.0, B2B, and Portal 2.0.
 */
final readonly class ShopExtendedWebRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string ROUTE_STOCK_ALERT = '/stock-alert';
    private const string ROUTE_CPQ_UPLOAD = '/cpq/upload';
    private const string ROUTE_CART_COUPON = '/cart/coupon';
    private const string ROUTE_CART_GIFT_CARD = '/cart/gift-card';
    private const array CART_EXTENDED_POST = [
        self::ROUTE_CART_COUPON, self::ROUTE_CART_GIFT_CARD,
        '/cart/quick-order', '/cart/save-for-later', '/cart/move-to-cart',
    ];
    private const array TRACKING_POST = [
        '/order-tracking/update-address', '/order-tracking/add-accessory', '/checkout/lookup-nip',
    ];
    private const array B2B_POST = [
        '/b2b/rfq', '/account/quotes/accept', '/cart/share',
        '/b2b/request-approval', '/b2b/decide-approval', '/b2b/load-approved',
    ];
    private const array PORTAL_POST = [
        '/account/appointments/book', '/account/lists/save', '/account/lists/load',
    ];

    private ?StorefrontThemeAssetController $themeAssetController;
    private ?ShopQuickViewHtmxController $quickViewController;
    private ?\App\Core\Theme\Presentation\Web\ThemeSwitchWebController $themeSwitchController;

    /** @param array<string, mixed> $extras */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?ShopLegalComplianceWebController $legalController = null,
        private ?MiddlewareInterface $csrfMiddleware = null,
        private ?ShopCatalogComparisonWebController $comparisonController = null,
        private ?ShopCatalogPdpActionWebController $pdpActionController = null,
        private ?ShopCartExtendedWebController $cartExtendedController = null,
        private ?ShopOrderTrackingAndGraceWebController $trackingController = null,
        private ?ShopB2bSelfServiceWebController $b2bController = null,
        private ?ShopCustomerPortalErpWebController $portalErpController = null,
        private ?ShopAiAndComparisonFeedWebController $aiFeedController = null,
        array $extras = []
    ) {
        $this->themeAssetController = ($extras['themeAsset'] ?? null) instanceof StorefrontThemeAssetController
            ? $extras['themeAsset'] : null;
        $this->quickViewController = ($extras['quickView'] ?? null) instanceof ShopQuickViewHtmxController
            ? $extras['quickView'] : null;
        $this->themeSwitchController = ($extras['themeSwitch'] ?? null)
            instanceof \App\Core\Theme\Presentation\Web\ThemeSwitchWebController ? $extras['themeSwitch'] : null;
    }

    public function canDispatch(string $path): bool
    {
        return str_starts_with($path, '/withdrawal')
            || str_starts_with($path, '/odstapienie-od-umowy')
            || str_starts_with($path, '/cart/shared/')
            || preg_match('#^/assets/theme-tokens/(?:[a-z]+-)?\d+(?:-[a-f0-9]{6,32})?\.css$#', $path) === 1
            || preg_match('#^/p/[A-Za-z0-9_-]+/quick-view$#', $path) === 1
            || (str_starts_with($path, '/p/') && str_ends_with($path, '.md'))
            || preg_match(
                '#^/account/(?:orders/\d+/(?:reorder|cancel|ksef\.xml)|complaints/\d+(?:/reply)?)$#',
                $path
            ) === 1
            || in_array($path, self::CART_EXTENDED_POST, true)
            || in_array($path, self::TRACKING_POST, true)
            || in_array($path, self::B2B_POST, true)
            || in_array($path, self::PORTAL_POST, true)
            || in_array($path, [
                '/accessibility-statement', '/deklaracja-dostepnosci', '/cart/quote-pdf', '/order-tracking',
                '/account/quotes', '/account/assets', '/account/downloads', '/account/contracts',
                '/feeds/ceneo.xml', '/feeds/ai-products.jsonl', '/llms.txt', '/switch-theme',
                '/compare', '/compare/toggle', self::ROUTE_STOCK_ALERT, self::ROUTE_CPQ_UPLOAD,
            ], true);
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $method = strtoupper($request->getMethod());

        return $this->dispatchThemeAndQuickView($path, $method, $request)
            ?? $this->dispatchAiAndFeeds($path, $method, $request)
            ?? $this->dispatchPortalErp($path, $method, $request)
            ?? $this->dispatchB2bSelfService($path, $method, $request)
            ?? $this->dispatchCartExtended($path, $method, $request)
            ?? $this->dispatchTrackingAndGrace($path, $method, $request)
            ?? $this->dispatchLegalAndCompliance($path, $method, $request)
            ?? $this->dispatchCatalogExtras($path, $method, $request);
    }

    private function dispatchThemeAndQuickView(
        string $path, string $method, ServerRequestInterface $req
    ): ?ResponseInterface {
        if ($path === '/switch-theme') {
            $ctrl = $this->themeSwitchController ?? new \App\Core\Theme\Presentation\Web\ThemeSwitchWebController(
                $this->responseFactory
            );
            $act = static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->switchTheme($r);
            return $method === 'POST'
                ? $this->withCsrf($req, $act)
                : $this->responseFactory->createResponse(405)->withHeader('Allow', 'POST');
        }
        if ($method !== 'GET') {
            return null;
        }
        $response = null;
        if ($this->themeAssetController !== null
            && preg_match('#^/assets/theme-tokens/((?:[a-z]+-)?(\d+)(?:-([a-f0-9]{6,32}))?)\.css$#', $path, $m) === 1
        ) {
            $response = $this->themeAssetController->themeTokensCss(
                $req, (int) $m[2], ($m[3] ?? '') !== '' ? $m[1] : null
            );
        } elseif ($this->quickViewController !== null
            && preg_match('#^/p/([A-Za-z0-9_-]+)/quick-view$#', $path, $m) === 1
        ) {
            $response = $this->quickViewController->quickView($req, $m[1]);
        }

        return $response;
    }

    private function dispatchAiAndFeeds(string $path, string $method, ServerRequestInterface $req): ?ResponseInterface
    {
        $ctrl = $this->aiFeedController;
        if ($ctrl === null || $method !== 'GET') {
            return null;
        }
        if (preg_match('#^/p/([A-Za-z0-9_-]+)\.md$#', $path, $m) === 1) {
            return $ctrl->productMarkdown($req, $m[1]);
        }

        return match ($path) {
            '/feeds/ceneo.xml'         => $ctrl->ceneoFeed($req),
            '/feeds/ai-products.jsonl' => $ctrl->aiProductsJsonl($req),
            '/llms.txt'                => $ctrl->llmsTxt($req),
            default                    => null,
        };
    }

    private function dispatchPortalErp(
        string $path,
        string $method,
        ServerRequestInterface $req
    ): ?ResponseInterface {
        $ctrl = $this->portalErpController;
        if ($ctrl === null) {
            return null;
        }
        $res = null;
        if ($method === 'GET' && ($path === '/account/assets' || $path === '/account/downloads')) {
            $res = $ctrl->assetsAndDownloads($req);
        } elseif ($method === 'GET' && $path === '/account/contracts') {
            $res = $ctrl->contractsAndServices($req);
        } elseif ($method === 'GET' && preg_match('#^/account/orders/(\d+)/ksef\.xml$#', $path, $m) === 1) {
            $res = $ctrl->downloadKsefXml($req, (int) $m[1]);
        } elseif ($method === 'GET' && preg_match('#^/account/complaints/(\d+)$#', $path, $m) === 1) {
            $res = $ctrl->complaintThread($req, (int) $m[1]);
        } elseif ($method === 'POST') {
            $act = $this->resolvePortalPostAction($ctrl, $path);
            $res = $act !== null ? $this->withCsrf($req, $act) : null;
        }

        return $res;
    }

    /** @return ?Closure(ServerRequestInterface): ResponseInterface */
    private function resolvePortalPostAction(ShopCustomerPortalErpWebController $ctrl, string $path): ?Closure
    {
        if (preg_match('#^/account/orders/(\d+)/(reorder|cancel)$#', $path, $m) === 1) {
            $oid = (int) $m[1];
            $action = $m[2];
            return static fn(ServerRequestInterface $r): ResponseInterface => $action === 'cancel'
                ? $ctrl->cancelOrder($r, $oid)
                : $ctrl->reorderOrder($r, $oid);
        }
        if (preg_match('#^/account/complaints/(\d+)/reply$#', $path, $m) === 1) {
            $cid = (int) $m[1];
            return static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->replyComplaint($r, $cid);
        }

        return in_array($path, self::PORTAL_POST, true) ? match ($path) {
            '/account/appointments/book' =>
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->bookAppointment($r),
            '/account/lists/save' =>
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->saveShoppingList($r),
            default => static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->loadShoppingList($r),
        } : null;
    }

    private function dispatchB2bSelfService(
        string $path,
        string $method,
        ServerRequestInterface $req
    ): ?ResponseInterface {
        $ctrl = $this->b2bController;
        if ($ctrl === null) {
            return null;
        }
        $res = null;
        if ($method === 'GET' && $path === '/account/quotes') {
            $res = $ctrl->quotesDashboard($req);
        } elseif (preg_match('#^/cart/shared/([A-Za-z0-9._-]+)$#', $path, $matches) === 1) {
            $tok = $matches[1];
            $res = match ($method) {
                'GET'   => $ctrl->previewSharedCart($req, $tok),
                'POST'  => $this->withCsrf(
                    $req,
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->restoreSharedCart($r, $tok)
                ),
                default => $this->responseFactory->createResponse(405)->withHeader('Allow', 'GET, POST'),
            };
        } elseif ($method === 'POST' && in_array($path, self::B2B_POST, true)) {
            $act = match ($path) {
                '/b2b/rfq' =>
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->submitRfq($r),
                '/account/quotes/accept' =>
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->acceptQuote($r),
                '/cart/share' =>
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->createSharedCart($r),
                '/b2b/request-approval' =>
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->requestApproval($r),
                '/b2b/load-approved' =>
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->loadApprovedCart($r),
                default => static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->decideApproval($r),
            };
            $res = $this->withCsrf($req, $act);
        }

        return $res;
    }

    private function dispatchTrackingAndGrace(
        string $path,
        string $method,
        ServerRequestInterface $req
    ): ?ResponseInterface {
        $ctrl = $this->trackingController;
        if ($ctrl === null) {
            return null;
        }
        if ($path === '/order-tracking' && $method === 'GET') {
            return WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, 'shop_order_tracking', 20)
                ?? $ctrl->showTracking($req);
        }
        $act = ($method === 'POST' && in_array($path, self::TRACKING_POST, true)) ? match ($path) {
            '/order-tracking/update-address' =>
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->updateAddress($r),
            '/order-tracking/add-accessory' =>
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->addAccessory($r),
            default => static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->lookupNip($r),
        } : null;
        $scope = $path === '/checkout/lookup-nip' ? 'shop_checkout_lookup_nip' : 'shop_order_tracking_mutate';

        return $act !== null
            ? (WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, $scope, 15)
                ?? $this->withCsrf($req, $act))
            : null;
    }

    private function dispatchLegalAndCompliance(
        string $path,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        $res = null;
        if ($path === '/withdrawal' || $path === '/odstapienie-od-umowy') {
            $res = $this->dispatchWithdrawal($method, $request);
        } elseif ($method === 'GET' && preg_match('#^/withdrawal/([A-Za-z0-9_-]+)/pdf$#', $path, $matches) === 1) {
            $res = $this->legalController?->downloadWithdrawalPdf($request, $matches[1]);
        } elseif ($method === 'GET' && ($path === '/accessibility-statement' || $path === '/deklaracja-dostepnosci')) {
            $res = $this->legalController?->accessibilityStatement($request);
        }

        return $res;
    }

    private function dispatchCatalogExtras(
        string $path,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        $res = null;
        if ($path === '/compare' && $method === 'GET') {
            $res = $this->comparisonController?->show($request);
        } elseif ($path === '/compare/toggle' && $this->comparisonController !== null) {
            $ctrl = $this->comparisonController;
            $res = $method === 'POST'
                ? $this->withCsrf(
                    $request,
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->toggle($r)
                )
                : $this->responseFactory->createResponse(405)->withHeader('Allow', 'POST');
        } elseif (($path === self::ROUTE_STOCK_ALERT || $path === self::ROUTE_CPQ_UPLOAD) && $method === 'POST') {
            $res = $this->dispatchPdpPostAction($path, $request);
        }

        return $res;
    }

    private function dispatchCartExtended(string $path, string $method, ServerRequestInterface $req): ?ResponseInterface
    {
        $ctrl = $this->cartExtendedController;
        if ($ctrl === null) {
            return null;
        }
        if ($path === '/cart/quote-pdf' && $method === 'GET') {
            return $ctrl->downloadQuotePdf($req);
        }
        $act = ($method === 'POST' && in_array($path, self::CART_EXTENDED_POST, true)) ? match ($path) {
            self::ROUTE_CART_COUPON =>
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->applyCoupon($r),
            self::ROUTE_CART_GIFT_CARD =>
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->redeemGiftCard($r),
            '/cart/quick-order' => static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->quickOrder($r),
            '/cart/save-for-later' =>
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->saveForLater($r),
            default => static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->moveToCart($r),
        } : null;
        $throttled = null;
        if ($act !== null && ($path === self::ROUTE_CART_GIFT_CARD || $path === self::ROUTE_CART_COUPON)) {
            $scope = $path === self::ROUTE_CART_GIFT_CARD ? 'shop_cart_gift_card' : 'shop_cart_coupon';
            $throttled = WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, $scope, 10);
        }

        return $act !== null ? ($throttled ?? $this->withCsrf($req, $act)) : null;
    }

    private function dispatchPdpPostAction(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->pdpActionController === null) {
            return null;
        }
        $throttled = WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'shop_pdp_action', 20);
        $ctrl = $this->pdpActionController;
        $act = $path === self::ROUTE_STOCK_ALERT
            ? static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->subscribeStockAlert($r)
            : static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->uploadCpqFile($r);

        return $throttled ?? $this->withCsrf($request, $act);
    }

    private function dispatchWithdrawal(string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->legalController === null) {
            return null;
        }
        $ctrl = $this->legalController;
        if ($method === 'GET') {
            return $ctrl->withdrawalForm($request);
        }

        $postAction = static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->submitWithdrawal($r);

        return $method === 'POST'
            ? (WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'shop_withdrawal_submit', 15)
                ?? $this->withCsrf($request, $postAction))
            : $this->responseFactory->createResponse(405)->withHeader('Allow', 'GET, POST');
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $action */
    private function withCsrf(ServerRequestInterface $request, Closure $action): ResponseInterface
    {
        if ($this->csrfMiddleware === null) {
            return ($action)($request);
        }
        return $this->csrfMiddleware->process($request, new class ($action) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $act) {}
            public function handle(ServerRequestInterface $req): ResponseInterface { return ($this->act)($req); }
        });
    }
}
