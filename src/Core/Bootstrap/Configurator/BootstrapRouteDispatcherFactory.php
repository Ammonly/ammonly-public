<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Presentation\Web\AccessWebController;
use App\Core\Api\Presentation\ApiDispatcher;
use App\Core\Api\Presentation\Web\OpenApiDocController;
use App\Core\Bootstrap\Support\LazyServiceProxyFactory;
use App\Core\DataExchange\Application\Service\DataExportService;
use App\Core\DataExchange\Application\Service\DataImportService;
use App\Core\DataExchange\Infrastructure\Repository\SqlImportJobRepository;
use App\Core\DataExchange\Presentation\Htmx\DataExchangeHtmxController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Api\FilterColumnsApiController;
use App\Core\Engine\Presentation\Api\MediaUploadApiControllerInterface;
use App\Core\Engine\Presentation\Api\ModuleFieldsApiController;
use App\Core\Engine\Presentation\Api\ModuleRelationsApiController;
use App\Core\Engine\Presentation\Api\PicklistValuesApiController;
use App\Core\Engine\Presentation\Api\RelationMmApiController;
use App\Core\Engine\Presentation\Web\CentralEngineWebController;
use App\Core\Instance\Application\Service\InstanceContextManager;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\ModuleBuilder\Application\Service\ModuleBuilderService;
use App\Core\ModuleBuilder\Presentation\Web\BuildersHubWebController;
use App\Core\ModuleBuilder\Presentation\Web\ModuleBuilderWebController;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Translation\Presentation\Api\LanguageTranslationsApiController;
use App\Modules\Panel\Server\About\Presentation\Web\AboutRequirementsWebController;
use App\Modules\Panel\Automation\Workflows\Infrastructure\DataExchange\WorkflowPackageExportProvider;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRepository;
use App\Modules\Workspace\Desk\Calendar\Presentation\Web\CalendarRsvpWebController;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\CommentsHtmxController;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\MentionsHtmxController;
use App\Modules\Workspace\Start\Comments\Presentation\Web\CommentAttachmentDownloadWebController;
use App\Modules\Workspace\Start\Comments\Presentation\Web\MentionsWebController;
use App\Modules\Panel\Finance\Currencies\Presentation\Web\CurrenciesWebController;
use App\Core\Dashboard\Presentation\Api\DashboardApiController;
use App\Core\Dashboard\Presentation\Htmx\DashboardHtmxController;
use App\Core\Dashboard\Presentation\Web\DashboardWebController;
use App\Modules\Panel\System\DataMapping\Presentation\Htmx\DataMappingHtmxController;
use App\Modules\Panel\System\DataMapping\Presentation\Web\DataMappingWebController;
use App\Modules\Workspace\Desk\Dav\Presentation\Web\DavSetupWebController;
use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Workspace\Desk\Documents\Presentation\Web\DocumentDownloadWebController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsSettingsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Web\LineItemsSettingsWebController;
use App\Modules\Panel\Logs\LogsApi\Presentation\Api\JsErrorLogApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\MailTemplateWebController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\WebmailWebController;
use App\Modules\Workspace\Desk\Maps\Presentation\Htmx\MapHtmxController;
use App\Modules\Workspace\Desk\Maps\Presentation\Web\MapWebController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfQueueHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfSignatureHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Web\DocumentVerificationWebController;
use App\Modules\Panel\System\Pdf\Presentation\Web\PdfWebController;
use App\Modules\Workspace\Sales\Quotes\Presentation\Web\QuoteConversionWebController;
use App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController;
use App\Modules\Panel\Finance\Taxes\Presentation\Web\TaxSettingsWebController;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\GuestOnlyMiddleware;
use App\Modules\Workspace\Start\Users\Presentation\Web\AuthController;
use App\Modules\Workspace\Start\Users\Presentation\Web\ImpersonationWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Router\UrlMatcherInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Factory responsible for assembling the central BootstrapRouteDispatcher and registering its DI definitions.
 */
