<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Currencies\Application\DTO\CurrencyCreateDto;
use App\Modules\Currencies\Application\DTO\CurrencyStatusUpdateDto;
use App\Modules\Currencies\Application\Service\CurrencySyncService;
use App\Modules\Currencies\Application\Service\CurrencyTierScopeResolver;
use App\Modules\Currencies\Domain\Model\Currency;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Web Controller for multi-tier Currencies & Exchange Rates management (`/settings/currencies`).
 */
final readonly class CurrenciesWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'currencies';

    private ?PermissionGuard $permissionGuard;
    private CurrencyTierScopeResolver $scopeResolver;
    private RequestValidationService $validator;

    public function __construct(
        CurrencyRepositoryInterface $currencyRepository,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?InstanceContextManagerInterface $instanceManager = null,
        private string $appProfile = 'panel',
        ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
        ?CurrencyTierScopeResolver $scopeResolver = null,
        ?RequestValidationService $validator = null,
    ) {
        $this->permissionGuard = $permissionGuard;
        $this->scopeResolver = $scopeResolver ?? new CurrencyTierScopeResolver(
            $currencyRepository,
            new CurrencySyncService(new TierExchangeRatesProviderResolver(), $currencyRepository)
        );
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $query = $request->getQueryParams();
        $explicitTier = isset($query['tier']) || isset($query['level'])
            ? (string) ($query['tier'] ?? $query['level'])
            : null;
        $scope = $this->scopeResolver->resolve($explicitTier, true);
        $currencies = $scope['repository']->findAll();
        $rateHistory = $scope['repository']->getAllRateHistory(50);

        $baseCurrency = null;
        $latestRateTable = null;
        $latestEffectiveDate = null;
        foreach ($currencies as $curr) {
            if ($curr->isBase()) {
                $baseCurrency = $curr;
            }
            if (!$curr->isBase() && $curr->getRateTableNo() !== null && $latestRateTable === null) {
                $latestRateTable = $curr->getRateTableNo();
                $latestEffectiveDate = $curr->getEffectiveDate();
            }
        }

        $html = $this->twig->render('currencies/index.twig', [
            'currencies'         => $currencies,
            'rate_history'       => $rateHistory,
            'base_currency'      => $baseCurrency,
            'base_code'          => $baseCurrency?->getCode() ?? 'EUR',
            'rate_table_no'      => $latestRateTable ?? '-',
            'effective_date'     => $latestEffectiveDate ?? '-',
            'active_integration' => $scope['integration'],
            'selected_tier'      => $scope['tier'],
            'is_panel_host'      => $scope['is_panel_host'],
            'available_tiers'    => TierRegistry::names(),
            'page_title'         => 'Currencies & Exchange Rates',
            'active_instance'    => $this->instanceManager?->getActiveInstance(),
            'app_profile'        => $this->appProfile,
        ]);

        return $this->htmlResponse($html);
    }

    public function add(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'create')) !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($request, CurrencyCreateDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof CurrencyCreateDto) {
            return $this->redirectToTier(null, false);
        }

        $scope = $this->scopeResolver->resolve($dto->tier !== '' ? $dto->tier : null, false);
        $code = strtoupper(trim($dto->code));
        if ($scope['repository']->findByCode($code) === null) {
            $symbol = trim($dto->symbol) !== '' ? trim($dto->symbol) : $code;
            $currency = new Currency(
                id: null,
                code: $code,
                name: trim($dto->name),
                symbol: $symbol,
                exchangeRate: round(max(0.00000001, $dto->exchangeRate), 8),
                rateTableNo: null,
                effectiveDate: date('Y-m-d'),
                isBase: false,
                isActive: $dto->isActive,
                sortOrder: max(0, $dto->sortOrder)
            );
            $scope['repository']->save($currency);
            if ($dto->isBase) {
                $scope['repository']->setBaseCurrency($code);
            }
        }

        return $this->redirectToTier($scope['tier'], $scope['is_panel_host']);
    }

    public function setBase(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $dto = $this->validator->validateRequest($request, CurrencyStatusUpdateDto::class)->getDto();
        $tier = $dto instanceof CurrencyStatusUpdateDto && $dto->tier !== '' ? $dto->tier : null;
        $scope = $this->scopeResolver->resolve($tier, false);
        $code = $dto instanceof CurrencyStatusUpdateDto ? strtoupper(trim($dto->code)) : '';
        if ($code !== '') {
            $scope['repository']->setBaseCurrency($code);
        }

        return $this->redirectToTier($scope['tier'], $scope['is_panel_host']);
    }

    public function toggleStatus(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $dto = $this->validator->validateRequest($request, CurrencyStatusUpdateDto::class)->getDto();
        $tier = $dto instanceof CurrencyStatusUpdateDto && $dto->tier !== '' ? $dto->tier : null;
        $scope = $this->scopeResolver->resolve($tier, false);
        $code = $dto instanceof CurrencyStatusUpdateDto ? strtoupper(trim($dto->code)) : '';
        if ($code !== '' && $dto instanceof CurrencyStatusUpdateDto) {
            $scope['repository']->updateStatus($code, $dto->isActive);
        }

        return $this->redirectToTier($scope['tier'], $scope['is_panel_host']);
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'delete')) !== null) {
            return $denied;
        }

        $dto = $this->validator->validateRequest($request, CurrencyStatusUpdateDto::class)->getDto();
        $tier = $dto instanceof CurrencyStatusUpdateDto && $dto->tier !== '' ? $dto->tier : null;
        $scope = $this->scopeResolver->resolve($tier, false);
        $code = $dto instanceof CurrencyStatusUpdateDto ? strtoupper(trim($dto->code)) : '';
        $id = $dto instanceof CurrencyStatusUpdateDto ? $dto->id : 0;

        if ($id > 0) {
            $scope['repository']->delete($id);
        } elseif ($code !== '') {
            $scope['repository']->deleteByCode($code);
        }

        return $this->redirectToTier($scope['tier'], $scope['is_panel_host']);
    }

    private function redirectToTier(?string $tier, bool $isPanelHost): ResponseInterface
    {
        $suffix = ($isPanelHost && $tier !== null && $tier !== '') ? ('?tier=' . rawurlencode($tier)) : '';

        return $this->psr17Factory->createResponse(302)->withHeader('Location', '/settings/currencies' . $suffix);
    }

    private function authorize(ServerRequestInterface $request, ?string $action = null): ?ResponseInterface
    {
        $attrCtx = $request->getAttribute('permission_context');
        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        $ctx = $attrCtx instanceof PermissionContext
            ? $attrCtx
            : (new PermissionContextFactory($session))->createFromRequest($request);

        if (
            $this->permissionGuard === null
            || !$ctx->isAuthenticated()
            || !$this->permissionGuard->canView($ctx, self::MODULE_NAME)
        ) {
            return $this->htmlResponse('Forbidden', 403);
        }
        if ($action !== null && !$this->permissionGuard->canAction($ctx, $action, self::MODULE_NAME)) {
            return $this->htmlResponse('Forbidden', 403);
        }

        return null;
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
