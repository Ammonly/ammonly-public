<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Service\YiiCapabilityAccessChecker;
use App\Core\Audit\Application\Service\AuditDataSanitizer;
use App\Core\Audit\Application\Service\SecurityAuditLogger;
use App\Core\Audit\Domain\Repository\SecurityAuditRepositoryInterface;
use App\Core\Audit\Infrastructure\Repository\SqlSecurityAuditRepository;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SharedEmailsAutocompleteService;
use App\Core\Engine\Presentation\Api\SharedEmailsAutocompleteApiController;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Core\Sharing\Presentation\Api\SharingPolicyApiController;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\UserIdentityRepository;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Yiisoft\Access\AccessCheckerInterface;
use Yiisoft\Di\ServiceProviderInterface;
use Yiisoft\Security\PasswordHasher;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceService;
use App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository\SqlAccountLockoutRepository;

/**
 * SecurityServiceProvider.
 *
 * Registers authentication, identity, and security audit services.
 *
 * @package App\Core\Bootstrap\Provider
 */
final class SecurityServiceProvider implements ServiceProviderInterface
{
    /**
     * @return array<string, mixed> Definitions mapping for PSR-11 container.
     */
    public function getDefinitions(): array
    {
        return [
            UserIdentityRepository::class => static fn(SqlUserRepository $r): UserIdentityRepository => (
                new UserIdentityRepository($r)
            ),

            PermissionContextFactory::class => static fn(
                ContainerInterface $c
            ): PermissionContextFactory => new PermissionContextFactory(
                $c->has(SessionInterface::class) ? $c->get(SessionInterface::class) : null,
                $c->has(PDO::class) ? $c->get(PDO::class) : null
            ),

            YiiCapabilityAccessChecker::class => static fn(
                ContainerInterface $c
            ): YiiCapabilityAccessChecker => new YiiCapabilityAccessChecker(
                $c->get(PermissionGuard::class),
                $c->get(PermissionContextFactory::class),
                $c->has(SessionInterface::class) ? $c->get(SessionInterface::class) : null
            ),

            AccessCheckerInterface::class => static fn(
                YiiCapabilityAccessChecker $checker
            ): AccessCheckerInterface => $checker,

            CurrentUser::class => static fn(
                UserIdentityRepository $idRepo,
                EventDispatcherInterface $dispatcher,
                AccessCheckerInterface $accessChecker
            ): CurrentUser => (new CurrentUser($idRepo, $dispatcher))->withAccessChecker($accessChecker),

            SecurityAuditRepositoryInterface::class => static fn(
                PDO $pdo
            ): SecurityAuditRepositoryInterface => new SqlSecurityAuditRepository($pdo),

            SecurityAuditLogger::class => static fn(
                SecurityAuditRepositoryInterface $repo
            ): SecurityAuditLogger => new SecurityAuditLogger($repo, new AuditDataSanitizer()),

            \App\Core\Audit\Application\Service\SecurityAuditLoggerInterface::class => static fn(
                SecurityAuditLogger $logger
            ): \App\Core\Audit\Application\Service\SecurityAuditLoggerInterface => $logger,

            PasswordHasher::class => static fn(): PasswordHasher => (
                new PasswordHasher(PASSWORD_BCRYPT, ['cost' => 12])
            ),

            \App\Core\Security\Middleware\RateLimiterMiddleware::class => static function (
                \Psr\Http\Message\ResponseFactoryInterface $rf,
                \Psr\SimpleCache\CacheInterface $cache,
                SecurityAuditLogger $auditLogger
            ): \App\Core\Security\Middleware\RateLimiterMiddleware {
                return \App\Core\Security\Middleware\RateLimiterMiddleware::createWithCache(
                    $rf,
                    $cache,
                    60,
                    60,
                    $auditLogger
                );
            },

            SharedEmailsAutocompleteApiController::class => static fn(
                SharedEmailsAutocompleteService $s,
                PermissionGuard $guard
            ): SharedEmailsAutocompleteApiController => new SharedEmailsAutocompleteApiController($s, null, $guard),

            SharingPolicyApiController::class => static fn(
                SharingFieldPolicyService $s,
                PermissionGuard $guard
            ): SharingPolicyApiController => new SharingPolicyApiController($s, null, $guard),

            \App\Core\Security\StepUp\ReAuthenticationServiceInterface::class => static fn(
                ContainerInterface $c,
                SqlUserRepository $userRepo
            ): \App\Core\Security\StepUp\ReAuthenticationServiceInterface => (
                self::createReAuthService($c, $userRepo)
            ),

            \App\Core\Security\StepUp\Presentation\Api\SudoApiController::class => static fn(
                ContainerInterface $c
            ): \App\Core\Security\StepUp\Presentation\Api\SudoApiController => (
                self::createSudoApiController($c)
            ),

            \App\Core\Security\StepUp\Middleware\SudoModeMiddleware::class => static fn(
                ContainerInterface $c
            ): \App\Core\Security\StepUp\Middleware\SudoModeMiddleware => (
                self::createSudoModeMiddleware($c)
            ),
        ];
    }

    private static function createReAuthService(
        ContainerInterface $c,
        SqlUserRepository $userRepo,
    ): \App\Core\Security\StepUp\ReAuthenticationServiceInterface {
        $mfaSvc = null;
        if ($c->has(\App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceServiceInterface::class)) {
            $mfaSvc = $c->get(UserMfaDeviceServiceInterface::class);
        } elseif ($c->has(PDO::class)) {
            $mfaSvc = new UserMfaDeviceService($c->get(PDO::class), $userRepo);
        }
        $lockout = $c->has(\App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager::class)
            ? $c->get(\App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager::class)
            : null;
        if ($lockout === null && $c->has(PDO::class)) {
            $pdo = $c->get(PDO::class);
            $lockout = new \App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager(
                new SqlAccountLockoutRepository($pdo),
                $userRepo,
                new \App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository($pdo)
            );
        }

        return new \App\Core\Security\StepUp\ReAuthenticationService($userRepo, $mfaSvc, $lockout);
    }

    private static function createSudoApiController(
        ContainerInterface $c,
    ): \App\Core\Security\StepUp\Presentation\Api\SudoApiController {
        $session = $c->has(SessionInterface::class) ? $c->get(SessionInterface::class) : null;
        $audit = $c->has(\App\Core\Audit\Application\Service\SecurityAuditLoggerInterface::class)
            ? $c->get(\App\Core\Audit\Application\Service\SecurityAuditLoggerInterface::class)
            : null;

        return new \App\Core\Security\StepUp\Presentation\Api\SudoApiController(
            $c->get(\Psr\Http\Message\ResponseFactoryInterface::class),
            $c->get(\App\Core\Security\StepUp\ReAuthenticationServiceInterface::class),
            $c->get(CurrentUser::class),
            $session,
            new \App\Shared\Infrastructure\Validation\RequestValidationService(),
            $audit,
        );
    }

    private static function createSudoModeMiddleware(
        ContainerInterface $c,
    ): \App\Core\Security\StepUp\Middleware\SudoModeMiddleware {
        $session = $c->has(SessionInterface::class) ? $c->get(SessionInterface::class) : null;

        return new \App\Core\Security\StepUp\Middleware\SudoModeMiddleware(
            $c->get(\App\Core\Security\StepUp\ReAuthenticationServiceInterface::class),
            $c->get(\Psr\Http\Message\ResponseFactoryInterface::class),
            $session,
            $c->get(CurrentUser::class),
        );
    }

    /**
     * @return array<string, mixed> Service extensions mapping.
     */
    public function getExtensions(): array
    {
        return [];
    }
}
