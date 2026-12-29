<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Instance\Application\Service\InstanceContextManager;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Application\Service\UserImpersonationService;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserImpersonationRepository;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Web\ImpersonationWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Provider responsible for user repositories and user impersonation services and controllers.
 *
 * @package App\Core\Bootstrap\Provider
 */
final readonly class ImpersonationBootstrapProvider
{
    /**
     * Initializes user tier and impersonation repositories.
     *
     * @return array{0: SqlUserRepository, 1: SqlUserImpersonationRepository}
     */
    public function initializeUserRepositories(
        PDO $pdo,
        SecurityAndTemplateConfigurator $sec,
        SqlUserRepository $userRepository
    ): array {
        $activeTier = AppTier::fromProfile($sec->activeProfile->name);
        $prefix = $activeTier->prefix();

        return [$userRepository, new SqlUserImpersonationRepository($pdo, $prefix)];
    }

    /**
     * Instantiates user impersonation domain service and web presentation controller.
     *
     * @param array<string, mixed> $context
     * @return array{0: UserImpersonationService, 1: ImpersonationWebController}
     */
    public function buildImpersonationSubsystem(
        array $context,
        ?SqlUserRepository $userUserRepo,
        SqlUserRepository $userRepository
    ): array {
        /** @var PDO $pdo */
        $pdo = $context['pdo'];
        $prefix = (string) $context['prefix'];
        /** @var SecurityAndTemplateConfigurator $sec */
        $sec = $context['sec'];
        /** @var SqlUserImpersonationRepository $userImpersonationRepo */
        $userImpersonationRepo = $context['userImpersonationRepo'];
        /** @var InstanceContextManager $instanceContextManager */
        $instanceContextManager = $context['instanceContextManager'];
        /** @var SessionInterface $session */
        $session = $context['session'];
        /** @var CurrentUser $currentUser */
        $currentUser = $context['currentUser'];
        /** @var Psr17Factory $psr17Factory */
        $psr17Factory = $context['psr17Factory'];
        $ctxGuard = ($context['permissionGuard'] ?? null) instanceof PermissionGuard
            ? $context['permissionGuard']
            : null;
        $permissionGuard = ($ctxGuard !== null && $ctxGuard->getProfileRepository() !== null)
            ? $ctxGuard
            : $sec->permissionGuard;
        $adminImpersonationRepo = new SqlUserImpersonationRepository($pdo, $prefix);
        $impersonationService = new UserImpersonationService(
            $adminImpersonationRepo,
            $userRepository,
            $userImpersonationRepo,
            $userUserRepo,
            $instanceContextManager,
            $permissionGuard
        );
        $sec->twigUserExtension->setImpersonationService($impersonationService);

        $impersonationWebController = new ImpersonationWebController(
            $impersonationService,
            $session,
            $currentUser,
            $psr17Factory,
            $sec->twig,
            $instanceContextManager,
            $sec->activeProfile->name,
            $sec->securityAuditLogger,
            null,
            null,
            $permissionGuard,
            null,
            $sec->csrfTokenManager
        );

        return [$impersonationService, $impersonationWebController];
    }
}
