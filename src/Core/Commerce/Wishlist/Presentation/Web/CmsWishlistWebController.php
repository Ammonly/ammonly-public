<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Wishlist\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Commerce\Cart\Application\Service\CmsCartService;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogListingEnricher;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Application\Service\CmsOmnibusPriceService;
use App\Core\Commerce\Catalog\Domain\Model\Product;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Content\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Core\Commerce\Wishlist\Application\Service\CmsWishlistService;
use App\Core\Commerce\Wishlist\Domain\Model\CmsWishlistItem;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Storefront Web controller rendering the authenticated customer's Wishlist (`/cms/account/wishlist`).
 *
 * Delegates all persistence strictly to `CmsWishlistService` (zero direct database or repository injection).
 *
 * @package App\Core\Commerce\Wishlist\Presentation\Web
 */
final readonly class CmsWishlistWebController
{
    private const string ROUTE_LOGIN_RETURN = '/cms/login?return_url=%2Fshop%2Faccount%2Fwishlist';
    private const string TEMPLATE_WISHLIST = 'cms/account/wishlist.twig';

    public function __construct(
        private CmsWishlistService $wishlistService,
        private CmsCustomerAccountService $customerService,
        private CmsCatalogService $catalogService,
        private CmsCartService $cartService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private CmsCustomerSessionManager $sessionManager = new CmsCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private ?CmsOmnibusPriceService $omnibusService = null,
        private ?CmsCatalogListingEnricher $listingEnricher = null,
    ) {
    }

    /**
     * GET /shop/account/wishlist
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->responseFactory->createResponse(302)->withHeader('Location', self::ROUTE_LOGIN_RETURN);
        }

        $customer = $this->customerService->getCustomer($customerId);
        $wishlistItems = $this->wishlistService->listForCustomer($customerId);
        $products = [];
        $productIds = [];
        foreach ($wishlistItems as $item) {
            if ($item instanceof CmsWishlistItem && $item->product instanceof Product) {
                $products[] = $item->product;
                $productIds[] = $item->product->id;
            }
        }
        $productIds = array_values(array_unique($productIds));

        $omnibusMap = $this->resolveOmnibusMap($products);
        $enrichment = $this->resolveListingEnrichment($products, $omnibusMap);

        $sessionToken = (string) (($request->getCookieParams())['ammonly_cart_id'] ?? '');
        $cartCount = $this->cartService->getCartItemCount($sessionToken, $customerId);
        $categories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            new \App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy(),
            \App\Core\Content\Settings\Presentation\Service\CmsWebContextHelper::buildVisitorContext(
                $request, $this->sessionManager, $this->session, $customer
            )
        );

        $html = $this->twig->render(self::TEMPLATE_WISHLIST, [
            'customer'             => $customer,
            'wishlist_items'       => $wishlistItems,
            'products'             => $products,
            'wishlist_product_ids' => $productIds,
            'wishlist_count'       => count($productIds),
            'omnibus_map'          => $omnibusMap,
            'listing_meta_map'     => $enrichment['listing_meta_map'],
            'ratings_map'          => $enrichment['ratings_map'],
            'cart_items_count'     => $cartCount,
            'cart_count'           => $cartCount,
            'categories'           => $categories,
            'shop_theme_mode'      => CmsThemeModeResolver::resolveThemeMode($request),
            'current_path'         => $request->getUri()->getPath(),
            'active_tab'           => 'wishlist',
            'active_nav'           => 'wishlist',
        ]);

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * @param list<Product> $products
     * @return array<int, \App\Core\Commerce\Catalog\Application\DTO\CmsOmnibusPriceDto>
     */
    private function resolveOmnibusMap(array $products): array
    {
        if ($this->omnibusService === null || $products === []) {
            return [];
        }

        $map = [];
        foreach ($products as $prod) {
            $map[$prod->id] = $this->omnibusService->resolveOmnibusPrice(
                $prod->id,
                null,
                $prod->salesPriceGross,
                null,
                $prod->currency
            );
        }

        return $map;
    }

    /**
     * @param list<Product> $products
     * @param array<int, \App\Core\Commerce\Catalog\Application\DTO\CmsOmnibusPriceDto> $omnibusMap
     * @return array{listing_meta_map: array<int, mixed>, ratings_map: array<int, mixed>}
     */
    private function resolveListingEnrichment(array $products, array $omnibusMap): array
    {
        if ($this->listingEnricher === null || $products === []) {
            return ['listing_meta_map' => [], 'ratings_map' => []];
        }

        $enriched = $this->listingEnricher->enrichProductLists($omnibusMap, null, $products);

        return [
            'listing_meta_map' => $enriched['listing_meta_map'],
            'ratings_map'      => $enriched['ratings_map'],
        ];
    }
}
