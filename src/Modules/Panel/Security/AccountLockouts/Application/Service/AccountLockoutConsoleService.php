<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountLockout;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use Closure;

/**
 * Coordinates tier-scoped account lockout listing, row formatting, and administrative unlock workflows.
 */
final readonly class AccountLockoutConsoleService
{
    /**
     * @param (Closure(AppTier): array{
     *     0: AccountLockoutRepositoryInterface,
     *     1: AccountLockoutManager
     * })|null $tierScopeFactory
     */
    public function __construct(
        private AccountLockoutRepositoryInterface $lockoutRepository,
        private UserRepositoryInterface $userRepository,
        private ?AccountLockoutManager $lockoutManager = null,
        private ?Closure $tierScopeFactory = null,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, total_count: int, active_count: int}
     */
    public function getLockoutsOverview(
        AppTier $tier,
        string $statusFilter,
        string $search,
        int $limit = 50,
        bool $includeActiveCount = false
    ): array {
        [$lockoutRepo] = $this->resolveScopedServices($tier);
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = method_exists($this->userRepository, 'forTier')
            ? $this->userRepository->forTier($tier)
            : $this->userRepository;

        $lockouts = $lockoutRepo->findAll(
            limit: $limit,
            offset: 0,
            statusFilter: $statusFilter,
            search: $search
        );
        $totalCount = $lockoutRepo->countAll(statusFilter: $statusFilter, search: $search);
        $activeCount = $includeActiveCount ? $lockoutRepo->countAll(statusFilter: 'active') : 0;

        $items = array_map(
            fn(AccountLockout $l): array => $this->formatLockoutWithUserRepo($l, $userRepo),
            $lockouts
        );

        return [
            'items'        => $items,
            'total_count'  => $totalCount,
            'active_count' => $activeCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function unlockByAdminAndFormat(
        AppTier $tier,
        int $lockoutId,
        int $adminUserId,
        bool $isAuthorized,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): array {
        [, $scopedManager] = $this->resolveScopedServices($tier);
        if ($scopedManager === null) {
            throw new \LogicException('AccountLockoutManager is not configured.');
        }

        $lockout = $scopedManager->unlockByAdmin(
            lockoutId:    $lockoutId,
            adminUserId:  $adminUserId,
            isAuthorized: $isAuthorized,
            note:         'Unlocked via Administrative Panel',
            context:      $context,
            guard:        $guard
        );

        return $this->formatLockoutRow($lockout, $tier);
    }

    /**
     * @return array<string, mixed>
     */
    public function formatLockoutRow(AccountLockout $lockout, ?AppTier $tier = null): array
    {
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = ($tier !== null && method_exists($this->userRepository, 'forTier'))
            ? $this->userRepository->forTier($tier)
            : $this->userRepository;

        return $this->formatLockoutWithUserRepo($lockout, $userRepo);
    }

    /**
     * @return array{0: AccountLockoutRepositoryInterface, 1: ?AccountLockoutManager}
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
        $scopedManager = $this->lockoutManager?->forTier($tier);

        return [$scopedRepo, $scopedManager];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatLockoutWithUserRepo(AccountLockout $lockout, UserRepositoryInterface $userRepo): array
    {
        $subjectId = $lockout->getSubjectId();
        $user = ($subjectId !== null && $subjectId > 0) ? $userRepo->findById($subjectId) : null;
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
}
