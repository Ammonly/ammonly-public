<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Domain\Model\User;
use App\Modules\User\Domain\Repository\UserImpersonationRepositoryInterface;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use App\Modules\User\Infrastructure\Repository\SqlUserImpersonationRepository;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use InvalidArgumentException;

/**
 * Service for managing user impersonation rules, fail-closed CBAC checks, and grant configuration.
 */
final class UserImpersonationService implements ResettableCacheInterface
{
    private const int MAX_SWITCHABLE_CACHE = 128;

    /** @var array<string, list<array<string, mixed>>> */
    private static array $switchableUsersCache = [];

    private readonly AppTier $activeTier;

    public function __construct(
        private readonly UserImpersonationRepositoryInterface $grantsRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly ?UserImpersonationRepositoryInterface $userGrantsRepository = null,
        private readonly ?UserRepositoryInterface $userUserRepository = null,
        private readonly ?InstanceContextManagerInterface $instanceContextManager = null,
        private readonly ?PermissionGuard $permissionGuard = null,
        ?AppTier $activeTier = null
    ) {
        $this->activeTier = $activeTier ?? (new TierPrefixResolver())->resolveTier();
    }

    public static function clearCache(): void
    {
        self::$switchableUsersCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /**
     * Determines whether an actor user is permitted to impersonate a target user via grants and CBAC.
     */
    public function canImpersonate(
        int $actorUserId,
        int $targetUserId,
        ?string $context = null
    ): bool {
        $contextTier = $this->resolveContextTier($context);
        if (
            $actorUserId <= 0
            || $targetUserId <= 0
            || ImpersonationPrivilegeCeilingPolicy::isSameTierSelf(
                $this->activeTier, $contextTier, $actorUserId, $targetUserId
            )
        ) {
            return false;
        }

        $userRepo = $this->resolveUserRepo($context);
        $targetUser = $userRepo->findById($targetUserId);
        if (!$this->isTargetImpersonationAllowed($targetUser, $actorUserId, $context)) {
            return false;
        }

        return $this->resolveGrantsRepo($context)->canImpersonate($actorUserId, $targetUserId);
    }

    private function isTargetImpersonationAllowed(
        ?User $targetUser,
        int $actorUserId,
        ?string $context
    ): bool {
        if ($targetUser === null || !$targetUser->isActive()) {
            return false;
        }
        $contextTier = $this->resolveContextTier($context);
        $targetSummary = $targetUser->toSummaryArray();
        $targetHasRoot = ImpersonationPrivilegeCeilingPolicy::hasTierRootCapability($targetSummary, $contextTier);
        $needsProfileComparison = (int) ($targetSummary['profile_id'] ?? 0) > 0
            && $this->permissionGuard?->getProfileRepository() !== null;
        $needsActorLookup = $targetHasRoot
            || $this->hasImpersonationToolCapability($targetSummary, $context)
            || $needsProfileComparison;
        $actorSummary = $needsActorLookup ? $this->findUserById($actorUserId, $context) : null;
        if ($targetHasRoot && $actorSummary === null) {
            return false;
        }

        return ImpersonationPrivilegeCeilingPolicy::canAssumeTarget(
            $actorSummary, $targetSummary, $contextTier, $this->permissionGuard
        );
    }

    /**
     * Evaluates via injected PermissionGuard whether a user identity holds `impersonate` tool capability.
     *
     * @param array<string, mixed> $userRow
     */
    public function hasImpersonationToolCapability(array $userRow, ?string $context = null): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        $permissionContext = PermissionContext::fromSession(
            array_diff_key($userRow, ['tier_id' => true]),
            '127.0.0.1',
            false,
            null,
            [],
            null,
            $this->resolveContextTier($context)->tierId()
        );

        return $this->permissionGuard->canTool($permissionContext, 'impersonate');
    }

