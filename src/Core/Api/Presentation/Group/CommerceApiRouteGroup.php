<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\SalesConversionApiController;
use App\Modules\Currencies\Presentation\Api\CurrenciesApiController;
use App\Modules\Discount\Presentation\Api\DiscountRatesApiController;
use App\Modules\Tax\Presentation\Api\TaxCalculateApiController;
use App\Modules\Tax\Presentation\Api\TaxGroupsApiController;
use App\Modules\Tax\Presentation\Api\TaxRatesApiController;
use App\Modules\Tax\Presentation\Api\TaxRulesApiController;
use App\Modules\User\PricingLookup\Presentation\Api\UserPricingLookupApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles REST API routing for Tax management, rates, groups, rules, simulation, Discounts, and Currencies.
 */
final readonly class CommerceApiRouteGroup
{
    private const string PATH_TAX_RATES = '/api/v1/tax/rates';
    private const string PATH_TAX_GROUPS = '/api/v1/tax/groups';
    private const string PATH_TAX_RULES = '/api/v1/tax/rules';
    private const string PATH_DISCOUNTS = '/api/v1/discounts';
    private const string PATH_CURRENCIES = '/api/v1/currencies';
    private const string REGEX_ID_SUFFIX = '/(\d+)$#';
    private const string ERR_INSUFFICIENT = 'Access denied: insufficient commerce permissions.';

    private ?UserPricingLookupApiController $userPricingApi;
    private ResponseFactoryInterface $factory;

    public function __construct(
        private ?TaxRatesApiController $taxRatesApi = null,
        private ?TaxGroupsApiController $taxGroupsApi = null,
        private ?TaxRulesApiController $taxRulesApi = null,
        private ?TaxCalculateApiController $taxCalculateApi = null,
        private ?DiscountRatesApiController $discountsApi = null,
        private ?CurrenciesApiController $currenciesApi = null,
        ?UserPricingLookupApiController $userPricingApi = null,
        ?UserPricingLookupApiController $clientPricingApi = null,
        private ?PermissionGuard $permissionGuard = null,
        ?ResponseFactoryInterface $responseFactory = null,
        private ?SalesConversionApiController $salesConversionApi = null,
    ) {
        $this->userPricingApi = $userPricingApi ?? $clientPricingApi;
        $this->factory = $responseFactory ?? new Psr17Factory();
    }

    /**
     * Routes commerce requests with centralized fail-closed CBAC authorization.
     */
    public function route(
        string $path,
        ServerRequestInterface $req,
        ?PermissionContext $ctx = null
    ): ?ResponseInterface {
        $targetModule = $this->resolveCommerceModule($path);
        if ($targetModule === null) {
            return null;
        }

        $denied = $this->authorizeCommerceRequest($path, $req->getMethod(), $targetModule, $ctx);
        if ($denied !== null) {
            return $denied;
        }

        return $this->routeClientPricingEndpoints($path, $req)
            ?? $this->routeTaxEndpoints($path, $req)
            ?? $this->dispatchStandardCrudRoute($path, $req, self::PATH_DISCOUNTS, $this->discountsApi, true)
            ?? $this->routeCurrencyEndpoints($path, $req)
            ?? $this->routeSalesConversionEndpoints($path, $req, $ctx);
    }

    private function resolveCommerceModule(string $path): ?string
    {
        return match (true) {
            str_starts_with($path, '/api/v1/user/pricing/') => 'pricing_lookup',
            str_starts_with($path, '/api/v1/tax/')          => 'taxes',
            str_starts_with($path, self::PATH_DISCOUNTS)    => 'discounts',
            str_starts_with($path, self::PATH_CURRENCIES)   => 'currencies',
            str_starts_with($path, '/api/v1/inquiries/')    => 'inquiries',
            str_starts_with($path, '/api/v1/carts/')        => 'carts',
            default                                         => null,
        };
    }

    private function authorizeCommerceRequest(
        string $path,
        string $method,
        string $targetModule,
        ?PermissionContext $ctx
    ): ?ResponseInterface {
        if ($ctx === null || !$ctx->isAuthenticated() || $this->permissionGuard === null) {
            return $this->jsonForbidden('Access denied: authentication context and permission guard required.');
        }
        $isReadOrCalc = $method === 'GET'
            || $path === '/api/v1/tax/calculate'
            || $path === '/api/v1/tax/simulate';
        if ($isReadOrCalc) {
            $readAllowed = $this->permissionGuard->canView($ctx, $targetModule)
                || $this->permissionGuard->canTool($ctx, $targetModule);

            return $readAllowed ? null : $this->jsonForbidden(self::ERR_INSUFFICIENT);
        }

        $action = match ($method) {
            'DELETE' => 'delete',
            'POST'   => 'create',
            default  => 'edit',
        };
        $allowed = $this->permissionGuard->canAction($ctx, $action, $targetModule)
            || ($method !== 'DELETE' && $this->permissionGuard->canAction($ctx, 'edit', $targetModule))
            || $this->permissionGuard->canTool($ctx, $targetModule)
            || $this->permissionGuard->canTool($ctx, 'system_settings');

        return $allowed ? null : $this->jsonForbidden(self::ERR_INSUFFICIENT);
    }

    private function jsonForbidden(string $error): ResponseInterface
    {
        $res = $this->factory->createResponse(403)->withHeader('Content-Type', 'application/json; charset=UTF-8');
        $res->getBody()->write((string) json_encode(['success' => false, 'error' => $error], JSON_THROW_ON_ERROR));

        return $res;
    }

    private function routeClientPricingEndpoints(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        if ($this->userPricingApi === null || $req->getMethod() !== 'GET') {
            return null;
        }

        return match ($path) {
            '/api/v1/user/pricing/taxes'     => $this->userPricingApi->getActiveTaxes($req),
            '/api/v1/user/pricing/discounts' => $this->userPricingApi->getActiveDiscounts($req),
            default                            => null,
        };
    }

    private function routeTaxEndpoints(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        return $this->dispatchStandardCrudRoute($path, $req, self::PATH_TAX_RATES, $this->taxRatesApi, false)
            ?? $this->dispatchStandardCrudRoute($path, $req, self::PATH_TAX_GROUPS, $this->taxGroupsApi, false)
            ?? $this->dispatchStandardCrudRoute($path, $req, self::PATH_TAX_RULES, $this->taxRulesApi, false)
            ?? $this->handleTaxCalcRoute($path, $req);
    }

    private function dispatchStandardCrudRoute(
        string $path,
        ServerRequestInterface $req,
        string $basePath,
        TaxRatesApiController|TaxGroupsApiController|TaxRulesApiController|DiscountRatesApiController|null $api,
        bool $allowPatch,
    ): ?ResponseInterface {
        if ($api === null || !str_starts_with($path, $basePath)) {
            return null;
        }
        if ($path === $basePath) {
            return match ($req->getMethod()) {
                'GET'   => $api->list($req),
                'POST'  => $api->create($req),
                default => null,
            };
        }
        $matched = preg_match('#^' . preg_quote($basePath, '#') . self::REGEX_ID_SUFFIX, $path, $m) === 1;

        return $matched
            ? $this->dispatchStandardCrudIdRoute($req->withAttribute('id', (int) $m[1]), $api, $allowPatch)
            : null;
    }

    private function dispatchStandardCrudIdRoute(
        ServerRequestInterface $reqWithId,
        TaxRatesApiController|TaxGroupsApiController|TaxRulesApiController|DiscountRatesApiController $api,
        bool $allowPatch,
    ): ?ResponseInterface {
        return match ($reqWithId->getMethod()) {
            'GET'    => $api->detail($reqWithId),
            'PUT'    => $api->update($reqWithId),
            'PATCH'  => $allowPatch ? $api->update($reqWithId) : null,
            'DELETE' => $api->delete($reqWithId),
            default  => null,
        };
    }

    private function handleTaxCalcRoute(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        if ($this->taxCalculateApi === null || $req->getMethod() !== 'POST') {
            return null;
        }

        return match ($path) {
            '/api/v1/tax/calculate' => $this->taxCalculateApi->calculate($req),
            '/api/v1/tax/simulate'  => $this->taxCalculateApi->simulate($req),
            default                 => null,
        };
    }

    private function routeCurrencyEndpoints(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        if (!str_starts_with($path, self::PATH_CURRENCIES) || $this->currenciesApi === null) {
            return null;
        }

        $method = $req->getMethod();
        if ($path === self::PATH_CURRENCIES) {
            return match ($method) {
                'GET'   => $this->currenciesApi->list($req),
                'POST'  => $this->currenciesApi->create($req),
                default => null,
            };
        }

        return $this->routeCurrencySpecialEndpoints($path, $req, $method);
    }

    private function routeCurrencySpecialEndpoints(
        string $path,
        ServerRequestInterface $req,
        string $method
    ): ?ResponseInterface {
        if ($path === '/api/v1/currencies/sync' && $method === 'POST') {
            return $this->currenciesApi?->sync($req);
        }

        if ($path === '/api/v1/currencies/history' && $method === 'GET') {
            return $this->currenciesApi?->history($req);
        }

        return $this->routeCurrencyCodeEndpoints($path, $req, $method);
    }

    private function routeCurrencyCodeEndpoints(
        string $path,
        ServerRequestInterface $req,
        string $method
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/currencies/([A-Za-z]{3})/(rate|base|status|history)$#', $path, $m)) {
            $withCode = $req->withAttribute('code', $m[1]);

            return match ($m[2] . ':' . $method) {
                'rate:POST'    => $this->currenciesApi?->updateRate($withCode),
                'base:POST'    => $this->currenciesApi?->setBase($withCode),
                'status:PATCH' => $this->currenciesApi?->updateStatus($withCode),
                'history:GET'  => $this->currenciesApi?->history($withCode),
                default        => null,
            };
        }

        return $this->routeCurrencyCodeCrud($path, $req, $method);
    }

    private function routeCurrencyCodeCrud(
        string $path,
        ServerRequestInterface $req,
        string $method
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/currencies/([A-Za-z]{3})$#', $path, $m)) {
            $withCode = $req->withAttribute('code', $m[1]);
            return match ($method) {
                'GET'    => $this->currenciesApi?->detail($withCode),
                'PUT'    => $this->currenciesApi?->update($withCode),
                'DELETE' => $this->currenciesApi?->delete($withCode),
                default  => null,
            };
        }

        return null;
    }

    private function routeSalesConversionEndpoints(
        string $path,
        ServerRequestInterface $req,
        ?PermissionContext $ctx = null
    ): ?ResponseInterface {
        if ($this->salesConversionApi === null || $req->getMethod() !== 'POST') {
            return null;
        }
        $attr = $req->getAttribute('permission_context');
        $permCtx = $ctx ?? ($attr instanceof PermissionContext ? $attr : null);
        if (preg_match('#^/api/v1/inquiries/(\d+)/convert-to-opportunity$#', $path, $m)) {
            return $this->salesConversionApi->convertInquiryToOpportunity($req, (int) $m[1], $permCtx);
        }
        $cartRx = '#^/api/v1/carts/(\d+)/convert/(opportunity|opportunities|quote|quotes|order|orders)$#';

        return preg_match($cartRx, $path, $m)
            ? $this->salesConversionApi->convertCart($req, (int) $m[1], $m[2], $permCtx)
            : null;
    }
}
