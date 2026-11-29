<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Security\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\Application\Service\AccountLockoutManager;
use App\Modules\Security\Domain\Exception\InactiveAccountCannotBeUnlockedException;
use App\Modules\Security\Domain\Exception\SecurityLockoutException;
use App\Modules\Security\Domain\Exception\UnauthorizedUnlockException;
use App\Modules\Security\Domain\Model\AccountLockout;
use App\Modules\Security\Domain\Repository\AccountLockoutRepositoryInterface;
use App\Modules\Security\Presentation\Web\AccountLockoutsWebController;
use Closure;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * AccountLockoutsHtmxController.
 *
 * Handles partial HTML updates, dynamic multi-tier table filtration, and HTMX unlocking.
 */
final readonly class AccountLockoutsHtmxController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';

    /**
     * @param (Closure(AppTier): array{
     *     0: AccountLockoutRepositoryInterface,
     *     1: AccountLockoutManager
     * })|null $tierScopeFactory
     */
    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private AccountLockoutRepositoryInterface $lockoutRepository,
        private AccountLockoutManager $lockoutManager,
        private AccountLockoutsWebController $webController,
        private CurrentUser $currentUser,
        private ?PermissionGuard $permissionGuard = null,
        private ?Closure $tierScopeFactory = null
    ) {
    }

    public function listPartial(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->resolveContext($request);
        $activeTier = $this->resolveTargetTier($request, $context);
        if (!$this->isListAuthorized($context, $activeTier)) {
            return $this->htmlResponse(
                '<div class="alert alert-danger py-2 mb-0">Access denied to account lockouts.</div>',
                403
            );
        }

        $queryParams = $request->getQueryParams();
        $statusFilter = (string) ($queryParams['status'] ?? 'active');
        $search = (string) ($queryParams['search'] ?? '');
        [$lockoutRepo] = $this->resolveScopedServices($activeTier);

        $lockouts = $lockoutRepo->findAll(
            limit: 50,
            offset: 0,
            statusFilter: $statusFilter,
            search: $search
        );
        $totalCount = $lockoutRepo->countAll(statusFilter: $statusFilter, search: $search);
        $items = array_map(fn(AccountLockout $l): array => $this->webController->formatLockoutRow($l), $lockouts);

        $html = $this->twig->render('security/lockouts_table.twig', [
            'items'       => $items,
            'total_count' => $totalCount,
            'active_tier' => $activeTier->value,
        ]);

        return $this->htmlResponse($html, 200);
    }

    public function unlockPartial(int $id, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $adminUserId = $this->resolveCurrentUserId($request);
        $context = $this->resolveContext($request);
        $activeTier = $this->resolveTargetTier($request, $context);
        $isAuthorized = $this->resolveUnlockAuthorization($context, $adminUserId);

        try {
            if ($context !== null) {
                try {
                    CrossTierBoundaryGuard::assertAndResolveLevel($activeTier->value, $context);
                } catch (PermissionDeniedException $e) {
                    throw new UnauthorizedUnlockException($e->getMessage());
                }
            }

            [, $scopedManager] = $this->resolveScopedServices($activeTier);
            $lockout = $scopedManager->unlockByAdmin(
                lockoutId:    $id,
                adminUserId:  $adminUserId,
                isAuthorized: $isAuthorized,
                note:         'Unlocked via Administrative Panel',
                context:      $context,
                guard:        $this->permissionGuard
            );

            $formatted = $this->webController->formatLockoutRow($lockout);
            $html = $this->twig->render('security/lockouts_table.twig', [
                'items'       => [$formatted],
                'total_count' => 1,
                'active_tier' => $activeTier->value,
            ]);

            return $this->htmlResponse($html, 200);
        } catch (Exception $e) {
            return $this->handleUnlockPartialException($e);
        }
    }

    /**
     * @return array{0: AccountLockoutRepositoryInterface, 1: AccountLockoutManager}
     */
    private function resolveScopedServices(AppTier $tier): array
    {
        if ($this->tierScopeFactory !== null) {
            return ($this->tierScopeFactory)($tier);
        }

        /** @var AccountLockoutRepositoryInterface $scopedRepo */
        $scopedRepo = method_exists($this->lockoutRepository, 'forTier')
            ? $this->lockoutRepository->forTier($tier)
            : $this->lockoutRepository;
        $scopedManager = $this->lockoutManager->forTier($tier);

        return [$scopedRepo, $scopedManager];
    }

    private function resolveTargetTier(?ServerRequestInterface $request, ?PermissionContext $context): AppTier
    {
        $query = $request?->getQueryParams() ?? [];
        $rawTier = $query['tier'] ?? $query['level'] ?? null;

        if (is_string($rawTier) && trim($rawTier) !== '') {
            $parsed = AppTier::tryFromProfile(trim($rawTier));
            if ($parsed !== null) {
                return $parsed;
            }
        }

        if ($context !== null) {
            $actorTier = AppTier::tryFromTierId($context->actorTierId);
            if ($actorTier !== null) {
                return $actorTier;
            }
        }

        $effective = SystemLevelResolver::resolveEffectiveLevel(
            is_string($rawTier) ? trim($rawTier) : null
        );

        return AppTier::tryFromProfile($effective) ?? AppTier::panel();
    }

    private function resolveContext(?ServerRequestInterface $request): ?PermissionContext
    {
        if ($request === null) {
            return null;
        }
        $raw = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');

        return $raw instanceof PermissionContext ? $raw : null;
    }

    private function isListAuthorized(?PermissionContext $context, AppTier $targetTier): bool
    {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }
        try {
            CrossTierBoundaryGuard::assertAndResolveLevel($targetTier->value, $context);
        } catch (PermissionDeniedException) {
            return false;
        }

        return $this->permissionGuard->canView($context, 'security_lockouts')
            || $this->permissionGuard->canView($context, 'account_lockouts')
            || $this->permissionGuard->canTool($context, 'security_lockouts');
    }

    private function handleUnlockPartialException(Exception $e): ResponseInterface
    {
        [$icon, $status] = match (true) {
            $e instanceof InactiveAccountCannotBeUnlockedException => ['bi-exclamation-octagon', 422],
            $e instanceof UnauthorizedUnlockException => ['bi-shield-x', 403],
            $e instanceof SecurityLockoutException && $e->getCode() === 404 => ['bi-exclamation-triangle', 404],
            default => ['bi-exclamation-triangle', 500],
        };

        if ($status === 500) {
            error_log('[AccountLockoutsHtmxController] unlock failed: ' . $e->getMessage());
            $msg = 'Internal server error while unlocking account.';
        } else {
            $msg = htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $errHtml = "<div class=\"alert alert-danger shadow-sm py-2 mb-0\">" .
                   "<i class=\"bi {$icon} me-1\"></i> {$msg}</div>";
        return $this->htmlResponse($errHtml, $status);
    }

    private function htmlResponse(string $html, int $status): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }

    private function resolveUnlockAuthorization(?PermissionContext $context, int $actorUserId): bool
    {
        if ($actorUserId <= 0 || $context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canAction($context, 'unlock', 'security_lockouts')
            || $this->permissionGuard->canAction($context, 'unlock_lockout', 'account_lockouts')
            || $this->permissionGuard->canAction($context, 'edit', 'account_lockouts');
    }

    private function resolveCurrentUserId(?ServerRequestInterface $request = null): int
    {
        if (!$this->currentUser->isGuest()) {
            $id = $this->currentUser->getId();
            if (is_numeric($id) && (int) $id > 0) {
                return (int) $id;
            }
        }

        $context = $this->resolveContext($request);

        return ($context !== null && $context->actorUserId > 0) ? $context->actorUserId : 0;
    }
}
