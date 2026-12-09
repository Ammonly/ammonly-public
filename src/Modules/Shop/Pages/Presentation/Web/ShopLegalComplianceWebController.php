<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Storefront statutory compliance controller:
 * - European Accessibility Act WCAG 2.2 AA/AAA Accessibility Statement (`/shop/accessibility-statement`).
 */
final readonly class ShopLegalComplianceWebController
{
    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?StorefrontConfigService $configService = null,
        private ?ShopCatalogService $catalogService = null,
        private ?ShopCartService $cartService = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?ShopCustomerAccountService $customerService = null
    ) {
    }

    public function accessibilityStatement(ServerRequestInterface $request): ResponseInterface
    {
        $locale = StorefrontWebContextHelper::resolveShopLocale($request);
        $html = $this->twig->render('shop/legal/accessibility_statement.twig', array_merge(
            $this->buildBaseContext($request),
            [
                'page_title'        => StorefrontWebContextHelper::translateLabel(
                    $this->twig, 'accessibility_statement_title', 'Accessibility Statement (WCAG 2.2)'
                ),
                'storefront_config' => $this->configService?->toTwigArray($locale) ?? [],
            ]
        ));

        return StorefrontWebContextHelper::createHtmlResponse($this->responseFactory, $html);
    }

    private function resolveCustomer(ServerRequestInterface $request): mixed
    {
        return StorefrontWebContextHelper::resolveCustomer(
            $request, $this->sessionManager, $this->session, $this->customerService
        );
    }

    /** @return array<string, mixed> */
    private function buildBaseContext(ServerRequestInterface $request): array
    {
        $cart = StorefrontWebContextHelper::resolveActiveCart(
            $request, $this->cartService, $this->sessionManager, $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;

        return [
            'mini_cart'        => $cart,
            'cart_count'       => $cnt,
            'cart_items_count' => $cnt,
            'customer'         => $this->resolveCustomer($request),
            'categories'       => $this->catalogService?->getAllCategories() ?? [],
            'shop_theme_mode'  => StorefrontThemeModeResolver::resolveThemeMode($request),
            'current_path'     => $request->getUri()->getPath(),
        ];
    }
}
