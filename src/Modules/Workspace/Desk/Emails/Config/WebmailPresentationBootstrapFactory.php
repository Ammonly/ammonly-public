<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Template\Application\Service\TemplateVariableResolver;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentFileValidator;
use App\Modules\Panel\Automation\Integrations\Application\Service\EmailSecurityScanner;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextAssociationServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Association\EmailContextWorkspaceResolver;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Connection\WebmailConnectionManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Folder\WebmailFolderCacheManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailDateFormatService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailMessageCacheManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailMessageMutationService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailFolderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailMessageService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailSenderService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailHtmlSanitizerInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\WebmailSenderServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use Yiisoft\Cache\CacheInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailTemplateRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailCalendarInviteRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailDocumentAttachmentLookupRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailRecipientLookupRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailVcardContactImporter;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailAttachmentStagingService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailCalendarInviteEnricher;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailDocumentAttachmentEnricher;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailTemplateLookupService;
use App\Modules\Workspace\Desk\Emails\Presentation\Htmx\WebmailAttachmentAndReceiptHtmxController;
use App\Modules\Workspace\Desk\Emails\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Workspace\Desk\Emails\Presentation\Security\WebmailPermissionAuthorizer;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Assembles fully wired Webmail HTMX controllers across DI and Bootstrap providers.
 */
