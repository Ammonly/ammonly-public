<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Action\Application\Service\ActionRegistryService;
use App\Core\Action\Infrastructure\Repository\SqlActionRepository;
use App\Core\Action\Presentation\Twig\ActionTwigExtension;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Bootstrap\Configurator\TranslationAndMenuConfigurator;
use App\Core\Bootstrap\Support\LazyServiceProxyFactory as LazyProxy;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Format\Application\Service\UserNumberFormatService;
use App\Core\Format\Presentation\Twig\NumberFormatTwigExtension;
use App\Core\Instance\Application\Service\InstanceContextManager;
use App\Core\Instance\Presentation\Api\InstanceContextApiController;
use App\Core\Instance\Presentation\Twig\TwigInstanceContextExtension;
use App\Core\Preference\Application\Command\ResetUserPreferencesHandler;
use App\Core\Preference\Application\Command\SaveUserPreferenceHandler;
use App\Core\Preference\Domain\Service\ConfigurationCascadeResolver;
use App\Core\Preference\Infrastructure\Repository\SqlUserPreferenceRepository;
use App\Core\Preference\Presentation\Api\UserPreferencesApiController;
use App\Core\Preference\Presentation\Twig\UserPreferencesTwigExtension;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Template\Infrastructure\Twig\LazyTwigRuntimeLoader;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository\SqlAccountLockoutRepository;
use App\Modules\Panel\System\Pdf\Presentation\Api\PdfApiController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfQueueHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfSignatureHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Web\DocumentVerificationWebController;
use App\Modules\Panel\System\Pdf\Presentation\Web\PdfWebController;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavAccountResolver;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavDeviceOnboardingService;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Config\AppleMobileConfigGenerator;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Repository\SqlDavDeviceRepository;
use App\Modules\Workspace\Desk\Dav\Presentation\Api\DavDeviceApiController;
use App\Modules\Workspace\Desk\Dav\Presentation\Web\DavSetupWebController;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailSenderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailTemplateRenderer;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailRepository;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\MailApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailEventsApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\MailTemplateWebController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\WebmailWebController;
use App\Modules\Workspace\Desk\Maps\Presentation\Api\MapApiController;
use App\Modules\Workspace\Desk\Maps\Presentation\Htmx\MapHtmxController;
use App\Modules\Workspace\Desk\Maps\Presentation\Web\MapWebController;
use App\Modules\Workspace\Start\Users\Application\Service\UserProfileService;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Api\UserProfileApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Cache\{ArrayCache, Cache, CacheInterface};
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Bootstrap provider encapsulating core features, collaboration, structure and search subsystems.
 */
