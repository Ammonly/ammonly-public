<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Presentation\Api\{AccessApiController, AccessDefinitionApiController};
use App\Core\Api\Domain\Model\{ApiPlane, ResolvedApiRouteContext};
use App\Core\Api\Middleware\{
    ApiExtractionQuotaMiddleware, ApiLoggingMiddleware, ApiPayloadGuardMiddleware, ApiTokenMiddleware,
    CorsMiddleware, IdempotencyMiddleware, RequestIdMiddleware, StepUpSudoMiddleware,
    ThreePlaneGatewayMiddleware, TierApiGatewayMiddleware,
};
use App\Core\Api\Presentation\Controller\GuestPreAuthPreferencesApiController;
use App\Core\Api\Presentation\Group\{
    CommerceApiRouteGroup, ControlPlaneSystemApiRouteGroup, EngineApiRouteGroup, InvoicesApiRouteGroup,
    SystemApiRouteGroup,
};
use App\Core\Api\Presentation\Support\ApiDispatcherGroupAssembler;
use App\Core\Audit\Presentation\Api\AuditApiController;
use App\Core\Cron\Presentation\Api\CronApiController;
use App\Core\DataExchange\Presentation\Api\DataExchangeApiController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\{
    CentralEngineApiController, FilterColumnsApiController, GridWidgetApiController,
    GridWidgetManagementApiController, InventoryFieldsApiController, KanbanApiController,
    MediaUploadApiControllerInterface, PicklistValuesApiController, SalesConversionApiController,
};
use App\Core\Instance\Presentation\Api\InstanceContextApiController;
use App\Core\Layout\Presentation\Api\LayoutApiController;
use App\Core\ModuleBuilder\Presentation\Api\ModuleBuilderApiController;
use App\Core\Preference\Presentation\Api\UserPreferencesApiController;
use App\Core\Search\Presentation\Api\{GlobalSearchApiController, SearchSettingsApiController};
use App\Core\Security\{
    Middleware\CsrfMiddleware, Middleware\RateLimiterMiddleware, StepUp\Middleware\SudoModeMiddleware,
    StepUp\Policy\HighRiskAdminSudoGate, StepUp\Presentation\Api\SudoApiController,
};
use App\Core\Settings\Presentation\Api\SettingsApiController;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Tier\{
    Domain\Model\AppTier, Presentation\Api\ClusterNodeHandshakeApiController,
    Presentation\Api\ServerInstancesApiController,
};
use App\Core\Translation\Presentation\Api\{LanguageTranslationsApiController, TranslationApiController};
use App\Modules\{
    About\Presentation\Api\AboutLicensesApiController, About\Presentation\Api\AboutRequirementsApiController,
    Admin\SystemApi\Presentation\Api\SystemApiInspectorController, Automation\Presentation\Api\WorkflowApiController,
    Comments\Presentation\Api\CommentsApiController, Currencies\Presentation\Api\CurrenciesApiController,
    Dashboard\Presentation\Api\DashboardApiControllerInterface, Dav\Presentation\Api\DavDeviceApiController,
    Discount\Presentation\Api\DiscountRatesApiController, Documents\Presentation\Api\DocumentApiController,
    Inventory\Presentation\Api\InventoryItemsApiController, Mail\Presentation\Api\MailApiController,
    Mail\Presentation\Api\WebmailApiController, Mail\Presentation\Api\WebmailEventsApiController,
    Map\Presentation\Api\MapApiController, Menu\Presentation\Api\MenuApiController,
    Pdf\Presentation\Api\PdfApiController, Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface,
    Profiles\Presentation\Api\ProfilePermissionApiController, Projects\Presentation\Api\ProjectGanttApiController,
    Security\Presentation\Api\SsoProviderManagementApiController, Structure\Presentation\Api\OwnershipApiController,
    Structure\Presentation\Api\StructureApiController, Tax\Presentation\Api\TaxCalculateApiController,
    Tax\Presentation\Api\TaxGroupsApiController, Tax\Presentation\Api\TaxRatesApiController,
    Tax\Presentation\Api\TaxRulesApiController, User\Invoices\Presentation\Api\InvoicesApiController,
    User\Presentation\Api\AuthApiController, User\Presentation\Api\LocaleApiController,
    User\Presentation\Api\MfaApiController, User\Presentation\Api\UserProfileApiController,
    User\Presentation\Api\WebAuthnApiController, User\PricingLookup\Presentation\Api\UserPricingLookupApiController,
};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Session\SessionInterface;

