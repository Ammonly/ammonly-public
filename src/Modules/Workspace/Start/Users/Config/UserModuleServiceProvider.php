<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Preference\Application\Command\ResetUserPreferencesHandler;
use App\Core\Preference\Application\Command\SaveUserPreferenceHandler;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Preference\Domain\Service\ConfigurationCascadeResolver;
use App\Core\Preference\Domain\Service\ConfigurationCascadeResolverInterface;
use App\Core\Preference\Infrastructure\Repository\SqlUserPreferenceRepository;
use App\Core\Preference\Presentation\Api\UserPreferencesApiController;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Mfa\MfaTicketIssuerInterface;
use App\Core\Security\Mfa\MfaTicketService;
use App\Core\Security\Mfa\ProfileMfaPolicyChecker;
use App\Core\Security\Mfa\ProfileMfaPolicyCheckerInterface;
use App\Core\Security\Mfa\WebAuthn\SqlWebAuthnCredentialRepository;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCeremonyServiceInterface;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCredentialRepositoryInterface;
use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;
use App\Core\Security\Sso\Domain\Repository\SsoProviderRepositoryInterface;
use App\Core\Security\Sso\Infrastructure\SqlSsoAuthStateRepository;
use App\Core\Security\Sso\Infrastructure\SqlSsoProviderRepository;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Workspace\Start\Users\Application\Service\PasswordResetServiceInterface;
use App\Modules\Workspace\Start\Users\Application\Service\UserImpersonationService;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserImpersonationRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserImpersonationRepository;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Api\AuthApiController;
use App\Modules\Workspace\Start\Users\Presentation\Web\AuthController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Di\ServiceProviderInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * UserModuleServiceProvider.
 *
 * Configures and registers user identity, authentication, and preference services.
 *
 * @package App\Modules\Workspace\Start\Users\Config
 */
final class UserModuleServiceProvider implements ServiceProviderInterface
{
    /** @var list<string> */
    public const array PROVIDER_PROFILES = ['all'];

    /**
     * @return array<string, mixed> Definitions mapping for PSR-11 container.
     */
    public function getDefinitions(): array
    {
        return [
            SqlUserRepository::class => static fn(PDO $pdo): SqlUserRepository => new SqlUserRepository($pdo),

            UserRepositoryInterface::class => static fn(ContainerInterface $c): UserRepositoryInterface
                => $c->get(SqlUserRepository::class),

            SqlUserImpersonationRepository::class => static fn(PDO $pdo): SqlUserImpersonationRepository
                => new SqlUserImpersonationRepository($pdo),

            UserImpersonationRepositoryInterface::class =>
                static fn(ContainerInterface $c): UserImpersonationRepositoryInterface
                    => $c->get(SqlUserImpersonationRepository::class),

            UserImpersonationService::class => static fn(ContainerInterface $c): UserImpersonationService
                => new UserImpersonationService(
                    $c->get(UserImpersonationRepositoryInterface::class),
                    $c->get(UserRepositoryInterface::class),
                    null,
                    null,
                    null,
                    self::optional($c, PermissionGuard::class)
                ),

            AuthApiController::class => static fn(ContainerInterface $c): AuthApiController => new AuthApiController(
                $c->get(Psr17Factory::class),
                $c->get(UserRepositoryInterface::class),
                null,
                self::optional($c, UserMfaDeviceServiceInterface::class),
                self::optional($c, PasswordResetServiceInterface::class),
                null,
                null,
                self::optional($c, AccountLockoutManager::class),
                self::optional($c, SessionInterface::class),
                self::optional($c, ProfileMfaPolicyCheckerInterface::class),
                self::optional($c, WebAuthnCredentialRepositoryInterface::class),
                self::optional($c, WebAuthnCeremonyServiceInterface::class)
            ),

            AuthController::class => static fn(
                Psr17Factory $psr17,
                TwigEnvironment $twig,
                AuthApiController $api,
                CurrentUser $currentUser,
                SessionInterface $session,
                ?SsoProviderRepositoryInterface $ssoRepo = null
            ): AuthController => new AuthController(
                $psr17,
                $twig,
                $api,
                $currentUser,
                $session,
                new \App\Core\Security\Sso\Application\Service\SsoPublicProviderCatalogService($ssoRepo)
            ),

            SsoProviderRepositoryInterface::class => static fn(PDO $pdo): SsoProviderRepositoryInterface
                => new SqlSsoProviderRepository($pdo, null, new AesGcmEncryptionService()),

            SsoAuthStateRepositoryInterface::class => static fn(PDO $pdo): SsoAuthStateRepositoryInterface
                => new SqlSsoAuthStateRepository($pdo, null, new AesGcmEncryptionService()),

            WebAuthnCredentialRepositoryInterface::class => static fn(PDO $pdo): WebAuthnCredentialRepositoryInterface
                => new SqlWebAuthnCredentialRepository($pdo),

            MfaTicketIssuerInterface::class => static fn(
                SsoAuthStateRepositoryInterface $stateRepo
            ): MfaTicketIssuerInterface => new MfaTicketService($stateRepo),

            ProfileMfaPolicyCheckerInterface::class => static fn(PDO $pdo): ProfileMfaPolicyCheckerInterface
                => new ProfileMfaPolicyChecker($pdo),

            SqlUserPreferenceRepository::class => static fn(
                PDO $pdo
            ): SqlUserPreferenceRepository => new SqlUserPreferenceRepository($pdo),

            UserPreferenceRepositoryInterface::class => static fn(
                SqlUserPreferenceRepository $r
            ): UserPreferenceRepositoryInterface => $r,

            ConfigurationCascadeResolver::class => static fn(
                UserPreferenceRepositoryInterface $r
            ): ConfigurationCascadeResolver => new ConfigurationCascadeResolver($r),

            ConfigurationCascadeResolverInterface::class => static fn(
                ConfigurationCascadeResolver $c
            ): ConfigurationCascadeResolverInterface => $c,

            SaveUserPreferenceHandler::class => static fn(
                SqlUserPreferenceRepository $r
            ): SaveUserPreferenceHandler => new SaveUserPreferenceHandler($r),

            ResetUserPreferencesHandler::class => static fn(
                SqlUserPreferenceRepository $r
            ): ResetUserPreferencesHandler => new ResetUserPreferencesHandler($r),

            UserPreferencesApiController::class => static fn(
                Psr17Factory $psr17,
                SqlUserPreferenceRepository $repo,
                ConfigurationCascadeResolver $cascade,
                SaveUserPreferenceHandler $saveHandler,
                ResetUserPreferencesHandler $resetHandler,
                ?SessionInterface $session = null
            ): UserPreferencesApiController => new UserPreferencesApiController(
                $psr17,
                $repo,
                $cascade,
                $saveHandler,
                $resetHandler,
                $session
            ),
        ];
    }

    /**
     * @return array<string, mixed> Service extensions mapping.
     */
    public function getExtensions(): array
    {
        return [];
    }

    private static function optional(ContainerInterface $container, string $id): mixed
    {
        return $container->has($id) ? $container->get($id) : null;
    }
}