final readonly class BootstrapRouteDispatcherFactory
{
    private const string LOGS_SUBPATH = '/storage/logs';

    public function __construct(
        private Psr17Factory $psr17Factory,
        private CurrentUser $currentUser,
        private SessionInterface $session,
        private SqlUserRepository $userRepository
    ) {
    }

    /**
     * Builds DI container definitions for all controllers and middlewares used by BootstrapRouteDispatcher.
     *
     * @param array<string, mixed> $context
     * @return array<class-string, object|null>
     */
    public function buildControllerDefinitions(
        SecurityAndTemplateConfigurator $sec,
        string $basePath,
        AuthController $authController,
        ApiDispatcher $apiDispatcher,
        BootstrapEngineFactory $engineFactory,
        array $context
    ): array {
        /** @var MetadataRepositoryInterface $metadataRepo */
        $metadataRepo = $context['metadata'];
        /** @var InstanceContextManager $instanceContextManager */
        $instanceContextManager = $context['instance_context'];
        $appProfile = (string) ($context['app_profile'] ?? 'admin');

        $pdo = $engineFactory->universalCrudService->getPersistenceManager()->getPdo();
        $contextFactory = new PermissionContextFactory($this->session, $pdo, $appProfile);
        $permissionGuard = $engineFactory->universalCrudService->getPermissionGuard();
        $psr17 = $this->psr17Factory;
        $openApiDocController = LazyServiceProxyFactory::proxy(
            OpenApiDocController::class,
            static fn(): OpenApiDocController => new OpenApiDocController(
                $psr17,
                $sec->twig,
                $sec->activeProfile,
                new \App\Core\Api\Application\Compiler\TierApiCompilerService($pdo),
                $contextFactory,
                $permissionGuard
            )
        );
        $jsErrorLogApiController = new JsErrorLogApiController(
            $this->psr17Factory,
            $basePath . self::LOGS_SUBPATH,
            $sec->securityAuditLogger
        );
        $authMiddleware = new AuthenticatedOnlyMiddleware($this->currentUser, $this->psr17Factory, $this->session);
        $guestMiddleware = new GuestOnlyMiddleware($this->currentUser, $this->psr17Factory);
        $extraCache = null;
        $resolveExtra = static function () use (
            &$extraCache, $psr17, $sec, $appProfile, $pdo, $metadataRepo, $engineFactory
        ): array {
            return $extraCache ??= self::buildExtraControllers(
                $psr17, $sec, $appProfile, $pdo, $metadataRepo, $engineFactory
            );
        };

        return [
            OpenApiDocController::class                    => $openApiDocController,
            JsErrorLogApiController::class                 => $jsErrorLogApiController,
            ApiDispatcher::class                           => $apiDispatcher,
            AuthController::class                          => $authController,
            CentralEngineWebController::class              => $engineFactory->centralEngineWebController,
            CentralEngineApiController::class              => $engineFactory->centralEngineApiController,
            PicklistValuesApiController::class             => $engineFactory->picklistValuesApiController,
            ModuleFieldsApiController::class               => $engineFactory->moduleFieldsApiController,
            ModuleRelationsApiController::class            => $engineFactory->moduleRelationsApiController,
            MetadataRepositoryInterface::class             => $metadataRepo,
            SqlUserRepository::class                       => $this->userRepository,
            CurrentUser::class                             => $this->currentUser,
            SessionInterface::class                        => $this->session,
            PermissionContextFactory::class                => $contextFactory,
            AuthenticatedOnlyMiddleware::class             => $authMiddleware,
            GuestOnlyMiddleware::class                     => $guestMiddleware,
            CsrfMiddleware::class                          => $sec->csrfMiddleware,
            Psr17Factory::class                            => $this->psr17Factory,
            InstanceContextManagerInterface::class         => $instanceContextManager,
            RelationMmApiController::class                 => $engineFactory->relationMmApiController,
            DavSetupWebController::class                   => $context['dav_setup'] ?? null,
            WebmailWebController::class                    => $context['webmail_web'] ?? null,
            WebmailHtmxController::class                   => $context['webmail_htmx'] ?? null,
            TwigEnvironment::class                         => $sec->twig,
            MediaUploadApiControllerInterface::class       => $engineFactory->mediaUploadApiController,
            DocumentDownloadWebController::class           => $engineFactory->documentDownloadWebController,
            MapWebController::class                        => $context['map_web'] ?? null,
            MapHtmxController::class                       => $context['map_htmx'] ?? null,
            PdfHtmxController::class                       => $context['pdf_htmx'] ?? null,
            PdfWebController::class                        => $context['pdf_web'] ?? null,
            DocumentVerificationWebController::class       => $context['doc_verification'] ?? null,
            PdfSignatureHtmxController::class              => $context['pdf_signature_htmx'] ?? null,
            PdfQueueHtmxController::class                  => $context['pdf_queue_htmx'] ?? null,
            MailTemplateWebController::class               => $context['mail_template_web'] ?? null,
            AccessWebController::class                     => $context['access_web'] ?? null,
            CommentsHtmxController::class                  => $context['comments_htmx'] ?? null,
            CommentAttachmentDownloadWebController::class  => $context['comment_attachment_download_web'] ?? null,
            MentionsWebController::class                   => $context['mentions_web'] ?? null,
            MentionsHtmxController::class                  => $context['mentions_htmx'] ?? null,
            ImpersonationWebController::class              => $context['impersonation_web'] ?? null,
            DashboardWebController::class                  => $context['dashboard_web'] ?? null,
            DashboardApiController::class                  => $context['dashboard_api'] ?? null,
            DashboardHtmxController::class                 => $context['dashboard_htmx'] ?? null,
            TaxSettingsWebController::class                => $context['tax_web'] ?? null,
            TaxHtmxController::class                       => $context['tax_htmx'] ?? null,
            DiscountSettingsWebController::class           => $context['discount_web'] ?? null,
            DiscountHtmxController::class                  => $context['discount_htmx'] ?? null,
            LineItemsSettingsWebController::class          => $context['inventory_web'] ?? null,
            LineItemsSettingsHtmxController::class         => $context['inventory_htmx'] ?? null,
            LineItemsHtmxController::class            => $context['inventory_items_htmx'] ?? null,
            DataMappingWebController::class                => $context['mapping_web'] ?? null,
            DataMappingHtmxController::class               => $context['mapping_htmx'] ?? null,
            QuoteConversionWebController::class            => $context['quote_conversion_web'] ?? null,
            CurrenciesWebController::class                 => $context['currencies_web'] ?? null,
            LanguageTranslationsApiController::class       => $engineFactory->languageTranslationsApiController,
            DataExchangeHtmxController::class              => LazyServiceProxyFactory::proxy(
                DataExchangeHtmxController::class,
                static fn(): DataExchangeHtmxController => $resolveExtra()['data_exchange_htmx']
            ),
            ModuleBuilderWebController::class              => LazyServiceProxyFactory::proxy(
                ModuleBuilderWebController::class,
                static fn(): ModuleBuilderWebController => $resolveExtra()['module_builder_web']
            ),
            CalendarRsvpWebController::class               => $context['calendar_rsvp_web'] ?? null,
            BuildersHubWebController::class                => LazyServiceProxyFactory::proxy(
                BuildersHubWebController::class,
                static fn(): BuildersHubWebController => $resolveExtra()['builders_hub_web']
            ),
            AboutRequirementsWebController::class          => $engineFactory->aboutRequirementsWebController,
            FilterColumnsApiController::class              => $engineFactory->filterColumnsApiController,
        ];
    }

    /**
     * Resolves a BootstrapRouteDispatcher directly from a configured PSR-11 DI container.
     */
    public static function fromContainer(
        ContainerInterface $container,
        string $appProfile = 'admin'
    ): BootstrapRouteDispatcher {
        $opt = static fn(string $id): ?object => $container->has($id) && is_object($svc = $container->get($id))
            ? $svc
            : null;

        $davCtrl = $opt(DavSetupWebController::class);
        $twigEnv = $opt(TwigEnvironment::class);

        /** @psalm-suppress MixedArgument */
        return new BootstrapRouteDispatcher(
            $container->get(OpenApiDocController::class),
            $container->get(JsErrorLogApiController::class),
            $container->get(ApiDispatcher::class),
            $container->get(AuthController::class),
            $container->get(CentralEngineWebController::class),
            $container->get(CentralEngineApiController::class),
            $container->get(PicklistValuesApiController::class),
            $container->get(ModuleFieldsApiController::class),
            $container->get(ModuleRelationsApiController::class),
            $container->get(MetadataRepositoryInterface::class),
            $container->get(SqlUserRepository::class),
            $container->get(CurrentUser::class),
            $container->get(SessionInterface::class),
            $container->get(PermissionContextFactory::class),
            $container->get(AuthenticatedOnlyMiddleware::class),
            $container->get(GuestOnlyMiddleware::class),
            $container->get(CsrfMiddleware::class),
            $container->get(Psr17Factory::class),
            $opt(InstanceContextManagerInterface::class),
            $opt(RelationMmApiController::class),
            ($davCtrl instanceof DavSetupWebController && $twigEnv instanceof TwigEnvironment)
                ? $davCtrl->withTwig($twigEnv) : $davCtrl,
            $opt(WebmailWebController::class),
            $opt(WebmailHtmxController::class),
            $twigEnv,
            $opt(MediaUploadApiControllerInterface::class),
            $opt(DocumentDownloadWebController::class),
            $opt(MapWebController::class),
            $opt(MapHtmxController::class),
            $opt(PdfHtmxController::class),
            $opt(PdfWebController::class),
            $opt(DocumentVerificationWebController::class),
            $opt(PdfSignatureHtmxController::class),
            $opt(PdfQueueHtmxController::class),
            $opt(MailTemplateWebController::class),
            $opt(AccessWebController::class),
            $opt(CommentsHtmxController::class),
            $opt(CommentAttachmentDownloadWebController::class),
            $opt(MentionsWebController::class),
            $opt(MentionsHtmxController::class),
            $opt(ImpersonationWebController::class),
            $opt(DashboardWebController::class),
            $opt(DashboardApiController::class),
            $opt(DashboardHtmxController::class),
            $appProfile,
            $opt(UrlMatcherInterface::class),
            $opt(TaxSettingsWebController::class),
            $opt(TaxHtmxController::class),
            $opt(DiscountSettingsWebController::class),
            $opt(DiscountHtmxController::class),
            $opt(LineItemsSettingsWebController::class),
            $opt(LineItemsSettingsHtmxController::class),
            $opt(LineItemsHtmxController::class),
            $opt(DataMappingWebController::class),
            $opt(DataMappingHtmxController::class),
            $opt(QuoteConversionWebController::class),
            $opt(CurrenciesWebController::class),
            $opt(LanguageTranslationsApiController::class),
            $opt(DataExchangeHtmxController::class),
            $opt(ModuleBuilderWebController::class),
            $opt(CalendarRsvpWebController::class),
            $opt(BuildersHubWebController::class),
            $opt(AboutRequirementsWebController::class),
            $opt(FilterColumnsApiController::class),
            $container
        );
    }

    /**
     * Creates and returns a fully configured BootstrapRouteDispatcher instance.
     *
     * @param array<string, mixed> $context
     */
    public function create(
        SecurityAndTemplateConfigurator $sec,
        string $basePath,
        AuthController $authController,
        ApiDispatcher $apiDispatcher,
        BootstrapEngineFactory $engineFactory,
        array $context
    ): BootstrapRouteDispatcher {
        $defs = $this->buildControllerDefinitions(
            $sec, $basePath, $authController, $apiDispatcher, $engineFactory, $context
        );
        $container = ContainerConfigurator::create($defs);

        return self::fromContainer($container, (string) ($context['app_profile'] ?? 'admin'));
    }

    /**
     * @return array{
     *     data_exchange_htmx: DataExchangeHtmxController,
     *     module_builder_web: ModuleBuilderWebController,
     *     builders_hub_web: BuildersHubWebController
     * }
     */
    private static function buildExtraControllers(
        Psr17Factory $psr17Factory,
        SecurityAndTemplateConfigurator $sec,
        string $appProfile,
        \PDO $pdo,
        MetadataRepositoryInterface $metadataRepo,
        BootstrapEngineFactory $engineFactory
    ): array {
        $permissionGuard = $engineFactory->centralEngineApiController->getCrudService()->getPermissionGuard();
        $crudService = $engineFactory->centralEngineApiController->getCrudService();
        $tierPrefix = (new TierPrefixResolver())->resolvePrefix($appProfile);
        $pkgProviders = [
            new WorkflowPackageExportProvider(
                new SqlWorkflowRepository($pdo, $tierPrefix), $crudService, $permissionGuard
            ),
        ];
        $exportService = new DataExportService($crudService, $pdo, $tierPrefix, $permissionGuard, $pkgProviders);
        $rowNormalizer = new \App\Core\DataExchange\Domain\Service\ImportRowNormalizer(
            new \App\Core\DataExchange\Domain\Service\UiTypeImportValidator(null, $engineFactory->uiTypeRegistry)
        );
        $importService = new DataImportService(
            $crudService, $pdo, $tierPrefix, $permissionGuard,
            DataImportService::MAX_SYNC_ROWS, DataImportService::MAX_BACKGROUND_ROWS, $pkgProviders, $rowNormalizer
        );
        $dataExchangePortal = new \App\Core\DataExchange\Application\Service\DataExchangePortalService(
            $metadataRepo, new SqlImportJobRepository($pdo, $tierPrefix)
        );
        $dataExchangeHtmxController = new DataExchangeHtmxController(
            $exportService, $importService, $dataExchangePortal, $sec->twig, $psr17Factory, $permissionGuard
        );
        $moduleBuilderService = new ModuleBuilderService(
            $pdo, null, $tierPrefix, null, null, null, null, $permissionGuard
        );
        $moduleBuilderWebController = new ModuleBuilderWebController(
            $moduleBuilderService, $sec->twig, $psr17Factory, $appProfile, $permissionGuard
        );
        $buildersHubWebController = new BuildersHubWebController($psr17Factory, $permissionGuard);

        return [
            'data_exchange_htmx' => $dataExchangeHtmxController,
            'module_builder_web' => $moduleBuilderWebController,
            'builders_hub_web'   => $buildersHubWebController,
        ];
    }
}
