<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Model\ResolvedApiRouteContext;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Fail-Close Engine API Guard for `On-Demand` Tiers (`TierResidencyMode::OnDemand`).
 *
 * Blocks generic User-Plane and Guest-Plane `/api/v1/engine/{module}*` CRUD listing, reading,
 * timelines, exports, and mutations on ephemeral private modules when the active tier operates
 * in `on_demand` residency mode, while allowing verified `Control Plane -> Tier` System-Plane sync.
 *
 * @package App\Core\Sync\Vault\Application\Security
 */
final readonly class OnDemandEngineApiGuard
{
    public static function guardIfBlocked(
        string $moduleName,
        ServerRequestInterface $request,
        PermissionContext $ctx,
        ?PDO $pdo,
        ResponseFactoryInterface $factory,
    ): ?ResponseInterface {
        $shouldCheck = TierResidencyPolicy::isEphemeralBusinessModule($moduleName)
            && !self::isTrustedControlPlaneSyncRequest($request);
        if (!$shouldCheck) {
            return null;
        }

        $tier = self::resolveActiveTier($request, $ctx, $pdo);
        if (!(new TierResidencyPolicy($pdo))->isOnDemandTier($tier, $pdo)) {
            return null;
        }

        return (new ApiJsonResponder($factory))->error(
            'Forbidden: Generic Engine CRUD access is disabled for ephemeral modules on On-Demand tiers.',
            403,
            null,
            'ON_DEMAND_ENGINE_BLOCKED',
            $request
        );
    }

    private static function isTrustedControlPlaneSyncRequest(ServerRequestInterface $request): bool
    {
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $isSystemPlane = $resolved instanceof ResolvedApiRouteContext && $resolved->plane === ApiPlane::System;
        $issuer = $request->getAttribute('issuer_tier');
        $isPanel = $issuer === AppTier::controlPlane() || $issuer === AppTier::controlPlane()->value;
        $isVerifiedPanel = $isPanel
            && ($request->getAttribute('tier_signature_verified') === true
                || $request->getAttribute('internal_subrequest') === true);

        return SyncExecutionContext::isOriginatingFromSync($request) || $isSystemPlane || $isVerifiedPanel;
    }

    private static function resolveActiveTier(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        ?PDO $pdo,
    ): AppTier {
        $attrTier = $request->getAttribute('app_tier');
        $resolvedCtx = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $resolved = null;
        if ($attrTier instanceof AppTier) {
            $resolved = $attrTier;
        } elseif ($resolvedCtx instanceof ResolvedApiRouteContext) {
            $resolved = $resolvedCtx->tier;
        } elseif ($ctx->actorTierId > 0) {
            $resolved = AppTier::tryFromTierId($ctx->actorTierId);
        }

        return $resolved ?? (new TierPrefixResolver(pdo: $pdo))->resolveTier();
    }
}
