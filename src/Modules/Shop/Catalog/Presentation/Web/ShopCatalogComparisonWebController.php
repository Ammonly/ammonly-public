<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\DTO\ShopCompareToggleDto;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogListingEnricher;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopOmnibusPriceService;
use App\Modules\Shop\Catalog\Application\Service\ShopProductComparisonService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Web controller serving the side-by-side Product Comparison page (`/shop/compare`)
 * and cookie/JSON toggle endpoint (`POST /shop/compare/toggle`).
 */
final readonly class ShopCatalogComparisonWebController
{
    private const string COOKIE_COMPARE = 'shop_compare_ids';

    public function __construct(
        private ShopProductComparisonService $comparisonService,
        private ShopCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?ShopCartService $cartService = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?ShopCustomerAccountService $customerService = null,
        private ?ShopCatalogListingEnricher $listingEnricher = null,
        private ?ShopOmnibusPriceService $omnibusService = null
    ) {
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $rawIds = isset($query['ids'])
            ? (string) $query['ids']
            : (string) ($request->getCookieParams()[self::COOKIE_COMPARE] ?? '');
        $ids = ShopProductComparisonService::parseIds($rawIds);
        $visitorCtx = StorefrontWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
        $matrix = $this->comparisonService->buildComparisonMatrix($ids, $visitorCtx);
        $cart = StorefrontWebContextHelper::resolveActiveCart(
            $request,
            $this->cartService,
            $this->sessionManager,
            $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;

        $params = [
            'page_title'       => StorefrontWebContextHelper::translateLabel(
                $this->twig,
                'compare_page_title',
                'Product Comparison'
            ),
            'products'         => $matrix['products'],
            'attribute_rows'   => $matrix['attribute_rows'],
            'compare_count'    => count($matrix['products']),
            'compare_ids'      => $ids,
            'mini_cart'        => $cart,
            'cart_count'       => $cnt,
            'cart_items_count' => $cnt,
            'categories'       => $this->catalogService->filterAccessibleCategories(
                $this->catalogService->getAllCategories(),
                new \App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy(),
                $visitorCtx
            ),
            'customer'         => StorefrontWebContextHelper::resolveCustomer(
                $request,
                $this->sessionManager,
                $this->session,
                $this->customerService
            ),
            'shop_theme_mode'  => StorefrontThemeModeResolver::resolveThemeMode($request),
            'current_path'     => $request->getUri()->getPath(),
        ];
        if ($this->listingEnricher !== null) {
            $params = $this->listingEnricher->enrichViewParams($params, $this->omnibusService, $this->catalogService);
        }

        return StorefrontWebContextHelper::createHtmlResponse(
            $this->responseFactory,
            $this->twig->render('shop/compare.twig', $params)
        );
    }

    public function toggle(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->responseFactory->createResponse(405)->withHeader('Allow', 'POST');
        }
        $validated = (new RequestValidationService())->validateRequest($request, ShopCompareToggleDto::class);
        /** @var ShopCompareToggleDto|null $dto */
        $dto = $validated->dto;
        $productId = $dto !== null ? $dto->productId : 0;
        $clearAll = $dto !== null && filter_var($dto->clear, FILTER_VALIDATE_BOOL);
        $current = ShopProductComparisonService::parseIds(
            (string) ($request->getCookieParams()[self::COOKIE_COMPARE] ?? '')
        );
        $visitorCtx = StorefrontWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
        $policy = new \App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy();
        $isRemoving = in_array($productId, $current, true);
        if (!$clearAll && !$isRemoving && $productId > 0
            && !$this->catalogService->isProductVisibleToVisitor($productId, $policy, $visitorCtx)
        ) {
            $toggled = $current;
        } else {
            $toggled = $clearAll ? [] : ShopProductComparisonService::toggleId($current, $productId);
        }
        $updated = array_values(array_filter(
            $toggled,
            fn(int $cid): bool => $this->catalogService->isProductVisibleToVisitor($cid, $policy, $visitorCtx)
        ));
        $cookieValue = implode(',', $updated);
        $isHttps = \App\Core\Security\Http\ClientIpResolver::isHttps($request);
        $setCookie = sprintf(
            '%s=%s; Path=/; Max-Age=604800; HttpOnly; SameSite=Lax%s',
            self::COOKIE_COMPARE,
            rawurlencode($cookieValue),
            $isHttps ? '; Secure' : ''
        );
        $target = $updated !== [] ? '/shop/compare?ids=' . $cookieValue : '/shop/compare';

        if ($this->wantsJsonResponse($request)) {
            $items = ShopCatalogListingEnricher::buildCompareTrayItems(
                $updated,
                [],
                $this->catalogService,
                $visitorCtx
            );
            $payload = (string) json_encode([
                'ok'          => true,
                'ids'         => $updated,
                'count'       => count($updated),
                'max'         => ShopProductComparisonService::MAX_COMPARE_ITEMS,
                'compare_url' => $target,
                'items'       => $items,
            ]);
            $res = $this->responseFactory->createResponse(200)
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withHeader('Set-Cookie', $setCookie);
            $res->getBody()->write($payload);

            return $res;
        }

        return $this->responseFactory->createResponse(302)
            ->withHeader('Set-Cookie', $setCookie)
            ->withHeader('Location', $target);
    }

    private function wantsJsonResponse(ServerRequestInterface $request): bool
    {
        return str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json')
            || strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest';
    }
}
