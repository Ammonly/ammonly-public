<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\ModuleAccessAuthorizer;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Infrastructure\Repository\SqlRecordCoOwnerRepository;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Template\Application\Service\Enricher\TemplateCounterpartyEnricher;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Template\Application\Service\TemplateVariableResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Application\Service\MailHtmlSanitizer;
use App\Modules\Mail\Application\Service\EmailContextAssociationService;
use App\Modules\Mail\Application\Service\MailDateFormatService;
use App\Modules\Mail\Application\Service\WebmailAuthService;
use App\Modules\Mail\Application\Service\WebmailFolderService;
use App\Modules\Mail\Application\Service\WebmailSenderService;
use App\Modules\Mail\Application\Service\WebmailSyncService;
use App\Modules\Mail\Config\WebmailPresentationBootstrapFactory;
use App\Modules\Mail\Infrastructure\Protocol\MailProtocolDriverRegistry;
use App\Modules\Mail\Infrastructure\Repository\SqlMailRepository;
use App\Modules\Mail\Infrastructure\Repository\SqlMailTemplateRepository;
use App\Modules\Mail\Presentation\Api\WebmailApiController;
use App\Modules\Mail\Presentation\Api\WebmailEventsApiController;
use App\Modules\Mail\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Mail\Presentation\Web\MailTemplateWebController;
use App\Modules\Mail\Presentation\Web\WebmailWebController;
use App\Modules\Map\Application\Service\IpGeolocationService;
use App\Modules\Map\Application\Service\MapGeocodingService;
use App\Modules\Map\Application\Service\MapRoutingService;
use App\Modules\Map\Infrastructure\Client\AmmonlyMapApiClient;
use App\Modules\Map\Infrastructure\GeoIp\MaxMindMmdbReader;
use App\Modules\Map\Infrastructure\Provider\AmmonlyLocalMapProvider;
use App\Modules\Map\Infrastructure\Provider\MapTilerMapProvider;
use App\Modules\Map\Infrastructure\Provider\SmartMapLoadBalancer;
use App\Modules\Map\Infrastructure\Repository\SqlMapRecordRepository;
use App\Modules\Map\Presentation\Api\MapApiController;
use App\Modules\Map\Presentation\Htmx\MapHtmxController;
use App\Modules\Map\Presentation\Web\MapWebController;
use App\Modules\Pdf\Application\Service\PdfFilenameGenerator;
use App\Modules\Pdf\Application\Service\PdfGeneratorService;
use App\Modules\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Pdf\Application\Service\PdfSignatureService;
use App\Modules\Pdf\Application\Task\ProcessPdfQueueTask;
use App\Modules\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use App\Modules\Pdf\Infrastructure\Driver\ChromiumRendererDriver;
use App\Modules\Pdf\Infrastructure\Repository\SqlDocumentVerificationRepository;
use App\Modules\Pdf\Infrastructure\Repository\SqlPdfQueueRepository;
use App\Modules\Pdf\Infrastructure\Repository\SqlPdfTemplateRepository;
use App\Modules\Pdf\Infrastructure\Repository\SqlPdfTemplateVersionRepository;
use App\Modules\Pdf\Presentation\Api\PdfApiController;
use App\Modules\Pdf\Presentation\Htmx\PdfHtmxController;
use App\Modules\Pdf\Presentation\Htmx\PdfQueueHtmxController;
use App\Modules\Pdf\Presentation\Htmx\PdfSignatureHtmxController;
use App\Modules\Pdf\Presentation\Web\DocumentVerificationWebController;
use App\Modules\Pdf\Presentation\Web\PdfWebController;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Bootstrap provider encapsulating instantiations of Webmail, Maps, and PDF subsystems.
 */
