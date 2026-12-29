<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiFieldProjectionGuard;
use App\Core\Api\Domain\Model\ActorCompiledManifest;
use App\Core\Api\Domain\Model\ApiActorIdentity;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Api\Domain\Model\ApiOwnershipMode;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Model\TierCompiledManifest;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;

/**
 * Level-2 Per-Actor API Compiler (`ActorApiCompilerService`).
 *
 * Computes `TierCompiledManifest(plane) ∩ Access ∩ Profile ∩ ApiScopes ∩ OwnershipMode`,
 * pre-computes `fields_read` / `fields_write` per module, and deduplicates signed
 * manifests (`0600`) by `PermissionVectorHash` + `(tier_api_epoch, actor_perm_epoch)`.
 *
 * @package App\Core\Api\Application\Compiler
 */
final class ActorApiCompilerService
{
    private const int DEFAULT_ACTOR_TTL_SECONDS = 86400;

    private readonly CompiledApiManifestSigner $manifestSigner;
    private readonly string $cacheBaseDir;

    public function __construct(
        private readonly TierApiCompilerService $tierCompiler,
        private readonly ?PermissionGuard $permissionGuard = null,
        ?CompiledApiManifestSigner $manifestSigner = null,
        ?string $cacheBaseDir = null,
    ) {
        $root = dirname(__DIR__, 5);
        $this->cacheBaseDir = rtrim(
            str_replace('\\', '/', $cacheBaseDir ?? ($root . '/storage/cache')),
            '/'
        );
        $this->manifestSigner = $manifestSigner ?? new CompiledApiManifestSigner(null, $this->cacheBaseDir);
    }

    public function hasPermissionGuard(): bool
    {
        return $this->permissionGuard !== null;
    }

    /**
     * Loads a verified actor manifest or compiles one for the actor's PermissionVectorHash.
     */
    public function loadOrCompileForActor(ApiActorIdentity $actor, ?int $now = null): ActorCompiledManifest
    {
        $ts = $now ?? time();
        $tierManifest = $this->tierCompiler->loadOrCompile($actor->tier, $ts);
        $actorEpoch = $this->readCurrentActorEpoch($actor->tier);
        $vectorHash = $actor->computePermissionVectorHash($tierManifest->epoch, $actorEpoch);
        $filePath = $this->vectorFilePath($actor->tier, $vectorHash);

        $hydrated = $this->manifestSigner->loadOrHydrateVerifiedObject(
            $filePath,
            $ts,
            static fn(array $raw): ActorCompiledManifest => ActorCompiledManifest::fromCompiledArray($raw),
            static fn(object $m): bool => $m instanceof ActorCompiledManifest
                && $m->permissionVectorHash === $vectorHash
                && $m->isFresh($tierManifest->epoch, $actorEpoch, $ts)
        );
        if ($hydrated instanceof ActorCompiledManifest) {
            return $hydrated;
        }

        return $this->compileForActorWithManifest($actor, $tierManifest, $actorEpoch, $vectorHash, $ts);
    }

    /**
     * Compiles a fresh ActorCompiledManifest against a given TierCompiledManifest.
     */
    public function compileForActor(
        ApiActorIdentity $actor,
        ?TierCompiledManifest $tierManifest = null,
        ?int $now = null,
    ): ActorCompiledManifest {
        $ts = $now ?? time();
        $resolvedTierManifest = $tierManifest ?? $this->tierCompiler->loadOrCompile($actor->tier, $ts);
        $actorEpoch = $this->readCurrentActorEpoch($actor->tier);
        $vectorHash = $actor->computePermissionVectorHash($resolvedTierManifest->epoch, $actorEpoch);

        return $this->compileForActorWithManifest($actor, $resolvedTierManifest, $actorEpoch, $vectorHash, $ts);
    }

