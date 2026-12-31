<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlRecordCoOwnerRepository;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextAssociationServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\EmailContextAssociationService;
use App\Modules\Workspace\Desk\Emails\Application\Service\InboundEmailSyncService;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailApiApplicationService;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailDateFormatService;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailHtmlSanitizer;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailSenderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailTemplateRenderer;
use App\Modules\Workspace\Desk\Emails\Application\Service\MimeDecoderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailFolderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailMessageService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailRecipientSearchService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailSenderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailSyncService;
use App\Modules\Workspace\Desk\Emails\Application\Task\InboundEmailSyncTask;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailHtmlSanitizerInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MimeDecoderInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\WebmailSenderServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\MailProtocolDriverRegistry;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailRecipientRepository;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\MailApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Api\WebmailEventsApiController;
use App\Modules\Workspace\Desk\Emails\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\WebmailWebController;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Di\ServiceProviderInterface;
use Yiisoft\User\CurrentUser;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Folder\WebmailFolderCacheManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard;
use App\Modules\Panel\Identity\Structure\Application\Service\OrganizationDomainService;
use Yiisoft\Session\SessionInterface;

/**
 * Configures DI container definitions for Webmail, protocol drivers, sanitizers, and controllers.
 */
final class MailModuleServiceProvider implements ServiceProviderInterface
{
    /** @var list<string> */
    public const array PROVIDER_PROFILES = ['all'];

    /** @return array<string, mixed> */
    public function getDefinitions(): array
    {
        return [
            ...$this->getCoreMailDefinitions(),
            ...$this->getWebmailControllerDefinitions(),
            ...$this->getWebmailApiDefinitions(),
        ];
    }