final readonly class PlatformFeaturesBootstrapProvider
{
    public function __construct(
        private Psr17Factory $psr17Factory,
        private CurrentUser $currentUser,
        private SessionInterface $session,
        private SqlUserRepository $userRepository
    ) {
    }

    /**
     * Initializes Webmail subsystem.
     *
     * @return array{
     *     apis: array<string, object>,
     *     webmail_web: WebmailWebController,
     *     webmail_htmx: WebmailHtmxController
     * }
     */
    public function initializeWebmail(
        ?PDO $pdo,
        SecurityAndTemplateConfigurator $sec,
        CacheInterface $cache,
        ?SqlMailRepository $sqlMailRepo = null,
        ?PdfGeneratorServiceInterface $pdfGenerator = null,
        ?PdfTemplateRepositoryInterface $pdfTemplateRepo = null
    ): array {
        $sqlMailRepo ??= new SqlMailRepository($pdo);
        $coOwnersRepo = new SqlRecordCoOwnerRepository($pdo);
        $enc = new AesGcmEncryptionService();
        $registry = new MailProtocolDriverRegistry();
        $sanitizer = new MailHtmlSanitizer();
        $mailGuard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $mailContextFactory = $pdo !== null
            ? new PermissionContextFactory($this->session, $pdo)
            : new PermissionContextFactory($this->session);

        $webmailAuth = new WebmailAuthService(
            $pdo, $sqlMailRepo, $coOwnersRepo, $enc, $registry, null, null, $mailGuard
        );
        $webmailFolder = new WebmailFolderService($pdo, $sqlMailRepo, $webmailAuth, $enc, $registry, $cache);
        $oauthTokens = new \App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService($enc, null, null, $pdo);
        $smimeCrypto = new \App\Modules\Mail\Application\Service\Security\SmimeCryptoService();
        $msgRuntime = WebmailPresentationBootstrapFactory::createMessageRuntime([
            'mail_repo' => $sqlMailRepo, 'co_owners' => $coOwnersRepo, 'encryption' => $enc,
            'registry' => $registry, 'sanitizer' => $sanitizer, 'date_format' => new MailDateFormatService(),
            'user_repo' => $this->userRepository, 'cache' => $cache, 'pdo' => $pdo,
            'oauth_token_service' => $oauthTokens, 'smime_crypto' => $smimeCrypto,
        ]);
        $webmailMessage = $msgRuntime['message_service'];
        $webmailSender = new WebmailSenderService(
            $sqlMailRepo, $coOwnersRepo, $enc, $registry, null, false, $cache, null, null, $oauthTokens, $smimeCrypto
        );
        $webmailWebController = new WebmailWebController(
            $sec->twig, $this->currentUser, $this->psr17Factory, $webmailAuth, null, $mailGuard, $mailContextFactory
        );

        $crmResolver = $pdo !== null
            ? new \App\Modules\Mail\Application\Service\Association\EmailContextCrmResolver(
                $pdo, null, null, null, null, null, $mailGuard
            )
            : null;
        $associationService = new EmailContextAssociationService(
            $pdo, $webmailMessage, null, $crmResolver, null, $mailGuard
        );
        $webmailHtmxController = WebmailPresentationBootstrapFactory::createHtmxController([
            'twig'                => $sec->twig,
            'current_user'        => $this->currentUser,
            'response_factory'    => $this->psr17Factory,
            'auth_service'        => $webmailAuth,
            'folder_service'      => $webmailFolder,
            'message_service'     => $webmailMessage,
            'sender_service'      => $webmailSender,
            'mail_repo'           => $sqlMailRepo,
            'pdo'                 => $pdo,
            'association_service' => $associationService,
            'pdf_generator'       => $pdfGenerator,
            'pdf_template_repo'   => $pdfTemplateRepo,
            'permission_guard'    => $mailGuard,
            'session'             => $this->session,
            'context_factory'     => $mailContextFactory,
            'encryption'          => $enc,
            'oauth_token_service' => $oauthTokens,
        ]);

        $webmailSync = new WebmailSyncService(
            $pdo, $sqlMailRepo, $enc, $registry, null, $oauthTokens,
            $msgRuntime['folder_cache'], $msgRuntime['message_cache']
        );
        $orgDomainService = new \App\Modules\Structure\Application\Service\OrganizationDomainService($pdo);
        $webmailApi = new WebmailApiController(
            $this->psr17Factory, $this->currentUser, $webmailAuth, $webmailFolder,
            $webmailMessage, $webmailSender, $webmailSync, $orgDomainService, null, null,
            $mailContextFactory, $mailGuard
        );
        $webmailEventsApi = new WebmailEventsApiController(
            $this->psr17Factory, $this->currentUser, $webmailAuth, $mailGuard, $mailContextFactory
        );

        return [
            'apis' => ['webmail' => $webmailApi, 'webmail_events' => $webmailEventsApi],
            'webmail_web'  => $webmailWebController,
            'webmail_htmx' => $webmailHtmxController,
        ];
    }

    /**
     * Initializes Maps subsystem.
     *
     * @return array{
     *     apis: array<string, object>,
     *     map_web: MapWebController,
     *     map_htmx: MapHtmxController
     * }
     */
    public function initializeMaps(
        ?PDO $pdo,
        SecurityAndTemplateConfigurator $sec
    ): array {
        $installerConfig = InstallerConfigLoader::load();
        $mapUrl = (string) ($installerConfig['maps']['api_url'] ?? $_ENV['AMMONLY_MAP_API_URL'] ?? '');
        $mapKey = (string) ($installerConfig['maps']['api_key'] ?? $_ENV['AMMONLY_MAP_API_KEY'] ?? '');
        $maptilerKey = (string) ($installerConfig['maps']['maptiler_key'] ?? $_ENV['MAPTILER_API_KEY']
            ?? MapTilerMapProvider::DEFAULT_KEY);
        $geoipDbPath = (string) ($installerConfig['maps']['geoip_db_path']
            ?? dirname(__DIR__, 4) . '/resources/geoip/GeoLite2-City.mmdb');

        $mapClient = new AmmonlyMapApiClient($mapUrl, $mapKey);
        $mmdbReader = new MaxMindMmdbReader($geoipDbPath);
        $ipGeoService = new IpGeolocationService($pdo, $mmdbReader);
        $smartLoadBalancer = new SmartMapLoadBalancer([
            new AmmonlyLocalMapProvider($mapClient),
            new MapTilerMapProvider($maptilerKey),
        ]);

        $geocodingService = new MapGeocodingService($mapClient);
        $routingService = new MapRoutingService($mapClient);
        $mapGuard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $mapContextFactory = new PermissionContextFactory($this->session, $pdo);
        $mapWebController = new MapWebController(
            $sec->twig, $this->currentUser, $this->psr17Factory, $mapClient,
            $smartLoadBalancer, $mapGuard, $mapContextFactory
        );
        $mapHtmxController = new MapHtmxController(
            $sec->twig, $this->psr17Factory, $mapClient,
            new \App\Modules\Map\Application\Service\MapModalApplicationService(
                new SqlMapRecordRepository($pdo), $ipGeoService
            ),
            $smartLoadBalancer, $mapGuard, $mapContextFactory
        );
        $mapApiController = new MapApiController(
            responseFactory: $this->psr17Factory, geocodingService: $geocodingService,
            routingService: $routingService, db: $pdo, ipGeoService: $ipGeoService,
            loadBalancer: $smartLoadBalancer, permissionGuard: $mapGuard, contextFactory: $mapContextFactory
        );

        return [
            'apis'     => ['maps' => $mapApiController],
            'map_web'  => $mapWebController,
            'map_htmx' => $mapHtmxController,
        ];
    }

    /**
     * Initializes PDF & Document Templates subsystem.
     *
     * @return array{
     *     apis: array<string, object>,
     *     pdf_htmx: PdfHtmxController,
     *     pdf_web: PdfWebController,
     *     doc_verification: DocumentVerificationWebController,
     *     pdf_signature_htmx: PdfSignatureHtmxController,
     *     pdf_queue_htmx: PdfQueueHtmxController,
     *     mail_template_web: MailTemplateWebController
     * }
     */
    public function initializePdf(
        ?PDO $pdo,
        SecurityAndTemplateConfigurator $sec,
        UniversalCrudService $crudService,
        ?string $prefix = null
    ): array {
        $tierResolver = new TierPrefixResolver();
        $pdfPrefix = ($prefix !== null && $prefix !== '')
            ? $prefix
            : $tierResolver->resolvePrefix();
        $tierContextService = new \App\Core\Tier\Application\Service\AdminTierContextService(
            $this->session,
            $tierResolver
        );
        $pdfContextFactory = new PermissionContextFactory($this->session, $pdo);
        $pdfGuard = $crudService->getGuard();
        $pdfRepo = new SqlPdfTemplateRepository($pdo, $pdfPrefix, $tierContextService);
        $versionRepo = new SqlPdfTemplateVersionRepository($pdo, $pdfRepo, $pdfPrefix);
        $counterpartyEnricher = new TemplateCounterpartyEnricher($pdo, $pdfPrefix, null, null, $pdfGuard);
        $resolver = new TemplateVariableResolver(
            pdo: $pdo,
            counterpartyEnricher: $counterpartyEnricher,
            tablePrefix: $pdfPrefix,
            defaultGuard: $pdfGuard,
        );
        $compiler = new TemplateCompilerService();
        $driver = new ChromiumRendererDriver();
        $generator = new PdfGeneratorService($pdfRepo, $resolver, $compiler, $driver, $pdo, $pdfPrefix);

        $pdfApiController = new PdfApiController(
            $this->psr17Factory,
            $pdfRepo,
            $generator,
            $resolver,
            $compiler,
            new ModuleAccessAuthorizer($crudService->getMetadataRepository(), $pdfGuard),
            $crudService,
            $versionRepo,
            $pdfGuard,
            $pdfContextFactory
        );
        $pdfTemplateService = new \App\Modules\Pdf\Application\Service\PdfTemplateApplicationService($pdfRepo);
        $pdfHtmxController = new PdfHtmxController(
            $sec->twig,
            $this->psr17Factory,
            $pdfTemplateService,
            $generator,
            $resolver,
            new PdfFilenameGenerator(),
            $pdfContextFactory,
            $pdfGuard,
            $crudService
        );
        $pdfWebController = new PdfWebController(
            $this->psr17Factory,
            $generator,
            $sec->twig,
            $pdfTemplateService,
            $crudService,
            $pdfContextFactory,
            $pdfGuard,
            $tierContextService
        );
        $docVerificationService = $pdo !== null
            ? new \App\Modules\Pdf\Application\Service\DocumentVerificationService(
                new SqlDocumentVerificationRepository($pdo)
            )
            : null;
        $docVerificationController = new DocumentVerificationWebController(
            $this->psr17Factory,
            $sec->twig,
            $docVerificationService
        );
        $pdfSignatureService = $pdo !== null ? new PdfSignatureService($pdo) : null;
        $pdfSignatureHtmxController = new PdfSignatureHtmxController(
            $sec->twig,
            $this->psr17Factory,
            $pdfSignatureService,
            $pdfGuard,
            $crudService,
            $pdfContextFactory
        );
        $pdfQueueService = $pdo !== null
            ? new \App\Modules\Pdf\Application\Service\PdfQueueApplicationService(new SqlPdfQueueRepository($pdo))
            : null;
        $storageService = $pdo !== null
            ? new \App\Core\Storage\Application\Service\TierFileStorageService($pdo)
            : null;
        $pdfQueueWorker = $pdo !== null
            ? new ProcessPdfQueueTask($generator, $pdo, $storageService, $pdfPrefix, $pdfGuard, $crudService)
            : null;
        $pdfQueueHtmxController = new PdfQueueHtmxController(
            $sec->twig,
            $this->psr17Factory,
            $pdfQueueService,
            $pdfQueueWorker,
            $storageService,
            $pdfGuard,
            $crudService,
            $pdfContextFactory,
            $pdfTemplateService
        );
        $mailTemplateRepo = $pdo !== null
            ? new SqlMailTemplateRepository($pdo, $pdfPrefix, null, $tierContextService)
            : null;
        $mailTemplateWebController = new MailTemplateWebController(
            responseFactory: $this->psr17Factory,
            twig:            $sec->twig,
            builderService:  new \App\Modules\Mail\Application\Service\MailTemplateBuilderService($mailTemplateRepo),
            contextFactory:  new PermissionContextFactory($this->session, $pdo),
            permissionGuard: $crudService->getGuard(),
            tierContext:     $tierContextService
        );

        return [
            'apis' => [
                'pdf' => $pdfApiController,
            ],
            'pdf_htmx'           => $pdfHtmxController,
            'pdf_web'            => $pdfWebController,
            'doc_verification'   => $docVerificationController,
            'pdf_signature_htmx' => $pdfSignatureHtmxController,
            'pdf_queue_htmx'     => $pdfQueueHtmxController,
            'mail_template_web'  => $mailTemplateWebController,
            'generator'          => $generator,
            'template_repo'      => $pdfRepo,
        ];
    }
}
