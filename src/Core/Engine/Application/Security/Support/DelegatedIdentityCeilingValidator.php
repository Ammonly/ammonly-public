<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;

/**
 * Enforces an actor privilege ceiling when a non-superuser delegates `/system/profiles`, `/system/access`,
 * target tiers, or API `scopes` to an API account (`/system/api`) or AI agent user (`TierAiUserProvisioner`).
 */
final readonly class DelegatedIdentityCeilingValidator
{
    /** @var list<string> Sensitive control-plane modules compared during same-tier profile delegation. */
    private const array PRIVILEGED_MODULES = [
        'profiles',
        'access',
        'system_api',
        'users',
        'integrations',
        'settings_parameters',
    ];

    public function __construct(
        private PermissionGuard $guard,
    ) {
    }

    /**
     * @param list<string> $requestedScopes
     */
    public function assertAllowed(
        string $moduleName,
        PermissionContext $context,
        int $targetTierId,
        int $targetProfileId,
        ?int $targetAccessId = null,
        array $requestedScopes = [],
        bool $mutatesProfileGrants = false,
    ): void {
        if (!$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }

        $this->assertScopesWithinActorCeiling($moduleName, $context, $targetTierId, $requestedScopes);
        if (
            $mutatesProfileGrants
            && !$this->guard->canAction($context, 'manage_permissions', 'profiles')
            && !$this->guard->canAction($context, 'edit', 'profiles')
        ) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }

        $canManagePermissions = $this->guard->canAction($context, 'manage_permissions', 'profiles')
            || $this->guard->canAction($context, 'manage_permissions', $moduleName);
        if ($targetTierId !== $context->actorTierId) {
            if ($context->actorTierId !== AppTier::panel()->tierId() || !$canManagePermissions) {
                throw PermissionDeniedException::superuserRequired($moduleName);
            }

            return;
        }

        if (!$canManagePermissions) {
            $this->assertMatchesOwnProfileAndAccess($moduleName, $context, $targetProfileId, $targetAccessId);

            return;
        }

        $this->assertTargetProfileNotExceedingActor($moduleName, $context, $targetProfileId);
    }

    /**
     * @param list<string> $requestedScopes
     */
    private function assertScopesWithinActorCeiling(
        string $moduleName,
        PermissionContext $context,
        int $targetTierId,
        array $requestedScopes,
    ): void {
        foreach ($requestedScopes as $rawScope) {
            $scope = strtolower(trim($rawScope));
            if ($scope === '' || $scope === '*' || $scope === 'system' || str_starts_with($scope, 'cluster:')) {
                if ($scope !== '') {
                    throw PermissionDeniedException::superuserRequired($moduleName);
                }
                continue;
            }
            if ($targetTierId === $context->actorTierId && str_contains($scope, ':')) {
                [$scopeMod, $scopeCap] = explode(':', $scope, 2);
                $this->assertModuleScopePermitted($moduleName, $context, $scopeMod, $scopeCap);
            }
        }
    }

    private function assertModuleScopePermitted(
        string $moduleName,
        PermissionContext $context,
        string $scopeModule,
        string $scopeCap,
    ): void {
        if ($scopeModule === '' || $scopeModule === 'engine') {
            return;
        }
        if ($scopeCap === 'read' && !$this->guard->canView($context, $scopeModule, $scopeModule)) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        if (in_array($scopeCap, ['write', 'edit', 'create', 'delete'], true)) {
            $mappedAction = $scopeCap === 'write' ? 'edit' : $scopeCap;
            if (!$this->guard->canAction($context, $mappedAction, $scopeModule)) {
                throw PermissionDeniedException::superuserRequired($moduleName);
            }
        }
    }

    private function assertMatchesOwnProfileAndAccess(
        string $moduleName,
        PermissionContext $context,
        int $targetProfileId,
        ?int $targetAccessId,
    ): void {
        if ($context->actorProfileId === null || $context->actorProfileId <= 0) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        if ($targetProfileId !== $context->actorProfileId) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        if (
            $targetAccessId !== null
            && $targetAccessId > 0
            && $context->actorAccessId !== null
            && $context->actorAccessId > 0
            && $targetAccessId !== $context->actorAccessId
        ) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
    }

    private function assertTargetProfileNotExceedingActor(
        string $moduleName,
        PermissionContext $context,
        int $targetProfileId,
    ): void {
        $repo = $this->guard->getProfileRepository();
        $actorProfileId = $context->actorProfileId;
        if (
            !$repo instanceof ProfilePermissionRepositoryInterface
            || $actorProfileId === null
            || $actorProfileId <= 0
            || $targetProfileId === $actorProfileId
        ) {
            return;
        }

        foreach (self::PRIVILEGED_MODULES as $adminModule) {
            $targetCanEdit = $repo->canEditInModule($targetProfileId, $adminModule);
            $actorCanEdit = $repo->canEditInModule($actorProfileId, $adminModule);
            if ($targetCanEdit && !$actorCanEdit) {
                throw PermissionDeniedException::superuserRequired($moduleName);
            }
            $targetCanManage = $repo->canActionInProfile($targetProfileId, 'manage_permissions', $adminModule);
            $actorCanManage = $repo->canActionInProfile($actorProfileId, 'manage_permissions', $adminModule);
            if ($targetCanManage && !$actorCanManage) {
                throw PermissionDeniedException::superuserRequired($moduleName);
            }
        }
    }
}
