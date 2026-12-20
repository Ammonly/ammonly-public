<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Infrastructure\Repository\SqlApiKeyRepository;
use App\Core\Audit\Presentation\Middleware\GuestActivityAuditMiddleware;
use App\Core\Bootstrap\Configurator\{
    ApplicationContainerBuilder, BootstrapRouteDispatcher, CoreEnvironmentInitializer, HttpMiddlewarePipelineFactory,
    RouteDispatcherOptionsBuilder, SecuritySubsystemInitializer, SessionSecurityValidator,
};
use App\Core\Bootstrap\Provider\{
    CommerceBootstrapProvider, DashboardBootstrapProvider, EngineComponentsBootstrapProvider,
    ImpersonationBootstrapProvider, PlatformFeaturesBootstrapProvider, PlatformServicesBootstrapProvider,
};
use App\Core\Diagnostics\ServerTimingMiddleware;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Format\Application\Service\UserNumberFormatService;
use App\Core\Security\Middleware\GlobalAuthenticationMiddleware;
use App\Core\Security\Middleware\InputSanitizerMiddleware;
use App\Core\Security\Middleware\QueryParameterGuardMiddleware;
use App\Core\Security\Middleware\SecurityHeadersMiddleware;
use App\Core\Security\Middleware\SessionSecurityMiddleware;
use App\Core\Template\Application\Service\HtmlMinifierService;
use App\Core\Template\Presentation\Middleware\HtmlMinifierMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Translation\Middleware\LocaleDetectionMiddleware;
use App\Core\Updater\Middleware\MaintenanceModeMiddleware;
use App\Core\Updater\Service\MaintenanceModeLockService;
use App\Modules\Admin\Debugging\Domain\Service\Contract\TierDebugConfigurationServiceInterface;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use App\Shared\Http\ActiveHttpRequestContext;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Bootstraps and coordinates the application lifecycle, DI container, and HTTP middleware pipeline.
 */
final class ApplicationBootstrap
{
    private ContainerInterface $container;
    private Psr17Factory $psr17Factory;
    private SessionInterface $session;
    private CurrentUser $currentUser;
    private SqlUserRepository $userRepository;
    private CentralEngineApiController $centralEngineApiController;
    private SecurityHeadersMiddleware $securityHeadersMiddleware;
    private InputSanitizerMiddleware $inputSanitizerMiddleware;
    private QueryParameterGuardMiddleware $queryParameterGuardMiddleware;
    private MiddlewareInterface $sessionMiddleware;
    private LocaleDetectionMiddleware $localeDetectionMiddleware;
    private GlobalAuthenticationMiddleware $globalAuthenticationMiddleware;
    private HtmlMinifierMiddleware $htmlMinifierMiddleware;
    private BootstrapRouteDispatcher $routeDispatcher;
    private ?SqlUserRepository $userUserRepository = null;
    private SessionSecurityValidator $sessionSecurityValidator;
    private SessionSecurityMiddleware $sessionSecurityMiddleware;
    private HttpMiddlewarePipelineFactory $pipelineFactory;

    public function __construct(string $basePath, ?PDO $pdo = null)
    {
        $startedNs = hrtime(true);
        $this->psr17Factory = new Psr17Factory();
        $coreContext = $this->initializeCoreContext($basePath, $pdo);
        $domainServices = $this->initializeDomainServices($basePath, $coreContext);
        $this->buildRoutingAndContainer($basePath, $coreContext, $domainServices);
        $bootstrapMs = (hrtime(true) - $startedNs) / 1_000_000.0;
        $this->pipelineFactory = $this->createPipelineFactory($basePath, $coreContext, $bootstrapMs);
    }

