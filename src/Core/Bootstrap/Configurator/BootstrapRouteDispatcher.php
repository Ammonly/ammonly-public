<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Presentation\Web\AccessWebController;
use App\Core\Api\Presentation\ApiDispatcher;
use App\Core\Api\Presentation\Web\OpenApiDocController;
use App\Core\Bootstrap\Dispatcher\{
    AdministratorSecurityHistoryRouteDispatcher, CentralEngineRouteDispatcher, CentralEngineRouteMatcher,
    DataExchangeRouteDispatcher, DomainDispatcherRegistry, ModuleRouteDispatcherInterface, StaticAndFastRouteDispatcher,
};
use App\Core\DataExchange\Presentation\Htmx\DataExchangeHtmxController;
use App\Core\Engine\Application\Security\{PermissionContextFactory, PermissionGuard};
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Presentation\Api\{
    CentralEngineApiController, FilterColumnsApiController, MediaUploadApiControllerInterface,
    ModuleFieldsApiController, ModuleRelationsApiController, PicklistValuesApiController, RelationMmApiController,
};
use App\Core\Engine\Presentation\Web\{CentralEngineWebController, HtmxEngineRequestHandler};
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\ModuleBuilder\Presentation\Web\{BuildersHubWebController, ModuleBuilderWebController};
use App\Core\Router\AppRouterFactory;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Translation\Presentation\Api\LanguageTranslationsApiController;
use App\Modules\About\Presentation\Web\AboutRequirementsWebController;
use App\Modules\Calendar\Presentation\Web\CalendarRsvpWebController;
use App\Modules\Comments\Presentation\Htmx\{CommentsHtmxController, MentionsHtmxController};
use App\Modules\Comments\Presentation\Web\{CommentAttachmentDownloadWebController, MentionsWebController};
use App\Modules\Currencies\Presentation\Web\CurrenciesWebController;
use App\Modules\Dashboard\Presentation\Api\DashboardApiController;
use App\Modules\Dashboard\Presentation\Htmx\DashboardHtmxController;
use App\Modules\Dashboard\Presentation\Web\DashboardWebController;
use App\Modules\DataMapping\Presentation\Htmx\DataMappingHtmxController;
use App\Modules\DataMapping\Presentation\Web\DataMappingWebController;
use App\Modules\Dav\Presentation\Web\DavSetupWebController;
use App\Modules\Discount\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Discount\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Documents\Presentation\Web\DocumentDownloadWebController;
use App\Modules\Inventory\Presentation\Htmx\{InventoryItemsHtmxController, InventorySettingsHtmxController};
use App\Modules\Inventory\Presentation\Web\InventorySettingsWebController;
use App\Modules\Logs\Presentation\Api\JsErrorLogApiController;
use App\Modules\Mail\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Mail\Presentation\Web\{MailTemplateWebController, WebmailWebController};
use App\Modules\Map\Presentation\Htmx\MapHtmxController;
use App\Modules\Map\Presentation\Web\MapWebController;
use App\Modules\Pdf\Presentation\Htmx\{PdfHtmxController, PdfQueueHtmxController, PdfSignatureHtmxController};
use App\Modules\Pdf\Presentation\Web\{DocumentVerificationWebController, PdfWebController};
use App\Modules\Quotes\Presentation\Web\QuoteConversionWebController;
use App\Modules\Tax\Presentation\Htmx\TaxHtmxController;
use App\Modules\Tax\Presentation\Web\TaxSettingsWebController;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use App\Modules\User\Presentation\Middleware\{AuthenticatedOnlyMiddleware, GuestOnlyMiddleware};
use App\Modules\User\Presentation\Web\{AuthController, ImpersonationWebController};
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Router\UrlMatcherInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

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
        public readonly ApiDispatcher $apiDispatcher,
        public readonly AuthController $authController,
        public readonly CentralEngineWebController $centralEngineWebController,
        public readonly CentralEngineApiController $centralEngineApiController,
        public readonly PicklistValuesApiController $picklistValuesApiController,
        public readonly ModuleFieldsApiController $moduleFieldsApiController,
        public readonly ModuleRelationsApiController $moduleRelationsApiController,
        public readonly MetadataRepositoryInterface $metadataRepo,
        public readonly SqlUserRepository $userRepository,
        public readonly CurrentUser $currentUser,
        public readonly SessionInterface $session,
        public readonly PermissionContextFactory $contextFactory,
        public readonly AuthenticatedOnlyMiddleware $authMiddleware,
        public readonly GuestOnlyMiddleware $guestMiddleware,
        public readonly CsrfMiddleware $csrfMiddleware,
        public readonly Psr17Factory $psr17Factory,
        public readonly ?InstanceContextManagerInterface $instanceContextManager = null,
        public readonly ?RelationMmApiController $relationMmApiController = null,
        public readonly ?DavSetupWebController $davSetupWebController = null,
        public readonly ?WebmailWebController $webmailWebController = null,
        public readonly ?WebmailHtmxController $webmailHtmxController = null,
        public readonly ?TwigEnvironment $twig = null,
        public readonly ?MediaUploadApiControllerInterface $mediaUploadApiController = null,
        public readonly ?DocumentDownloadWebController $documentDownloadWebController = null,
        public readonly ?MapWebController $mapWebController = null,
        public readonly ?MapHtmxController $mapHtmxController = null,
        public readonly ?PdfHtmxController $pdfHtmxController = null,
        public readonly ?PdfWebController $pdfWebController = null,
        public readonly ?DocumentVerificationWebController $documentVerificationWebController = null,
        public readonly ?PdfSignatureHtmxController $pdfSignatureHtmxController = null,
        public readonly ?PdfQueueHtmxController $pdfQueueHtmxController = null,
        public readonly ?MailTemplateWebController $mailTemplateWebController = null,
        public readonly ?AccessWebController $accessWebController = null,
        public readonly ?CommentsHtmxController $commentsHtmxController = null,
        public readonly ?CommentAttachmentDownloadWebController $commentAttachmentDownloadWebController = null,
        public readonly ?MentionsWebController $mentionsWebController = null,
        public readonly ?MentionsHtmxController $mentionsHtmxController = null,
        public readonly ?ImpersonationWebController $impersonationWebController = null,
        public readonly ?DashboardWebController $dashboardWebController = null,
        public readonly ?DashboardApiController $dashboardApiController = null,
        public readonly ?DashboardHtmxController $dashboardHtmxController = null,
        public readonly ?string $appProfile = 'admin',
        public readonly ?UrlMatcherInterface $urlMatcher = null,
        public readonly ?TaxSettingsWebController $taxSettingsWebController = null,
        public readonly ?TaxHtmxController $taxHtmxController = null,
        public readonly ?DiscountSettingsWebController $discountSettingsWebController = null,
        public readonly ?DiscountHtmxController $discountHtmxController = null,
        public readonly ?InventorySettingsWebController $inventorySettingsWebController = null,
        public readonly ?InventorySettingsHtmxController $inventorySettingsHtmxController = null,
        public readonly ?InventoryItemsHtmxController $inventoryItemsHtmxController = null,
        public readonly ?DataMappingWebController $dataMappingWebController = null,
        public readonly ?DataMappingHtmxController $dataMappingHtmxController = null,
        public readonly ?QuoteConversionWebController $quoteConversionWebController = null,
        public readonly ?CurrenciesWebController $currenciesWebController = null,
        public readonly ?LanguageTranslationsApiController $languageTranslationsApiController = null,
        public readonly ?DataExchangeHtmxController $dataExchangeHtmxController = null,
        public readonly ?ModuleBuilderWebController $moduleBuilderWebController = null,
        public readonly ?CalendarRsvpWebController $calendarRsvpWebController = null,
        public readonly ?BuildersHubWebController $buildersHubWebController = null,
        public readonly ?AboutRequirementsWebController $aboutRequirementsWebController = null,
        public readonly ?FilterColumnsApiController $filterColumnsApiController = null,
        public readonly ?ContainerInterface $container = null,
    ) {
    }

    /** Creates a BootstrapRouteDispatcher resolving dependencies from the PSR-11 DI container. */
    public static function fromContainer(ContainerInterface $container, ?string $appProfile = 'admin'): self
    {
        return BootstrapRouteDispatcherFactory::fromContainer($container, $appProfile ?? 'admin');
    }

    public function resolvePermissionGuard(): ?PermissionGuard
    {
        $vars = get_object_vars($this);
        if (isset($vars['container']) && $this->container?->has(PermissionGuard::class)) {
            $guard = $this->container->get(PermissionGuard::class);
            return $guard instanceof PermissionGuard ? $guard : null;
        }
        try {
            return isset($vars['centralEngineApiController'])
                ? $this->centralEngineApiController->getCrudService()->getPermissionGuard() : null;
        } catch (\Exception $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    public function resolvePdo(): ?\PDO
    {
        try {
            return isset(get_object_vars($this)['centralEngineApiController'])
                ? $this->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo() : null;
        } catch (\Exception $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    /** @return list<ModuleRouteDispatcherInterface> */
    private function getDomainDispatchers(): array
    {
        return $this->cachedDomainDispatchers ??= DomainDispatcherRegistry::createDispatchersFromRouteDispatcher($this);
    }

    public function getUrlMatcher(): UrlMatcherInterface
    {
        return $this->urlMatcher ?? AppRouterFactory::createMatcher(null, $this->appProfile);
    }

    public function getDashboardApiController(): ?DashboardApiController
    {
        return $this->dashboardApiController;
    }

    public function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $path = \App\Shared\Http\SafeUriParser::extractPath($request->getUri()->getPath(), '/');
        if (str_starts_with($path, '/api/v1/') && !$this->isOpenApiSelfEndpoint($path)) {
            $extResponse = $this->findExtensionApiResponse($path, $request);
            if ($extResponse !== null) {
                return $extResponse;
            }

            return $this->apiDispatcher->dispatch(
                $path,
                $request,
                function (ServerRequestInterface $r) use ($path): ?ResponseInterface {
                    $ctx = $r->getAttribute(\App\Core\Api\Domain\Model\ResolvedApiRouteContext::ATTRIBUTE_NAME);
                    $effective = $ctx instanceof \App\Core\Api\Domain\Model\ResolvedApiRouteContext
                        ? $ctx->normalizedHandlerPath
                        : $path;

                    return $this->dispatchFastAndStatic($effective, $r);
                }
            );
        }

        return $this->dispatchFastAndStatic($path, $request) ?? $this->dispatchDynamicRoutes($path, $request);
    }

    private function findExtensionApiResponse(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $list = $this->cachedExtensionDispatchers
            ??= \App\Core\Installer\Service\WorkspaceExtensionBridge::getRouteDispatchers($this);
        foreach ($list as $dispatcher) {
            if ($dispatcher->canDispatch($path) && ($res = $dispatcher->dispatch($path, $request)) !== null) {
                return $res;
            }
        }

        return null;
    }

    private function isOpenApiSelfEndpoint(string $path): bool
    {
        $slugs = array_map(
            static fn(string $n): string => preg_quote($n, '#'),
            [...\App\Core\Tier\Domain\Service\TierRegistry::names(), 'all']
        );

        return $path === '/api/v1/openapi.json'
            || preg_match('#^/api/v1/(?:' . implode('|', $slugs) . ')(?:/openapi\.json)?$#', $path) === 1;
    }

    private function dispatchDynamicRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $dataExchangeDispatcher = new DataExchangeRouteDispatcher(
            $this->dataExchangeHtmxController, $this->contextFactory, $this->psr17Factory,
            $this->authMiddleware, $this->csrfMiddleware
        );
        if ($dataExchangeDispatcher->canDispatch($path)) {
            return $dataExchangeDispatcher->dispatch($path, $request);
        }

        $htmxResponse = $this->dispatchCustomHtmxRoutes($path, $request);
        if ($htmxResponse !== null) {
            return $htmxResponse;
        }

        return str_starts_with($path, '/api/v1/')
            ? $this->apiDispatcher->dispatch($path, $request)
            : $this->dispatchWebRoutes($path, $request);
    }

    private function dispatchCustomHtmxRoutes(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if (str_starts_with($path, '/htmx/engine/')) {
            return $this->dispatchHtmxEngineRoutes($path, $request);
        }
        if (str_starts_with($path, '/htmx/administrators/')) {
            $pdo = $this->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo();
            return (new AdministratorSecurityHistoryRouteDispatcher(
                $pdo, $this->twig, $this->psr17Factory, $this->authMiddleware, $this->csrfMiddleware,
                null, null, $this->contextFactory, $this->resolvePermissionGuard()
            ))->dispatch($path, $request);
        }

        return null;
    }

    private function dispatchFastAndStatic(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $fastDispatcher = new StaticAndFastRouteDispatcher(
            openApiDocController: $this->openApiDocController,
            jsErrorLogApiController: $this->jsErrorLogApiController,
            authMiddleware: $this->authMiddleware,
            psr17Factory: $this->psr17Factory,
            documentVerificationWebController: $this->documentVerificationWebController,
            calendarRsvpWebController: $this->calendarRsvpWebController,
            aboutRequirementsWebController: $this->aboutRequirementsWebController,
            twig: $this->twig,
            pdo: $this->resolvePdo(),
            contextFactory: $this->contextFactory,
            permissionGuard: $this->resolvePermissionGuard(),
            appProfile: $this->appProfile,
            container: $this->container,
        );

        $matchResult = $this->getUrlMatcher()->match($request);
        if ($matchResult->isSuccess()) {
            $matchedRequest = $request;
            foreach ($matchResult->arguments() as $argName => $argValue) {
                $matchedRequest = $matchedRequest->withAttribute($argName, $argValue);
            }
            $route = $matchResult->route();
            $rName = (string) $route->getData('name');
            $matched = $fastDispatcher->dispatchFastRouteMatch($rName, $matchedRequest, $route);
            if ($matched !== null) {
                return $matched;
            }
        }

        $staticMatch = $request->getUri()->getPath() !== $path
            ? $fastDispatcher->dispatchStaticRoutes($path, $request)
            : null;

        return $staticMatch ?? $this->findDomainResponse($path, $request);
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
        $fallbackPath = $this->resolveDomainFallbackPath($path);
        $domainResponse = ($fallbackPath !== null && $fallbackPath !== $path)
            ? $this->findDomainResponse($fallbackPath, $request)
            : null;
        if ($domainResponse !== null) {
            return $domainResponse;
        }

        $mbResponse = DomainDispatcherRegistry::dispatchModuleBuilderRoutes(
            $path, $request, $this->contextFactory, $this->psr17Factory,
            $this->buildersHubWebController, $this->moduleBuilderWebController, $this->resolvePermissionGuard()
        );
        if ($mbResponse !== null) {
            return $mbResponse;
        }

        $targetPath = DomainDispatcherRegistry::resolveAliasedPath($path) ?? $path;
        $effectivePath = ($targetPath === '/' || $targetPath === '') ? self::PATH_DASHBOARD : $targetPath;

        return $this->dispatchCentralEngineWebRoute($effectivePath, $request);
    }

    private function resolveDomainFallbackPath(string $path): ?string
    {
        return DomainDispatcherRegistry::resolveAliasedPath($path)
            ?? ((($path === '/' || $path === '') && $this->dashboardWebController !== null)
                ? self::PATH_DASHBOARD
                : null);
    }

    private function findDomainResponse(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        foreach ($this->getDomainDispatchers() as $dispatcher) {
            if ($dispatcher->canDispatch($path)) {
                $subResponse = $dispatcher->dispatch($path, $request);
                if ($subResponse !== null) {
                    return $subResponse;
                }
            }
        }

        return null;
    }

    private function dispatchCentralEngineWebRoute(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $matcher = new CentralEngineRouteMatcher();
        $activeModules = $this->metadataRepo->findAllActiveModules();
        [$matchedModule, $action, $recordId] = $matcher->matchModuleRoute('/' . trim($path, '/'), $activeModules);
        if ($matchedModule === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $matcher->resolveRemoteRedirect(
            $matchedModule, $activeModules, $this->instanceContextManager, $this->psr17Factory
        ) ?? (new CentralEngineRouteDispatcher(
            $this->centralEngineWebController, $this->contextFactory, $this->authMiddleware, $this->resolvePdo()
        ))->executeAction($request, $matchedModule->name, $action, $recordId);
    }
}