    /**
     * Atomically increments `actor_perm_epoch` on the target tier using flock so cached vectors invalidate immediately.
     */
    public function bumpActorEpoch(AppTier $tier, ?int $fallbackEpoch = null): int
    {
        unset($fallbackEpoch);
        $current = $this->readCurrentActorEpoch($tier);
        $safePath = $this->resolveWritableEpochPath($tier);
        $handle = ($safePath !== null && is_writable(dirname($safePath))) ? fopen($safePath, 'c+') : false;
        if ($safePath === null || $handle === false) {
            error_log('[ActorApiCompilerService] Unable to open writable actor epoch file for tier: ' . $tier->value);

            return $current;
        }

        try {
            flock($handle, LOCK_EX);
            rewind($handle);
            $raw = trim((string) stream_get_contents($handle));
            $latest = ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : 1;
            $next = $latest + 1;
            rewind($handle);
            ftruncate($handle, 0);
            $written = fwrite($handle, (string) $next);
            fflush($handle);
            if ($written === false) {
                error_log('[ActorApiCompilerService] Failed to write actor epoch file: ' . $safePath);
                $next = $latest;
            } else {
                chmod($safePath, 0600);
            }

            return $next + SqlProfilePermissionRepository::getInProcessMutationEpoch();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function readCurrentActorEpoch(AppTier $tier): int
    {
        $offset = SqlProfilePermissionRepository::getInProcessMutationEpoch();
        $safeEpochFile = SafeStoragePathResolver::resolve(
            $this->cacheBaseDir,
            'tier_' . $tier->value . '/actor_perm_epoch.txt'
        );
        $content = $safeEpochFile !== null
            ? \App\Shared\Infrastructure\Filesystem\SafeDirectory::readFileQuietly($safeEpochFile)
            : null;
        if ($content === null) {
            return 1 + $offset;
        }
        $raw = trim($content);
        $diskEpoch = ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return $diskEpoch + $offset;
    }

    private function compileForActorWithManifest(
        ApiActorIdentity $actor,
        TierCompiledManifest $tierManifest,
        int $actorEpoch,
        string $vectorHash,
        int $ts,
    ): ActorCompiledManifest {
        $permCtx = $actor->toPermissionContext();
        if ($this->permissionGuard !== null && $permCtx->actorProfileId !== null && $permCtx->actorProfileId > 0) {
            $profRepo = $this->permissionGuard->getProfileRepository();
            $profRepo?->getModulePermissions($permCtx->actorProfileId);
            $profRepo?->getFieldPermissions($permCtx->actorProfileId);
            $profRepo?->getActionPermissions($permCtx->actorProfileId);
        }
        $methodsByCode = [];
        $ephemeralCodes = [];
        $referencedModules = [];

        foreach ($tierManifest->getMethodsForPlane($actor->plane) as $candidate) {
            if (!$this->isMethodPermittedForActor($candidate, $actor, $permCtx)) {
                continue;
            }
            $methodsByCode[$candidate->methodCode] = $candidate;
            if ($candidate->moduleName !== '' && $candidate->moduleName !== 'core') {
                $referencedModules[$candidate->moduleName] = true;
            }
            if ($this->requiresEphemeralResourceToken($candidate, $actor)) {
                $ephemeralCodes[] = $candidate->methodCode;
            }
        }

        [$fieldsRead, $fieldsWrite] = $this->compileModuleFieldProjections(
            array_keys($referencedModules),
            $tierManifest,
            $permCtx
        );

        $provisional = new ActorCompiledManifest(
            permissionVectorHash:      $vectorHash,
            tier:                      $actor->tier,
            plane:                     $actor->plane,
            tierEpoch:                 $tierManifest->epoch,
            actorPermEpoch:            $actorEpoch,
            compiledAt:                $ts,
            expiresAt:                 $ts + self::DEFAULT_ACTOR_TTL_SECONDS,
            methodsByCode:             $methodsByCode,
            fieldsReadByModule:        $fieldsRead,
            fieldsWriteByModule:       $fieldsWrite,
            ephemeralTokenMethodCodes: $ephemeralCodes,
        );

        $sig = $this->manifestSigner->writeSignedPhpFile(
            $this->vectorFilePath($actor->tier, $vectorHash),
            $provisional->toUnsignedPayloadArray()
        );

        return new ActorCompiledManifest(
            permissionVectorHash:      $vectorHash,
            tier:                      $actor->tier,
            plane:                     $actor->plane,
            tierEpoch:                 $tierManifest->epoch,
            actorPermEpoch:            $actorEpoch,
            compiledAt:                $ts,
            expiresAt:                 $ts + self::DEFAULT_ACTOR_TTL_SECONDS,
            methodsByCode:             $methodsByCode,
            fieldsReadByModule:        $fieldsRead,
            fieldsWriteByModule:       $fieldsWrite,
            ephemeralTokenMethodCodes: $ephemeralCodes,
            signature:                 $sig,
        );
    }

    private function isMethodPermittedForActor(
        ApiMethodDefinition $method,
        ApiActorIdentity $actor,
        PermissionContext $permCtx,
    ): bool {
        if (
            ($actor->plane === ApiPlane::System && !$actor->hasSystemRootContext)
            || ($actor->plane !== ApiPlane::Guest && $actor->boundUserId <= 0)
            || !$this->matchesActorScopes($method, $actor->grantedScopes)
            || $this->isBlockedCollectionEnumeration($method, $actor)
        ) {
            return false;
        }

        return $this->evaluateCapability($method, $actor, $permCtx);
    }

    /** @param list<string>|null $grantedScopes */
    private function matchesActorScopes(ApiMethodDefinition $method, ?array $grantedScopes): bool
    {
        if ($grantedScopes === null || $method->capabilityType === 'public') {
            return true;
        }
        $accepted = $method->acceptedScopes();
        foreach ($grantedScopes as $scope) {
            if (in_array($scope, $accepted, true)) {
                return true;
            }
        }

        return false;
    }

    private function isBlockedCollectionEnumeration(ApiMethodDefinition $method, ApiActorIdentity $actor): bool
    {
        if ($actor->ownershipMode !== ApiOwnershipMode::EphemeralToken || $method->capabilityType === 'public') {
            return false;
        }

        return str_ends_with($method->methodCode, '.list')
            || str_ends_with($method->methodCode, '.list_explicit')
            || str_ends_with($method->methodCode, '.export');
    }

    private function requiresEphemeralResourceToken(ApiMethodDefinition $method, ApiActorIdentity $actor): bool
    {
        if ($actor->ownershipMode !== ApiOwnershipMode::EphemeralToken || $method->capabilityType === 'public') {
            return false;
        }

        return $method->capabilityType === 'view'
            && (str_contains($method->routePattern, '{id}') || str_contains($method->routePattern, '{orderNumber}'));
    }

    private function evaluateCapability(
        ApiMethodDefinition $method,
        ApiActorIdentity $actor,
        PermissionContext $permCtx
    ): bool {
        return match ($method->capabilityType) {
            'public'        => true,
            'authenticated' => $permCtx->isAuthenticated(),
            'session_only'  => $permCtx->isAuthenticated() && $actor->apiAccountId === null,
            default         => $this->permissionGuard !== null
                && $this->evaluateGuardCapability($this->permissionGuard, $method, $permCtx),
        };
    }

    private function evaluateGuardCapability(
        PermissionGuard $guard,
        ApiMethodDefinition $method,
        PermissionContext $permCtx
    ): bool {
        $mod = $method->moduleName;
        $capKey = $method->capabilityKey;

        return match ($method->capabilityType) {
            'view'       => $guard->canView($permCtx, $mod, $mod),
            'create'     => $guard->canView($permCtx, $mod, $mod) && $guard->canAction($permCtx, 'create', $mod),
            'edit'       => $guard->canView($permCtx, $mod, $mod) && $guard->canAction($permCtx, 'edit', $mod),
            'edit_state' => $guard->canView($permCtx, $mod, $mod)
                && ($guard->canAction($permCtx, 'edit_state', $mod) || $guard->canAction($permCtx, 'delete', $mod)),
            'delete'     => $guard->canView($permCtx, $mod, $mod) && $guard->canAction($permCtx, 'delete', $mod),
            'action'     => $guard->canView($permCtx, $mod, $mod)
                && $guard->canAction($permCtx, $capKey !== '' ? $capKey : 'edit', $mod),
            'tool'       => $guard->canTool($permCtx, $capKey !== '' ? $capKey : $mod),
            default      => false,
        };
    }

    /**
     * @param list<string> $moduleNames
     * @return array{0: array<string, list<string>>, 1: array<string, list<string>>}
     */
    private function compileModuleFieldProjections(
        array $moduleNames,
        TierCompiledManifest $tierManifest,
        PermissionContext $permCtx,
    ): array {
        $fieldsRead = [];
        $fieldsWrite = [];
        if ($this->permissionGuard === null) {
            return [$fieldsRead, $fieldsWrite];
        }

        foreach ($moduleNames as $mod) {
            $tierFields = $tierManifest->getModuleFields($mod);
            if ($tierFields === []) {
                continue;
            }
            $canEditState = $this->permissionGuard->canAction($permCtx, 'edit_state', $mod)
                || $this->permissionGuard->canAction($permCtx, 'delete', $mod);
            $readable = [];
            $writable = [];
            foreach ($tierFields as $fieldKey) {
                if ($this->permissionGuard->canField($permCtx, $mod, $fieldKey, 'read')) {
                    $readable[] = $fieldKey;
                }
                if ($this->permissionGuard->canField($permCtx, $mod, $fieldKey, 'write')) {
                    $writable[] = $fieldKey;
                }
            }
            $fieldsRead[$mod] = ApiFieldProjectionGuard::sanitizeReadableFieldList($readable);
            $fieldsWrite[$mod] = ApiFieldProjectionGuard::sanitizeWritableFieldList($writable, $canEditState);
        }

        return [$fieldsRead, $fieldsWrite];
    }

    private function resolveWritableEpochPath(AppTier $tier): ?string
    {
        $tierDir = $this->cacheBaseDir . '/tier_' . $tier->value;
        if (!\App\Shared\Infrastructure\Filesystem\SafeDirectory::ensureIfWritable($tierDir, 0700)) {
            return null;
        }

        return SafeStoragePathResolver::resolveWritable(
            $this->cacheBaseDir,
            'tier_' . $tier->value . '/actor_perm_epoch.txt'
        );
    }

    private function vectorFilePath(AppTier $tier, string $vectorHash): string
    {
        return $this->cacheBaseDir . '/tier_' . $tier->value . '/actors/vec_' . $vectorHash . '.php';
    }
}