    /** @return array<string, mixed> */
    private function initializeCoreContext(string $basePath, ?PDO $pdo): array
    {
        $envInitializer = new CoreEnvironmentInitializer();
        [
            $pdo,
            $prefix,
            $sec,
            $cache,
            $cacheHandler,
            $metadataRepo,
            $instanceContextManager,
            $remoteEngineGateway,
        ] = $envInitializer->initialize($basePath, $pdo, $this->psr17Factory);

        $this->session = $sec->session;
        $this->sessionMiddleware = $sec->sessionMiddleware;
        $this->securityHeadersMiddleware = $sec->securityHeadersMiddleware;
        $this->inputSanitizerMiddleware = $sec->inputSanitizerMiddleware;
        $this->queryParameterGuardMiddleware = $sec->queryParameterGuardMiddleware;
        $this->htmlMinifierMiddleware = new HtmlMinifierMiddleware(new HtmlMinifierService(), $this->psr17Factory);

        $securityInitializer = new SecuritySubsystemInitializer($this->psr17Factory, $this->session);
        $secContext = $securityInitializer->initialize($basePath, $pdo, $prefix, $sec, [
            'metadataRepo'           => $metadataRepo,
            'instanceContextManager' => $instanceContextManager,
            'cache'                  => $cache,
        ]);
        $this->currentUser = $secContext['currentUser'];
        $this->userRepository = $secContext['userRepository'];
        $this->localeDetectionMiddleware = $secContext['localeDetectionMiddleware'];
        $apiKeyRepo = $pdo !== null ? new SqlApiKeyRepository($pdo, $prefix) : null;
        $this->globalAuthenticationMiddleware = new GlobalAuthenticationMiddleware(
            $this->psr17Factory, $this->currentUser, null, null, $apiKeyRepo
        );

        $tierContext = defined('AMMONLY_APP_PROFILE')
            ? (string) AMMONLY_APP_PROFILE
            : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $userPrefix = (new TierPrefixResolver())->resolvePrefix($tierContext);
        $userNumberFormatService = new UserNumberFormatService(
            $this->currentUser, $this->session, $pdo, $userPrefix
        );

        $impersonationProvider = new ImpersonationBootstrapProvider();
        [$this->userUserRepository, $userImpersonationRepo] = $impersonationProvider
            ->initializeUserRepositories($pdo, $sec, $this->userRepository);

        $this->sessionSecurityValidator = new SessionSecurityValidator(
            $this->session,
            $this->currentUser,
            $this->userRepository,
            $this->userUserRepository,
            $pdo,
            $sec->securityAuditLogger
        );
        $this->sessionSecurityMiddleware = new SessionSecurityMiddleware($this->sessionSecurityValidator);

        return compact(
            'pdo', 'prefix', 'sec', 'cache', 'cacheHandler', 'metadataRepo',
            'instanceContextManager', 'remoteEngineGateway', 'secContext',
            'userPrefix', 'userNumberFormatService', 'impersonationProvider', 'userImpersonationRepo'
        );
    }

