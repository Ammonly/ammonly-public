<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Security\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\Domain\Model\AccountLockout;
use App\Modules\Security\Domain\Repository\AccountLockoutRepositoryInterface;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * AccountLockoutsWebController.
 *
 * Renders the administrative dashboard for monitoring and managing account lockouts.
 */
final readonly class AccountLockoutsWebController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private AccountLockoutRepositoryInterface $lockoutRepository,
        private UserRepositoryInterface $userRepository,
        private ?PermissionGuard $permissionGuard = null,
        private ?AppTier $activeTier = null,
        private ?SessionInterface $session = null,
    ) {
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAuthorized($request)) {
            $denied = $this->responseFactory->createResponse(403);
            $denied->getBody()->write('Forbidden');

            return $denied->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        }

        $queryParams = $request->getQueryParams();
        $statusFilter = (string) ($queryParams['status'] ?? 'active');
        $search = (string) ($queryParams['search'] ?? '');
        $rawTier = $queryParams['tier'] ?? $queryParams['level']
            ?? SystemLevelResolver::resolveEffectiveLevel(null);
        $activeTier = AppTier::tryFromProfile((string) $rawTier) ?? AppTier::panel();

        /** @var AccountLockoutRepositoryInterface $lockoutRepo */
        $lockoutRepo = method_exists($this->lockoutRepository, 'forTier')
            ? $this->lockoutRepository->forTier($activeTier)
            : $this->lockoutRepository;
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = method_exists($this->userRepository, 'forTier')
            ? $this->userRepository->forTier($activeTier)
            : $this->userRepository;

        $lockouts = $lockoutRepo->findAll(
            limit: 50,
            offset: 0,
            statusFilter: $statusFilter,
            search: $search
        );
        $totalCount = $lockoutRepo->countAll(statusFilter: $statusFilter, search: $search);
        $activeCount = $lockoutRepo->countAll(statusFilter: 'active');

        $items = array_map(
            fn(AccountLockout $l): array => $this->formatLockoutRow($l, $userRepo),
            $lockouts
        );

        $html = $this->twig->render('security/lockouts_index.twig', [
            'items'         => $items,
            'total_count'   => $totalCount,
            'active_count'  => $activeCount,
            'active_tier'   => $activeTier->value,
            'current_level' => $activeTier->value,
        ]);

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }

    /**
     * Maps an AccountLockout entity to a template-ready view array with user status lookup.
     *
     * @return array<string, mixed>
     */
    public function formatLockoutRow(
        AccountLockout $lockout,
        ?UserRepositoryInterface $userRepo = null
    ): array {
        $subjectId = $lockout->getSubjectId();
        $repo = $userRepo ?? $this->userRepository;
        $user = ($subjectId !== null && $subjectId > 0) ? $repo->findById($subjectId) : null;
        $isUserActive = $user !== null && $user->isActive();

        $remainingSeconds = $lockout->getRemainingSeconds();
        $remainingMinutes = (int) ceil($remainingSeconds / 60);

        return [
            'id'                    => $lockout->getId(),
            'subject_type'          => $lockout->getSubjectType(),
            'subject_id'            => $lockout->getSubjectId(),
            'login_identifier'      => $lockout->getLoginIdentifier(),
            'lockout_type'          => $lockout->getLockoutType()->value,
            'status'                => $lockout->getStatus()->value,
            'failed_attempts_count' => $lockout->getFailedAttemptsCount(),
            'source_ips'            => $lockout->getSourceIps(),
            'locked_at'             => $lockout->getLockedAt()->format('Y-m-d H:i:s'),
            'locked_until'          => $lockout->getLockedUntil()?->format('Y-m-d H:i:s'),
            'is_active'             => $lockout->isCurrentlyActive(),
            'remaining_minutes'     => $remainingMinutes,
            'unlock_note'           => $lockout->getUnlockNote(),
            'is_user_active'        => $isUserActive,
        ];
    }

    private function isAuthorized(ServerRequestInterface $request): bool
    {
        if (!$this->resolveRequestTier($request)->isPanel()) {
            return false;
        }

        $rawCtx = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        if ($rawCtx instanceof PermissionContext) {
            $ctx = $rawCtx;
        } else {
            $ctx = $session !== null ? (new PermissionContextFactory($session))->createFromRequest($request) : null;
        }

        $cannotView = $ctx === null
            || !$ctx->isAuthenticated()
            || $ctx->actorTierId !== AppTier::panel()->tierId()
            || $this->permissionGuard === null;
        if ($cannotView) {
            return false;
        }

        return $this->permissionGuard->canView($ctx, 'account_lockouts')
            || $this->permissionGuard->canView($ctx, 'security_lockouts')
            || $this->permissionGuard->canTool($ctx, 'security_lockouts');
    }

    private function resolveRequestTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('tier') ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }
        $parsed = (is_string($attr) && $attr !== '') ? AppTier::tryFromProfile($attr) : null;

        return $parsed
            ?? $this->activeTier
            ?? (new TierPrefixResolver())->resolveTier($request->getUri()->getPath());
    }
}