final readonly class CoreServicesBootstrapProvider
{
    private CoreCollaborationBootstrapProvider $collaborationProvider;
    private CoreOrganizationBootstrapProvider $organizationProvider;

    public function __construct(
        private Psr17Factory $psr17Factory,
        private CurrentUser $currentUser,
        private SessionInterface $session,
        private SqlUserRepository $userRepository,
        private CoreFeaturesBootstrapProvider $coreFeaturesProvider,
        ?CoreCollaborationBootstrapProvider $collaborationProvider = null,
        ?CoreOrganizationBootstrapProvider $organizationProvider = null,
    ) {
        $this->collaborationProvider = $collaborationProvider ?? new CoreCollaborationBootstrapProvider(
            $this->psr17Factory, $this->session, $this->userRepository
        );
        $this->organizationProvider = $organizationProvider ?? new CoreOrganizationBootstrapProvider(
            $this->psr17Factory, $this->session, $this->userRepository
        );
    }

    /**
     * @param array{
     *     cache?: ?CacheInterface,
     *     accessRepo?: ?AccessRepositoryInterface,
     *     metadataRepo?: ?MetadataRepositoryInterface,
     *     profileRepo?: ?ProfilePermissionRepositoryInterface,
     *     basePath?: ?string,
     *     format_service?: ?UserNumberFormatService,
     *     menuRepo?: ?\App\Modules\Panel\System\Menu\Domain\Repository\MenuRepositoryInterface
     * } $options
     * @return array<string, mixed>
     */
    public function registerAll(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        TranslationAndMenuConfigurator $i18n,
        InstanceContextManager $instanceContextManager,
        UniversalCrudService $crudService,
        array $options = [],
    ): array {
        $cache = $options['cache'] ?? new Cache(new ArrayCache());
        $metadataRepo = $options['metadataRepo'] ?? new SqlMetadataRepository($pdo);

        $mailAndContext = $this->initMailAndContextServices(
            $pdo, $prefix, $sec, $instanceContextManager, $crudService->getPermissionGuard()
        );
        $prefAndProfile = $this->initPreferenceAndProfileServices(
            $pdo, $prefix, $sec, $i18n, $options['format_service'] ?? null, $metadataRepo
        );
        $davServices = $this->initDavServices($pdo, $prefix, $crudService->getPermissionGuard());
        $features = $this->initCoreFeatures(
            $pdo, $prefix, $sec, $crudService, $cache, $mailAndContext['sql_mail_repo']
        );
        $structAndAccess = $this->organizationProvider->initializeStructureAndAccess(
            $pdo, $prefix, $sec, $instanceContextManager, $cache, $options['accessRepo'] ?? null
        );
        $searchAndProfile = $this->organizationProvider->initializeSearchAndProfilePermissions(
            $pdo, $prefix, $metadataRepo, $prefAndProfile['user_pref_repo'], $options['profileRepo'] ?? null,
            $structAndAccess['access_repo'],
            [
                'menu_repo'                => $options['menuRepo'] ?? null,
                'app_profile'              => $sec->activeProfile->name,
                'instance_context_manager' => $instanceContextManager,
                'permission_guard'         => isset($sec->permissionGuard)
                    ? $sec->permissionGuard
                    : $crudService->getPermissionGuard(),
            ]
        );
        $commentsServices = $this->collaborationProvider->initializeComments(
            $pdo, $prefix, $sec, $searchAndProfile['search_service'], $options['basePath'] ?? null, $crudService
        );
        $calendarRsvpController = $this->collaborationProvider->initializeCalendarRsvp(
            $pdo, $prefix, $sec, $mailAndContext['sql_mail_repo']
        );

        return [
            'apis' => array_merge([
                'mail'                => $mailAndContext['mail_api'],
                'instance'            => $mailAndContext['instance_api'],
                'preferences'         => $prefAndProfile['pref_api'],
                'profile'             => $prefAndProfile['profile_api'],
                'format_service'      => $prefAndProfile['format_service'],
                'dav_device'          => $davServices['dav_device_api'],
                'ownership'           => $structAndAccess['ownership_api'],
                'structure'           => $structAndAccess['structure_api'],
                'access'              => $structAndAccess['access_api'],
                'access_definition'   => $structAndAccess['access_definition_api'],
                'profile_permissions' => $searchAndProfile['profile_api'],
                'search'              => $searchAndProfile['search_api'],
                'search_settings'     => $searchAndProfile['search_settings_api'],
                'comments'            => $commentsServices['comments_api'],
            ], $features['webmail']['apis'], $features['maps']['apis'], $features['pdf']['apis']),
            'dav_setup'                       => $davServices['dav_setup_web'],
            'access_web'                      => $structAndAccess['access_web'],
            'webmail_web'                     => $features['webmail']['webmail_web'],
            'webmail_htmx'                    => $features['webmail']['webmail_htmx'],
            'map_web'                         => $features['maps']['map_web'],
            'map_htmx'                        => $features['maps']['map_htmx'],
            'pdf_htmx'                        => $features['pdf']['pdf_htmx'],
            'pdf_web'                         => $features['pdf']['pdf_web'],
            'doc_verification'                => $features['pdf']['doc_verification'],
            'pdf_signature_htmx'              => $features['pdf']['pdf_signature_htmx'],
            'pdf_queue_htmx'                  => $features['pdf']['pdf_queue_htmx'],
            'mail_template_web'               => $features['pdf']['mail_template_web'] ?? null,
            'comments_htmx'                   => $commentsServices['comments_htmx'],
            'mentions_web'                    => $commentsServices['mentions_web'],
            'mentions_htmx'                   => $commentsServices['mentions_htmx'],
            'comment_attachment_download_web' => $commentsServices['attachment_download_web'],
            'calendar_rsvp_web'               => $calendarRsvpController,
        ];
    }

    /**
     * @return array{sql_mail_repo: SqlMailRepository, mail_api: MailApiController,
     *     instance_api: InstanceContextApiController}
     */
    private function initMailAndContextServices(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        InstanceContextManager $instanceContextManager,
        ?PermissionGuard $permissionGuard = null,
    ): array {
        $sqlMailRepo = new SqlMailRepository($pdo, $prefix);
        $mailSender = new MailSenderService($sqlMailRepo, new MailTemplateRenderer(), new AesGcmEncryptionService());
        LazyTwigRuntimeLoader::registerLazyExtension(
            $sec->twig,
            TwigInstanceContextExtension::class,
            static fn(): TwigInstanceContextExtension => new TwigInstanceContextExtension($instanceContextManager)
        );

        return [
            'sql_mail_repo' => $sqlMailRepo,
            'mail_api'      => new MailApiController($this->psr17Factory, $sqlMailRepo, $mailSender, $permissionGuard),
            'instance_api'  => new InstanceContextApiController(
                $instanceContextManager, $this->psr17Factory, $permissionGuard
            ),
        ];
    }

    /**
     * @return array{user_pref_repo: SqlUserPreferenceRepository, pref_api: UserPreferencesApiController,
     *     profile_api: UserProfileApiController, format_service: UserNumberFormatService}
     */
    private function initPreferenceAndProfileServices(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        TranslationAndMenuConfigurator $i18n,
        ?UserNumberFormatService $formatService = null,
        ?MetadataRepositoryInterface $metadataRepo = null,
    ): array {
        $userPrefix = ($prefix !== '') ? $prefix : (new TierPrefixResolver())->resolvePrefix();
        $userPreferenceRepo = new SqlUserPreferenceRepository($pdo, $userPrefix);
        $cascadeResolver = new ConfigurationCascadeResolver(
            $userPreferenceRepo, new SqlSettingsRepository($i18n->settingsApiController, $prefix)
        );
        $userPrefApiController = new UserPreferencesApiController(
            $this->psr17Factory, $userPreferenceRepo, $cascadeResolver,
            new SaveUserPreferenceHandler($userPreferenceRepo), new ResetUserPreferencesHandler($userPreferenceRepo)
        );
        LazyTwigRuntimeLoader::registerLazyExtension(
            $sec->twig,
            UserPreferencesTwigExtension::class,
            static fn(): UserPreferencesTwigExtension => new UserPreferencesTwigExtension(
                $cascadeResolver, $userPreferenceRepo
            )
        );
        $actionRegistry = new ActionRegistryService(
            new SqlActionRepository($pdo, $prefix), $metadataRepo ?? new SqlMetadataRepository($pdo)
        );
        LazyTwigRuntimeLoader::registerLazyExtension(
            $sec->twig,
            ActionTwigExtension::class,
            static fn(): ActionTwigExtension => new ActionTwigExtension($actionRegistry)
        );
        $userNumberFormatService = $formatService ?? new UserNumberFormatService(
            $this->currentUser, $this->session, $pdo, $userPrefix
        );
        LazyTwigRuntimeLoader::registerLazyExtension(
            $sec->twig,
            NumberFormatTwigExtension::class,
            static fn(): NumberFormatTwigExtension => new NumberFormatTwigExtension($userNumberFormatService)
        );

        $profileLockout = $pdo !== null ? new AccountLockoutManager(
            new SqlAccountLockoutRepository($pdo, $userPrefix),
            $this->userRepository,
            new SqlSettingsRepository($i18n->settingsApiController, $userPrefix)
        ) : null;

        return [
            'user_pref_repo' => $userPreferenceRepo,
            'pref_api'       => $userPrefApiController,
            'profile_api'    => new UserProfileApiController(
                new UserProfileService($this->userRepository, null, $profileLockout),
                $this->session, $this->currentUser, $this->psr17Factory
            ),
            'format_service' => $userNumberFormatService,
        ];
    }

    /**
     * @return array{dav_device_api: DavDeviceApiController, dav_setup_web: DavSetupWebController}
     */
    private function initDavServices(?PDO $pdo, string $prefix, PermissionGuard $permissionGuard): array
    {
        [$psr17, $sess, $currUser, $userRepo] = [
            $this->psr17Factory, $this->session, $this->currentUser, $this->userRepository,
        ];
        $davBundle = null;
        $resolve = static function () use (
            &$davBundle, $psr17, $sess, $currUser, $userRepo, $pdo, $prefix, $permissionGuard
        ): array {
            if ($davBundle !== null) {
                return $davBundle;
            }
            $davDeviceRepo = new SqlDavDeviceRepository($pdo, $prefix);

            return $davBundle = [
                'api' => new DavDeviceApiController($davDeviceRepo, $sess, $currUser, $psr17, $permissionGuard),
                'web' => new DavSetupWebController(
                    new DavDeviceOnboardingService($davDeviceRepo, $userRepo),
                    new AppleMobileConfigGenerator(), $psr17, '',
                    $pdo !== null ? new DavAccountResolver($pdo, $prefix) : null
                ),
            ];
        };

        return [
            'dav_device_api' => LazyProxy::proxy(DavDeviceApiController::class, static fn() => $resolve()['api']),
            'dav_setup_web'  => LazyProxy::proxy(DavSetupWebController::class, static fn() => $resolve()['web']),
        ];
    }

    /** @return array{maps: array<string, mixed>, pdf: array<string, mixed>, webmail: array<string, mixed>} */
    private function initCoreFeatures(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        UniversalCrudService $crudService,
        CacheInterface $cache,
        SqlMailRepository $sqlMailRepo,
    ): array {
        $fp = $this->coreFeaturesProvider;
        [$mapSetup, $pdfSetup, $webmailSetup] = [null, null, null];
        $maps = static function () use (&$mapSetup, $fp, $pdo, $sec): array {
            return $mapSetup ??= $fp->initializeMaps($pdo, $sec);
        };
        $pdf = static function () use (&$pdfSetup, $fp, $pdo, $sec, $crudService, $prefix): array {
            return $pdfSetup ??= $fp->initializePdf($pdo, $sec, $crudService, $prefix);
        };
        $mail = static function () use (&$webmailSetup, $fp, $pdf, $pdo, $sec, $cache, $sqlMailRepo): array {
            if ($webmailSetup !== null) {
                return $webmailSetup;
            }
            $resolvedPdf = $pdf();

            return $webmailSetup = $fp->initializeWebmail(
                $pdo, $sec, $cache, $sqlMailRepo,
                $resolvedPdf['generator'], $resolvedPdf['template_repo']
            );
        };

        return [
            'maps' => [
                'apis' => [
                    'maps' => LazyProxy::proxy(MapApiController::class, static fn() => $maps()['apis']['maps']),
                ],
                'map_web'  => LazyProxy::proxy(MapWebController::class, static fn() => $maps()['map_web']),
                'map_htmx' => LazyProxy::proxy(MapHtmxController::class, static fn() => $maps()['map_htmx']),
            ],
            'pdf' => [
                'apis' => [
                    'pdf' => LazyProxy::proxy(PdfApiController::class, static fn() => $pdf()['apis']['pdf']),
                ],
                'pdf_htmx' => LazyProxy::proxy(PdfHtmxController::class, static fn() => $pdf()['pdf_htmx']),
                'pdf_web'  => LazyProxy::proxy(PdfWebController::class, static fn() => $pdf()['pdf_web']),
                'doc_verification' => LazyProxy::proxy(
                    DocumentVerificationWebController::class, static fn() => $pdf()['doc_verification']
                ),
                'pdf_signature_htmx' => LazyProxy::proxy(
                    PdfSignatureHtmxController::class, static fn() => $pdf()['pdf_signature_htmx']
                ),
                'pdf_queue_htmx' => LazyProxy::proxy(
                    PdfQueueHtmxController::class, static fn() => $pdf()['pdf_queue_htmx']
                ),
                'mail_template_web' => LazyProxy::proxy(
                    MailTemplateWebController::class, static fn() => $pdf()['mail_template_web']
                ),
            ],
            'webmail' => [
                'apis' => [
                    'webmail' => LazyProxy::proxy(
                        WebmailApiController::class, static fn() => $mail()['apis']['webmail']
                    ),
                    'webmail_events' => LazyProxy::proxy(
                        WebmailEventsApiController::class, static fn() => $mail()['apis']['webmail_events']
                    ),
                ],
                'webmail_web'  => LazyProxy::proxy(WebmailWebController::class, static fn() => $mail()['webmail_web']),
                'webmail_htmx' => LazyProxy::proxy(
                    WebmailHtmxController::class, static fn() => $mail()['webmail_htmx']
                ),
            ],
        ];
    }
}