    /**
     * @param array<string, mixed> $c
     * @return array<string, mixed>
     */
    private function initializeDomainServices(string $basePath, array $c): array
    {
        $engineProvider = new EngineComponentsBootstrapProvider($this->psr17Factory);
        [$engineFactory, $licensesApi, $requirementsApi] = $engineProvider->initialize(
            $c['pdo'],
            $c['prefix'],
            $basePath,
            $c['sec'],
            [
                'audit_repo'               => $c['secContext']['auditRepo'],
                'metadata_repo'            => $c['metadataRepo'],
                'cache'                    => $c['cache'],
                'event_dispatcher'         => $c['secContext']['eventDispatcher'],
                'instance_context_manager' => $c['instanceContextManager'],
                'remote_engine_gateway'    => $c['remoteEngineGateway'],
                'access_repo'              => $c['secContext']['accessRepo'],
                'profile_repo'             => $c['secContext']['profileRepo'],
                'user_pdo'                 => $c['pdo'],
                'translator'               => $c['secContext']['i18n']->translator,
                'format_service'           => $c['userNumberFormatService'],
            ]
        );
        $this->centralEngineApiController = $engineFactory->centralEngineApiController;

        $dashboard = (new DashboardBootstrapProvider())->initialize(
            $c['pdo'], $c['userPrefix'], $c['sec'], $c['instanceContextManager'], $this->psr17Factory
        );
        $commerceSetup = (new CommerceBootstrapProvider($this->psr17Factory))->registerAll(
            $c['pdo'],
            $c['prefix'],
            $c['sec'],
            $c['metadataRepo'],
            $this->centralEngineApiController->getCrudService(),
            new PermissionContextFactory($this->session, $c['pdo'], $c['sec']->activeProfile->name),
            [
                'instanceContextManager' => $c['instanceContextManager'],
                'userPdo'                => $c['pdo'],
                'remoteGateway'          => $c['remoteEngineGateway'],
            ]
        );
        $platformFeaturesProvider = new PlatformFeaturesBootstrapProvider(
            $this->psr17Factory, $this->currentUser, $this->session, $this->userRepository
        );
        $platformServicesProvider = new PlatformServicesBootstrapProvider(
            $this->psr17Factory, $this->currentUser, $this->session, $this->userRepository, $platformFeaturesProvider
        );
        $featureSetup = $platformServicesProvider->registerAll(
            $c['pdo'],
            $c['prefix'],
            $c['sec'],
            $c['secContext']['i18n'],
            $c['instanceContextManager'],
            $this->centralEngineApiController->getCrudService(),
            [
                'cache'          => $c['cache'],
                'accessRepo'     => $c['secContext']['accessRepo'],
                'metadataRepo'   => $c['metadataRepo'],
                'profileRepo'    => $c['secContext']['profileRepo'],
                'basePath'       => $basePath,
                'format_service' => $c['userNumberFormatService'],
            ]
        );

        return compact(
            'engineFactory', 'licensesApi', 'requirementsApi',
            'dashboard', 'commerceSetup', 'featureSetup'
        );
    }

    /**
     * @param array<string, mixed> $c
     * @param array<string, mixed> $s
     */
    private function buildRoutingAndContainer(string $basePath, array $c, array $s): void
    {
        $c['psr17Factory'] = $this->psr17Factory;
        $c['currentUser'] = $this->currentUser;
        $c['session'] = $this->session;
        $c['sessionSecurityValidator'] = $this->sessionSecurityValidator;
        $c['permissionGuard'] = $this->centralEngineApiController->getCrudService()->getPermissionGuard();
        $s['centralEngineApiController'] = $this->centralEngineApiController;

        $optionsBuilder = new RouteDispatcherOptionsBuilder();
        $apis = $optionsBuilder->assembleApis(
            [
                'auth'         => $c['secContext']['authApiController'],
                'mfa'          => $c['secContext']['mfaApiController'],
                'locale'       => $c['secContext']['localeApiController'],
                'licenses'     => $s['licensesApi'],
                'requirements' => $s['requirementsApi'],
                'dashboard'    => $s['dashboard']['api'],
            ],
            $s['featureSetup']['apis'],
            $s['commerceSetup']['apis']
        );

        $apiDispatcher = $optionsBuilder->createApiDispatcher(
            $apis,
            $c,
            $s['engineFactory'],
            $this->centralEngineApiController
        );

        /** @var ImpersonationBootstrapProvider $impersonationProvider */
        $impersonationProvider = $c['impersonationProvider'];
        [$impersonationService, $impersonationWebController] = $impersonationProvider
            ->buildImpersonationSubsystem($c, $this->userUserRepository, $this->userRepository);

        $dispatcherOptions = $optionsBuilder->buildRouteDispatcherOptions(
            $c['metadataRepo'],
            $c['instanceContextManager'],
            $s['featureSetup'],
            $s['commerceSetup'],
            $c['sec'],
            $impersonationWebController,
            $s['dashboard']
        );

        $dispatcherDefs = $optionsBuilder->buildDispatcherDefinitions(
            $basePath,
            $apiDispatcher,
            $s['engineFactory'],
            $dispatcherOptions,
            $c,
            $this->userRepository
        );

        $containerBuilder = new ApplicationContainerBuilder();
        $containerServices = $containerBuilder->buildContainerServices([
            'sec' => $c['sec'], 'prefix' => $c['prefix'], 'basePath' => $basePath,
            'app_profile' => $dispatcherOptions['app_profile'] ?? 'admin', 'dispatcher_defs' => $dispatcherDefs,
            'apis' => $apis, 'profile_repo' => $c['secContext']['profileRepo'],
            'impersonation_service' => $impersonationService, 'impersonation_web' => $impersonationWebController,
            'api_dispatcher' => $apiDispatcher,
        ], $s['dashboard'], $s['commerceSetup']);

        $this->container = $containerBuilder->build($c, $s, $containerServices);
        $this->routeDispatcher = BootstrapRouteDispatcher::fromContainer(
            $this->container,
            (string) ($dispatcherOptions['app_profile'] ?? 'admin')
        );
    }

