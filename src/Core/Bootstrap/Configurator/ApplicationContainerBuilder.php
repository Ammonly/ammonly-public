<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Api\Client\ClusterAwareTierApiClient;
use App\Core\Api\Client\InternalSubRequestApiClient;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Repository\ApiLoggerInterface;
use App\Core\Api\Domain\Service\PayloadSanitizer;
use App\Core\Api\Infrastructure\Repository\SqlApiLoggerRepository;
use App\Core\Api\Presentation\ApiDispatcher;
use App\Core\Audit\Application\Service\AuditIntegrityService;
use App\Core\Audit\Application\Service\AuditRetentionService;
use App\Core\Audit\Application\Service\SecurityAuditLogger;
use App\Core\Audit\Presentation\Api\AuditApiController;
use App\Core\Cron\Presentation\Api\CronApiController;
use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\Database\YiiDbConnectionFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\RecordConversionPipelineServiceInterface;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\DataSource\DynamicDataProviderRegistry;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Settings\EngineSettings;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Api\SalesConversionApiController;
use App\Core\Engine\Presentation\Web\CentralEngineWebController;
use App\Core\Event\RecordEventListenerRegistry;
use App\Core\Event\SystemEventDispatcher;
use App\Core\Layout\Presentation\Api\LayoutApiController;
use App\Core\Memory\Infrastructure\YiiStateResetterBridge;
use App\Core\Preference\Presentation\Api\UserPreferencesApiController;
use App\Core\Profile\Application\Service\ProfileManager;
use App\Core\Profile\Domain\Model\Profile;
use App\Core\Router\AppRouterFactory;
use App\Core\Security\Cryptography\ActorTokenSigner;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Http\SsrfPinnedHttpClient;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Infrastructure\Clock\SystemClock;
use App\Core\Settings\Presentation\Api\SettingsApiController;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Translation\Presentation\Api\TranslationApiController;
use App\Modules\Panel\Server\About\Presentation\Api\AboutLicensesApiController;
use App\Modules\Panel\Server\About\Presentation\Api\AboutRequirementsApiController;
use App\Modules\Panel\Server\About\Presentation\Web\AboutRequirementsWebController;
use App\Modules\Panel\Finance\Currencies\Presentation\Api\CurrenciesApiController;
use App\Modules\Panel\Finance\Currencies\Presentation\Web\CurrenciesWebController;
use App\Core\Dashboard\Application\Service\DashboardCalendarActionService;
use App\Core\Dashboard\Application\Service\DashboardWidgetsService;
use App\Core\Dashboard\Presentation\Api\DashboardApiController;
use App\Core\Dashboard\Presentation\Htmx\DashboardHtmxController;
use App\Core\Dashboard\Presentation\Web\DashboardWebController;
use App\Modules\Panel\System\DataMapping\Presentation\Htmx\DataMappingHtmxController;
use App\Modules\Panel\System\DataMapping\Presentation\Web\DataMappingWebController;
use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsSettingsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Web\LineItemsSettingsWebController;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\MailApiController;
use App\Modules\Panel\System\Menu\Presentation\Api\MenuApiController;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use App\Modules\Workspace\Sales\Quotes\Presentation\Web\QuoteConversionWebController;
use App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController;
use App\Modules\Panel\Finance\Taxes\Presentation\Web\TaxSettingsWebController;
use App\Modules\Workspace\Start\Users\Application\Service\UserImpersonationService;
use App\Modules\Workspace\Marketing\Carts\Presentation\Web\CartsConversionWebController;
use App\Modules\Workspace\Marketing\Inquiries\Application\Service\InquiriesConversationServiceInterface;
use App\Modules\Workspace\Marketing\Inquiries\Presentation\Htmx\InquiriesHtmxController;
use App\Modules\Workspace\Marketing\Inquiries\Presentation\Web\InquiriesConversionWebController;
use App\Modules\Workspace\Start\Users\Presentation\Api\AuthApiController;
use App\Modules\Workspace\Start\Users\Presentation\Web\AuthController;
use App\Modules\Workspace\Start\Users\Presentation\Web\ImpersonationWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface as SimpleCacheInterface;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\LoaderInterface;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Di\StateResetter;
use Yiisoft\Router\UrlMatcherInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/** Builds DI definitions and configures the PSR-11 dependency injection container. */
final readonly class ApplicationContainerBuilder
{
    /**
     * @param array<string, mixed> $baseServices
     * @param array<string, mixed> $dashboard
     * @param array<string, mixed> $commerce
     * @return array<string, mixed>
     */
    public function buildContainerServices(array $baseServices, array $dashboard, array $commerce): array
    {
        return array_merge($baseServices, [
            'dashboard_widgets_service' => $dashboard['widgets_service'],
            'dashboard_action_service' => $dashboard['action_service'],
            'dashboard_htmx' => $dashboard['htmx'], 'dashboard_web' => $dashboard['web'],
            'tax_web' => $commerce['tax_web'], 'tax_htmx' => $commerce['tax_htmx'],
            'discount_web' => $commerce['discount_web'], 'discount_htmx' => $commerce['discount_htmx'],
            'inventory_web' => $commerce['inventory_web'], 'inventory_htmx' => $commerce['inventory_htmx'],
            'inventory_items_htmx' => $commerce['inventory_items_htmx'],
            'mapping_web' => $commerce['mapping_web'], 'mapping_htmx' => $commerce['mapping_htmx'],
            'quote_conversion_web' => $commerce['quote_conversion_web'],
            'currencies_web' => $commerce['currencies_web'], 'currencies_api' => $commerce['currencies_api'],
            'sales_workflow' => $commerce['sales_workflow'] ?? [],
        ]);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $domainServices
     * @param array<string, mixed> $services
     */
    public function build(array $context, array $domainServices, array $services): ContainerInterface
    {
        $coreDefinitions = $this->createCoreDefinitions($context, $domainServices, $services);

        /** @var SecurityAndTemplateConfigurator $sec */
        $sec = $services['sec'];
        $basePath = (string) ($services['basePath'] ?? dirname(__DIR__, 4));
        $moduleDefinitions = ModuleDiRegistry::loadModuleDefinitions($basePath, $sec->activeProfile->name);
        $profileDefinitions = $sec->profileManager->loadDiDefinitions($sec->activeProfile);
        $extensionDefinitions = ModuleDiRegistry::loadExtensionOverrideDefinitions(
            $basePath, $sec->activeProfile->name
        );
        $providers = [
            \App\Core\Bootstrap\Provider\CoreServiceProvider::class,
            \App\Core\Bootstrap\Provider\SecurityServiceProvider::class,
            \App\Core\Bootstrap\Provider\EngineServiceProvider::class,
            \App\Core\Bootstrap\Provider\I18nServiceProvider::class,
            \App\Core\Sync\Config\SyncModuleServiceProvider::class,
            ...ModuleDiRegistry::loadModuleProviders($basePath, $sec->activeProfile->name),
        ];

        $container = ContainerConfigurator::create(
            ModuleDiKeyAggregator::mergeDefinitions(
                $moduleDefinitions,
                $profileDefinitions,
                $coreDefinitions,
                $extensionDefinitions
            ),
            $providers
        );
        $this->bindContainerExtensionListeners($container, $context, $domainServices);

        return $container;
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $domainServices
     */
    private function bindContainerExtensionListeners(
        ContainerInterface $container,
        array $context,
        array $domainServices,
    ): void {
        if (!$container->has(RecordEventListenerRegistry::class)) {
            return;
        }
        $centralApi = ($domainServices['centralEngineApiController'] ?? null) instanceof CentralEngineApiController
            ? $domainServices['centralEngineApiController']
            : null;
        $eventDispatcher = ($context['secContext']['eventDispatcher'] ?? null) instanceof SystemEventDispatcher
            ? $context['secContext']['eventDispatcher']
            : $centralApi?->getCrudService()->getEventDispatcher();
        if (!$eventDispatcher instanceof SystemEventDispatcher) {
            return;
        }
        $registry = $container->get(RecordEventListenerRegistry::class);
        if ($registry instanceof RecordEventListenerRegistry) {
            $eventDispatcher->attachExtensionRegistry($registry);
        }
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $domainServices
     * @param array<string, mixed> $services
     * @return array<string, mixed>
     */
    private function createCoreDefinitions(
        array $context,
        array $domainServices,
        array $services
    ): array {
        /** @var SecurityAndTemplateConfigurator $sec */
        $sec = $services['sec'];
        /** @var array<string, mixed> $apis */
        $apis = $services['apis'];
        $prefix = (string)($services['prefix'] ?? (new TierPrefixResolver())->resolvePrefix());
        $pdo = $context['pdo'];
        $psr17Factory = $context['psr17Factory'];
        $session = $context['session'];
        $currentUser = $context['currentUser'];
        $cache = $context['cache'];
        $metadataRepo = $context['metadataRepo'];
        $centralEngineApiController = $domainServices['centralEngineApiController'];
        $engineFactory = $domainServices['engineFactory'];
        $authController = $context['secContext']['authController'];
        $i18n = $context['secContext']['i18n'];
        /** @var ApiDispatcher|null $apiDispatcher */
        $apiDispatcher = $services['api_dispatcher'] ?? null;
        $activeTier = AppTier::fromProfile($sec->activeProfile->name);
        $tierSigner = new TierCryptographicSigner();
        $actorSigner = \App\Core\Security\Cryptography\ActorTokenRuntimeFactory::createForTier($activeTier);

        $localSubRequestClient = $apiDispatcher !== null
            ? new InternalSubRequestApiClient(
                $apiDispatcher, $psr17Factory, $tierSigner, $activeTier, $currentUser, $actorSigner, $session
            )
            : null;
        $tierApiClient = $this->createClusterAwareTierClient(
            $context, $services, $activeTier, $localSubRequestClient, $tierSigner, $actorSigner
        );
        \App\Core\Api\Client\ClusterTierClientRuntimeRegistry::set($tierApiClient);

        /** @var array<string, mixed> $dispatcherDefs */
        $dispatcherDefs = is_array($services['dispatcher_defs'] ?? null) ? $services['dispatcher_defs'] : [];
        $appProfile = (string) ($services['app_profile'] ?? $sec->activeProfile->name);
        $cacheHandler = ($context['cacheHandler'] ?? null) instanceof SimpleCacheInterface
            ? $context['cacheHandler']
            : null;
        $stateResetterBridge = new YiiStateResetterBridge(
            [
                $metadataRepo,
                $context['secContext']['accessRepo'] ?? null,
                $services['profile_repo'] ?? null,
                $context['sessionSecurityValidator'] ?? null,
                $sec->twigPermissionExtension,
            ],
            $currentUser instanceof CurrentUser ? $currentUser : null,
            $pdo instanceof PDO ? $pdo : null
        );

        return array_merge($dispatcherDefs, [
            PDO::class                             => $pdo,
            ConnectionInterface::class             => static fn(): ConnectionInterface =>
                YiiDbConnectionFactory::create([], null, $prefix),
            Psr17Factory::class                    => $psr17Factory,
            SessionInterface::class                => $session,
            CurrentUser::class                     => $currentUser,
            CacheInterface::class                  => $cache,
            YiiStateResetterBridge::class          => $stateResetterBridge,
            StateResetter::class                   => static fn(ContainerInterface $c): StateResetter =>
                YiiStateResetterBridge::createStateResetter($c),
            MetadataRepositoryInterface::class     => $metadataRepo,
            AccessRepositoryInterface::class       => $context['secContext']['accessRepo'] ?? null,
            \Yiisoft\Access\AccessCheckerInterface::class => $context['secContext']['accessChecker'] ?? null,
            \App\Core\Access\Application\Service\YiiCapabilityAccessChecker::class =>
                $context['secContext']['accessChecker'] ?? null,
            PermissionGuard::class                 => $centralEngineApiController->getCrudService()->getGuard(),
            UrlMatcherInterface::class             => static fn(): UrlMatcherInterface =>
                AppRouterFactory::createMatcher($cacheHandler, $appProfile),
            BootstrapRouteDispatcher::class        => static fn(ContainerInterface $c): BootstrapRouteDispatcher =>
                BootstrapRouteDispatcher::fromContainer($c, $appProfile),
            TierCryptographicSigner::class         => $tierSigner,
            ActorTokenSigner::class                => $actorSigner,
            TierApiClientInterface::class          => $tierApiClient,
            InternalSubRequestApiClient::class     => $localSubRequestClient,
            ApiDispatcher::class                   => $apiDispatcher,
            TwigEnvironment::class                 => $sec->twig,
            \App\Core\Security\Twig\TwigPermissionExtension::class => $sec->twigPermissionExtension,
            LoaderInterface::class                 => $sec->twig->getLoader(),
            UniversalCrudService::class            => $centralEngineApiController->getCrudService(),
            \App\Core\Engine\Application\Persistence\UniversalPersistenceManager::class =>
                $centralEngineApiController->getCrudService()->getPersistenceManager(),
            CentralEngineApiController::class      => $centralEngineApiController,
            CentralEngineWebController::class      => $engineFactory->centralEngineWebController,
            AuthApiController::class               => $apis['auth'],
            AuthController::class                  => $authController,
            MenuApiController::class               => $i18n->menuApiController,
            AboutLicensesApiController::class      => $apis['licenses'],
            AboutRequirementsApiController::class  => $apis['requirements'],
            AboutRequirementsWebController::class  => $engineFactory->aboutRequirementsWebController,
            TranslationApiController::class        => $i18n->translationApiController,
            SettingsApiController::class           => $i18n->settingsApiController,
            LayoutApiController::class             => $i18n->layoutApiController,
            CronApiController::class               => $i18n->cronApiController,
            MailApiController::class               => $apis['mail'],
            AuditApiController::class              => $sec->auditApiController,
            SecurityAuditLogger::class             => $sec->securityAuditLogger,
            \App\Core\Audit\Application\Service\SecurityAuditLoggerInterface::class => $sec->securityAuditLogger,
            AuditIntegrityService::class           => $sec->auditIntegrityService,
            AuditRetentionService::class           => $sec->auditRetentionService,
            ProfileManager::class                  => $sec->profileManager,
            Profile::class                         => $sec->activeProfile,
            EngineSettings::class                  => static fn(): EngineSettings =>
                new EngineSettings($pdo, $prefix),
            AuditRepositoryInterface::class        => $services['audit_repo'] ?? null,
            DynamicDataProviderRegistry::class     => $services['data_providers'] ?? null,
            ApiLoggerInterface::class              => static fn(): ApiLoggerInterface =>
                new SqlApiLoggerRepository($pdo),
            PayloadSanitizer::class                => static fn(): PayloadSanitizer =>
                new PayloadSanitizer(),
            ...$this->createFoundationDefinitions($pdo instanceof PDO ? $pdo : null),
            UserImpersonationService::class        => $services['impersonation_service'] ?? null,
            ImpersonationWebController::class      => $services['impersonation_web'] ?? null,
            ProfilePermissionRepositoryInterface::class => $services['profile_repo'] ?? null,
            DashboardWidgetsService::class        => $services['dashboard_widgets_service'] ?? null,
            DashboardCalendarActionService::class => $services['dashboard_action_service'] ?? null,
            DashboardApiController::class         => $apis['dashboard'] ?? null,
            DashboardHtmxController::class        => $services['dashboard_htmx'] ?? null,
            DashboardWebController::class         => $services['dashboard_web'] ?? null,
            TaxSettingsWebController::class       => $services['tax_web'] ?? null,
            TaxHtmxController::class              => $services['tax_htmx'] ?? null,
            DiscountSettingsWebController::class  => $services['discount_web'] ?? null,
            DiscountHtmxController::class         => $services['discount_htmx'] ?? null,
            LineItemsSettingsWebController::class => $services['inventory_web'] ?? null,
            LineItemsSettingsHtmxController::class => $services['inventory_htmx'] ?? null,
            LineItemsHtmxController::class   => $services['inventory_items_htmx'] ?? null,
            DataMappingWebController::class       => $services['mapping_web'] ?? null,
            DataMappingHtmxController::class      => $services['mapping_htmx'] ?? null,
            QuoteConversionWebController::class   => $services['quote_conversion_web'] ?? null,
            CurrenciesWebController::class        => $services['currencies_web'] ?? null,
            CurrenciesApiController::class        => $services['currencies_api'] ?? null,
            SalesConversionApiController::class   => $apis['sales_conversion'] ?? null,
            RecordConversionPipelineServiceInterface::class =>
                $services['sales_workflow']['conversion_pipeline'] ?? null,
            InquiriesConversationServiceInterface::class =>
                $services['sales_workflow']['inquiries_conversation_service'] ?? null,
            InquiriesHtmxController::class        => $services['sales_workflow']['inquiries_htmx'] ?? null,
            InquiriesConversionWebController::class =>
                $services['sales_workflow']['inquiries_conversion_web'] ?? null,
            CartsConversionWebController::class   => $services['sales_workflow']['carts_conversion_web'] ?? null,
        ]);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $services
     */
    private function createClusterAwareTierClient(
        array $context,
        array $services,
        AppTier $activeTier,
        ?TierApiClientInterface $localClient,
        TierCryptographicSigner $signer,
        ?\App\Core\Security\Cryptography\ActorTokenSigner $actorSigner = null,
    ): ?TierApiClientInterface {
        if (!$activeTier->isControlPlane()) {
            return $localClient;
        }
        $pdo = ($context['pdo'] ?? null) instanceof PDO ? $context['pdo'] : null;
        $basePath = (string) ($services['basePath'] ?? dirname(__DIR__, 4));
        $currentUser = ($context['currentUser'] ?? null) instanceof CurrentUser ? $context['currentUser'] : null;
        $session = ($context['session'] ?? null) instanceof SessionInterface ? $context['session'] : null;

        return new ClusterAwareTierApiClient(
            $activeTier,
            $localClient,
            new \App\Core\Tier\Application\Service\TierTopologyService($pdo),
            new \App\Core\Tier\Application\Service\ClusterPeerKeyStore($basePath),
            $signer,
            $basePath,
            null,
            $currentUser,
            $actorSigner,
            $session
        );
    }

    /** @return array<class-string, callable> */
    private function createFoundationDefinitions(?PDO $pdo): array
    {
        return [
            ClockInterface::class        => static fn(): ClockInterface => new SystemClock(),
            SystemClock::class           => static fn(): SystemClock => new SystemClock(),
            SsrfPinnedHttpClient::class  => static fn(): SsrfPinnedHttpClient => new SsrfPinnedHttpClient(),
            SqlTransactionManager::class => static fn(): ?SqlTransactionManager =>
                $pdo !== null ? SqlTransactionManager::forPdo($pdo) : null,
        ];
    }
}
