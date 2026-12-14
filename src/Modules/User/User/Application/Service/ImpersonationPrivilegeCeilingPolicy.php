<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\DelegatedIdentityCeilingValidator;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Enforces privilege ceiling, superuser isolation, same-tier self-impersonation prevention,
 * and configurable self-grant editing policy (`#138`) across `/system/impersonation` and runtime switching.
 */
final readonly class ImpersonationPrivilegeCeilingPolicy
{
    public const string SETTING_ALLOW_SELF_GRANT_EDIT = 'security.impersonation_allow_self_grant_edit';

    public static function isSameTierSelf(
        AppTier $activeTier,
        AppTier $contextTier,
        int $actorUserId,
        int $targetUserId,
    ): bool {
        return $activeTier === $contextTier && $actorUserId > 0 && $actorUserId === $targetUserId;
    }

    /** @param array<string, mixed>|null $actorSummary */
    public static function hasTierRootCapability(?array $actorSummary, AppTier $tier): bool
    {
        return $actorSummary !== null
            && PermissionGuard::hasSuperuserCapability(self::toContext($actorSummary, $tier->tierId()));
    }

    /**
     * Verifies whether `$actorSummary` may assume `$targetSummary` within `$tier` without privilege escalation.
     *
     * @param array<string, mixed>|null $actorSummary
     * @param array<string, mixed>      $targetSummary
     */
    public static function canAssumeTarget(
        ?array $actorSummary,
        array $targetSummary,
        AppTier $tier,
        ?PermissionGuard $guard = null,
    ): bool {
        if (!self::isEligibleHumanTarget($targetSummary)) {
            return false;
        }
        $actorHasRoot = self::hasTierRootCapability($actorSummary, $tier);
        $targetHasRoot = self::hasTierRootCapability($targetSummary, $tier);
        if ($actorHasRoot || (!$targetHasRoot && ($guard === null || $actorSummary === null))) {
            return $actorHasRoot || !$targetHasRoot;
        }

        return !$targetHasRoot
            && $actorSummary !== null
            && $guard !== null
            && self::passesCapabilityAndProfileCeiling($actorSummary, $targetSummary, $tier, $guard);
    }

    /**
     * Enforces `security.impersonation_allow_self_grant_edit` when a non-superuser operator modifies own Panel grants.
     *
     * @param array<string, mixed> $operatorSession
     */
    public static function assertOperatorMayEditGrants(
        array $operatorSession,
        int $granteeUserId,
        AppTier $targetTier,
        ?PDO $pdo = null,
    ): void {
        $operatorId = (int) ($operatorSession['id'] ?? 0);
        if (
            self::hasTierRootCapability($operatorSession, AppTier::panel())
            || !$targetTier->isControlPlane()
            || $operatorId <= 0
            || $operatorId !== $granteeUserId
        ) {
            return;
        }
        $panelPrefix = AppTier::panel()->prefix();
        if (!RuntimeSettingResolver::getBool(self::SETTING_ALLOW_SELF_GRANT_EDIT, $pdo, $panelPrefix, false)) {
            throw new InvalidArgumentException(
                'Modifying impersonation grants for your own account is disabled by security policy.'
            );
        }
    }

    /**
     * Filters candidate target user rows against both the grantee's ceiling and the saving operator's ceiling.
     *
     * @param array<string, mixed>|null        $operatorSummary
     * @param array<string, mixed>             $granteeSummary
     * @param array<int, array<string, mixed>> $candidateRows
     * @return list<int>
     */
    public static function filterAllowedGrantTargets(
        ?array $operatorSummary,
        array $granteeSummary,
        array $candidateRows,
        AppTier $targetTier,
        ?PermissionGuard $guard = null,
    ): array {
        $operatorHasRoot = $operatorSummary === null
            || self::hasTierRootCapability($operatorSummary, AppTier::panel());
        $allowed = [];
        foreach ($candidateRows as $targetRow) {
            $withinGrantee = self::canAssumeTarget($granteeSummary, $targetRow, $targetTier, $guard);
            $withinOperator = $operatorHasRoot || (
                !self::hasTierRootCapability($targetRow, $targetTier)
                && (
                    !$targetTier->isControlPlane()
                    || self::canAssumeTarget($operatorSummary, $targetRow, $targetTier, $guard)
                )
            );
            if ($withinGrantee && $withinOperator) {
                $allowed[] = (int) $targetRow['id'];
            }
        }

        return $allowed;
    }

    /** @param array<string, mixed> $summary */
    private static function toContext(array $summary, int $tierId): PermissionContext
    {
        return PermissionContext::fromSession(
            array_diff_key($summary, ['tier_id' => true]), '127.0.0.1', false, null, [], null, $tierId
        );
    }

    /** @param array<string, mixed> $targetSummary */
    private static function isEligibleHumanTarget(array $targetSummary): bool
    {
        return empty($targetSummary['is_ai_agent'])
            && strtolower((string) ($targetSummary['username'] ?? '')) !== 'system';
    }

    /**
     * @param array<string, mixed> $actorSummary
     * @param array<string, mixed> $targetSummary
     */
    private static function passesCapabilityAndProfileCeiling(
        array $actorSummary,
        array $targetSummary,
        AppTier $tier,
        PermissionGuard $guard,
    ): bool {
        $tierId = $tier->tierId();
        $actorCtx = self::toContext($actorSummary, $tierId);
        $targetCtx = self::toContext($targetSummary, $tierId);
        $actorProfileId = (int) ($actorSummary['profile_id'] ?? 0);
        $targetProfileId = (int) ($targetSummary['profile_id'] ?? 0);
        if ($guard->canTool($targetCtx, 'impersonate') && !$guard->canTool($actorCtx, 'impersonate')) {
            return false;
        }
        if ($actorProfileId <= 0 || $targetProfileId <= 0) {
            return true;
        }

        $withinCeiling = false;
        try {
            $targetAccessId = isset($targetSummary['access_id']) ? (int) $targetSummary['access_id'] : null;
            (new DelegatedIdentityCeilingValidator($guard))->assertAllowed(
                'users', $actorCtx, $tierId, $targetProfileId, $targetAccessId
            );
            $withinCeiling = true;
        } catch (PermissionDeniedException) {
            $withinCeiling = false;
        }

        return $withinCeiling;
    }
}
