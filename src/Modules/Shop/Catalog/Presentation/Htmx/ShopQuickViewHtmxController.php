<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopOmnibusPriceService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * HTMX partial controller serving accessible Quick-View product modals (`GET /shop/p/{slug}/quick-view`)
 * while strictly enforcing `StorefrontViewAccessPolicy` and EU Omnibus 30-day lowest price disclosure.
 *
 * @package App\Modules\Shop\Catalog\Presentation\Htmx
 */
final readonly class ShopQuickViewHtmxController
{
    private StorefrontViewAccessPolicy $viewAccessPolicy;

    public function __construct(
        private ShopCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?ShopOmnibusPriceService $omnibusService = null,
        ?StorefrontViewAccessPolicy $viewAccessPolicy = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null
    ) {
        $this->viewAccessPolicy = $viewAccessPolicy ?? new StorefrontViewAccessPolicy();
    }

    public function quickView(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $cleanSlug = trim($slug);
        if ($cleanSlug === '') {
            return $this->responseFactory->createResponse(404);
        }

        $product = $this->catalogService->getProductBySlug($cleanSlug);
        $visitorCtx = StorefrontWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
        $allCategories = $this->catalogService->getAllCategories();
        if (
            $product === null
            || !$this->catalogService->isCategoryIdAccessible(
                $product->categoryId,
                $allCategories,
                $this->viewAccessPolicy,
                $visitorCtx
            )
        ) {
            return $this->responseFactory->createResponse(404);
        }

        $omnibusMap = $this->omnibusService !== null
            ? $this->omnibusService->resolveBatchForProductLists([$product])
            : [];
        $html = $this->twig->render('shop/partials/_quick_view_modal.twig', [
            'product'     => $product,
            'omnibus'     => $omnibusMap[$product->id] ?? null,
            'current_url' => '/shop/p/' . rawurlencode($product->slug),
        ]);

        return StorefrontWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200)
            ->withHeader('HX-Trigger', (string) json_encode(['shopQuickViewLoaded' => ['slug' => $product->slug]]));
    }
}
