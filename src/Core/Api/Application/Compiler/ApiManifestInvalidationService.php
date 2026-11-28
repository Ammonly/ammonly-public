<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\TierCompiledManifest;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Coordinates live invalidation and recompilation of Level-1 Tier and Level-2 Actor API manifests.
 *
 * Triggered whenever modules, actions, profiles, access matrices, or API accounts mutate
 * (`ASVS V8.3.2` immediate capability revocation + TUF epoch progression).
 *
 * @package App\Core\Api\Application\Compiler
 */
final readonly class ApiManifestInvalidationService
{
    /** @var list<string> Structural metadata modules whose mutation triggers Level-1 tier recompilation. */
    public const array TIER_REBUILD_MODULES = [
        'system_modules',
        'system_actions',
        'system_fields',
        'system_relations_1m',
        'system_relations_mm',
        'system_widgets',
    ];

    /** @var list<string> Authorization modules whose mutation triggers Level-2 actor epoch bump. */
    public const array ACTOR_EPOCH_MODULES = [
        'system_profiles',
        'system_access',
        'system_api',
        'system_sharing',
        'users',
    ];

    public function __construct(
        private TierApiCompilerService $tierCompiler,
        private ActorApiCompilerService $actorCompiler,
    ) {
    }

    /**
     * Recompiles Level-1 Tier API manifest and bumps Level-2 actor epoch for the target tier.
     */
    public function rebuildTier(AppTier $tier, ?int $now = null): TierCompiledManifest
    {
        $manifest = $this->tierCompiler->compileTier($tier, $now);
        $this->actorCompiler->bumpActorEpoch($tier, $now);

        return $manifest;
    }

    /**
     * Recompiles Level-1 + Level-2 manifests across all 4 tiers.
     *
     * @return array<string, TierCompiledManifest>
     */
    public function rebuildAllTiers(?int $now = null): array
    {
        $result = [];
        foreach (AppTier::cases() as $tier) {
            $result[$tier->value] = $this->rebuildTier($tier, $now);
        }

        return $result;
    }

    /**
     * Invalidates cached Level-2 Actor manifests on a tier without full Level-1 SQL rebuild.
     */
    public function invalidateActorsForTier(AppTier $tier, ?int $now = null): int
    {
        return $this->actorCompiler->bumpActorEpoch($tier, $now);
    }

    /**
     * Reacts automatically to a CRUD/admin mutation on a named module.
     */
    public function handleModuleMutation(string $mutatedModuleName, AppTier $affectedTier): void
    {
        if (in_array($mutatedModuleName, self::TIER_REBUILD_MODULES, true)) {
            $this->rebuildTier($affectedTier);
            return;
        }

        if (in_array($mutatedModuleName, self::ACTOR_EPOCH_MODULES, true)) {
            $this->actorCompiler->bumpActorEpoch($affectedTier);
        }
    }
}
