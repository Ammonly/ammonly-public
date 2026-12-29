<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Security\Http\WebRouteRateLimiter;
use App\Modules\Cms\Ecommerce\Cart\Presentation\Web\CmsB2bSelfServiceWebController;
use App\Modules\Cms\Ecommerce\Cart\Presentation\Web\CmsCartExtendedWebController;
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Htmx\CmsQuickViewHtmxController;
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Web\CmsAiAndComparisonFeedWebController;
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Web\CmsCatalogComparisonWebController;
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Web\CmsCatalogPdpActionWebController;
use App\Modules\Cms\Ecommerce\Checkout\Presentation\Web\CmsOrderTrackingAndGraceWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerPortalErpWebController;
use App\Modules\Cms\Start\Pages\Presentation\Web\CmsLegalComplianceWebController;
use App\Modules\Cms\Start\Settings\Presentation\Web\CmsThemeAssetController;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Extended storefront route dispatcher for statutory compliance, comparison, PDP, Cart 2.0, B2B, and Portal 2.0.
 */
final readonly class CmsExtendedWebRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string ROUTE_STOCK_ALERT = '/stock-alert';
    private const string ROUTE_STOCK_ALERT_CONFIRM = '/stock-alert/confirm';
    private const string ROUTE_CPQ_UPLOAD = '/cpq/upload';
    private const string ROUTE_CART_GIFT_CARD = '/cart/gift-card';
    private const array CART_EXTENDED_POST = [
        self::ROUTE_CART_GIFT_CARD,
        '/cart/quick-order', '/cart/save-for-later', '/cart/move-to-cart',
    ];
    private const array TRACKING_POST = [
        '/order-tracking/update-address', '/order-tracking/add-accessory', '/checkout/lookup-nip',
    ];
    private const array B2B_POST = [
        '/b2b/rfq', '/account/quotes/accept', '/cart/share',
        '/b2b/request-approval', '/b2b/decide-approval', '/b2b/load-approved',
    ];
    private const string ROUTE_APPOINTMENTS_BOOK = '/account/appointments/book';
    private const array PORTAL_POST = [
        self::ROUTE_APPOINTMENTS_BOOK, '/account/lists/save', '/account/lists/load',
    ];

    private ?CmsThemeAssetController $themeAssetController;
    private ?CmsQuickViewHtmxController $quickViewController;
    private ?\App\Core\Theme\Presentation\Web\ThemeSwitchWebController $themeSwitchController;

    /** @param array<string, mixed> $extras */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?CmsLegalComplianceWebController $legalController = null,
        private ?MiddlewareInterface $csrfMiddleware = null,
        private ?CmsCatalogComparisonWebController $comparisonController = null,
        private ?CmsCatalogPdpActionWebController $pdpActionController = null,
        private ?CmsCartExtendedWebController $cartExtendedController = null,
        private ?CmsOrderTrackingAndGraceWebController $trackingController = null,
        private ?CmsB2bSelfServiceWebController $b2bController = null,
        private ?CmsCustomerPortalErpWebController $portalErpController = null,
        private ?CmsAiAndComparisonFeedWebController $aiFeedController = null,
        array $extras = []
    ) {
        $this->themeAssetController = ($extras['themeAsset'] ?? null) instanceof CmsThemeAssetController
            ? $extras['themeAsset'] : null;
        $this->quickViewController = ($extras['quickView'] ?? null) instanceof CmsQuickViewHtmxController
            ? $extras['quickView'] : null;
        $this->themeSwitchController = ($extras['themeSwitch'] ?? null)
            instanceof \App\Core\Theme\Presentation\Web\ThemeSwitchWebController ? $extras['themeSwitch'] : null;
    }

    public function canDispatch(string $path): bool
    {
        return str_starts_with($path, '/cart/shared/')
            || preg_match('#^/assets/theme-tokens/(?:[a-z][a-z0-9]{0,6}-)?\d+(?:-[a-f0-9]{6,32})?\.css$#', $path) === 1
            || preg_match('#^/p/[A-Za-z0-9_-]+/quick-view$#', $path) === 1
            || (str_starts_with($path, '/p/') && str_ends_with($path, '.md'))
            || preg_match(
                '#^/account/(?:orders/\d+/(?:reorder|ksef\.xml)|complaints/\d+(?:/reply)?)$#',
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
                '/compare', '/compare/toggle',
                self::ROUTE_STOCK_ALERT, self::ROUTE_STOCK_ALERT_CONFIRM, self::ROUTE_CPQ_UPLOAD,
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
            && preg_match('#^/assets/theme-tokens/((?:[a-z][a-z0-9]{0,6}-)?(\d+)(?:-([a-f0-9]{6,32}))?)\.css$#', $path,
                $m) === 1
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
            $res = $this->dispatchPortalErpPost($ctrl, $path, $req);
        }

        return $res;
    }

    private function dispatchPortalErpPost(
        CmsCustomerPortalErpWebController $ctrl,
        string $path,
        ServerRequestInterface $req
    ): ?ResponseInterface {
        if ($path === self::ROUTE_APPOINTMENTS_BOOK) {
            $throttled = WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, 'shop_portal_appt_book', 10);
            if ($throttled !== null) {
                return $throttled;
            }
        }
        $act = $this->resolvePortalPostAction($ctrl, $path);

        return $act !== null ? $this->withCsrf($req, $act) : null;
    }

    /** @return ?Closure(ServerRequestInterface): ResponseInterface */
    private function resolvePortalPostAction(CmsCustomerPortalErpWebController $ctrl, string $path): ?Closure
    {
        if (preg_match('#^/account/orders/(\d+)/reorder$#', $path, $m) === 1) {
            $oid = (int) $m[1];
            return static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->reorderOrder($r, $oid);
        }
        if (preg_match('#^/account/complaints/(\d+)/reply$#', $path, $m) === 1) {
            $cid = (int) $m[1];
            return static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->replyComplaint($r, $cid);
        }

        return in_array($path, self::PORTAL_POST, true) ? match ($path) {
            self::ROUTE_APPOINTMENTS_BOOK =>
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
        if ($method === 'GET' && ($path === '/accessibility-statement' || $path === '/deklaracja-dostepnosci')) {
            return $this->legalController?->accessibilityStatement($request);
        }

        return null;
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
        } elseif ($path === self::ROUTE_STOCK_ALERT_CONFIRM && $this->pdpActionController !== null) {
            $ctrl = $this->pdpActionController;
            $res = match ($method) {
                'GET'   => $ctrl->confirmStockAlertForm($request),
                'POST'  => WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'shop_pdp_action', 20)
                    ?? $this->withCsrf(
                        $request,
                        static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->confirmStockAlertSubmit($r)
                    ),
                default => $this->responseFactory->createResponse(405)->withHeader('Allow', 'GET, POST'),
            };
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
            self::ROUTE_CART_GIFT_CARD =>
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->redeemGiftCard($r),
            '/cart/quick-order' => static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->quickOrder($r),
            '/cart/save-for-later' =>
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->saveForLater($r),
            default => static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->moveToCart($r),
        } : null;
        $throttled = ($act !== null && $path === self::ROUTE_CART_GIFT_CARD)
            ? WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, 'shop_cart_gift_card', 10)
            : null;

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
