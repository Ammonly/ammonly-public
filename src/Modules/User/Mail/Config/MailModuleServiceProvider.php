<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlRecordCoOwnerRepository;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Modules\Mail\Application\Contract\EmailContextAssociationServiceInterface;
use App\Modules\Mail\Application\Service\EmailContextAssociationService;
use App\Modules\Mail\Application\Service\InboundEmailSyncService;
use App\Modules\Mail\Application\Service\MailDateFormatService;
use App\Modules\Mail\Application\Service\MailHtmlSanitizer;
use App\Modules\Mail\Application\Service\MailSenderService;
use App\Modules\Mail\Application\Service\MailTemplateRenderer;
use App\Modules\Mail\Application\Service\MimeDecoderService;
use App\Modules\Mail\Application\Service\WebmailAuthService;
use App\Modules\Mail\Application\Service\WebmailFolderService;
use App\Modules\Mail\Application\Service\WebmailMessageService;
use App\Modules\Mail\Application\Service\WebmailRecipientSearchService;
use App\Modules\Mail\Application\Service\WebmailSenderService;
use App\Modules\Mail\Application\Service\WebmailSyncService;
use App\Modules\Mail\Application\Task\InboundEmailSyncTask;
use App\Modules\Mail\Domain\Contract\MailHtmlSanitizerInterface;
use App\Modules\Mail\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Mail\Domain\Contract\MimeDecoderInterface;
use App\Modules\Mail\Domain\Contract\WebmailSenderServiceInterface;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use App\Modules\Mail\Infrastructure\Protocol\MailProtocolDriverRegistry;
use App\Modules\Mail\Infrastructure\Repository\SqlMailRepository;
use App\Modules\Mail\Infrastructure\Repository\SqlWebmailRecipientRepository;
use App\Modules\Mail\Presentation\Api\MailApiController;
use App\Modules\Mail\Presentation\Api\WebmailApiController;
use App\Modules\Mail\Presentation\Api\WebmailEventsApiController;
use App\Modules\Mail\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Mail\Presentation\Web\WebmailWebController;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Di\ServiceProviderInterface;
use Yiisoft\User\CurrentUser;

/**
 * Configures DI container definitions for Webmail, protocol drivers, sanitizers, and controllers.
 */
final class MailModuleServiceProvider implements ServiceProviderInterface
{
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
            SqlMailRepository::class => static fn(PDO $pdo): SqlMailRepository => new SqlMailRepository($pdo),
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
            \App\Modules\Mail\Application\Service\Security\SmimeCryptoService::class => static fn(
            ): \App\Modules\Mail\Application\Service\Security\SmimeCryptoService =>
                new \App\Modules\Mail\Application\Service\Security\SmimeCryptoService(),
            \App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService::class => static fn(
                PDO $pdo,
                EncryptionServiceInterface $enc
            ): \App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService =>
                new \App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService($enc, null, null, $pdo),
            WebmailMessageService::class => static function (
                ContainerInterface $c
            ): WebmailMessageService {
                $mailRepo = $c->get(SqlMailRepository::class);
                $coOwners = $c->get(RecordCoOwnerRepositoryInterface::class);
                $enc = $c->get(EncryptionServiceInterface::class);
                $registry = $c->get(MailProtocolDriverRegistryInterface::class);
                $cache = $c->get(CacheInterface::class);
                $oauth = $c->get(\App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService::class);
                $connManager = new \App\Modules\Mail\Application\Service\Connection\WebmailConnectionManager(
                    $mailRepo, $enc, $registry, $oauth
                );
                $msgCache = new \App\Modules\Mail\Application\Service\Message\WebmailMessageCacheManager($cache);
                $folderCache = new \App\Modules\Mail\Application\Service\Folder\WebmailFolderCacheManager(
                    $c->get(PDO::class), $cache
                );
                $mutation = new \App\Modules\Mail\Application\Service\Message\WebmailMessageMutationService(
                    $connManager, $msgCache, $mailRepo, $coOwners, $folderCache
                );

                return new WebmailMessageService(
                    $mailRepo,
                    $coOwners,
                    $enc,
                    $registry,
                    $c->get(MailHtmlSanitizerInterface::class),
                    $c->get(MailDateFormatService::class),
                    $c->get(SqlUserRepository::class),
                    $cache,
                    null,
                    $msgCache,
                    null,
                    $connManager,
                    $mutation,
                    null,
                    null,
                    $oauth,
                    $c->get(\App\Modules\Mail\Application\Service\Security\SmimeCryptoService::class)
                );
            },
            WebmailSenderService::class => static fn(
                SqlMailRepository $repo,
                RecordCoOwnerRepositoryInterface $coOwners,
                EncryptionServiceInterface $enc,
                MailProtocolDriverRegistryInterface $registry,
                \App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService $oauthTokens,
                \App\Modules\Mail\Application\Service\Security\SmimeCryptoService $smimeCrypto,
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
                \App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService $oauthTokens
            ): WebmailSyncService => new WebmailSyncService($pdo, $repo, $enc, $registry, null, $oauthTokens),
            InboundEmailSyncService::class => static fn(
                PDO $pdo,
                SqlMailRepository $repo,
                EncryptionServiceInterface $enc,
                MailProtocolDriverRegistryInterface $registry,
                EventDispatcherInterface $dispatcher,
                \App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService $oauthTokens
            ): InboundEmailSyncService => new InboundEmailSyncService(
                $pdo, $repo, $enc, $registry, $dispatcher, null, null, $oauthTokens
            ),
            InboundEmailSyncTask::class => static fn(
                InboundEmailSyncService $sync
            ): InboundEmailSyncTask => new InboundEmailSyncTask($sync),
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
                SqlMailRepository $repo,
                ContainerInterface $c
            ): WebmailWebController => new WebmailWebController(
                $twig, $user, $psr17, $auth, $repo, null, self::optionalGuard($c), self::optionalContextFactory($c)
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
            MailApiController::class => static fn(
                Psr17Factory $psr17,
                SqlMailRepository $repo,
                MailSenderService $sender,
                ContainerInterface $c
            ): MailApiController => new MailApiController($psr17, $repo, $sender, self::optionalGuard($c)),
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
                    new \App\Modules\Structure\Application\Service\OrganizationDomainService($c->get(PDO::class)),
                    $c->get(WebmailRecipientSearchService::class),
                    null,
                    self::optionalContextFactory($c) ?? new PermissionContextFactory(),
                    self::optionalGuard($c)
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
