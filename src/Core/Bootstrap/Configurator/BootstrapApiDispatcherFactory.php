<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Infrastructure\Repository\SqlApiKeyRepository;
use App\Core\Api\Infrastructure\Repository\SqlApiLoggerRepository;
use App\Core\Api\Middleware\ApiLoggingMiddleware;
use App\Core\Api\Middleware\ApiPayloadGuardMiddleware;
use App\Core\Api\Middleware\ApiTokenMiddleware;
use App\Core\Api\Middleware\CorsMiddleware;
use App\Core\Api\Middleware\IdempotencyMiddleware;
use App\Core\Api\Middleware\RequestIdMiddleware;
use App\Core\Api\Presentation\ApiDispatcher;
use App\Core\Api\Presentation\ApiPublicRouteResolver;
use App\Core\Bootstrap\Support\LazyServiceProxyFactory;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Api\Domain\Service\PayloadSanitizer;
use App\Core\Security\Middleware\RateLimiterMiddleware;
use App\Core\Security\Sso\Application\SsoBootstrapAssembler;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Security\StepUp\Presentation\Api\SudoApiController;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Api\Application\Service\TierApiAuthorizationService;
use App\Core\Api\Middleware\IdentityTierBindingGuard;
use App\Core\Api\Middleware\TierApiGatewayMiddleware;
use App\Core\Tier\Application\Service\RequestTierResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository\SqlAccountLockoutRepository;
use App\Modules\Panel\Security\SsoProviders\Presentation\Api\SsoProviderManagementApiController;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceService;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Api\SsoPublicApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\WebAuthnApiController;
use App\Modules\Workspace\Catalog\PricingLookup\Infrastructure\Repository\SqlPricingLookupRepository;
use App\Modules\Workspace\Catalog\PricingLookup\Presentation\Api\UserPricingLookupApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRepository;

/**
 * Factory responsible for assembling the ApiDispatcher and its middleware pipeline.
 */
