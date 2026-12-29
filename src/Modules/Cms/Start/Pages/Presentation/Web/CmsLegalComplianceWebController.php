<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Storefront statutory compliance controller:
 * - European Accessibility Act WCAG 2.2 AA/AAA Accessibility Statement (`/cms/accessibility-statement`).
 */
final readonly class CmsLegalComplianceWebController
{
    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?CmsConfigService $configService = null,
        private ?CmsCatalogService $catalogService = null,
        private ?CmsCartService $cartService = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null,
        private ?CmsCustomerAccountService $customerService = null
    ) {
    }

    public function accessibilityStatement(ServerRequestInterface $request): ResponseInterface
    {
        $locale = CmsWebContextHelper::resolveShopLocale($request);
        $html = $this->twig->render('cms/legal/accessibility_statement.twig', array_merge(
            $this->buildBaseContext($request),
            [
                'page_title'        => CmsWebContextHelper::translateLabel(
                    $this->twig, 'accessibility_statement_title', 'Accessibility Statement (WCAG 2.2)'
                ),
                'storefront_config' => $this->configService?->toTwigArray($locale) ?? [],
            ]
        ));

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html);
    }

    private function resolveCustomer(ServerRequestInterface $request): mixed
    {
        return CmsWebContextHelper::resolveCustomer(
            $request, $this->sessionManager, $this->session, $this->customerService
        );
    }

    /** @return array<string, mixed> */
    private function buildBaseContext(ServerRequestInterface $request): array
    {
        $cart = CmsWebContextHelper::resolveActiveCart(
            $request, $this->cartService, $this->sessionManager, $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;

        return [
            'mini_cart'        => $cart,
            'cart_count'       => $cnt,
            'cart_items_count' => $cnt,
            'customer'         => $this->resolveCustomer($request),
            'categories'       => $this->catalogService?->getAllCategories() ?? [],
            'shop_theme_mode'  => CmsThemeModeResolver::resolveThemeMode($request),
            'current_path'     => $request->getUri()->getPath(),
        ];
    }
}
