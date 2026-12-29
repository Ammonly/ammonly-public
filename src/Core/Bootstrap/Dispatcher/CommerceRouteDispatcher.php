<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Finance\Currencies\Presentation\Web\CurrenciesWebController;
use App\Modules\Panel\System\DataMapping\Presentation\Htmx\DataMappingHtmxController;
use App\Modules\Panel\System\DataMapping\Presentation\Web\DataMappingWebController;
use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsSettingsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Web\LineItemsSettingsWebController;
use App\Modules\Workspace\Sales\Quotes\Presentation\Web\QuoteConversionWebController;
use App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController;
use App\Modules\Panel\Finance\Taxes\Presentation\Web\TaxSettingsWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Modular route dispatcher for Commerce subsystem:
 * Taxes, Discounts, Inventory Fields & Items, Data Mapping, Quote conversion, and Currencies.
 */
final readonly class CommerceRouteDispatcher implements TierRestrictedRouteDispatcherInterface
{
    private const string QUOTE_CONVERT_RX = '#^/quotes/(\d+)/convert-to-order$#';
    private CommerceHtmxRouteDispatcher $htmxDispatcher;

    public function __construct(
        private ?TaxSettingsWebController $taxWebController,
        ?TaxHtmxController $taxHtmxController,
        private ?DiscountSettingsWebController $discountWebController,
        ?DiscountHtmxController $discountHtmxController,
        private ?LineItemsSettingsWebController $inventoryWebController,
        ?LineItemsSettingsHtmxController $inventoryFieldsHtmxController,
        ?LineItemsHtmxController $inventoryItemsHtmxController,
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
            || $path === '/settings/currencies/set-base'
            || $path === '/settings/currencies/toggle-status'
            || $path === '/settings/currencies/delete'
            || $path === '/tools/currencies'
            || $this->htmxDispatcher->canDispatch($path)
            || (bool) preg_match('#^/settings/modules/(\d+)/line-item-fields$#', $path)
            || (bool) preg_match(self::QUOTE_CONVERT_RX, $path);
    }

    public function resolveTierRequirement(string $path): ?TierRouteRequirement
    {
        if (str_starts_with($path, '/htmx/line-items/')) {
            return null;
        }
        if (preg_match(self::QUOTE_CONVERT_RX, $path) === 1) {
            return TierRouteRequirement::capability('sales_conversions');
        }

        return TierRouteRequirement::controlPlane();
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->htmxDispatcher->canDispatch($path)) {
            return $this->htmxDispatcher->dispatch($path, $request);
        }
        $reqSpec = $this->resolveTierRequirement($path);
        $activeTier = preg_match(self::QUOTE_CONVERT_RX, $path) === 1
            ? $request->getAttribute('active_tier')
            : ActiveTierRequestResolver::resolve($request);
        if (
            $reqSpec !== null
            && $activeTier instanceof AppTier
            && !$reqSpec->isSatisfiedBy($activeTier)
        ) {
            return $this->psr17Factory->createResponse(403);
        }

        return match (true) {
            $path === '/settings/tax' => $this->dispatchTaxWebRoute($request),
            $path === '/settings/discount' => $this->dispatchDiscountWebRoute($request),
            $path === '/settings/data-mapping' => $this->dispatchDataMappingWebRoute($request),
            $path === '/settings/currencies' || $path === '/tools/currencies' =>
                $this->dispatchCurrenciesWebRoute($request),
            $path === '/settings/currencies/add' =>
                $this->dispatchCurrenciesPostAction($request, 'add'),
            $path === '/settings/currencies/set-base' =>
                $this->dispatchCurrenciesPostAction($request, 'setBase'),
            $path === '/settings/currencies/toggle-status' =>
                $this->dispatchCurrenciesPostAction($request, 'toggleStatus'),
            $path === '/settings/currencies/delete' =>
                $this->dispatchCurrenciesDeleteRoute($request),
            (bool) preg_match(self::QUOTE_CONVERT_RX, $path, $m) =>
                $this->dispatchQuoteConversionRoute((int) $m[1], $request),
            (bool) preg_match('#^/settings/modules/(\d+)/line-item-fields$#', $path, $m) =>
                $this->dispatchInventoryFieldsWebRoute((int) $m[1], $request),
            default => null,
        };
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
                    return $this->controller->index($req);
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
                    return $this->controller->index($req);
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
                    return $this->controller->index($req);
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
                    private LineItemsSettingsWebController $controller,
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

    /** @param 'add'|'setBase'|'toggleStatus' $action */
    private function dispatchCurrenciesPostAction(
        ServerRequestInterface $request,
        string $action
    ): ResponseInterface {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        if ($this->currenciesWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->processWithCsrfAndAuth(
            $request,
            new class($this->currenciesWebController, $action) implements RequestHandlerInterface {
                /** @param 'add'|'setBase'|'toggleStatus' $action */
                public function __construct(
                    private CurrenciesWebController $controller,
                    private string $action
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return match ($this->action) {
                        'setBase'      => $this->controller->setBase($req),
                        'toggleStatus' => $this->controller->toggleStatus($req),
                        default        => $this->controller->add($req),
                    };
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