/** Dispatches versioned REST API v1 routes through security and logging middleware pipeline. */
readonly class ApiDispatcher
{
    private const string PATH_SETTINGS = '/api/v1/settings';
    private EngineApiRouteGroup $engineRouteGroup;
    private CommerceApiRouteGroup $commerceRouteGroup;
    private InvoicesApiRouteGroup $invoicesRouteGroup;
    private SystemApiRouteGroup $systemRouteGroup;
    private ControlPlaneSystemApiRouteGroup $controlPlaneRouteGroup;
    private ApiPublicRouteResolver $publicRouteResolver;
    private ApiMiddlewarePipelineBuilder $pipelineBuilder;

    public function __construct(
        protected AuthApiController $authApi, protected LocaleApiController $localeApi,
        protected MenuApiController $menuApi, protected AboutLicensesApiController $aboutApi,
        protected AboutRequirementsApiController $aboutRequirementsApi,
        private CentralEngineApiController $engineApi,
        protected GridWidgetApiController $gridWidgetApi, protected PicklistValuesApiController $picklistValuesApi,
        protected TranslationApiController $transApi, protected SettingsApiController $settingsApi,
        protected LayoutApiController $layoutApi, protected CronApiController $cronApi,
        protected MailApiController $mailApi, protected AuditApiController $auditApi,
        private PermissionContextFactory $contextFactory, protected RequestIdMiddleware $requestIdMiddleware,
        protected CorsMiddleware $corsMiddleware, protected ApiPayloadGuardMiddleware $apiPayloadGuardMiddleware,
        protected RateLimiterMiddleware $loginLimiter, protected RateLimiterMiddleware $apiLimiter,
        protected IdempotencyMiddleware $idempotency, protected CsrfMiddleware $csrf,
        private ApiTokenMiddleware $tokenMiddleware, private ResponseFactoryInterface $factory,
        protected ?InstanceContextApiController $instanceContextApi = null,
        protected ?ApiLoggingMiddleware $apiLoggingMiddleware = null,
        protected ?UserPreferencesApiController $preferencesApi = null,
        protected ?UserProfileApiController $userProfileApi = null,
        protected ?DavDeviceApiController $davDeviceApi = null, protected ?WebmailApiController $webmailApi = null,
        protected ?WebmailEventsApiController $webmailEventsApi = null,
        protected ?WorkflowApiController $workflowApi = null,
        protected ?MfaApiController $mfaApi = null, protected ?ProjectGanttApiController $ganttApi = null,
        protected ?KanbanApiController $kanbanApi = null, protected ?DocumentApiController $documentApi = null,
        protected ?MapApiController $mapApi = null, protected ?PdfApiController $pdfApi = null,
        private string $profile = 'admin', protected ?OwnershipApiController $ownershipApi = null,
        protected ?StructureApiController $structureApi = null, protected ?AccessApiController $accessApi = null,
        protected ?ProfilePermissionApiController $profileApi = null,
        protected ?MediaUploadApiControllerInterface $mediaUploadApi = null,
        protected ?GlobalSearchApiController $searchApi = null,
        protected ?SearchSettingsApiController $searchSettingsApi = null,
        protected ?CommentsApiController $commentsApi = null,
        protected ?DashboardApiControllerInterface $dashboardApi = null,
        protected ?TaxRatesApiController $taxRatesApi = null, protected ?TaxGroupsApiController $taxGroupsApi = null,
        protected ?TaxRulesApiController $taxRulesApi = null,
        protected ?TaxCalculateApiController $taxCalculateApi = null,
        protected ?DiscountRatesApiController $discountsApi = null,
        protected ?InventoryFieldsApiController $inventoryFieldsApi = null,
        protected ?CurrenciesApiController $currenciesApi = null,
        protected ?InventoryItemsApiController $inventoryItemsApi = null,
        protected ?LanguageTranslationsApiController $languageTranslationsApi = null,
        protected ?DataExchangeApiController $dataExchangeApi = null,
        protected ?ModuleBuilderApiController $moduleBuilderApi = null,
        protected ?GridWidgetManagementApiController $gridWidgetManagementApi = null,
        ?ApiPublicRouteResolver $publicRouteResolver = null, ?ApiMiddlewarePipelineBuilder $pipelineBuilder = null,
        protected ?FilterColumnsApiController $filterColumnsApi = null,
        protected ?UserPricingLookupApiController $clientPricingApi = null,
        protected ?TierApiGatewayMiddleware $tierGatewayMiddleware = null,
        protected ?AccessDefinitionApiController $accessDefinitionApi = null,
        protected ?WebAuthnApiController $webAuthnApi = null,
        protected ?SsoProviderManagementApiController $ssoProviderAdminApi = null,
        protected ?ServerInstancesApiController $serverInstancesApi = null,
        protected ?ClusterNodeHandshakeApiController $clusterNodeApi = null,
        protected ?SalesConversionApiController $salesConversionApi = null,
        protected ?InvoicesApiController $invoicesApi = null, protected ?SudoApiController $sudoApi = null,
        private ?SudoModeMiddleware $sudoMiddleware = null,
        protected ?SystemApiInspectorController $systemApiInspector = null,
        protected ?SessionInterface $session = null,
        ?CacheInterface $quotaCache = null,
    ) {
        $groups = ApiDispatcherGroupAssembler::assemble($this->engineApi, $this->factory, [
            'authApi' => $this->authApi, 'menuApi' => $this->menuApi, 'transApi' => $this->transApi,
            'settingsApi' => $this->settingsApi, 'auditApi' => $this->auditApi, 'aboutApi' => $this->aboutApi,
            'aboutRequirementsApi' => $this->aboutRequirementsApi, 'layoutApi' => $this->layoutApi,
            'cronApi' => $this->cronApi, 'mailApi' => $this->mailApi, 'gridWidgetApi' => $this->gridWidgetApi,
            'picklistValuesApi' => $this->picklistValuesApi, 'instanceContextApi' => $this->instanceContextApi,
            'preferencesApi' => $this->preferencesApi, 'userProfileApi' => $this->userProfileApi,
            'davDeviceApi' => $this->davDeviceApi, 'webmailApi' => $this->webmailApi,
            'webmailEventsApi' => $this->webmailEventsApi, 'workflowApi' => $this->workflowApi,
            'mfaApi' => $this->mfaApi, 'ganttApi' => $this->ganttApi, 'kanbanApi' => $this->kanbanApi,
            'documentApi' => $this->documentApi, 'mapApi' => $this->mapApi, 'pdfApi' => $this->pdfApi,
            'ownershipApi' => $this->ownershipApi, 'structureApi' => $this->structureApi,
            'accessApi' => $this->accessApi, 'profileApi' => $this->profileApi, 'searchApi' => $this->searchApi,
            'mediaUploadApi' => $this->mediaUploadApi, 'searchSettingsApi' => $this->searchSettingsApi,
            'commentsApi' => $this->commentsApi, 'dashboardApi' => $this->dashboardApi,
            'taxRatesApi' => $this->taxRatesApi, 'taxGroupsApi' => $this->taxGroupsApi,
            'taxRulesApi' => $this->taxRulesApi, 'taxCalculateApi' => $this->taxCalculateApi,
            'discountsApi' => $this->discountsApi, 'inventoryFieldsApi' => $this->inventoryFieldsApi,
            'currenciesApi' => $this->currenciesApi, 'inventoryItemsApi' => $this->inventoryItemsApi,
            'dataExchangeApi' => $this->dataExchangeApi, 'invoicesApi' => $this->invoicesApi,
            'languageTranslationsApi' => $this->languageTranslationsApi, 'sudoApi' => $this->sudoApi,
            'moduleBuilderApi' => $this->moduleBuilderApi, 'filterColumnsApi' => $this->filterColumnsApi,
            'gridWidgetManagementApi' => $this->gridWidgetManagementApi, 'webAuthnApi' => $this->webAuthnApi,
            'clientPricingApi' => $this->clientPricingApi, 'accessDefinitionApi' => $this->accessDefinitionApi,
            'ssoProviderAdminApi' => $this->ssoProviderAdminApi, 'clusterNodeApi' => $this->clusterNodeApi,
            'serverInstancesApi' => $this->serverInstancesApi, 'salesConversionApi' => $this->salesConversionApi,
            'sudoMiddleware' => $this->sudoMiddleware, 'systemApiInspector' => $this->systemApiInspector,
            'session' => $this->session, 'tokenMiddleware' => $this->tokenMiddleware,
        ]);
        $this->engineRouteGroup = $groups['engine'];
        $this->commerceRouteGroup = $groups['commerce'];
        $this->invoicesRouteGroup = $groups['invoices'];
        $this->systemRouteGroup = $groups['system'];
        $this->controlPlaneRouteGroup = $groups['control_plane'];
        $this->publicRouteResolver = $publicRouteResolver ?? new ApiPublicRouteResolver(
            $this->authApi, $this->localeApi, $this->loginLimiter, $this->csrf, null, $this->webAuthnApi,
            $this->clusterNodeApi, new GuestPreAuthPreferencesApiController($this->factory)
        );
        $resolvedSession = $this->session ?? $this->tokenMiddleware->getSession();
        $this->pipelineBuilder = $pipelineBuilder ?? new ApiMiddlewarePipelineBuilder(
            $this->requestIdMiddleware, $this->corsMiddleware, $this->apiPayloadGuardMiddleware,
            $this->apiLimiter, $this->idempotency, $this->csrf, $this->tokenMiddleware,
            $this->apiLoggingMiddleware, null, null, $this->tierGatewayMiddleware,
            new ThreePlaneGatewayMiddleware($this->factory), new StepUpSudoMiddleware($this->factory, $resolvedSession),
            new ApiExtractionQuotaMiddleware($this->factory, $quotaCache ?? new ArrayCache())
        );
    }

    /** Executes API security middleware chain and dispatches requested route. */
    public function dispatch(
        string $path, ServerRequestInterface $request, ?\Closure $domainFallback = null,
    ): ResponseInterface {
        return $this->pipelineBuilder->buildDispatchPipeline($this, $path, $request, $domainFallback);
    }

    /** Runs 3-plane routing, Guest isolation, or authenticated Zero-Trust pipeline. */
    public function runPipeline(
        string $path, ServerRequestInterface $req, ?\Closure $domainFallback = null,
    ): ResponseInterface {
        $publicRes = $this->publicRouteResolver->routePublicEndpoint($path, $req);
        if ($publicRes !== null) {
            return $publicRes;
        }
        $resolved = $req->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        if ($resolved instanceof ResolvedApiRouteContext && $resolved->plane === ApiPlane::Guest) {
            return $this->pipelineBuilder->buildGuestPipeline($req, $this->factory, $domainFallback);
        }

        return $this->pipelineBuilder->buildAuthenticatedPipeline($this, $path, $req, $domainFallback);
    }

    /** Routes authenticated endpoints to appropriate domain controllers. */
    public function routeAuthenticatedEndpoint(
        string $path,
        ServerRequestInterface $req,
        ?PermissionContext $ctx = null,
        ?\Closure $domainFallback = null,
    ): ResponseInterface {
        $effectivePath = $this->resolveEffectiveRoutePath($path, $req);
        $accessError = $this->checkScopeAndProfileError($effectivePath, $req);
        if ($accessError !== null) {
            return $accessError;
        }

        $context = $ctx ?? $this->contextFactory->createFromRequest($req);
        if (
            $req->getAttribute('auth_type') === 'session'
            && !in_array(strtoupper($req->getMethod()), ['GET', 'HEAD', 'OPTIONS'], true)
        ) {
            return $this->pipelineBuilder->processSessionCsrf(
                $this, $effectivePath, $context, $req, $domainFallback
            );
        }

        return SyncExecutionContext::isOriginatingFromSync($req)
            ? SyncExecutionContext::run(
                fn(): ResponseInterface => $this->dispatchAuthenticatedRoute(
                    $effectivePath, $req, $context, $domainFallback
                ),
                $req
            )
            : $this->dispatchAuthenticatedRoute($effectivePath, $req, $context, $domainFallback);
    }

    private function resolveEffectiveRoutePath(string $path, ServerRequestInterface $req): string
    {
        $resolved = $req->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        if ($resolved instanceof ResolvedApiRouteContext) {
            return $resolved->normalizedHandlerPath;
        }
        $tierNorm = (string) ($req->getAttribute('tier_normalized_path') ?? '');

        return $tierNorm !== '' ? $tierNorm : $path;
    }

    private function checkScopeAndProfileError(string $effectivePath, ServerRequestInterface $req): ?ResponseInterface
    {
        if (!$this->isTokenScopePermitted($req, $effectivePath)) {
            return $this->jsonError(
                $this->factory,
                'Forbidden: API key scope does not permit access to this endpoint.',
                403
            );
        }
        $issuerTier = $req->getAttribute('issuer_tier');
        $isVerifiedPanelIssuer = $issuerTier === AppTier::panel() || $issuerTier === AppTier::panel()->value;
        if (!$isVerifiedPanelIssuer && !$this->isAllowedInCurrentProfile($effectivePath)) {
            return $this->jsonError(
                $this->factory,
                'This API endpoint is restricted to the administrative application profile.',
                403
            );
        }

        return null;
    }

    private function isTokenScopePermitted(ServerRequestInterface $req, string $effectivePath = ''): bool
    {
        return \App\Core\Api\Application\Security\ApiTokenScopeAuthorizer::isPermitted($req, $effectivePath);
    }

    /** Dispatches authenticated request to matching domain endpoints. */
    public function dispatchAuthenticatedRoute(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context,
        ?\Closure $domainFallback = null,
    ): ResponseInterface {
        $req = $req->withAttribute('permission_context', $context);
        $normPath = $this->publicRouteResolver->normalizeApiPath($path);
        $profileRepo = $this->resolveProfileMfaRepository();
        if ($profileRepo === false) {
            return $this->jsonError(
                $this->factory,
                'Profile MFA policy repository is temporarily unavailable.',
                503
            );
        }

        return HighRiskAdminSudoGate::guardIfRequired(
            $this->sudoMiddleware,
            $normPath,
            $req,
            fn(): ResponseInterface => $this->controlPlaneRouteGroup->route($normPath, $req, $context)
                ?? $this->engineRouteGroup->route($normPath, $req, $context)
                ?? $this->commerceRouteGroup->route($normPath, $req, $context)
                ?? $this->invoicesRouteGroup->route($normPath, $req, $context)
                ?? $this->systemRouteGroup->route($normPath, $req, $context)
                ?? ($domainFallback !== null ? $domainFallback($req) : null)
                ?? $this->factory->createResponse(404),
            $profileRepo
        );
    }

    private function resolveProfileMfaRepository(): ProfileMfaPermissionRepositoryInterface|null|false
    {
        try {
            $repo = $this->engineApi->getCrudService()->getProfileRepository();
            return $repo instanceof ProfileMfaPermissionRepositoryInterface ? $repo : null;
        } catch (\Exception | \Error $e) {
            error_log('[ApiDispatcher] Profile MFA repository unavailable (failing closed): ' . $e->getMessage());
            return false;
        }
    }

    /** Determines whether the given path is allowed in the current application profile. */
    public function isAllowedInCurrentProfile(string $path): bool
    {
        $norm = $this->publicRouteResolver->normalizeApiPath($path);
        $tier = AppTier::fromProfile($this->profile);

        if ($tier->isPanel()) {
            $crmConversionRx = '#^/api/v1/(?:inquiries/\d+/convert-to-opportunity'
                . '|carts/\d+/convert/|orders/\d+/generate-invoice)#';
            return !str_starts_with($norm, '/api/v1/quotes/convert-to-order')
                && !str_starts_with($norm, '/api/v1/inventory/calculate')
                && !preg_match($crmConversionRx, $norm);
        }

        if ($tier->isHelpdesk() || $tier->isShop()) {
            return !$this->isAdminOnlyEndpoint($path) && !$this->isCrmCommerceEndpoint($path);
        }

        return !$this->isAdminOnlyEndpoint($path);
    }

    private const array ADMIN_ONLY_PREFIXES = [
        '/api/v1/system/', '/api/v1/profiles', '/api/v1/debugging', '/api/v1/security/sharing-policies',
        '/api/v1/security/lockouts', '/api/v1/administrators', '/api/v1/sync', '/api/v1/instance', '/api/v1/about',
        '/api/v1/audit', '/api/v1/cron', '/api/v1/layout', '/api/v1/structure', '/api/v1/access',
        '/api/v1/server/instances', '/api/v1/server-dns', self::PATH_SETTINGS,
    ];
    private const array CRM_COMMERCE_PREFIXES = [
        '/api/v1/tax', '/api/v1/currencies', '/api/v1/inventory', '/api/v1/discounts',
        '/api/v1/quotes', '/api/v1/inquiries', '/api/v1/carts',
    ];

    /** Checks if the endpoint path is strictly restricted to administrative consoles. */
    public function isAdminOnlyEndpoint(string $path): bool
    {
        $norm = $this->publicRouteResolver->normalizeApiPath($path);

        return str_starts_with($path, '/api/v1/admin/')
            || array_any(self::ADMIN_ONLY_PREFIXES, static fn(string $p): bool => str_starts_with($norm, $p));
    }

    private function isCrmCommerceEndpoint(string $path): bool
    {
        $norm = $this->publicRouteResolver->normalizeApiPath($path);
        $invoiceMutationRx = '#^/api/v1/(?:orders/\d+/generate-invoice|invoices/\d+/(?!visualization$))#';
        if (preg_match($invoiceMutationRx, $norm) === 1) {
            return true;
        }

        return array_any(self::CRM_COMMERCE_PREFIXES, static fn(string $p): bool => str_starts_with($norm, $p));
    }

    private function jsonError(ResponseFactoryInterface $factory, string $message, int $status): ResponseInterface
    {
        $response = $factory->createResponse($status);
        $payload = json_encode(['success' => false, 'error' => $message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $response->getBody()->write($payload);

        return $response->withHeader('Content-Type', 'application/json');
    }

    public function getTokenMiddleware(): ApiTokenMiddleware
    {
        return $this->tokenMiddleware;
    }
}
