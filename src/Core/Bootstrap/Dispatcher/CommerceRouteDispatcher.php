<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Currencies\Presentation\Web\CurrenciesWebController;
use App\Modules\DataMapping\Presentation\Htmx\DataMappingHtmxController;
use App\Modules\DataMapping\Presentation\Web\DataMappingWebController;
use App\Modules\Discount\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Discount\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Inventory\Presentation\Htmx\InventoryItemsHtmxController;
use App\Modules\Inventory\Presentation\Htmx\InventorySettingsHtmxController;
use App\Modules\Inventory\Presentation\Web\InventorySettingsWebController;
use App\Modules\Quotes\Presentation\Web\QuoteConversionWebController;
use App\Modules\Tax\Presentation\Htmx\TaxHtmxController;
use App\Modules\Tax\Presentation\Web\TaxSettingsWebController;
use App\Modules\User\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Modular route dispatcher for Commerce subsystem:
 * Taxes, Discounts, Inventory Fields & Items, Data Mapping, Quote conversion, and Currencies.
 */
final readonly class CommerceRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private CommerceHtmxRouteDispatcher $htmxDispatcher;

    public function __construct(
        private ?TaxSettingsWebController $taxWebController,
        ?TaxHtmxController $taxHtmxController,
        private ?DiscountSettingsWebController $discountWebController,
        ?DiscountHtmxController $discountHtmxController,
        private ?InventorySettingsWebController $inventoryWebController,
        ?InventorySettingsHtmxController $inventoryFieldsHtmxController,
        ?InventoryItemsHtmxController $inventoryItemsHtmxController,
        private ?DataMappingWebController $dataMappingWebController,
        ?DataMappingHtmxController $dataMappingHtmxController,
        private ?QuoteConversionWebController $quoteConversionWebController,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private Psr17Factory $psr17Factory,
        private ?CurrenciesWebController $currenciesWebController = null,
        ?CommerceHtmxRouteDispatcher $htmxDispatcher = null,
        private ?CsrfMiddleware $csrfMiddleware = null
    ) {
        $this->htmxDispatcher = $htmxDispatcher ?? new CommerceHtmxRouteDispatcher(
            $taxHtmxController,
            $discountHtmxController,
            $inventoryFieldsHtmxController,
            $inventoryItemsHtmxController,
            $dataMappingHtmxController,
            $authMiddleware,
            $psr17Factory,
            $csrfMiddleware
        );
    }

    public function canDispatch(string $path): bool
    {
        return $path === '/settings/tax'
            || $path === '/settings/discount'
            || $path === '/settings/data-mapping'
            || $path === '/settings/currencies'
            || $path === '/settings/currencies/add'
            || $path === '/settings/currencies/delete'
            || $path === '/tools/currencies'
            || $this->htmxDispatcher->canDispatch($path)
            || (bool) preg_match('#^/settings/modules/(\d+)/inventory-fields$#', $path)
            || (bool) preg_match('#^/quotes/(\d+)/convert-to-order$#', $path);
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->htmxDispatcher->canDispatch($path)) {
            return $this->htmxDispatcher->dispatch($path, $request);
        }
        if (preg_match('#^/quotes/(\d+)/convert-to-order$#', $path, $m) === 1) {
            return $this->dispatchQuoteConversionRoute((int) $m[1], $request);
        }

        return ActiveTierRequestResolver::resolve($request)->isPanel()
            ? match (true) {
                $path === '/settings/tax' => $this->dispatchTaxWebRoute($request),
                $path === '/settings/discount' => $this->dispatchDiscountWebRoute($request),
                $path === '/settings/data-mapping' => $this->dispatchDataMappingWebRoute($request),
                $path === '/settings/currencies' || $path === '/tools/currencies' =>
                    $this->dispatchCurrenciesWebRoute($request),
                $path === '/settings/currencies/add' =>
                    $this->dispatchCurrenciesAddRoute($request),
                $path === '/settings/currencies/delete' =>
                    $this->dispatchCurrenciesDeleteRoute($request),
                (bool) preg_match('#^/settings/modules/(\d+)/inventory-fields$#', $path, $m) =>
                    $this->dispatchInventoryFieldsWebRoute((int) $m[1], $request),
                default => null,
            }
            : $this->psr17Factory->createResponse(403);
    }

    private function dispatchTaxWebRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->taxWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->taxWebController) implements RequestHandlerInterface {
                public function __construct(private TaxSettingsWebController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->index();
                }
            }
        );
    }

    private function dispatchDiscountWebRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->discountWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->discountWebController) implements RequestHandlerInterface {
                public function __construct(private DiscountSettingsWebController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->index();
                }
            }
        );
    }

    private function dispatchDataMappingWebRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->dataMappingWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->dataMappingWebController) implements RequestHandlerInterface {
                public function __construct(private DataMappingWebController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->index();
                }
            }
        );
    }

    private function dispatchInventoryFieldsWebRoute(int $moduleId, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->inventoryWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->inventoryWebController, $moduleId) implements RequestHandlerInterface {
                public function __construct(
                    private InventorySettingsWebController $controller,
                    private int $moduleId
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->index($req, $this->moduleId);
                }
            }
        );
    }

    private function dispatchQuoteConversionRoute(int $quoteId, ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        if ($this->quoteConversionWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->processWithCsrfAndAuth(
            $request,
            new class($this->quoteConversionWebController, $quoteId) implements RequestHandlerInterface {
                public function __construct(
                    private QuoteConversionWebController $controller,
                    private int $quoteId
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->convert($req, $this->quoteId);
                }
            }
        );
    }

    private function dispatchCurrenciesWebRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->currenciesWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->currenciesWebController) implements RequestHandlerInterface {
                public function __construct(private CurrenciesWebController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->index($req);
                }
            }
        );
    }

    private function dispatchCurrenciesAddRoute(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        if ($this->currenciesWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->processWithCsrfAndAuth(
            $request,
            new class($this->currenciesWebController) implements RequestHandlerInterface {
                public function __construct(private CurrenciesWebController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->add($req);
                }
            }
        );
    }

    private function dispatchCurrenciesDeleteRoute(ServerRequestInterface $request): ResponseInterface
    {
        if (!in_array(strtoupper($request->getMethod()), ['POST', 'DELETE'], true)) {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST, DELETE');
        }

        if ($this->currenciesWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->processWithCsrfAndAuth(
            $request,
            new class($this->currenciesWebController) implements RequestHandlerInterface {
                public function __construct(private CurrenciesWebController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->delete($req);
                }
            }
        );
    }

    private function processWithCsrfAndAuth(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $authProtected = new class($this->authMiddleware, $handler) implements RequestHandlerInterface {
            public function __construct(
                private AuthenticatedOnlyMiddleware $authMiddleware,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->authMiddleware->process($req, $this->next);
            }
        };

        if ($this->csrfMiddleware !== null) {
            return $this->csrfMiddleware->process($request, $authProtected);
        }

        if (!in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $this->psr17Factory->createResponse(403);
        }

        return $authProtected->handle($request);
    }
}
