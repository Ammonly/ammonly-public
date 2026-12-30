<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\ModuleAccessAuthorizer;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Infrastructure\Repository\SqlRecordCoOwnerRepository;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Storage\Application\Service\TierFileStorageService;
use App\Core\Template\Application\Service\Enricher\TemplateCounterpartyEnricher;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Template\Application\Service\TemplateVariableResolver;
use App\Core\Tier\Application\Service\AdminTierContextService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlQueueRepository;
use App\Modules\Panel\Identity\Structure\Application\Service\OrganizationDomainService;
use App\Modules\Panel\System\Pdf\Application\Service\DocumentVerificationService;
use App\Modules\Panel\System\Pdf\Application\Service\PdfFilenameGenerator;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorService;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Panel\System\Pdf\Application\Service\PdfQueueApplicationService;
use App\Modules\Panel\System\Pdf\Application\Service\PdfSignatureService;
use App\Modules\Panel\System\Pdf\Application\Service\PdfTemplateApplicationService;
use App\Modules\Panel\System\Pdf\Application\Task\ProcessPdfQueueTask;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\ChromiumRendererDriver;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlDocumentVerificationRepository;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfQueueRepository;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfTemplateRepository;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfTemplateVersionRepository;
use App\Modules\Panel\System\Pdf\Presentation\Api\PdfApiController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfQueueHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfSignatureHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Web\DocumentVerificationWebController;
use App\Modules\Panel\System\Pdf\Presentation\Web\PdfWebController;
use App\Modules\Workspace\Desk\Emails\Application\Service\Association\EmailContextWorkspaceResolver;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService;
use App\Modules\Workspace\Desk\Emails\Application\Service\EmailContextAssociationService;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailDateFormatService;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailHtmlSanitizer;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailTemplateBuilderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailFolderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailSenderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailSyncService;
use App\Modules\Workspace\Desk\Emails\Config\WebmailPresentationBootstrapFactory;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\MailProtocolDriverRegistry;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailTemplateRepository;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailEventsApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\MailTemplateWebController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\WebmailWebController;
use App\Modules\Workspace\Desk\Maps\Application\Service\IpGeolocationService;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapGeocodingService;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapModalApplicationService;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapRoutingService;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Client\AmmonlyMapApiClient;
use App\Modules\Workspace\Desk\Maps\Infrastructure\GeoIp\MaxMindMmdbReader;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\AmmonlyLocalMapProvider;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\MapTilerMapProvider;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Provider\SmartMapLoadBalancer;
use App\Modules\Workspace\Desk\Maps\Infrastructure\Repository\SqlMapRecordRepository;
use App\Modules\Workspace\Desk\Maps\Presentation\Api\MapApiController;
use App\Modules\Workspace\Desk\Maps\Presentation\Htmx\MapHtmxController;
use App\Modules\Workspace\Desk\Maps\Presentation\Web\MapWebController;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Bootstrap provider encapsulating instantiations of Webmail, Maps, and PDF subsystems.
 */
