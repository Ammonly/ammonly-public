<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use App\Core\{
    Access\Presentation\Web\AccessWebController, Api\Application\Routing\ResolvedApiRouteContextResolver,
    Api\Domain\Model\ResolvedApiRouteContext, Api\Presentation\ApiDispatcher,
    Api\Presentation\Web\OpenApiDocController,
    DataExchange\Presentation\Htmx\DataExchangeHtmxController, Engine\Application\Security\PermissionContextFactory,
    Engine\Application\Security\PermissionGuard, Engine\Domain\Repository\MetadataRepositoryInterface,
    Engine\Presentation\Api\CentralEngineApiController, Engine\Presentation\Api\FilterColumnsApiController,
    Engine\Presentation\Api\MediaUploadApiControllerInterface, Engine\Presentation\Api\ModuleFieldsApiController,
    Engine\Presentation\Api\ModuleRelationsApiController, Engine\Presentation\Api\PicklistValuesApiController,
    Engine\Presentation\Api\RelationMmApiController, Engine\Presentation\Web\CentralEngineWebController,
    Engine\Presentation\Web\HtmxEngineRequestHandler, Instance\Application\Service\InstanceContextManagerInterface,
    Installer\Service\WorkspaceExtensionBridge, ModuleBuilder\Presentation\Web\BuildersHubWebController,
    ModuleBuilder\Presentation\Web\ModuleBuilderWebController, Router\AppRouterFactory,
    Security\Middleware\CsrfMiddleware, Seo\Presentation\Web\TierRobotsTxtResponder,
    Tier\Application\Service\TierSearchIndexingPolicy, Tier\Domain\Service\TierRegistry,
    Translation\Presentation\Api\LanguageTranslationsApiController,
};
use App\Core\Bootstrap\Dispatcher\{
    ActiveTierRequestResolver, AdministratorSecurityHistoryRouteDispatcher, CentralEngineRouteDispatcher,
    CentralEngineRouteMatcher, DataExchangeRouteDispatcher, DomainDispatcherRegistry,
    ModuleRouteDispatcherInterface, StaticAndFastRouteDispatcher, TierRestrictedRouteDispatcherInterface,
};
use App\Modules\Panel\Server\About\Presentation\Web\AboutRequirementsWebController as AboutReqWeb;
use App\Modules\Workspace\Desk\Calendar\Presentation\Web\CalendarRsvpWebController as CalRsvpWeb;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\CommentsHtmxController as CommentsHtmx;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\MentionsHtmxController as MentionsHtmx;
use App\Modules\Workspace\Start\Comments\Presentation\Web\CommentAttachmentDownloadWebController as CommentDlWeb;
use App\Modules\Workspace\Start\Comments\Presentation\Web\MentionsWebController as MentionsWeb;
use App\Modules\Panel\Finance\Currencies\Presentation\Web\CurrenciesWebController as CurrenciesWeb;
use App\Core\Dashboard\Presentation\Htmx\DashboardHtmxController as DashHtmx;
use App\Core\Dashboard\Presentation\Web\DashboardWebController as DashWeb;
use App\Modules\Panel\System\DataMapping\Presentation\Htmx\DataMappingHtmxController as DataMapHtmx;
use App\Modules\Panel\System\DataMapping\Presentation\Web\DataMappingWebController as DataMapWeb;
use App\Modules\Workspace\Desk\Dav\Presentation\Web\DavSetupWebController as DavWeb;
use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController as DiscHtmx;
use App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController as DiscWeb;
use App\Modules\Workspace\Desk\Documents\Presentation\Web\DocumentDownloadWebController as DocDlWeb;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsHtmxController as InvItemsHtmx;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsSettingsHtmxController as InvSetHtmx;
use App\Modules\Workspace\Start\LineItems\Presentation\Web\LineItemsSettingsWebController as InvSetWeb;
use App\Modules\Workspace\Desk\Emails\Presentation\Htmx\WebmailHtmxController as WebmailHtmx;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\MailTemplateWebController as MailTplWeb;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\WebmailWebController as MailWeb;
use App\Modules\Workspace\Desk\Maps\Presentation\{Htmx\MapHtmxController as MapHtmx, Web\MapWebController as MapWeb};
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfHtmxController as PdfHtmx;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfQueueHtmxController as PdfQueueHtmx;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfSignatureHtmxController as PdfSigHtmx;
use App\Modules\Panel\System\Pdf\Presentation\Web\DocumentVerificationWebController as DocVerifyWeb;
use App\Modules\Panel\System\Pdf\Presentation\Web\PdfWebController as PdfWeb;
use App\Modules\Workspace\Sales\Quotes\Presentation\Web\QuoteConversionWebController as QuoteConvWeb;
use App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController as TaxHtmx;
use App\Modules\Panel\Finance\Taxes\Presentation\Web\TaxSettingsWebController as TaxWeb;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\{AuthenticatedOnlyMiddleware, GuestOnlyMiddleware};
use App\Modules\Workspace\Start\Users\Presentation\Web\{AuthController, ImpersonationWebController as ImpersonationWeb};
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\{Router\UrlMatcherInterface, Session\SessionInterface, User\CurrentUser};
use App\Core\Dashboard\Presentation\Api\DashboardApiController;
use App\Modules\Panel\Logs\LogsApi\Presentation\Api\JsErrorLogApiController;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Shared\Http\SafeUriParser;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;