    /** @return array<int, array<string, mixed>> */
    public function getSwitchableUsersFor(int $actorUserId, ?string $context = null): array
    {
        if ($actorUserId <= 0) {
            return [];
        }

        $cacheKey = spl_object_id($this->resolveGrantsRepo($context)) . ':'
            . spl_object_id($this->resolveUserRepo($context)) . ':'
            . $this->resolveContextTier($context)->prefix() . ':' . $actorUserId . ':' . ($context ?? 'active');
        $cached = BoundedLruMap::get(self::$switchableUsersCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $resolved = $this->querySwitchableUsers($actorUserId, $context);
        BoundedLruMap::put(self::$switchableUsersCache, $cacheKey, $resolved, self::MAX_SWITCHABLE_CACHE, self::class);

        return $resolved;
    }

    /** @return array<int, array<string, mixed>> */
    private function querySwitchableUsers(int $actorUserId, ?string $context): array
    {
        $grantedIds = $this->resolveGrantsRepo($context)->getGrantedTargetUserIds($actorUserId);
        if ($grantedIds === []) {
            return [];
        }

        $allActive = $this->resolveUserRepo($context)->getActiveUsers(500);
        $contextTier = $this->resolveContextTier($context);
        $grantedMap = array_flip($grantedIds);
        $actorRow = null;
        foreach ($allActive as $row) {
            if ($this->activeTier === $contextTier && (int) ($row['id'] ?? 0) === $actorUserId) {
                $actorRow = $row;
                break;
            }
        }
        if ($actorRow === null && $this->activeTier !== $contextTier) {
            $actorRow = $this->findUserById($actorUserId, $this->activeTier->value);
        }

        return array_values(array_filter(
            $allActive,
            fn(array $u): bool => isset($grantedMap[(int) $u['id']])
                && !ImpersonationPrivilegeCeilingPolicy::isSameTierSelf(
                    $this->activeTier, $contextTier, $actorUserId, (int) $u['id']
                )
                && ImpersonationPrivilegeCeilingPolicy::canAssumeTarget(
                    $actorRow ?? $this->findUserById($actorUserId, $context),
                    $u,
                    $contextTier,
                    $this->permissionGuard
                )
        ));
    }

    public function hasAnyImpersonationRights(int $actorUserId, ?string $context = null): bool
    {
        return $actorUserId > 0 && $this->resolveGrantsRepo($context)->getGrantedTargetUserIds($actorUserId) !== [];
    }

    /** @return array<int, int> */
    public function getGrantsForUser(int $userId, ?string $context = null): array
    {
        return $this->resolveGrantsRepo($context)->getGrantedTargetUserIds($userId);
    }

    /** @return array<int, array<string, mixed>> */
    public function getActorsForTargetUser(int $targetUserId, ?string $context = null): array
    {
        $actorIds = $targetUserId > 0
            ? $this->resolveGrantsRepo($context)->getGrantedActorUserIds($targetUserId)
            : [];

        return $actorIds !== [] ? $this->resolveUserRepo($context)->findUsersByIds($actorIds) : [];
    }

    /** @return array<int, array<int, int>> */
    public function getAllGrantsMap(?string $context = null): array
    {
        return $this->resolveGrantsRepo($context)->getAllGrantsMap();
    }

    /** @return array<int, array<string, mixed>> */
    public function getAllActiveUsers(?string $context = null, int $limit = 500): array
    {
        return $this->resolveUserRepo($context)->getActiveUsers($limit);
    }

    /** @return array<int, array<string, mixed>> */
    public function searchUsers(string $query, int $limit = 20, ?string $context = null): array
    {
        return $this->resolveUserRepo($context)->searchAutocomplete($query, $limit);
    }

    /** @return array<string, mixed>|null */
    public function findUserById(int $userId, ?string $context = null): ?array
    {
        $user = $userId > 0 ? $this->resolveUserRepo($context)->findById($userId) : null;

        return ($user !== null && $user->isActive()) ? $user->toSummaryArray() : null;
    }

    /** @param array<int, int> $userIds @return array<int, array<string, mixed>> */
    public function findUsersByIds(array $userIds, ?string $context = null): array
    {
        return $userIds !== [] ? $this->resolveUserRepo($context)->findUsersByIds($userIds) : [];
    }

    /**
    /** @param array<int, int> $targetUserIds @param array<string, mixed>|null $operatorSummary */
    public function saveGrants(
        int $userId,
        array $targetUserIds,
        int $operatorId,
        ?string $context = null,
        ?array $operatorSummary = null,
    ): void {
        if ($userId <= 0 || $operatorId <= 0) {
            throw new InvalidArgumentException('Valid positive actor and operator user IDs are required.');
        }

        $userRepo = $this->resolveUserRepo($context);
        $actorUser = $userRepo->findById($userId);
        if (
            $actorUser === null
            || !$actorUser->isActive()
            || $actorUser->isAiAgent()
            || strtolower($actorUser->getUsername()) === 'system'
        ) {
            throw new InvalidArgumentException('Target operator user account not found or inactive.');
        }

        $filteredTargets = array_values(array_unique(array_filter(
            array_map('intval', $targetUserIds),
            static fn(int $targetId): bool => $targetId > 0 && $targetId !== $userId
        )));
        if ($filteredTargets !== []) {
            $filteredTargets = $this->filterAllowedGrantTargets(
                $userRepo, $actorUser->toSummaryArray(), $filteredTargets, $context, $operatorSummary
            );
        }

        $this->resolveGrantsRepo($context)->saveGrants($userId, $filteredTargets, $operatorId);
        self::clearCache();
    }

    /** @param array<string, mixed> $actorSummary @param list<int> $candidateTargetIds @return list<int> */
    private function filterAllowedGrantTargets(
        UserRepositoryInterface $userRepo,
        array $actorSummary,
        array $candidateTargetIds,
        ?string $context,
        ?array $operatorSummary = null,
    ): array {
        return ImpersonationPrivilegeCeilingPolicy::filterAllowedGrantTargets(
            $operatorSummary,
            $actorSummary,
            $userRepo->findUsersByIds($candidateTargetIds),
            $this->resolveContextTier($context),
            $this->permissionGuard
        );
    }

    /** Resolves a tier-scoped UserRepositoryInterface without exposing SqlUserRepository to Presentation. */
    public function resolveUserRepositoryForTier(AppTier $tier): ?UserRepositoryInterface
    {
        return match ($tier) {
            AppTier::from('panel') => $this->userRepository,
            AppTier::from('crm')   => $this->userUserRepository
                ?? ($this->userRepository instanceof SqlUserRepository
                    ? $this->userRepository->forTier(AppTier::from('crm'))
                    : null),
            default => $this->userRepository instanceof SqlUserRepository
                ? $this->userRepository->forTier($tier)
                : null,
        };
    }

    public function findUserForTier(AppTier $tier, int $userId): ?User
    {
        return $this->resolveUserRepositoryForTier($tier)?->findById($userId);
    }

    private function resolveContextTier(?string $context): AppTier
    {
        if ($context !== null && trim($context) !== '') {
            $parsed = AppTier::tryFromProfile($context);
            if ($parsed !== null) {
                return $parsed;
            }
        }
        if ($this->isUserContext($context)) {
            return AppTier::from('crm');
        }

        return $this->activeTier;
    }

    private function resolveGrantsRepo(?string $context = null): UserImpersonationRepositoryInterface
    {
        $tier = $context !== null ? AppTier::tryFromProfile($context) : null;
        $isOtherTier = $tier !== null && !$tier->hasCapability('impersonation_target') && !$tier->isControlPlane();
        if ($isOtherTier && $this->grantsRepository instanceof SqlUserImpersonationRepository) {
            return $this->grantsRepository->forTier($tier);
        }

        return $this->isUserContext($context) ? $this->resolveUserContextGrantsRepo() : $this->grantsRepository;
    }

    private function resolveUserContextGrantsRepo(): UserImpersonationRepositoryInterface
    {
        if ($this->userGrantsRepository !== null) {
            return $this->userGrantsRepository;
        }
        if ($this->grantsRepository instanceof SqlUserImpersonationRepository) {
            return $this->grantsRepository->forTier(AppTier::from('crm'));
        }
        $pdo = FallbackPdoResolver::resolveDefaultConnection();

        return $pdo !== null ? new SqlUserImpersonationRepository($pdo, AppTier::PREFIX_CRM) : $this->grantsRepository;
    }

    private function resolveUserRepo(?string $context = null): UserRepositoryInterface
    {
        $tier = $context !== null ? AppTier::tryFromProfile($context) : null;
        $isOtherTier = $tier !== null && !$tier->hasCapability('impersonation_target') && !$tier->isControlPlane();
        if ($isOtherTier && $this->userRepository instanceof SqlUserRepository) {
            return $this->userRepository->forTier($tier);
        }

        return $this->isUserContext($context) ? $this->resolveUserContextUserRepo() : $this->userRepository;
    }

    private function resolveUserContextUserRepo(): UserRepositoryInterface
    {
        if ($this->userUserRepository !== null) {
            return $this->userUserRepository;
        }
        if ($this->userRepository instanceof SqlUserRepository) {
            return $this->userRepository->forTier(AppTier::from('crm'));
        }
        $pdo = FallbackPdoResolver::resolveDefaultConnection();

        return $pdo !== null ? new SqlUserRepository($pdo, AppTier::PREFIX_CRM) : $this->userRepository;
    }

    private function isUserContext(?string $context): bool
    {
        $ctxTier = $context !== null ? AppTier::tryFromProfile($context) : null;

        return ($ctxTier !== null && $ctxTier->hasCapability('impersonation_target'))
            || ($context === null && $this->instanceContextManager !== null
                && $this->instanceContextManager->isRemote());
    }
}
