<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyCreateDto;
use App\Modules\Panel\Finance\Currencies\Application\DTO\CurrencyStatusUpdateDto;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencyTierScopeResolver;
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
    private RequestValidationService $validator;

    public function __construct(
        private CurrencyTierScopeResolver $scopeResolver,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?InstanceContextManagerInterface $instanceManager = null,
        private string $appProfile = 'panel',
        ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
        ?RequestValidationService $validator = null,
    ) {
        $this->permissionGuard = $permissionGuard;
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $overview = $this->scopeResolver->getManagementOverview();

        return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
            $this->twig,
            $this->psr17Factory
        ))->renderStandaloneWorkspace($request, self::MODULE_NAME, 'currencies/index.twig', [
            'currencies'         => $overview['currencies'],
            'rate_history'       => $overview['rate_history'],
            'base_currency'      => $overview['base_currency'],
            'base_code'          => $overview['base_code'],
            'rate_table_no'      => $overview['rate_table_no'],
            'effective_date'     => $overview['effective_date'],
            'active_integration' => $overview['active_integration'],
            'selected_tier'      => $overview['selected_tier'],
            'is_panel_host'      => $overview['is_panel_host'],
            'available_tiers'    => TierRegistry::names(),
            'page_title'         => 'Currencies & Exchange Rates',
            'active_instance'    => $this->instanceManager?->getActiveInstance(),
            'app_profile'        => $this->appProfile,
        ]);
    }

    public function add(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'create')) !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($request, CurrencyCreateDto::class);
        $dto = $validation->getDto();
        if ($validation->isValid() && $dto instanceof CurrencyCreateDto) {
            $this->scopeResolver->createCurrency($dto);
        }

        return $this->redirectToCurrencies();
    }

    public function setBase(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $dto = $this->validator->validateRequest($request, CurrencyStatusUpdateDto::class)->getDto();
        if ($dto instanceof CurrencyStatusUpdateDto) {
            $this->scopeResolver->setBaseCurrency($dto);
        }

        return $this->redirectToCurrencies();
    }

    public function toggleStatus(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit')) !== null) {
            return $denied;
        }

        $dto = $this->validator->validateRequest($request, CurrencyStatusUpdateDto::class)->getDto();
        if ($dto instanceof CurrencyStatusUpdateDto) {
            $this->scopeResolver->updateCurrencyStatus($dto);
        }

        return $this->redirectToCurrencies();
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'delete')) !== null) {
            return $denied;
        }

        $dto = $this->validator->validateRequest($request, CurrencyStatusUpdateDto::class)->getDto();
        if ($dto instanceof CurrencyStatusUpdateDto) {
            $this->scopeResolver->deleteCurrency($dto);
        }

        return $this->redirectToCurrencies();
    }

    private function redirectToCurrencies(): ResponseInterface
    {
        return $this->psr17Factory->createResponse(302)->withHeader('Location', '/settings/currencies');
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