/** Lightweight orchestrator delegating requests to FastRoute, domain sub-dispatchers, API or CentralEngine. */
final class BootstrapRouteDispatcher
{
    private const string PATH_DASHBOARD = '/dashboard';
    /** @var list<ModuleRouteDispatcherInterface>|null */
    private ?array $cachedDomainDispatchers = null;
    /** @var list<ModuleRouteDispatcherInterface>|null */
    private ?array $cachedExtensionDispatchers = null;

    public function __construct(
        public readonly OpenApiDocController $openApiDocController,
        public readonly JsErrorLogApiController $jsErrorLogApiController,
        public readonly ApiDispatcher $apiDispatcher, public readonly AuthController $authController,
        public readonly CentralEngineWebController $centralEngineWebController,
        public readonly CentralEngineApiController $centralEngineApiController,
        public readonly PicklistValuesApiController $picklistValuesApiController,
        public readonly ModuleFieldsApiController $moduleFieldsApiController,
        public readonly ModuleRelationsApiController $moduleRelationsApiController,
        public readonly MetadataRepositoryInterface $metadataRepo, public readonly SqlUserRepository $userRepository,
        public readonly CurrentUser $currentUser, public readonly SessionInterface $session,
        public readonly PermissionContextFactory $contextFactory,
        public readonly AuthenticatedOnlyMiddleware $authMiddleware,
        public readonly GuestOnlyMiddleware $guestMiddleware, public readonly CsrfMiddleware $csrfMiddleware,
        public readonly Psr17Factory $psr17Factory,
        public readonly ?InstanceContextManagerInterface $instanceContextManager = null,
        public readonly ?RelationMmApiController $relationMmApiController = null,
        public readonly ?DavWeb $davSetupWebController = null, public readonly ?MailWeb $webmailWebController = null,
        public readonly ?WebmailHtmx $webmailHtmxController = null, public readonly ?TwigEnvironment $twig = null,
        public readonly ?MediaUploadApiControllerInterface $mediaUploadApiController = null,
        public readonly ?DocDlWeb $documentDownloadWebController = null,
        public readonly ?MapWeb $mapWebController = null, public readonly ?MapHtmx $mapHtmxController = null,
        public readonly ?PdfHtmx $pdfHtmxController = null, public readonly ?PdfWeb $pdfWebController = null,
        public readonly ?DocVerifyWeb $documentVerificationWebController = null,
        public readonly ?PdfSigHtmx $pdfSignatureHtmxController = null,
        public readonly ?PdfQueueHtmx $pdfQueueHtmxController = null,
        public readonly ?MailTplWeb $mailTemplateWebController = null,
        public readonly ?AccessWebController $accessWebController = null,
        public readonly ?CommentsHtmx $commentsHtmxController = null,
        public readonly ?CommentDlWeb $commentAttachmentDownloadWebController = null,
        public readonly ?MentionsWeb $mentionsWebController = null,
        public readonly ?MentionsHtmx $mentionsHtmxController = null,
        public readonly ?ImpersonationWeb $impersonationWebController = null,
        public readonly ?DashWeb $dashboardWebController = null,
        public readonly ?DashboardApiController $dashboardApiController = null,
        public readonly ?DashHtmx $dashboardHtmxController = null,
        public readonly ?string $appProfile = 'admin', public readonly ?UrlMatcherInterface $urlMatcher = null,
        public readonly ?TaxWeb $taxSettingsWebController = null, public readonly ?TaxHtmx $taxHtmxController = null,
        public readonly ?DiscWeb $discountSettingsWebController = null,
        public readonly ?DiscHtmx $discountHtmxController = null,
        public readonly ?InvSetWeb $inventorySettingsWebController = null,
        public readonly ?InvSetHtmx $inventorySettingsHtmxController = null,
        public readonly ?InvItemsHtmx $inventoryItemsHtmxController = null,
        public readonly ?DataMapWeb $dataMappingWebController = null,
        public readonly ?DataMapHtmx $dataMappingHtmxController = null,
        public readonly ?QuoteConvWeb $quoteConversionWebController = null,
        public readonly ?CurrenciesWeb $currenciesWebController = null,
        public readonly ?LanguageTranslationsApiController $languageTranslationsApiController = null,
        public readonly ?DataExchangeHtmxController $dataExchangeHtmxController = null,
        public readonly ?ModuleBuilderWebController $moduleBuilderWebController = null,
        public readonly ?CalRsvpWeb $calendarRsvpWebController = null,
        public readonly ?BuildersHubWebController $buildersHubWebController = null,
        public readonly ?AboutReqWeb $aboutRequirementsWebController = null,
        public readonly ?FilterColumnsApiController $filterColumnsApiController = null,
        public readonly ?ContainerInterface $container = null,
    ) {}
    public static function fromContainer(ContainerInterface $c, ?string $appProfile = 'admin'): self
    { return BootstrapRouteDispatcherFactory::fromContainer($c, $appProfile ?? 'admin'); }
    public function resolvePermissionGuard(): ?PermissionGuard
    {
        $vars = get_object_vars($this);
        if (isset($vars['container']) && $this->container?->has(PermissionGuard::class)) {
            $g = $this->container->get(PermissionGuard::class);
            return $g instanceof PermissionGuard ? $g : null;
        }
        try {
            return isset($vars['centralEngineApiController'])
                ? $this->centralEngineApiController->getCrudService()->getPermissionGuard() : null;
        } catch (\Exception $e) { error_log($e->getMessage()); return null; }
    }
    public function resolvePdo(): ?\PDO
    {
        try {
            return isset(get_object_vars($this)['centralEngineApiController'])
                ? $this->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo() : null;
        } catch (\Exception $e) { error_log($e->getMessage()); return null; }
    }