    public function getContainer(): ContainerInterface
    {
        return $this->container;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $fallbackHandler = new class($this) implements RequestHandlerInterface {
            public function __construct(private ApplicationBootstrap $app)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->app->dispatch($request);
            }
        };

        return $this->pipelineFactory->createDispatcher($this->container)->dispatch($request, $fallbackHandler);
    }

    /** @param array<string, mixed> $coreContext */
    private function createPipelineFactory(
        string $basePath,
        array $coreContext,
        float $bootstrapMs,
    ): HttpMiddlewarePipelineFactory {
        $pdo = ($coreContext['pdo'] ?? null) instanceof PDO ? $coreContext['pdo'] : null;
        $activeTier = AppTier::fromProfile($coreContext['sec']->activeProfile->name);
        $svc = $this->container->has(TierDebugConfigurationServiceInterface::class)
            ? $this->container->get(TierDebugConfigurationServiceInterface::class)
            : null;
        $debugService = $svc instanceof TierDebugConfigurationServiceInterface ? $svc : null;

        $pipeline = new HttpMiddlewarePipelineFactory(
            $this->securityHeadersMiddleware,
            $this->htmlMinifierMiddleware,
            $this->inputSanitizerMiddleware,
            $this->queryParameterGuardMiddleware,
            $this->sessionMiddleware,
            $this->sessionSecurityMiddleware,
            $this->localeDetectionMiddleware,
            $this->globalAuthenticationMiddleware,
            new ServerTimingMiddleware($pdo, $debugService, $activeTier, $bootstrapMs),
            new MaintenanceModeMiddleware(new MaintenanceModeLockService($basePath), $this->psr17Factory),
            new GuestActivityAuditMiddleware($pdo, $this->currentUser, $this->session, $activeTier),
            $activeTier,
        );

        return $pipeline->withOfflineModeMiddleware(
            new \App\Core\Updater\Middleware\OfflineModeMiddleware(
                new \App\Core\Updater\Service\OfflineModeService($basePath),
                $this->psr17Factory,
                $activeTier,
                $this->centralEngineApiController->getCrudService()->getPermissionGuard(),
                new PermissionContextFactory($this->session, $pdo, $coreContext['sec']->activeProfile->name),
                $coreContext['sec']->twig,
            )
        );
    }

    public function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        ActiveHttpRequestContext::set($request);
        try {
            $this->sessionSecurityValidator->validate($request);
            if (AppTier::panel()->matchesSessionCookieName($this->session->getName())) {
                (new \App\Core\Tier\Application\Service\AdminTierContextService($this->session))
                    ->getActiveTier($request);
            }

            return $this->routeDispatcher->dispatch($request);
        } finally {
            ActiveHttpRequestContext::clear();
        }
    }

    public function getCentralEngineApiController(): CentralEngineApiController
    {
        return $this->centralEngineApiController;
    }

    public function getPsr17Factory(): Psr17Factory
    {
        return $this->psr17Factory;
    }

    public function getSession(): SessionInterface
    {
        return $this->session;
    }

    public function resetState(): void
    {
        ActiveHttpRequestContext::clear();
        if ($this->container->has(\Yiisoft\Di\StateResetter::class)) {
            /** @var \Yiisoft\Di\StateResetter $resetter */
            $resetter = $this->container->get(\Yiisoft\Di\StateResetter::class);
            $resetter->reset();
        }
    }
}
