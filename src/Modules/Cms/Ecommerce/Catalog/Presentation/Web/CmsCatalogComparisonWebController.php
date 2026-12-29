<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Catalog\Application\DTO\CmsCompareToggleDto;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogListingEnricher;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsOmnibusPriceService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsProductComparisonService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Web controller serving the side-by-side Product Comparison page (`/cms/compare`)
 * and cookie/JSON toggle endpoint (`POST /shop/compare/toggle`).
 */
final readonly class CmsCatalogComparisonWebController
{
    use ApiResponseTrait;

    private const string COOKIE_COMPARE = 'shop_compare_ids';

    public function __construct(
        private CmsProductComparisonService $comparisonService,
        private CmsCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?CmsCartService $cartService = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?CmsCustomerAccountService $customerService = null,
        private ?CmsCatalogListingEnricher $listingEnricher = null,
        private ?CmsOmnibusPriceService $omnibusService = null
    ) {
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $rawIds = isset($query['ids'])
            ? (string) $query['ids']
            : (string) ($request->getCookieParams()[self::COOKIE_COMPARE] ?? '');
        $ids = CmsProductComparisonService::parseIds($rawIds);
        $visitorCtx = CmsWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
        $matrix = $this->comparisonService->buildComparisonMatrix($ids, $visitorCtx);
        $cart = CmsWebContextHelper::resolveActiveCart(
            $request,
            $this->cartService,
            $this->sessionManager,
            $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;

        $params = [
            'page_title'       => CmsWebContextHelper::translateLabel(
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
                new \App\Core\Security\Tier\Policy\CmsViewAccessPolicy(),
                $visitorCtx
            ),
            'customer'         => CmsWebContextHelper::resolveCustomer(
                $request,
                $this->sessionManager,
                $this->session,
                $this->customerService
            ),
            'shop_theme_mode'  => CmsThemeModeResolver::resolveThemeMode($request),
            'current_path'     => $request->getUri()->getPath(),
        ];
        if ($this->listingEnricher !== null) {
            $params = $this->listingEnricher->enrichViewParams($params, $this->omnibusService, $this->catalogService);
        }

        return CmsWebContextHelper::createHtmlResponse(
            $this->responseFactory,
            $this->twig->render('cms/compare.twig', $params)
        );
    }

    public function toggle(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->responseFactory->createResponse(405)->withHeader('Allow', 'POST');
        }
        $validated = (new RequestValidationService())->validateRequest($request, CmsCompareToggleDto::class);
        /** @var CmsCompareToggleDto|null $dto */
        $dto = $validated->dto;
        $productId = $dto !== null ? $dto->productId : 0;
        $clearAll = $dto !== null && filter_var($dto->clear, FILTER_VALIDATE_BOOL);
        $current = CmsProductComparisonService::parseIds(
            (string) ($request->getCookieParams()[self::COOKIE_COMPARE] ?? '')
        );
        $visitorCtx = CmsWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
        $policy = new \App\Core\Security\Tier\Policy\CmsViewAccessPolicy();
        $isRemoving = in_array($productId, $current, true);
        if (!$clearAll && !$isRemoving && $productId > 0
            && !$this->catalogService->isProductVisibleToVisitor($productId, $policy, $visitorCtx)
        ) {
            $toggled = $current;
        } else {
            $toggled = $clearAll ? [] : CmsProductComparisonService::toggleId($current, $productId);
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
        $target = $updated !== [] ? '/cms/compare?ids=' . $cookieValue : '/cms/compare';

        if ($this->wantsJsonResponse($request)) {
            $items = CmsCatalogListingEnricher::buildCompareTrayItems(
                $updated,
                [],
                $this->catalogService,
                $visitorCtx
            );

            return $this->buildJsonResponse($this->responseFactory, [
                'ok'          => true,
                'ids'         => $updated,
                'count'       => count($updated),
                'max'         => CmsProductComparisonService::MAX_COMPARE_ITEMS,
                'compare_url' => $target,
                'items'       => $items,
            ])->withHeader('Set-Cookie', $setCookie);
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