final readonly class CoreFeaturesBootstrapProvider
{
    public function __construct(
        private Psr17Factory $psr17Factory,
        private CurrentUser $currentUser,
        private SessionInterface $session,
        private SqlUserRepository $userRepository,
    ) {
    }

    /**
     * @return array{apis: array<string, object>, webmail_web: WebmailWebController,
     *     webmail_htmx: WebmailHtmxController}
     */
    public function initializeWebmail(
        ?PDO $pdo,
        SecurityAndTemplateConfigurator $sec,
        CacheInterface $cache,
        ?SqlMailRepository $sqlMailRepo = null,
        ?PdfGeneratorServiceInterface $pdfGenerator = null,
        ?PdfTemplateRepositoryInterface $pdfTemplateRepo = null,
    ): array {
        $sqlMailRepo ??= new SqlMailRepository($pdo);
        $coOwnersRepo = new SqlRecordCoOwnerRepository($pdo);
        $enc = new AesGcmEncryptionService();
        $registry = new MailProtocolDriverRegistry();
        $mailGuard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $mailContextFactory = $pdo !== null
            ? new PermissionContextFactory($this->session, $pdo)
            : new PermissionContextFactory($this->session);

        $webmailAuth = new WebmailAuthService(
            $pdo, $sqlMailRepo, $coOwnersRepo, $enc, $registry, null, null, $mailGuard
        );
        $webmailFolder = new WebmailFolderService($pdo, $sqlMailRepo, $webmailAuth, $enc, $registry, $cache);
        $oauthTokens = new WebmailOAuth2TokenService($enc, null, null, $pdo);
        $smimeCrypto = new SmimeCryptoService();
        $msgRuntime = WebmailPresentationBootstrapFactory::createMessageRuntime([
            'mail_repo' => $sqlMailRepo, 'co_owners' => $coOwnersRepo, 'encryption' => $enc,
            'registry' => $registry, 'sanitizer' => new MailHtmlSanitizer(),
            'date_format' => new MailDateFormatService(), 'user_repo' => $this->userRepository,
            'cache' => $cache, 'pdo' => $pdo, 'oauth_token_service' => $oauthTokens, 'smime_crypto' => $smimeCrypto,
        ]);
        $webmailMessage = $msgRuntime['message_service'];
        $webmailSender = new WebmailSenderService(
            $sqlMailRepo, $coOwnersRepo, $enc, $registry, null, false, $cache, null, null, $oauthTokens, $smimeCrypto
        );
        $secRuntime = WebmailPresentationBootstrapFactory::createSecurityAndPasswordRuntime([
            'pdo' => $pdo, 'user_repo' => $this->userRepository, 'session' => $this->session,
            'permission_guard' => $mailGuard, 'auth_service' => $webmailAuth, 'encryption' => $enc,
            'registry' => $registry, 'response_factory' => $this->psr17Factory, 'current_user' => $this->currentUser,
        ]);
        $mfaAccessGuard = $secRuntime['mfa_guard'];
        $webmailWebController = new WebmailWebController(
            $sec->twig, $this->currentUser, $this->psr17Factory, $webmailAuth, null,
            $mailGuard, $mailContextFactory, $mfaAccessGuard
        );

        $workspaceResolver = $pdo !== null
            ? new EmailContextWorkspaceResolver($pdo, null, null, null, null, null, $mailGuard)
            : null;
        $associationService = new EmailContextAssociationService(
            $pdo, $webmailMessage, null, $workspaceResolver, null, $mailGuard
        );
        $webmailHtmxController = WebmailPresentationBootstrapFactory::createHtmxController([
            'twig' => $sec->twig, 'current_user' => $this->currentUser, 'response_factory' => $this->psr17Factory,
            'auth_service' => $webmailAuth, 'folder_service' => $webmailFolder, 'message_service' => $webmailMessage,
            'sender_service' => $webmailSender, 'mail_repo' => $sqlMailRepo, 'pdo' => $pdo,
            'association_service' => $associationService, 'pdf_generator' => $pdfGenerator,
            'pdf_template_repo' => $pdfTemplateRepo, 'permission_guard' => $mailGuard, 'session' => $this->session,
            'context_factory' => $mailContextFactory, 'encryption' => $enc, 'oauth_token_service' => $oauthTokens,
            'password_service' => $secRuntime['password_service'], 'mfa_access_guard' => $mfaAccessGuard,
        ]);

        $webmailSync = new WebmailSyncService(
            $pdo, $sqlMailRepo, $enc, $registry, null, $oauthTokens,
            $msgRuntime['folder_cache'], $msgRuntime['message_cache']
        );
        $webmailApi = new WebmailApiController(
            $this->psr17Factory, $this->currentUser, $webmailAuth, $webmailFolder, $webmailMessage, $webmailSender,
            $webmailSync, new OrganizationDomainService($pdo), null, null, $mailContextFactory, $mailGuard,
            $secRuntime['password_api'], $mfaAccessGuard
        );
        $webmailEventsApi = new WebmailEventsApiController(
            $this->psr17Factory, $this->currentUser, $webmailAuth, $mailGuard, $mailContextFactory
        );

        return [
            'apis'         => ['webmail' => $webmailApi, 'webmail_events' => $webmailEventsApi],
            'webmail_web'  => $webmailWebController,
            'webmail_htmx' => $webmailHtmxController,
        ];
    }

    /**
     * @return array{apis: array<string, object>, map_web: MapWebController, map_htmx: MapHtmxController}
     */
    public function initializeMaps(?PDO $pdo, SecurityAndTemplateConfigurator $sec): array
    {
        $cfg = InstallerConfigLoader::load();
        $mapUrl = (string) ($cfg['maps']['api_url'] ?? $_ENV['AMMONLY_MAP_API_URL'] ?? '');
        $mapKey = (string) ($cfg['maps']['api_key'] ?? $_ENV['AMMONLY_MAP_API_KEY'] ?? '');
        $maptilerKey = (string) ($cfg['maps']['maptiler_key'] ?? $_ENV['MAPTILER_API_KEY']
            ?? MapTilerMapProvider::DEFAULT_KEY);
        $geoipDbPath = (string) ($cfg['maps']['geoip_db_path']
            ?? dirname(__DIR__, 4) . '/resources/geoip/GeoLite2-City.mmdb');

        $mapClient = new AmmonlyMapApiClient($mapUrl, $mapKey);
        $ipGeoService = new IpGeolocationService($pdo, new MaxMindMmdbReader($geoipDbPath));
        $smartLoadBalancer = new SmartMapLoadBalancer([
            new AmmonlyLocalMapProvider($mapClient),
            new MapTilerMapProvider($maptilerKey),
        ]);
        $mapGuard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $mapContextFactory = new PermissionContextFactory($this->session, $pdo);

        return [
            'apis' => [
                'maps' => new MapApiController(
                    responseFactory: $this->psr17Factory,
                    geocodingService: new MapGeocodingService($mapClient),
                    routingService: new MapRoutingService($mapClient),
                    db: $pdo,
                    ipGeoService: $ipGeoService,
                    loadBalancer: $smartLoadBalancer,
                    permissionGuard: $mapGuard,
                    contextFactory: $mapContextFactory,
                ),
            ],
            'map_web' => new MapWebController(
                $sec->twig, $this->currentUser, $this->psr17Factory, $mapClient,
                $smartLoadBalancer, $mapGuard, $mapContextFactory
            ),
            'map_htmx' => new MapHtmxController(
                $sec->twig, $this->psr17Factory, $mapClient,
                new MapModalApplicationService(new SqlMapRecordRepository($pdo), $ipGeoService),
                $smartLoadBalancer, $mapGuard, $mapContextFactory
            ),
        ];
    }

    /**
     * @return array{
     *     apis: array<string, object>, pdf_htmx: PdfHtmxController, pdf_web: PdfWebController,
     *     doc_verification: DocumentVerificationWebController, pdf_signature_htmx: PdfSignatureHtmxController,
     *     pdf_queue_htmx: PdfQueueHtmxController, mail_template_web: MailTemplateWebController,
     *     generator: PdfGeneratorService, template_repo: SqlPdfTemplateRepository
     * }
     */
    public function initializePdf(
        ?PDO $pdo,
        SecurityAndTemplateConfigurator $sec,
        UniversalCrudService $crudService,
        ?string $prefix = null,
    ): array {
        $tierResolver = new TierPrefixResolver();
        $pdfPrefix = ($prefix !== null && $prefix !== '') ? $prefix : $tierResolver->resolvePrefix();
        $tierContextService = new AdminTierContextService($this->session, $tierResolver);
        $pdfContextFactory = new PermissionContextFactory($this->session, $pdo);
        $pdfGuard = $crudService->getGuard();
        $pdfRepo = new SqlPdfTemplateRepository($pdo, $pdfPrefix, $tierContextService);
        $versionRepo = new SqlPdfTemplateVersionRepository($pdo, $pdfRepo, $pdfPrefix);
        $resolver = new TemplateVariableResolver(
            pdo: $pdo,
            counterpartyEnricher: new TemplateCounterpartyEnricher($pdo, $pdfPrefix, null, null, $pdfGuard),
            tablePrefix: $pdfPrefix,
            defaultGuard: $pdfGuard,
        );
        $compiler = new TemplateCompilerService();
        $generator = new PdfGeneratorService(
            $pdfRepo, $resolver, $compiler, new ChromiumRendererDriver(), $pdo, $pdfPrefix
        );
        $pdfTemplateService = new PdfTemplateApplicationService($pdfRepo);
        $docVerificationService = $pdo !== null
            ? new DocumentVerificationService(new SqlDocumentVerificationRepository($pdo))
            : null;
        $pdfQueueService = $pdo !== null
            ? new PdfQueueApplicationService(
                new SqlPdfQueueRepository($pdo, $pdfPrefix), new SqlQueueRepository($pdo, $pdfPrefix)
            )
            : null;
        $storageService = $pdo !== null ? new TierFileStorageService($pdo) : null;
        $pdfQueueWorker = $pdo !== null
            ? new ProcessPdfQueueTask($generator, $pdo, $storageService, $pdfPrefix, $pdfGuard, $crudService)
            : null;
        $mailTemplateRepo = $pdo !== null
            ? new SqlMailTemplateRepository($pdo, $pdfPrefix, null, $tierContextService)
            : null;

        return [
            'apis' => [
                'pdf' => new PdfApiController(
                    $this->psr17Factory, $pdfRepo, $generator, $resolver, $compiler,
                    new ModuleAccessAuthorizer($crudService->getMetadataRepository(), $pdfGuard),
                    $crudService, $versionRepo, $pdfGuard, $pdfContextFactory
                ),
            ],
            'pdf_htmx' => new PdfHtmxController(
                $sec->twig, $this->psr17Factory, $pdfTemplateService, $generator, $resolver,
                new PdfFilenameGenerator(), $pdfContextFactory, $pdfGuard, $crudService
            ),
            'pdf_web' => new PdfWebController(
                $this->psr17Factory, $generator, $sec->twig, $pdfTemplateService,
                $crudService, $pdfContextFactory, $pdfGuard, $tierContextService
            ),
            'doc_verification' => new DocumentVerificationWebController(
                $this->psr17Factory, $sec->twig, $docVerificationService
            ),
            'pdf_signature_htmx' => new PdfSignatureHtmxController(
                $sec->twig, $this->psr17Factory,
                $pdo !== null ? new PdfSignatureService($pdo) : null,
                $pdfGuard, $crudService, $pdfContextFactory
            ),
            'pdf_queue_htmx' => new PdfQueueHtmxController(
                $sec->twig, $this->psr17Factory, $pdfQueueService, $pdfQueueWorker, $storageService,
                $pdfGuard, $crudService, $pdfContextFactory, $pdfTemplateService
            ),
            'mail_template_web' => new MailTemplateWebController(
                responseFactory: $this->psr17Factory,
                twig: $sec->twig,
                builderService: new MailTemplateBuilderService($mailTemplateRepo),
                contextFactory: new PermissionContextFactory($this->session, $pdo),
                permissionGuard: $pdfGuard,
                tierContext: $tierContextService,
            ),
            'generator'     => $generator,
            'template_repo' => $pdfRepo,
        ];
    }
}