    /** @return array<string, mixed> */
    private function getCoreMailDefinitions(): array
    {
        return [
            SqlMailRepository::class => static fn(
                PDO $pdo,
                ContainerInterface $c
            ): SqlMailRepository => new SqlMailRepository($pdo, self::optionalTierPrefix($c)),
            MailRepositoryInterface::class => static fn(SqlMailRepository $r): MailRepositoryInterface => $r,
            MailTemplateRenderer::class => static fn(): MailTemplateRenderer => new MailTemplateRenderer(),
            RecordCoOwnerRepositoryInterface::class => static fn(
                PDO $pdo
            ): RecordCoOwnerRepositoryInterface => new SqlRecordCoOwnerRepository($pdo),
            MimeDecoderInterface::class => static fn(): MimeDecoderInterface => new MimeDecoderService(),
            MailHtmlSanitizerInterface::class => static fn(): MailHtmlSanitizerInterface => new MailHtmlSanitizer(),
            MailProtocolDriverRegistryInterface::class => static fn(
            ): MailProtocolDriverRegistryInterface => new MailProtocolDriverRegistry(),
            WebmailAuthService::class => static fn(
                PDO $pdo,
                SqlMailRepository $repo,
                RecordCoOwnerRepositoryInterface $coOwners,
                EncryptionServiceInterface $enc,
                MailProtocolDriverRegistryInterface $registry,
                ContainerInterface $c
            ): WebmailAuthService => new WebmailAuthService(
                $pdo, $repo, $coOwners, $enc, $registry, null, null, self::optionalGuard($c)
            ),
            WebmailFolderService::class => static fn(
                PDO $pdo,
                SqlMailRepository $repo,
                WebmailAuthService $auth,
                EncryptionServiceInterface $enc,
                MailProtocolDriverRegistryInterface $registry,
                CacheInterface $cache
            ): WebmailFolderService => new WebmailFolderService($pdo, $repo, $auth, $enc, $registry, $cache),
            MailDateFormatService::class => static fn(): MailDateFormatService => new MailDateFormatService(),
            \App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService::class => static fn(
            ): \App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService =>
                new \App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService(),
            \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService::class => static fn(
                PDO $pdo,
                EncryptionServiceInterface $enc
            ): \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService =>
                new WebmailOAuth2TokenService($enc, null, null, $pdo),
            WebmailMfaAccessGuard::class => static function (ContainerInterface $c): WebmailMfaAccessGuard {
                $session = $c->has(SessionInterface::class) ? $c->get(SessionInterface::class) : null;
                $reAuth = $c->has(\App\Core\Security\StepUp\ReAuthenticationServiceInterface::class)
                    ? $c->get(\App\Core\Security\StepUp\ReAuthenticationServiceInterface::class)
                    : null;

                return new WebmailMfaAccessGuard(
                    $session instanceof SessionInterface ? $session : null,
                    $reAuth instanceof \App\Core\Security\StepUp\ReAuthenticationServiceInterface ? $reAuth : null,
                    self::optionalGuard($c)
                );
            },
            WebmailPasswordChangeService::class => static fn(
                PDO $pdo,
                WebmailAuthService $auth,
                EncryptionServiceInterface $enc,
                MailProtocolDriverRegistryInterface $registry
            ): WebmailPasswordChangeService => new WebmailPasswordChangeService($pdo, $auth, $enc, $registry),
            WebmailMessageService::class => static function (ContainerInterface $c): WebmailMessageService {
                return WebmailPresentationBootstrapFactory::createMessageRuntime([
                    'mail_repo'           => $c->get(SqlMailRepository::class),
                    'co_owners'           => $c->get(RecordCoOwnerRepositoryInterface::class),
                    'encryption'          => $c->get(EncryptionServiceInterface::class),
                    'registry'            => $c->get(MailProtocolDriverRegistryInterface::class),
                    'sanitizer'           => $c->get(MailHtmlSanitizerInterface::class),
                    'date_format'         => $c->get(MailDateFormatService::class),
                    'user_repo'           => $c->get(SqlUserRepository::class),
                    'cache'               => $c->get(CacheInterface::class),
                    'pdo'                 => $c->get(PDO::class),
                    'oauth_token_service' => $c->get(
                        \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService::class
                    ),
                    'smime_crypto'        => $c->get(
                        \App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService::class
                    ),
                ])['message_service'];
            },
            WebmailSenderService::class => static fn(
                SqlMailRepository $repo,
                RecordCoOwnerRepositoryInterface $coOwners,
                EncryptionServiceInterface $enc,
                MailProtocolDriverRegistryInterface $registry,
                \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService $oauthTokens,
                \App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService $smimeCrypto,
                ContainerInterface $c
            ): WebmailSenderService => new WebmailSenderService(
                $repo,
                $coOwners,
                $enc,
                $registry,
                null,
                false,
                $c->has(CacheInterface::class) ? $c->get(CacheInterface::class) : null,
                null,
                null,
                $oauthTokens,
                $smimeCrypto
            ),
            WebmailSenderServiceInterface::class => static fn(
                WebmailSenderService $service
            ): WebmailSenderServiceInterface => $service,
            WebmailSyncService::class => static fn(
                PDO $pdo,
                SqlMailRepository $repo,
                EncryptionServiceInterface $enc,
                MailProtocolDriverRegistryInterface $registry,
                CacheInterface $cache,
                \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService $oauthTokens
            ): WebmailSyncService => new WebmailSyncService(
                $pdo, $repo, $enc, $registry, null, $oauthTokens,
                new WebmailFolderCacheManager($pdo, $cache),
                new \App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailMessageCacheManager($cache)
            ),
            InboundEmailSyncService::class => static fn(
                PDO $pdo,
                SqlMailRepository $repo,
                EncryptionServiceInterface $enc,
                MailProtocolDriverRegistryInterface $registry,
                EventDispatcherInterface $dispatcher,
                \App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService $oauthTokens,
                ContainerInterface $c
            ): InboundEmailSyncService => new InboundEmailSyncService(
                $pdo, $repo, $enc, $registry, $dispatcher, self::optionalTierPrefix($c), null, $oauthTokens
            ),
            InboundEmailSyncTask::class => static fn(
                InboundEmailSyncService $sync,
                PDO $pdo,
                ContainerInterface $c
            ): InboundEmailSyncTask => new InboundEmailSyncTask($sync, $pdo, self::optionalTierPrefix($c)),
            MailSenderService::class => static fn(
                SqlMailRepository $repo,
                MailTemplateRenderer $renderer,
                EncryptionServiceInterface $enc,
                MailProtocolDriverRegistryInterface $registry
            ): MailSenderService => new MailSenderService(
                $repo,
                $renderer,
                $enc,
                null,
                false,
                false,
                $registry
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function getWebmailControllerDefinitions(): array
    {
        return [
            WebmailWebController::class => static fn(
                TwigEnvironment $twig,
                CurrentUser $user,
                Psr17Factory $psr17,
                WebmailAuthService $auth,
                WebmailMfaAccessGuard $mfaGuard,
                ContainerInterface $c
            ): WebmailWebController => new WebmailWebController(
                $twig, $user, $psr17, $auth, null, self::optionalGuard($c), self::optionalContextFactory($c), $mfaGuard
            ),
            EmailContextAssociationServiceInterface::class => static fn(
                PDO $pdo,
                WebmailMessageService $msg,
                ContainerInterface $c
            ): EmailContextAssociationServiceInterface => new EmailContextAssociationService(
                $pdo, $msg, null, null, null, self::optionalGuard($c)
            ),
            WebmailHtmxController::class => static fn(
                ContainerInterface $c
            ): WebmailHtmxController => WebmailPresentationBootstrapFactory::createFromContainer($c),
        ];
    }

    /** @return array<string, mixed> */
    private function getWebmailApiDefinitions(): array
    {
        return [
            MailApiApplicationService::class => static fn(
                MailRepositoryInterface $repo,
                MailSenderService $sender
            ): MailApiApplicationService => new MailApiApplicationService($repo, $sender),
            MailApiController::class => static fn(
                Psr17Factory $psr17,
                MailApiApplicationService $mailService,
                ContainerInterface $c
            ): MailApiController => new MailApiController($psr17, $mailService, null, self::optionalGuard($c)),
            SqlWebmailRecipientRepository::class => static fn(ContainerInterface $c): SqlWebmailRecipientRepository =>
                new SqlWebmailRecipientRepository(
                    $c->get(PDO::class),
                    null,
                    self::optionalGuard($c),
                    self::resolveSecurityFilterBuilder($c)
                ),
            WebmailRecipientSearchService::class => static fn(ContainerInterface $c): WebmailRecipientSearchService =>
                new WebmailRecipientSearchService(
                    $c->get(PDO::class),
                    $c->get(SqlWebmailRecipientRepository::class),
                    self::optionalGuard($c)
                ),
            WebmailApiController::class => static fn(ContainerInterface $c): WebmailApiController =>
                new WebmailApiController(
                    $c->get(Psr17Factory::class),
                    $c->get(CurrentUser::class),
                    $c->get(WebmailAuthService::class),
                    $c->get(WebmailFolderService::class),
                    $c->get(WebmailMessageService::class),
                    $c->get(WebmailSenderService::class),
                    $c->get(WebmailSyncService::class),
                    new OrganizationDomainService($c->get(PDO::class)),
                    $c->get(WebmailRecipientSearchService::class),
                    null,
                    self::optionalContextFactory($c) ?? new PermissionContextFactory(),
                    self::optionalGuard($c),
                    null,
                    $c->has(WebmailMfaAccessGuard::class) ? $c->get(WebmailMfaAccessGuard::class) : null
                ),
            WebmailEventsApiController::class => static fn(
                Psr17Factory $psr17,
                CurrentUser $user,
                WebmailAuthService $auth,
                ContainerInterface $c
            ): WebmailEventsApiController => new WebmailEventsApiController(
                $psr17, $user, $auth, self::optionalGuard($c), self::optionalContextFactory($c)
            ),
        ];
    }

    private static function optionalGuard(ContainerInterface $c): ?PermissionGuard
    {
        $service = $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null;
        return $service instanceof PermissionGuard ? $service : null;
    }

    private static function optionalContextFactory(ContainerInterface $c): ?PermissionContextFactory
    {
        $service = $c->has(PermissionContextFactory::class) ? $c->get(PermissionContextFactory::class) : null;
        return $service instanceof PermissionContextFactory ? $service : null;
    }

    private static function optionalTierPrefix(ContainerInterface $c): ?string
    {
        $tier = $c->has(\App\Core\Tier\Domain\Model\AppTier::class)
            ? $c->get(\App\Core\Tier\Domain\Model\AppTier::class)
            : null;

        return $tier instanceof \App\Core\Tier\Domain\Model\AppTier ? $tier->prefix() : null;
    }

    private static function resolveSecurityFilterBuilder(ContainerInterface $c): SecurityFilterClauseBuilder
    {
        $service = $c->has(SecurityFilterClauseBuilder::class) ? $c->get(SecurityFilterClauseBuilder::class) : null;
        return $service instanceof SecurityFilterClauseBuilder
            ? $service
            : new SecurityFilterClauseBuilder(null, null, $c->get(PDO::class));
    }

    /** @return array<string, mixed> */
    public function getExtensions(): array
    {
        return [];
    }
}
