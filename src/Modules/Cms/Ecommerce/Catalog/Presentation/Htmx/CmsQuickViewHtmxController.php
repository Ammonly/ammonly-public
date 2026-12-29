<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsOmnibusPriceService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use App\Shared\Infrastructure\Http\HtmxTriggerResponder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * HTMX partial controller serving accessible Quick-View product modals (`GET /shop/p/{slug}/quick-view`)
 * while strictly enforcing `CmsViewAccessPolicy` and EU Omnibus 30-day lowest price disclosure.
 *
 * @package App\Modules\Cms\Ecommerce\Catalog\Presentation\Htmx
 */
final readonly class CmsQuickViewHtmxController
{
    private CmsViewAccessPolicy $viewAccessPolicy;

    public function __construct(
        private CmsCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?CmsOmnibusPriceService $omnibusService = null,
        ?CmsViewAccessPolicy $viewAccessPolicy = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null
    ) {
        $this->viewAccessPolicy = $viewAccessPolicy ?? new CmsViewAccessPolicy();
    }

    public function quickView(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $cleanSlug = trim($slug);
        if ($cleanSlug === '') {
            return $this->responseFactory->createResponse(404);
        }

        $product = $this->catalogService->getProductBySlug($cleanSlug);
        $visitorCtx = CmsWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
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
        $html = $this->twig->render('cms/partials/_quick_view_modal.twig', [
            'product'     => $product,
            'omnibus'     => $omnibusMap[$product->id] ?? null,
            'current_url' => '/cms/p/' . rawurlencode($product->slug),
        ]);

        return HtmxTriggerResponder::withTriggers(
            CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200),
            ['shopQuickViewLoaded' => ['slug' => $product->slug]]
        );
    }
}