    /** @return list<ModuleRouteDispatcherInterface> */
    private function getDomainDispatchers(): array {
        return $this->cachedDomainDispatchers
            ??= DomainDispatcherRegistry::createDispatchersFromRouteDispatcher($this);
    }
    public function getUrlMatcher(): UrlMatcherInterface
    { return $this->urlMatcher ?? AppRouterFactory::createMatcher(null, $this->appProfile); }
    public function getDashboardApiController(): ?DashboardApiController { return $this->dashboardApiController; }
    public function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $apiPrefix = '/api/v' . '1/';
        $path = SafeUriParser::extractPath($request->getUri()->getPath(), '/');
        [$stripped, $strippedReq] = $this->stripActiveTierWebPrefix($path, $request);
        $apiTarget = str_starts_with($path, $apiPrefix) ? $path : null;
        $apiReq = $request;
        if ($apiTarget === null && $stripped !== null && str_starts_with($stripped, $apiPrefix)) {
            [$apiTarget, $apiReq] = [$stripped, $strippedReq];
        }
        if ($apiTarget !== null && !$this->isOpenApiSelfEndpoint($apiTarget)) {
            return $this->dispatchVersionedApi($apiTarget, $apiReq);
        }
        if (($stripped ?? $path) === '/.well-known/mcp.json' && strtoupper($request->getMethod()) === 'GET') {
            $mcpReq = ($strippedReq ?? $request)->withUri($request->getUri()->withPath('/api/v1/mcp/manifest'));
            return $this->apiDispatcher->dispatch('/api/v1/mcp/manifest', $mcpReq);
        }
        return $this->dispatchFastAndStatic($path, $request)
            ?? ($stripped !== null ? $this->dispatchFastAndStatic($stripped, $strippedReq) : null)
            ?? TierRobotsTxtResponder::tryRespond(
                $stripped ?? $path, $strippedReq, $this->psr17Factory,
                new TierSearchIndexingPolicy($this->resolvePdo()), $this->appProfile
            )
            ?? $this->dispatchDynamicRoutes($stripped ?? $path, $strippedReq);
    }

    private function dispatchVersionedApi(string $apiPath, ServerRequestInterface $request): ResponseInterface
    {
        $req = $this->matchesExtensionApiRoute($apiPath, $request)
            ? $request->withAttribute('extension_api_route_matched', true) : $request;
        return $this->apiDispatcher->dispatch($apiPath, $req, function (ServerRequestInterface $r) use ($apiPath) {
            $ctx = $r->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
            $eff = $ctx instanceof ResolvedApiRouteContext ? $ctx->normalizedHandlerPath : $apiPath;
            return $this->dispatchFastAndStatic($eff, $r)
                ?? ($eff !== $apiPath ? $this->dispatchFastAndStatic($apiPath, $r) : null)
                ?? $this->findExtensionApiResponse($eff, $r)
                ?? ($eff !== $apiPath ? $this->findExtensionApiResponse($apiPath, $r) : null);
        });
    }

    private function matchesExtensionApiRoute(string $apiPath, ServerRequestInterface $request): bool
    {
        $norm = (new ResolvedApiRouteContextResolver())->resolve($request, $apiPath)->normalizedHandlerPath;
        $paths = ($norm !== $apiPath && $norm !== '/api/v1/guest/__unmapped__') ? [$norm, $apiPath] : [$apiPath];
        $ext = $this->cachedExtensionDispatchers ??= WorkspaceExtensionBridge::getRouteDispatchers($this);
        foreach ($paths as $candidate) {
            if (array_any($ext, static fn(ModuleRouteDispatcherInterface $d): bool => $d->canDispatch($candidate))
                || $this->matchesExtensionFastRoute($candidate, $request)
            ) {
                return true;
            }
        }
        return false;
    }

    private function matchesExtensionFastRoute(string $path, ServerRequestInterface $request): bool
    {
        $uri = $request->getUri();
        $probe = $uri->getPath() === $path ? $request : $request->withUri($uri->withPath($path));
        $match = $this->getUrlMatcher()->match($probe);
        if (!$match->isSuccess()) { return false; }
        $route = $match->route();
        $mws = $route->getData('hasMiddlewares') ? $route->getData('enabledMiddlewares') : [];
        $act = $mws !== [] ? $mws[array_key_last($mws)] : null;
        $ref = match (true) {
            $act instanceof \Closure => new \ReflectionFunction($act),
            is_array($act) && is_string($act[0] ?? null) && class_exists($act[0]) => new \ReflectionClass($act[0]),
            default => null,
        };
        $file = $ref !== null ? str_replace('\\', '/', (string) $ref->getFileName()) : '';
        $coreSrc = str_replace('\\', '/', dirname(__DIR__, 3)) . '/';
        return $file !== ''
            ? !str_starts_with($file, $coreSrc)
            : str_starts_with((string) $route->getData('name'), 'ext_');
    }

    /** @return array{0: ?string, 1: ServerRequestInterface} */
    private function stripActiveTierWebPrefix(string $path, ServerRequestInterface $request): array
    {
        $tier = ActiveTierRequestResolver::resolve($request, $this->appProfile);
        $prefix = '/' . $tier->folderName();
        if ($path !== $prefix && !str_starts_with($path, $prefix . '/')) { return [null, $request]; }
        $sub = substr($path, strlen($prefix));
        $isMeta = $sub === '/api' || str_starts_with($sub, '/api/')
            || $sub === '/docs' || str_starts_with($sub, '/docs/') || $sub === '/.well-known/mcp.json';
        if ($tier->hasCapability('cms') && !$isMeta) { return [null, $request]; }
        $norm = ($sub === '' || $sub === '/') ? '/' : $sub;
        $nextReq = str_starts_with($norm, '/api/v' . '1/')
            ? $request->withUri($request->getUri()->withPath($norm)) : $request;
        $needsAttr = $nextReq->getAttribute('tierName') === null
            && in_array($norm, ['/api', '/api/', '/docs', '/docs/', '/docs/openapi.json'], true);
        return [$norm, $needsAttr ? $nextReq->withAttribute('tierName', $tier->value) : $nextReq];
    }

    private function findExtensionApiResponse(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        foreach ($this->cachedExtensionDispatchers ??= WorkspaceExtensionBridge::getRouteDispatchers($this) as $d) {
            if ($d->canDispatch($path) && ($res = $d->dispatch($path, $request)) !== null) { return $res; }
        }
        return null;
    }

    private function isOpenApiSelfEndpoint(string $path): bool
    {
        $slugs = array_map(static fn(string $n): string => preg_quote($n, '#'), [...TierRegistry::names(), 'all']);
        return $path === '/api/v1/openapi.json'
            || preg_match('#^/api/v1/(?:' . implode('|', $slugs) . ')(?:/openapi\.json)?$#', $path) === 1;
    }
    private function dispatchDynamicRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $dx = new DataExchangeRouteDispatcher(
            $this->dataExchangeHtmxController, $this->contextFactory, $this->psr17Factory,
            $this->authMiddleware, $this->csrfMiddleware
        );
        if ($dx->canDispatch($path)) { return $dx->dispatch($path, $request); }
        if (($htmx = $this->dispatchCustomHtmxRoutes($path, $request)) !== null) { return $htmx; }
        return str_starts_with($path, '/api/v1/')
            ? $this->apiDispatcher->dispatch($path, $request) : $this->dispatchWebRoutes($path, $request);
    }
    private function dispatchCustomHtmxRoutes(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if (str_starts_with($path, '/htmx/engine/')) { return $this->dispatchHtmxEngineRoutes($path, $request); }
        if (!str_starts_with($path, '/htmx/administrators/')) { return null; }
        $pdo = $this->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo();
        return (new AdministratorSecurityHistoryRouteDispatcher(
            $pdo, $this->twig, $this->psr17Factory, $this->authMiddleware, $this->csrfMiddleware,
            null, null, $this->contextFactory, $this->resolvePermissionGuard()
        ))->dispatch($path, $request);
    }
    private function dispatchFastAndStatic(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        [$path, $request] = \App\Core\Content\Application\Service\MenuRouteContextResolver::prepareWebDispatch(
            $path, $request, $this->resolvePdo(), $this->appProfile
        );
        $fastDispatcher = new StaticAndFastRouteDispatcher(
            $this->openApiDocController, $this->jsErrorLogApiController, $this->authMiddleware, $this->psr17Factory,
            $this->documentVerificationWebController, $this->calendarRsvpWebController,
            $this->aboutRequirementsWebController, null, null, $this->twig, null, $this->resolvePdo(),
            $this->contextFactory, $this->resolvePermissionGuard(), $this->appProfile,
            $this->container, $this->csrfMiddleware,
        );
        $targetReq = $request->getUri()->getPath() === $path
            ? $request : $request->withUri($request->getUri()->withPath($path));
        $matchResult = $this->getUrlMatcher()->match($targetReq);
        if ($matchResult->isSuccess()) {
            $matchedReq = $request;
            foreach ($matchResult->arguments() as $argName => $argValue) {
                $matchedReq = $matchedReq->withAttribute($argName, $argValue);
            }
            $route = $matchResult->route();
            $rName = $this->normalizeOpenApiRouteName((string) $route->getData('name'), $matchedReq);
            if (($matched = $fastDispatcher->dispatchFastRouteMatch($rName, $matchedReq, $route)) !== null) {
                return $matched;
            }
        }
        return $this->findDomainResponse($path, $request);
    }

    private function normalizeOpenApiRouteName(string $rName, ServerRequestInterface $request): string
    {
        $hasTier = is_string($t = $request->getAttribute('tierName')) && $t !== '';
        return match ($rName) {
            'docs_ui', 'docs_ui_slash', 'api_doc_ui', 'api_doc_ui_slash' => $hasTier ? 'api_doc_tier_ui' : 'api_doc_ui',
            'docs_tier_ui', 'docs_tier_ui_slash'                         => 'api_doc_tier_ui',
            'docs_openapi_spec', 'openapi_spec' => $hasTier ? 'openapi_tier_spec' : 'openapi_spec',
            default                             => $rName,
        };
    }

    private function dispatchHtmxEngineRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $handler = new HtmxEngineRequestHandler(
            $this->authMiddleware, $path, $this->centralEngineApiController, $this->picklistValuesApiController,
            $this->moduleFieldsApiController, $this->moduleRelationsApiController, $this->contextFactory,
            $this->psr17Factory, $this->relationMmApiController, $this->twig, $this->mediaUploadApiController,
            $this->languageTranslationsApiController, $this->dataExchangeHtmxController,
            $this->filterColumnsApiController
        );
        return $this->csrfMiddleware->process($request, $handler);
    }

    private function dispatchWebRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        [$path, $request] = \App\Core\Content\Application\Service\MenuRouteContextResolver::prepareWebDispatch(
            $path, $request, $this->resolvePdo(), $this->appProfile
        );
        $fb = $this->resolveDomainFallbackPath($path);
        if ($fb !== null && $fb !== $path && ($r = $this->findDomainResponse($fb, $request)) !== null) { return $r; }
        $mb = DomainDispatcherRegistry::dispatchModuleBuilderRoutes(
            $path, $request, $this->contextFactory, $this->psr17Factory,
            $this->buildersHubWebController, $this->moduleBuilderWebController, $this->resolvePermissionGuard()
        );
        if ($mb !== null) { return $mb; }
        $t = DomainDispatcherRegistry::resolveAliasedPath($path) ?? $path;
        return $this->dispatchCentralEngineWebRoute(($t === '/' || $t === '') ? self::PATH_DASHBOARD : $t, $request);
    }

    private function resolveDomainFallbackPath(string $path): ?string
    {
        $isRoot = ($path === '/' || $path === '') && $this->dashboardWebController !== null;
        return DomainDispatcherRegistry::resolveAliasedPath($path) ?? ($isRoot ? self::PATH_DASHBOARD : null);
    }

    private function findDomainResponse(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        foreach ($this->getDomainDispatchers() as $d) {
            if (!$d->canDispatch($path)) { continue; }
            $tier = ActiveTierRequestResolver::resolve($request, $this->appProfile);
            if ($d instanceof TierRestrictedRouteDispatcherInterface
                && ($spec = $d->resolveTierRequirement($path)) !== null
                && !$spec->isSatisfiedBy($tier, $this->resolvePdo())
            ) {
                return $this->psr17Factory->createResponse(403);
            }
            if (($sub = $d->dispatch($path, $request)) !== null) { return $sub; }
        }
        return null;
    }

    private function dispatchCentralEngineWebRoute(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $matcher = new CentralEngineRouteMatcher();
        $mods = $this->metadataRepo->findAllActiveModules();
        [$mod, $act, $id] = $matcher->matchModuleRoute('/' . trim($path, '/'), $mods);
        return $mod === null ? $this->psr17Factory->createResponse(404)
            : ($matcher->resolveRemoteRedirect($mod, $mods, $this->instanceContextManager, $this->psr17Factory)
                ?? (new CentralEngineRouteDispatcher(
                    $this->centralEngineWebController, $this->contextFactory, $this->authMiddleware, $this->resolvePdo()
                ))->executeAction($request, $mod->name, $act, $id));
    }
}