final readonly class BootstrapApiDispatcherFactory
{
    public function __construct(
        private Psr17Factory $psr17Factory,
        private CurrentUser $currentUser,
        private SessionInterface $session,
        private CentralEngineApiController $centralEngineApiController
    ) {
    }

    /**
     * Instantiates configured API Dispatcher middleware pipeline.
     *
     * @param array<string, mixed> $apis Extra API controllers.
     */
    public function create(
        array $apis,
        TranslationAndMenuConfigurator $i18n,
        BootstrapEngineFactory $engineFactory,
        SecurityAndTemplateConfigurator $sec,
        mixed $cacheHandler,
        string $prefix,
        PDO $pdo
    ): ApiDispatcher {
        $activeProfileName = $sec->activeProfile->name;
        $contextFactory = new PermissionContextFactory($this->session, $pdo, $activeProfileName);
        $apiLoggingMiddleware = new ApiLoggingMiddleware(
            new SqlApiLoggerRepository($pdo),
            new PayloadSanitizer()
        );
        $apiRateLimit = 300;
        $permissionGuard = $this->centralEngineApiController->getCrudService()->getPermissionGuard();

        $psr17 = $this->psr17Factory;
        $crudService = $this->centralEngineApiController->getCrudService();
        $uiTypeRegistry = $engineFactory->uiTypeRegistry;
        $featureApis = null;
        $resolveFeatureApis = static function () use (
            &$featureApis, $psr17, $crudService, $pdo, $prefix, $permissionGuard, $uiTypeRegistry
        ): array {
            return $featureApis ??= self::createFeatureApiControllers(
                $psr17, $crudService, $pdo, $prefix, $permissionGuard, $uiTypeRegistry
            );
        };
        $dataExchangeApiController = LazyServiceProxyFactory::proxy(
            \App\Core\DataExchange\Presentation\Api\DataExchangeApiController::class,
            static fn() => $resolveFeatureApis()[0]
        );
        $moduleBuilderApiController = LazyServiceProxyFactory::proxy(
            \App\Core\ModuleBuilder\Presentation\Api\ModuleBuilderApiController::class,
            static fn() => $resolveFeatureApis()[1]
        );
        [$tierGatewayMiddleware, $psr16Cache] = $this->createTierGatewayAndCache(
            $pdo,
            $cacheHandler,
            $activeProfileName,
            $permissionGuard,
            $contextFactory
        );
        $loginLimiter = RateLimiterMiddleware::createWithCache(
            $this->psr17Factory,
            $psr16Cache,
            20,
            60,
            $sec->securityAuditLogger,
            'auth_rl_'
        );
        [
            $webAuthnApi,
            $ssoPublicApi,
            $ssoAdminApi,
            $clusterNodeApi,
            $serverInstancesApi,
            $sudoApi,
            $sudoMiddleware,
        ] = $this->createSsoAndClusterControllers(
            $pdo,
            $prefix,
            $permissionGuard,
            $contextFactory,
            $sec->securityAuditLogger
        );

        $publicRouteResolver = new ApiPublicRouteResolver(
            $apis['auth'], $apis['locale'], $loginLimiter, $sec->csrfMiddleware,
            $ssoPublicApi, $webAuthnApi, $clusterNodeApi,
            new \App\Core\Api\Presentation\Controller\GuestPreAuthPreferencesApiController(
                $this->psr17Factory,
                $this->session,
                new \App\Core\Translation\Infrastructure\Repository\SqlLanguageRepository($pdo, $prefix)
            )
        );
        $apiLimiter = RateLimiterMiddleware::createWithCache(
            $this->psr17Factory, $psr16Cache, $apiRateLimit, 60, $sec->securityAuditLogger, 'api_rl_'
        );
        $idempotencyMiddleware = new IdempotencyMiddleware($this->psr17Factory, $psr16Cache);
        $tokenMiddleware = new ApiTokenMiddleware(
            $this->psr17Factory, new SqlSettingsRepository($i18n->settingsApiController, $prefix),
            new SqlApiKeyRepository($pdo, $prefix), $sec->securityAuditLogger, $this->currentUser, $this->session
        );
        $pipelineBuilder = new \App\Core\Api\Presentation\ApiMiddlewarePipelineBuilder(
            new RequestIdMiddleware(), new CorsMiddleware($this->psr17Factory),
            new ApiPayloadGuardMiddleware($this->psr17Factory), $apiLimiter, $idempotencyMiddleware,
            $sec->csrfMiddleware, $tokenMiddleware, $apiLoggingMiddleware, null, null, $tierGatewayMiddleware,
            new \App\Core\Api\Middleware\ThreePlaneGatewayMiddleware(
                $this->psr17Factory,
                session: $this->session
            ),
            new \App\Core\Api\Middleware\StepUpSudoMiddleware($this->psr17Factory, $this->session),
            new \App\Core\Api\Middleware\ApiExtractionQuotaMiddleware(
                $this->psr17Factory, $psr16Cache, 10_000, false, $sec->securityAuditLogger
            )
        );

        return new ApiDispatcher(
            $apis['auth'], $apis['locale'], $i18n->menuApiController, $apis['licenses'], $apis['requirements'],
            $this->centralEngineApiController, $engineFactory->gridWidgetApiController,
            $engineFactory->picklistValuesApiController, $i18n->translationApiController,
            $i18n->settingsApiController, $i18n->layoutApiController, $i18n->cronApiController,
            $apis['mail'], $sec->auditApiController, $contextFactory, new RequestIdMiddleware(),
            new CorsMiddleware($this->psr17Factory), new ApiPayloadGuardMiddleware($this->psr17Factory),
            $loginLimiter, $apiLimiter, $idempotencyMiddleware, $sec->csrfMiddleware, $tokenMiddleware,
            $this->psr17Factory, $apis['instance'] ?? null, $apiLoggingMiddleware,
            $apis['preferences'] ?? null, $apis['profile'] ?? null, $apis['dav_device'] ?? null,
            $apis['webmail'] ?? null, $apis['webmail_events'] ?? null, $engineFactory->workflowApiController,
            $apis['mfa'] ?? null, $engineFactory->projectGanttApiController, $engineFactory->kanbanApiController,
            $engineFactory->documentApiController, $apis['maps'] ?? null, $apis['pdf'] ?? null, $activeProfileName,
            $apis['ownership'] ?? null, $apis['structure'] ?? null, $apis['access'] ?? null,
            $apis['profile_permissions'] ?? null, $engineFactory->mediaUploadApiController,
            $apis['search'] ?? null, $apis['search_settings'] ?? null, $apis['comments'] ?? null,
            $apis['dashboard'] ?? null, $apis['tax_rates'] ?? null, $apis['tax_groups'] ?? null,
            $apis['tax_rules'] ?? null, $apis['tax_calculate'] ?? null, $apis['discounts'] ?? null,
            $apis['inventory_fields'] ?? null, $apis['currencies'] ?? null, $apis['inventory_items'] ?? null,
            $engineFactory->languageTranslationsApiController, $dataExchangeApiController,
            $moduleBuilderApiController, $engineFactory->gridWidgetManagementApiController,
            $publicRouteResolver, $pipelineBuilder, $engineFactory->filterColumnsApiController,
            $apis['client_pricing'] ?? LazyServiceProxyFactory::proxy(
                UserPricingLookupApiController::class,
                static fn(): UserPricingLookupApiController => new UserPricingLookupApiController(
                    new SqlPricingLookupRepository($pdo, $prefix, $permissionGuard),
                    $psr17,
                    $prefix,
                    $permissionGuard
                )
            ),
            $tierGatewayMiddleware, $apis['access_definition'] ?? null,
            $webAuthnApi, $ssoAdminApi, $serverInstancesApi, $clusterNodeApi,
            $apis['sales_conversion'] ?? null, $apis['invoices'] ?? null,
            $sudoApi, $sudoMiddleware,
            LazyServiceProxyFactory::proxy(
                \App\Modules\Panel\Identity\SystemApi\Presentation\Api\SystemApiInspectorController::class,
                static fn() => \App\Core\Bootstrap\Provider\SystemApiInspectorBootstrapProvider::create(
                    $psr17, $pdo, $permissionGuard
                )
            )
        );
    }

    /**
     * @return array{
     *     0: \App\Core\DataExchange\Presentation\Api\DataExchangeApiController,
     *     1: \App\Core\ModuleBuilder\Presentation\Api\ModuleBuilderApiController
     * }
     */
    private static function createFeatureApiControllers(
        Psr17Factory $psr17Factory,
        \App\Core\Engine\Application\Service\UniversalCrudService $crudService,
        PDO $pdo,
        string $prefix,
        \App\Core\Engine\Application\Security\PermissionGuard $permissionGuard,
        \App\Core\Engine\Application\Registry\UiTypeRegistry $uiTypeRegistry,
    ): array {
        $pkgProviders = [
            new \App\Modules\Panel\Automation\Workflows\Infrastructure\DataExchange\WorkflowPackageExportProvider(
                new SqlWorkflowRepository($pdo, $prefix),
                $crudService,
                $permissionGuard
            ),
        ];
        $exportService = new \App\Core\DataExchange\Application\Service\DataExportService(
            $crudService, $pdo, $prefix, $permissionGuard, $pkgProviders
        );
        $rowNormalizer = new \App\Core\DataExchange\Domain\Service\ImportRowNormalizer(
            new \App\Core\DataExchange\Domain\Service\UiTypeImportValidator(null, $uiTypeRegistry)
        );
        $importService = new \App\Core\DataExchange\Application\Service\DataImportService(
            $crudService, $pdo, $prefix, $permissionGuard,
            \App\Core\DataExchange\Application\Service\DataImportService::MAX_SYNC_ROWS,
            \App\Core\DataExchange\Application\Service\DataImportService::MAX_BACKGROUND_ROWS,
            $pkgProviders, $rowNormalizer
        );
        $dataExchangeApiController = new \App\Core\DataExchange\Presentation\Api\DataExchangeApiController(
            $exportService, $importService, $psr17Factory, $pdo, $prefix, $permissionGuard
        );
        $moduleBuilderService = new \App\Core\ModuleBuilder\Application\Service\ModuleBuilderService(
            $pdo, null, $prefix, null, null, null, null, $permissionGuard
        );

        return [
            $dataExchangeApiController,
            new \App\Core\ModuleBuilder\Presentation\Api\ModuleBuilderApiController(
                $moduleBuilderService, $psr17Factory, $permissionGuard
            ),
        ];
    }

    /**
     * @return array{0: TierApiGatewayMiddleware, 1: \Psr\SimpleCache\CacheInterface}
     */
    private function createTierGatewayAndCache(
        PDO $pdo,
        mixed $cacheHandler,
        string $activeProfileName,
        \App\Core\Engine\Application\Security\PermissionGuard $permissionGuard,
        PermissionContextFactory $contextFactory,
    ): array {
        $authService = new TierApiAuthorizationService(
            new \App\Core\Api\Application\Catalog\ApiMethodCatalog(),
            new EngineModuleTierGuard($pdo)
        );
        $isPsr16 = $cacheHandler instanceof \Psr\SimpleCache\CacheInterface;
        $nonceCache = $isPsr16
            ? new \App\Core\Security\Cryptography\Psr16NonceCache($cacheHandler)
            : new \App\Core\Security\Cryptography\InMemoryNonceCache();
        $psr16Cache = $isPsr16 ? $cacheHandler : new \Yiisoft\Cache\ArrayCache();
        $cryptoValidator = new \App\Core\Security\Cryptography\TierSignatureValidator(
            new \App\Core\Security\Cryptography\TierCryptographicSigner(),
            $nonceCache
        );
        $actorSigner = \App\Core\Security\Cryptography\ActorTokenRuntimeFactory::createForTier($activeProfileName);
        $tierCompiler = new \App\Core\Api\Application\Compiler\TierApiCompilerService($pdo);
        $actorEnricher = new \App\Core\Api\Application\Compiler\GatewayActorManifestEnricher(
            $this->psr17Factory,
            $tierCompiler,
            new \App\Core\Api\Application\Compiler\ActorApiCompilerService(
                $tierCompiler,
                $permissionGuard
            ),
            $contextFactory
        );

        return [
            new TierApiGatewayMiddleware(
                $this->psr17Factory, new RequestTierResolver(), new IdentityTierBindingGuard(),
                $authService, $cryptoValidator, $actorSigner, $nonceCache, null, $actorEnricher
            ),
            $psr16Cache,
        ];
    }

    /**
     * @return array{
     *     0: ?WebAuthnApiController,
     *     1: ?SsoPublicApiController,
     *     2: ?SsoProviderManagementApiController,
     *     3: \App\Core\Tier\Presentation\Api\ClusterNodeHandshakeApiController,
     *     4: \App\Core\Tier\Presentation\Api\ServerInstancesApiController,
     *     5: SudoApiController,
     *     6: SudoModeMiddleware
     * }
     */
    private function createSsoAndClusterControllers(
        PDO $pdo,
        string $prefix,
        \App\Core\Engine\Application\Security\PermissionGuard $permissionGuard,
        PermissionContextFactory $contextFactory,
        ?\App\Core\Audit\Application\Service\SecurityAuditLoggerInterface $auditLogger = null,
    ): array {
        $psr17 = $this->psr17Factory;
        $currUser = $this->currentUser;
        $sess = $this->session;
        $bundle = null;
        $resolve = static function () use (
            &$bundle, $psr17, $currUser, $sess, $pdo, $prefix, $permissionGuard, $contextFactory, $auditLogger
        ): array {
            if ($bundle !== null) {
                return $bundle;
            }
            $userRepo = new SqlUserRepository($pdo, $prefix);
            $mfaSvc = new UserMfaDeviceService($pdo, $userRepo, null, null, $prefix);
            $lockoutManager = new AccountLockoutManager(
                new SqlAccountLockoutRepository($pdo, $prefix), $userRepo, new SqlSettingsRepository($pdo, $prefix)
            );
            $reAuth = new ReAuthenticationService($userRepo, $mfaSvc, $lockoutManager);
            $sso = SsoBootstrapAssembler::create($pdo, $prefix, $userRepo, $mfaSvc);
            if ($sso === null) {
                throw new \LogicException('SsoBootstrapAssembler failed to initialize with non-null PDO.');
            }
            $clusterRepo = new \App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository($pdo);
            $clusterPairingSvc = new \App\Core\Tier\Application\Service\ClusterPairingService($clusterRepo);

            return $bundle = [
                'webauthn' => new WebAuthnApiController(
                    responseFactory: $psr17, ceremonyService: $sso->webAuthnService,
                    credentialRepository: $sso->webAuthnRepository, userRepository: $userRepo,
                    currentUser: $currUser, ticketIssuer: $sso->mfaTicketIssuer, session: $sess,
                    reAuthService: $reAuth, lockoutManager: $lockoutManager
                ),
                'sso_public' => new SsoPublicApiController(
                    responseFactory: $psr17, orchestrator: $sso->orchestrator,
                    session: $sess, lockoutManager: $lockoutManager
                ),
                'sso_admin' => new SsoProviderManagementApiController(
                    $psr17, $sso->providerRepository, $sso->oidcDiscoveryService, $permissionGuard, $reAuth, $sess
                ),
                'cluster_node' => new \App\Core\Tier\Presentation\Api\ClusterNodeHandshakeApiController(
                    $psr17,
                    new \App\Core\Tier\Application\Service\NodeClusterIdentityService(null, null, null, $clusterRepo),
                    null, $permissionGuard, $contextFactory
                ),
                'server_instances' => new \App\Core\Tier\Presentation\Api\ServerInstancesApiController(
                    $psr17,
                    new \App\Core\Tier\Application\Service\TierTopologyService($pdo, null, $clusterPairingSvc),
                    $clusterPairingSvc, null, $permissionGuard, $sess
                ),
                'sudo_api' => new SudoApiController($psr17, $reAuth, $currUser, $sess, auditLogger: $auditLogger),
                'sudo_mw' => new SudoModeMiddleware($reAuth, $psr17, $sess, $currUser),
            ];
        };

        return [
            LazyServiceProxyFactory::proxy(WebAuthnApiController::class, static fn() => $resolve()['webauthn']),
            LazyServiceProxyFactory::proxy(SsoPublicApiController::class, static fn() => $resolve()['sso_public']),
            LazyServiceProxyFactory::proxy(
                SsoProviderManagementApiController::class, static fn() => $resolve()['sso_admin']
            ),
            LazyServiceProxyFactory::proxy(
                \App\Core\Tier\Presentation\Api\ClusterNodeHandshakeApiController::class,
                static fn() => $resolve()['cluster_node']
            ),
            LazyServiceProxyFactory::proxy(
                \App\Core\Tier\Presentation\Api\ServerInstancesApiController::class,
                static fn() => $resolve()['server_instances']
            ),
            LazyServiceProxyFactory::proxy(SudoApiController::class, static fn() => $resolve()['sudo_api']),
            LazyServiceProxyFactory::proxy(SudoModeMiddleware::class, static fn() => $resolve()['sudo_mw']),
        ];
    }
}
