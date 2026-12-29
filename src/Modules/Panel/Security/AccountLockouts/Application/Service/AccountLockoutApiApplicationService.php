<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\InactiveAccountCannotBeUnlockedException;
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountLockout;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutRepositoryInterface;
use Closure;
use InvalidArgumentException;

/**
 * Application service orchestrating multi-tier Account Lockouts REST API queries and admin unlock workflows.
 *
 * @package App\Modules\Panel\Security\AccountLockouts\Application\Service
 */
final readonly class AccountLockoutApiApplicationService
{
    /**
     * @param (Closure(AppTier): array{
     *     0: AccountLockoutRepositoryInterface,
     *     1: AccountLockoutManager
     * })|null $tierScopeFactory
     */
    public function __construct(
        private AccountLockoutRepositoryInterface $lockoutRepository,
        private AccountLockoutManager $lockoutManager,
        private ?Closure $tierScopeFactory = null,
    ) {
    }

    public static function fromControllerArgs(
        object $lockoutSource,
        ?AccountLockoutManager $lockoutManager = null,
        ?Closure $tierScopeFactory = null,
    ): self {
        if ($lockoutSource instanceof self) {
            return $lockoutSource;
        }
        if (!$lockoutSource instanceof AccountLockoutRepositoryInterface || $lockoutManager === null) {
            throw new InvalidArgumentException('Valid account lockout repository and manager are required.');
        }

        return new self($lockoutSource, $lockoutManager, $tierScopeFactory);
    }

    /**
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listPaginated(
        PermissionContext $context,
        ?string $rawTier,
        int $perPage,
        int $offset,
        string $status,
        string $search,
    ): array {
        [$scopedRepo] = $this->resolveScopedServices($context, $rawTier);
        $records = $scopedRepo->findAll($perPage, $offset, $status, $search);
        $total = $scopedRepo->countAll($status, $search);

        $data = array_map(static fn(AccountLockout $l): array => [
            'id'                    => $l->getId(),
            'subject_type'          => $l->getSubjectType(),
            'subject_id'            => $l->getSubjectId(),
            'login_identifier'      => $l->getLoginIdentifier(),
            'lockout_type'          => $l->getLockoutType()->value,
            'status'                => $l->getStatus()->value,
            'failed_attempts_count' => $l->getFailedAttemptsCount(),
            'source_ips'            => $l->getSourceIps(),
            'locked_at'             => $l->getLockedAt()->format(DATE_ATOM),
            'locked_until'          => $l->getLockedUntil()?->format(DATE_ATOM),
            'is_active'             => $l->isCurrentlyActive(),
            'remaining_seconds'     => $l->getRemainingSeconds(),
        ], $records);

        return ['data' => array_values($data), 'total' => $total];
    }

    public function unlockSingle(
        int $lockoutId,
        int $adminUserId,
        string $note,
        PermissionContext $context,
        PermissionGuard $guard,
        ?string $rawTier,
    ): AccountLockout {
        [, $scopedManager] = $this->resolveScopedServices($context, $rawTier);

        return $scopedManager->unlockByAdmin(
            lockoutId:    $lockoutId,
            adminUserId:  $adminUserId,
            isAuthorized: true,
            note:         $note,
            context:      $context,
            guard:        $guard
        );
    }

    /**
     * @param list<int> $ids
     * @return array{
     *     unlocked_count: int,
     *     skipped_inactive_count: int,
     *     already_unlocked_count: int,
     *     not_found_count: int,
     *     unlocked_ids: list<int>
     * }
     */
    public function bulkUnlock(
        array $ids,
        int $adminUserId,
        string $note,
        PermissionContext $context,
        PermissionGuard $guard,
        ?string $rawTier,
    ): array {
        [$scopedRepo, $scopedManager] = $this->resolveScopedServices($context, $rawTier);
        $unlockedIds = [];
        $skippedInactive = 0;
        $alreadyUnlocked = 0;
        $notFound = 0;

        foreach ($ids as $lockoutId) {
            $existing = $scopedRepo->findById($lockoutId);
            if ($existing === null) {
                $notFound++;
                continue;
            }
            if (!$existing->isCurrentlyActive()) {
                $alreadyUnlocked++;
                continue;
            }
            try {
                $scopedManager->unlockByAdmin(
                    lockoutId:    $lockoutId,
                    adminUserId:  $adminUserId,
                    isAuthorized: true,
                    note:         $note,
                    context:      $context,
                    guard:        $guard
                );
                $unlockedIds[] = $lockoutId;
            } catch (InactiveAccountCannotBeUnlockedException) {
                $skippedInactive++;
            }
        }

        return [
            'unlocked_count'         => count($unlockedIds),
            'skipped_inactive_count' => $skippedInactive,
            'already_unlocked_count' => $alreadyUnlocked,
            'not_found_count'        => $notFound,
            'unlocked_ids'           => $unlockedIds,
        ];
    }

    /**
     * @return array{0: AccountLockoutRepositoryInterface, 1: AccountLockoutManager}
     */
    private function resolveScopedServices(PermissionContext $context, ?string $rawTier): array
    {
        if ($this->tierScopeFactory === null || $context->actorTierId !== AppTier::panel()->tierId()) {
            return [$this->lockoutRepository, $this->lockoutManager];
        }

        $trimmed = $rawTier !== null ? trim($rawTier) : '';
        $targetTier = $trimmed !== '' ? AppTier::tryFromProfile($trimmed) : null;
        if ($targetTier === null) {
            return [$this->lockoutRepository, $this->lockoutManager];
        }

        return ($this->tierScopeFactory)($targetTier);
    }
}