final readonly class WebmailPresentationBootstrapFactory
{
    /**
     * Builds MFA unlock guard, password change queue service, and password API delegate for Webmail.
     *
     * @param array<string, mixed> $deps
     * @return array{
     *     mfa_guard: \App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard,
     *     password_service: ?\App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService,
     *     password_api: \App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailPasswordApiController
     * }
     */
    public static function createSecurityAndPasswordRuntime(array $deps): array
    {
        $pdo = self::typed($deps, 'pdo', PDO::class);
        /** @var SqlUserRepository $userRepository */
        $userRepository = $deps['user_repo'];
        /** @var SessionInterface $session */
        $session = $deps['session'];
        $mailGuard = self::typed($deps, 'permission_guard', PermissionGuard::class);
        /** @var WebmailAuthService $webmailAuth */
        $webmailAuth = $deps['auth_service'];
        /** @var EncryptionServiceInterface $encryption */
        $encryption = $deps['encryption'];
        /** @var MailProtocolDriverRegistryInterface $registry */
        $registry = $deps['registry'];
        /** @var ResponseFactoryInterface $responseFactory */
        $responseFactory = $deps['response_factory'];
        /** @var CurrentUser $currentUser */
        $currentUser = $deps['current_user'];

        $reAuth = $pdo !== null
            ? new \App\Core\Security\StepUp\ReAuthenticationService(
                $userRepository,
                new \App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceService($pdo, $userRepository)
            )
            : null;
        $mfaGuard = new \App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard(
            $session,
            $reAuth,
            $mailGuard
        );
        $pwdSvc = $pdo !== null
            ? new \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService(
                $pdo,
                $webmailAuth,
                $encryption,
                $registry
            )
            : null;
        $pwdApi = new \App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailPasswordApiController(
            $responseFactory,
            $currentUser,
            $webmailAuth,
            $pwdSvc,
            $mfaGuard
        );

        return ['mfa_guard' => $mfaGuard, 'password_service' => $pwdSvc, 'password_api' => $pwdApi];
    }

    /**
     * Builds WebmailMessageService with folder-count and message-list cache managers wired identically across DI
     * and HTTP bootstrap runtimes.
     *
     * @param array<string, mixed> $deps
     * @return array{
     *     message_service: WebmailMessageService,
     *     folder_cache: ?WebmailFolderCacheManager,
     *     message_cache: WebmailMessageCacheManager
     * }
     */
    public static function createMessageRuntime(array $deps): array
    {
        /** @var MailRepositoryInterface $mailRepo */
        $mailRepo = $deps['mail_repo'];
        /** @var RecordCoOwnerRepositoryInterface $coOwners */
        $coOwners = $deps['co_owners'];
        /** @var EncryptionServiceInterface $encryption */
        $encryption = $deps['encryption'];
        /** @var MailProtocolDriverRegistryInterface $registry */
        $registry = $deps['registry'];
        /** @var MailHtmlSanitizerInterface $sanitizer */
        $sanitizer = $deps['sanitizer'];
        /** @var MailDateFormatService $dateFormat */
        $dateFormat = $deps['date_format'];
        $userRepo = self::typed($deps, 'user_repo', SqlUserRepository::class);
        $cache = self::typed($deps, 'cache', CacheInterface::class);
        $pdo = self::typed($deps, 'pdo', PDO::class);
        $oauth = self::typed($deps, 'oauth_token_service', WebmailOAuth2TokenService::class);
        $smime = self::typed($deps, 'smime_crypto', SmimeCryptoService::class);

        $connManager = new WebmailConnectionManager($mailRepo, $encryption, $registry, $oauth);
        $msgCache = new WebmailMessageCacheManager($cache);
        $folderCache = $pdo !== null ? new WebmailFolderCacheManager($pdo, $cache) : null;
        $mutation = new WebmailMessageMutationService($connManager, $msgCache, $mailRepo, $coOwners, $folderCache);

        $messageService = new WebmailMessageService(
            $mailRepo, $coOwners, $encryption, $registry, $sanitizer, $dateFormat,
            $userRepo, $cache, null, $msgCache, null, $connManager, $mutation,
            null, null, $oauth, $smime
        );

        return [
            'message_service' => $messageService,
            'folder_cache'    => $folderCache,
            'message_cache'   => $msgCache,
        ];
    }

    public static function createFromContainer(ContainerInterface $c): WebmailHtmxController
    {
        return self::createHtmxController([
            'twig'                => $c->get(TwigEnvironment::class),
            'current_user'        => $c->get(CurrentUser::class),
            'response_factory'    => $c->get(Psr17Factory::class),
            'auth_service'        => $c->get(WebmailAuthService::class),
            'folder_service'      => $c->get(WebmailFolderService::class),
            'message_service'     => $c->get(WebmailMessageService::class),
            'sender_service'      => $c->get(WebmailSenderService::class),
            'mail_repo'           => $c->get(SqlMailRepository::class),
            'pdo'                 => self::getOptional($c, PDO::class),
            'security_scanner'    => self::getOptional($c, EmailSecurityScanner::class),
            'association_service' => self::getOptional($c, EmailContextAssociationServiceInterface::class),
            'pdf_generator'       => self::getOptional($c, PdfGeneratorServiceInterface::class),
            'pdf_template_repo'   => self::getOptional($c, PdfTemplateRepositoryInterface::class),
            'permission_guard'    => self::getOptional($c, PermissionGuard::class),
            'session'             => self::getOptional($c, SessionInterface::class),
            'context_factory'     => self::getOptional($c, PermissionContextFactory::class),
            'encryption'          => self::getOptional(
                $c,
                \App\Core\Security\Encryption\EncryptionServiceInterface::class
            ),
            'oauth_token_service' => self::getOptional(
                $c,
                \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService::class
            ),
            'password_service'    => self::getOptional(
                $c,
                \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService::class
            ),
            'mfa_access_guard'    => self::getOptional(
                $c,
                \App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard::class
            ),
        ]);
    }

    /**
     * @param array<string, mixed> $deps
     */
    public static function createHtmxController(array $deps): WebmailHtmxController
    {
        /** @var TwigEnvironment $twig */
        $twig = $deps['twig'];
        /** @var CurrentUser $currentUser */
        $currentUser = $deps['current_user'];
        /** @var ResponseFactoryInterface $responseFactory */
        $responseFactory = $deps['response_factory'];
        /** @var WebmailAuthService $authService */
        $authService = $deps['auth_service'];
        /** @var WebmailFolderService $folderService */
        $folderService = $deps['folder_service'];
        /** @var WebmailMessageService $messageService */
        $messageService = $deps['message_service'];
        /** @var WebmailSenderServiceInterface $senderService */
        $senderService = $deps['sender_service'];
        /** @var MailRepositoryInterface $mailRepo */
        $mailRepo = $deps['mail_repo'];

        $pdo = self::typed($deps, 'pdo', PDO::class);
        $scanner = self::typed($deps, 'security_scanner', EmailSecurityScanner::class)
            ?? new EmailSecurityScanner();
        $associationService = self::typed(
            $deps,
            'association_service',
            EmailContextAssociationServiceInterface::class
        );
        $pdfGenerator = self::typed($deps, 'pdf_generator', PdfGeneratorServiceInterface::class);
        $pdfTemplateRepo = self::typed($deps, 'pdf_template_repo', PdfTemplateRepositoryInterface::class);
        $permissionGuard = self::typed($deps, 'permission_guard', PermissionGuard::class);
        $session = self::typed($deps, 'session', SessionInterface::class);
        $resolvedContextFactory = self::resolveContextFactory($deps, $session, $pdo);

        [$crmResolver, $templateRepo, $variableResolver, $recipientLookupRepo, $inviteRepo, $vcardImporter] =
            self::buildPdoCollaborators($pdo, $permissionGuard);

        $stagingService = new WebmailAttachmentStagingService(
            $mailRepo,
            $pdfGenerator,
            $pdfTemplateRepo,
            $recipientLookupRepo,
            $variableResolver,
            null,
            $permissionGuard,
            new DocumentFileValidator(),
            $templateRepo
        );
        $calendarEnricher = new WebmailCalendarInviteEnricher(
            $twig,
            $currentUser,
            $stagingService,
            $inviteRepo,
            $permissionGuard
        );
        $documentEnricher = $pdo !== null
            ? new WebmailDocumentAttachmentEnricher(
                $stagingService,
                new SqlWebmailDocumentAttachmentLookupRepository($pdo, null, $permissionGuard)
            )
            : null;
        $templateLookupService = new WebmailTemplateLookupService($templateRepo, $variableResolver, $permissionGuard);
        $authorizer = new WebmailPermissionAuthorizer($permissionGuard, $resolvedContextFactory);
        $receiptController = new WebmailAttachmentAndReceiptHtmxController(
            $twig,
            $currentUser,
            $responseFactory,
            $authService,
            $messageService,
            $senderService,
            $vcardImporter
        );

        return new WebmailHtmxController(
            twig: $twig,
            currentUser: $currentUser,
            responseFactory: $responseFactory,
            authService: $authService,
            folderService: $folderService,
            messageService: $messageService,
            senderService: $senderService,
            securityScanner: $scanner,
            associationService: $associationService,
            pdfGenerator: $pdfGenerator,
            permissionGuard: $permissionGuard,
            contextFactory: $resolvedContextFactory,
            crmResolver: $crmResolver,
            authorizer: $authorizer,
            stagingService: $stagingService,
            calendarEnricher: $calendarEnricher,
            templateLookupService: $templateLookupService,
            receiptController: $receiptController,
            encryption: self::typed(
                $deps,
                'encryption',
                \App\Core\Security\Encryption\EncryptionServiceInterface::class
            ),
            oauthTokenService: self::typed(
                $deps,
                'oauth_token_service',
                \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService::class
            ),
            session: $session,
            documentEnricher: $documentEnricher,
            passwordService: self::typed(
                $deps,
                'password_service',
                \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService::class
            ),
            mfaAccessGuard: self::typed(
                $deps,
                'mfa_access_guard',
                \App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard::class
            ),
        );
    }

    /**
     * @template T of object
     * @param array<string, mixed> $deps
     * @param class-string<T>      $type
     * @return T|null
     */
    private static function typed(array $deps, string $key, string $type): ?object
    {
        $val = $deps[$key] ?? null;

        return $val instanceof $type ? $val : null;
    }

    /**
     * @param array<string, mixed> $deps
     */
    private static function resolveContextFactory(
        array $deps,
        ?SessionInterface $session,
        ?PDO $pdo
    ): ?PermissionContextFactory {
        $explicit = self::typed($deps, 'context_factory', PermissionContextFactory::class);
        if ($explicit !== null) {
            return $explicit;
        }

        return ($session !== null || $pdo !== null) ? new PermissionContextFactory($session, $pdo) : null;
    }

    /**
     * @return array{
     *     0: ?EmailContextWorkspaceResolver,
     *     1: ?SqlMailTemplateRepository,
     *     2: ?TemplateVariableResolver,
     *     3: ?SqlWebmailRecipientLookupRepository,
     *     4: ?SqlWebmailCalendarInviteRepository,
     *     5: ?SqlWebmailVcardContactImporter
     * }
     */
    private static function buildPdoCollaborators(?PDO $pdo, ?PermissionGuard $guard): array
    {
        if ($pdo === null) {
            return [null, null, null, null, null, null];
        }

        return [
            new EmailContextWorkspaceResolver($pdo, null, null, null, null, null, $guard),
            new SqlMailTemplateRepository($pdo),
            new TemplateVariableResolver($pdo, defaultGuard: $guard, allowSystemContext: false),
            new SqlWebmailRecipientLookupRepository($pdo, null, $guard),
            new SqlWebmailCalendarInviteRepository($pdo, null, $guard),
            new SqlWebmailVcardContactImporter($pdo, null, $guard),
        ];
    }

    private static function getOptional(ContainerInterface $c, string $id): mixed
    {
        return $c->has($id) ? $c->get($id) : null;
    }
}
