<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Enforces strict single-database multi-tier boundary isolation across all registered tiers
 * on explicit `level`, `tier`, `_level`, and tier-qualified module overrides.
 *
 * Only Control Plane actors (`TierAccessPolicy::canManageSystemMetadata()`) may address another
 * tier's namespace; workload actors are strictly confined to their own active tier.
 *
 * @package App\Core\Engine\Application\Security
 */
final readonly class CrossTierBoundaryGuard
{
    /**
     * Validates an optional requested tier/level override against the actor's authenticated tier,
     * returning the effective safe level string to pass into `SystemLevelResolver`.
     *
     * @throws PermissionDeniedException When a non-Control-Plane actor attempts to target another or unknown tier.
     */
    public static function assertAndResolveLevel(?string $requestedLevel, PermissionContext $context): ?string
    {
        $trimmed = $requestedLevel !== null ? trim($requestedLevel) : '';
        if (!$context->isAuthenticated()) {
            return self::resolveAnonymousLevel($trimmed, $context);
        }

        $actorTier = AppTier::tryFromTierId($context->actorTierId)
            ?? throw new PermissionDeniedException('Authenticated actor tier is invalid or unconfigured.');
        if (TierAccessPolicy::canManageSystemMetadata($actorTier)) {
            return $trimmed !== '' ? $trimmed : null;
        }
        if ($trimmed !== '') {
            $targetTier = AppTier::tryFromProfile($trimmed);
            if ($targetTier === null || $targetTier->tierId() !== $actorTier->tierId()) {
                throw new PermissionDeniedException(sprintf(
                    'Cross-tier access to "%s" is strictly forbidden for "%s" tier actors.',
                    $trimmed,
                    $actorTier->value
                ));
            }
        }

        return $actorTier->value;
    }

    private static function resolveAnonymousLevel(string $trimmed, PermissionContext $context): ?string
    {
        $anonTier = AppTier::tryFromTierId($context->actorTierId);
        if ($trimmed !== '') {
            $targetAnon = AppTier::tryFromProfile($trimmed);
            if ($anonTier === null || $targetAnon === null || $targetAnon->tierId() !== $anonTier->tierId()) {
                throw new PermissionDeniedException('Authentication is required for tier level overrides.');
            }
        }

        return ($anonTier !== null && !TierAccessPolicy::canManageSystemMetadata($anonTier))
            ? $anonTier->value
            : null;
    }

    /**
     * Asserts that a module name (including `panel.users`, `helpdesk.users`, `system_users`)
     * does not cross outside a non-Control-Plane actor's tier boundary.
     *
     * @throws PermissionDeniedException When module targets a different tier than the workload actor.
     */
    public static function assertModuleTierBoundary(string $moduleName, PermissionContext $context): void
    {
        $explicitModuleTier = self::extractExplicitModuleTier($moduleName);
        if (!$context->isAuthenticated()) {
            if ($explicitModuleTier !== null) {
                throw new PermissionDeniedException('Authentication is required for tier-qualified modules.');
            }

            return;
        }

        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier === null) {
            throw new PermissionDeniedException('Authenticated actor tier is invalid or unconfigured.');
        }
        if (TierAccessPolicy::canManageSystemMetadata($actorTier)) {
            return;
        }

        if ($explicitModuleTier !== null && $explicitModuleTier->tierId() !== $actorTier->tierId()) {
            throw new PermissionDeniedException(sprintf(
                'Module "%s" belongs to tier "%s" and is forbidden for "%s" tier actors.',
                $moduleName,
                $explicitModuleTier->value,
                $actorTier->value
            ));
        }
    }

    private static function extractExplicitModuleTier(string $moduleName): ?AppTier
    {
        $normalized = strtolower(trim($moduleName));
        if (str_contains($normalized, '.')) {
            [$prefix] = explode('.', $normalized, 2);
            return AppTier::tryFromProfile($prefix);
        }

        return null;
    }
}
