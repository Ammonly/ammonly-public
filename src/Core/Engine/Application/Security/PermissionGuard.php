<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\ModuleAccessLevel;
use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Engine\Application\Security\Support\TierScopedSuperuserGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RecordStatus;
use App\Core\Security\StepUp\Policy\ProfileMfaStepUpEnforcer;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;

/** Central access control point for all multi-tier engine operations and explicit sharing rules. */
readonly class PermissionGuard
{
    private CapabilityEvaluator $evaluator;
    private TierScopedSuperuserGuard $tierSuperuserGuard;

    public function __construct(
        private ?AccessRepositoryInterface $accessRepo = null,
        private ?ProfilePermissionRepositoryInterface $profileRepo = null,
        ?CapabilityEvaluator $evaluator = null,
        ?TierScopedSuperuserGuard $tierSuperuserGuard = null,
        private ?SharingFieldPolicyService $sharingPolicyService = null,
    ) {
        $this->tierSuperuserGuard = $tierSuperuserGuard ?? new TierScopedSuperuserGuard();
        $this->evaluator = $evaluator ?? new CapabilityEvaluator(
            $this->accessRepo, $this->profileRepo, $this->tierSuperuserGuard, null, $this->sharingPolicyService
        );
    }

    private function getTierSuperuserGuard(): TierScopedSuperuserGuard
    {
        return isset(get_object_vars($this)['tierSuperuserGuard'])
            ? $this->tierSuperuserGuard
            : new TierScopedSuperuserGuard();
    }

    public static function hasSuperuserCapability(PermissionContext $context): bool
    {
        return $context->isAuthenticated() && $context->isSuperuser;
    }

    public function assertReadAccess(ModuleMetadata $module, PermissionContext $context): void
    {
        if (!$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
        if ($this->getTierSuperuserGuard()->isSuperuserForModule($module, $context)) {
            return;
        }
        if (
            ($this->accessRepo === null && $this->profileRepo === null)
            || ($context->actorProfileId !== null && $context->actorProfileId <= 0)
            || ($context->actorAccessId !== null && $context->actorAccessId <= 0)
        ) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }

        $readPerm = $this->accessRepo?->hasModuleActionPermission(
            $module->name, $context->actorUserId, $context->actorStructureIds, 'read', $context->actorAccessId
        );
        if ($readPerm === false) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
        $this->assertProfileModuleAction($module->name, $context, 'read', $readPerm);
        $this->assertRepositoryReadLevel($module, $context, $readPerm);
    }

    private function assertProfileModuleAction(
        string $moduleName,
        PermissionContext $context,
        string $action,
        ?bool $explicitPerm
    ): void {
        if ($explicitPerm === true) {
            return;
        }
        if ($this->profileRepo === null) {
            if ($context->actorProfileId !== null) {
                throw PermissionDeniedException::superuserRequired($moduleName);
            }

            return;
        }
        $permitted = $context->actorProfileId !== null
            && ($action === 'read'
                ? $this->profileRepo->canViewModule($context->actorProfileId, $moduleName)
                : $this->canPerformModuleAction($context->actorProfileId, $moduleName, $action));
        if (!$permitted) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
    }

    private function assertRepositoryReadLevel(
        ModuleMetadata $module, PermissionContext $context, ?bool $readPerm
    ): void {
        if ($this->accessRepo === null) {
            if ($module->requiresSuperuserAccess()) {
                throw PermissionDeniedException::superuserRequired($module->name);
            }

            return;
        }
        $level = $this->resolveModuleAccessLevel($module->name, $context->actorAccessId);
        if ($level->isPublic() || $readPerm === true || $module->hasOwnerScope()) {
            return;
        }
        if (!$this->accessRepo->canAccessNonCrudModule(
            $module->name, $context->actorUserId, $context->actorStructureIds, $context->actorAccessId
        )) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
    }

    public function canReadModule(ModuleMetadata $module, PermissionContext $context): bool
    {
        try {
            $this->assertReadAccess($module, $context);

            return true;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    public function assertWriteAccess(
        ModuleMetadata $module, PermissionContext $context, ?int $ownerId = null,
        array|string|null $coOwners = [], string $ownerType = 'user', string $action = 'update', mixed ...$extra,
    ): void {
        /** @var int|null $recordStatus */
        $recordStatus = array_key_exists(0, $extra) ? $extra[0] : ($extra['recordStatus'] ?? null);
        /** @var array<int|string, mixed>|string|null $sharedWith */
        $sharedWith = array_key_exists(1, $extra) ? $extra[1] : ($extra['sharedWith'] ?? null);

        $this->assertReadAccess($module, $context);
        if (!$module->isWritable()) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
        if ($this->getTierSuperuserGuard()->isSuperuserForModule($module, $context)) {
            return;
        }
        $actionPerm = $this->accessRepo?->hasModuleActionPermission(
            $module->name, $context->actorUserId, $context->actorStructureIds, $action, $context->actorAccessId
        );
        if ($actionPerm === false) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
        $this->assertProfileModuleAction($module->name, $context, $action, $actionPerm);
        if ($recordStatus === RecordStatus::HIDDEN) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
        if (
            $action === 'create'
            || $this->isPublicLevelPermitted($module->name, $action, $recordStatus, $context->actorAccessId)
        ) {
            return;
        }
        $this->assertRecordOwnershipOrSharedAccess(
            $module, $context, $ownerId, $ownerType, $coOwners, $action, $sharedWith
        );
    }

    /** Blocks non-superusers from mutating records belonging to superuser accounts. */
    public function assertTargetRecordNotSuperuser(
        ModuleMetadata|string $module, PermissionContext $context, object|array $record
    ): void {
        $moduleName = $module instanceof ModuleMetadata ? $module->name : $module;
        if (
            !$this->getTierSuperuserGuard()->isSuperuserForModule($module, $context)
            && $this->isSuperuserTargetRecord($record)
        ) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
    }

    /** @param array<string, mixed> $payload @param array<string, mixed>|null $snapshot */
    public function assertIdentityPrivilegeCeiling(
        ModuleMetadata $module, PermissionContext $context, array $payload, ?array $snapshot = null
    ): void {
        $isIdentity = $module->isIdentityModule()
            || ModuleMetadata::matchesBootstrapCapability($module->name, 'identity');
        if (!$isIdentity || $this->getTierSuperuserGuard()->isSuperuserForModule($module, $context)) {
            return;
        }
        if (!empty($payload['is_superuser'])) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
        $mutatesPrivilege = $this->isPrivilegeAssignmentMutated($payload, $snapshot, 'profile_id')
            || $this->isPrivilegeAssignmentMutated($payload, $snapshot, 'access_id');
        if (
            $mutatesPrivilege
            && !$this->canAction($context, 'manage_permissions', $module->name)
            && !$this->canAction($context, 'manage_permissions', 'profiles')
        ) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
    }

    /** @param list<string> $requestedScopes */
    public function assertDelegatedIdentityCeiling(
        string $moduleName, PermissionContext $context, int $targetTierId, int $targetProfileId,
        ?int $targetAccessId = null, array $requestedScopes = [], bool $mutatesProfileGrants = false,
    ): void {
        if (!$this->getTierSuperuserGuard()->isSuperuserForModule($moduleName, $context)) {
            (new Support\DelegatedIdentityCeilingValidator($this))->assertAllowed(
                $moduleName, $context, $targetTierId, $targetProfileId,
                $targetAccessId, $requestedScopes, $mutatesProfileGrants
            );
        }
    }

    /** @param array<string, mixed> $payload @param array<string, mixed>|null $snapshot */
    private function isPrivilegeAssignmentMutated(array $payload, ?array $snapshot, string $key): bool
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null || (string) $payload[$key] === '') {
            return false;
        }

        return $snapshot === null || (int) $payload[$key] !== (int) ($snapshot[$key] ?? 0);
    }

    private function isPublicLevelPermitted(
        string $moduleName, string $action, ?int $recordStatus, ?int $actorAccessId = null
    ): bool {
        if (in_array($recordStatus, [RecordStatus::HIDDEN, RecordStatus::ALL_WRITE, RecordStatus::ALL_DELETE], true)) {
            return false;
        }
        $level = $this->resolveModuleAccessLevel($moduleName, $actorAccessId);

        return ($level === ModuleAccessLevel::PUBLIC_DELETE)
            || ($level === ModuleAccessLevel::PUBLIC_EDIT && $action !== 'delete');
    }

    private function resolveModuleAccessLevel(string $moduleName, ?int $actorAccessId): ModuleAccessLevel
    {
        if ($this->accessRepo === null) {
            return ModuleAccessLevel::PRIVATE;
        }

        return $actorAccessId !== null
            ? $this->accessRepo->getModuleLevel($moduleName, $actorAccessId)
            : $this->accessRepo->getModuleLevel($moduleName);
    }

    /** @param array<int|string, mixed>|string|null $coOwners @param array<int|string, mixed>|string|null $sharedWith */
    private function assertRecordOwnershipOrSharedAccess(
        ModuleMetadata $module, PermissionContext $context, ?int $ownerId, string $ownerType,
        array|string|null $coOwners, string $action, array|string|null $sharedWith = null,
    ): void {
        if ($action === 'create' || !$module->hasOwnerScope()) {
            return;
        }
        $resolvedOwnerId = ($ownerId !== null && $ownerId > 0) ? $ownerId : null;
        if ($this->evaluator->hasDirectOwnership(
            $context, $module->name, $resolvedOwnerId, $ownerType, $coOwners, $sharedWith
        )) {
            return;
        }
        $requiredAction = ($action === 'delete') ? 'delete' : 'edit';
        if (
            $resolvedOwnerId === null
            || $this->accessRepo === null
            || !$this->accessRepo->hasSharedOwnerAccess(
                $module->name, $context->actorUserId, $ownerType, $resolvedOwnerId, $requiredAction
            )
        ) {
            throw PermissionDeniedException::ownerRequired($module->name, $resolvedOwnerId ?? 0);
        }
    }

    /** @param array<int|string, mixed>|string|null $coOwners @param array<int|string, mixed>|string|null $sharedWith */
    public function assertDeleteAccess(
        ModuleMetadata $module, PermissionContext $context, ?int $ownerId = null,
        array|string|null $coOwners = [], string $ownerType = 'user',
        ?int $recordStatus = null, array|string|null $sharedWith = null,
    ): void {
        $this->assertWriteAccess(
            $module, $context, $ownerId, $coOwners, $ownerType, 'delete', $recordStatus, $sharedWith
        );
    }

    public function hasSharedRecordAccess(
        string $moduleName, PermissionContext $context, string $ownerType, int $ownerId, string $action = 'read'
    ): bool {
        if (!$context->isAuthenticated()) {
            return false;
        }
        if ($this->getTierSuperuserGuard()->isSuperuserForModule($moduleName, $context)) {
            return true;
        }

        return $this->accessRepo !== null && $this->accessRepo->hasSharedOwnerAccess(
            $moduleName, $context->actorUserId, $ownerType, $ownerId, $action
        );
    }

    public function shouldApplyOwnerScope(ModuleMetadata $module, PermissionContext $context): bool
    {
        if (!$module->hasOwnerScope() || $this->getTierSuperuserGuard()->isSuperuserForModule($module, $context)) {
            return false;
        }

        return $this->accessRepo === null
            || $this->resolveModuleAccessLevel($module->name, $context->actorAccessId) === ModuleAccessLevel::PRIVATE;
    }

    public function getProfileRepository(): ?ProfilePermissionRepositoryInterface { return $this->profileRepo; }
    public function assertOperationMfaStepUp(
        PermissionContext $context, string $moduleName, string $operation, ?string $resolvedModuleName = null,
    ): void {
        ProfileMfaStepUpEnforcer::assertModuleOperation(
            $this->profileRepo, $context, $moduleName, $operation, $resolvedModuleName
        );
    }
    public function assertActionMfaStepUp(
        PermissionContext $context, string $actionName, ?string $moduleName = null,
    ): void {
        ProfileMfaStepUpEnforcer::assertDomainAction($this->profileRepo, $context, $actionName, $moduleName);
    }
    public function canView(PermissionContext $context, string $view, ?string $module = null): bool {
        return $this->evaluator->canView($context, $view, $module);
    }
    public function canTool(PermissionContext $context, string $tool): bool {
        return $this->evaluator->canTool($context, $tool);
    }
    public function canField(PermissionContext $context, string $module, string $field, string $mode = 'read'): bool {
        return $this->evaluator->canField($context, $module, $field, $mode);
    }
    public function canAction(PermissionContext $context, string $action, ?string $module = null): bool {
        return $this->evaluator->canAction($context, $action, $module);
    }

    public function canRecord(PermissionContext $context, object|array $record, string $operation = 'read'): bool
    {
        if (!$context->isAuthenticated()) {
            return false;
        }
        /** @var array<string, mixed> $recordData */
        $recordData = is_object($record) ? (array) $record : $record;
        $blockedSuperuserTarget = $operation !== 'read'
            && !$this->getTierSuperuserGuard()->isSuperuserForRecord($context, $recordData)
            && $this->isSuperuserTargetRecord($record);

        return !$blockedSuperuserTarget && $this->evaluator->canRecord($context, $record, $operation);
    }

    public function isRecordOwner(PermissionContext $context, object|array $record): bool
    {
        return $this->evaluator->isRecordOwner($context, $record);
    }

    public function can(PermissionContext $context, string $type, string $target, mixed $subject = null): bool
    {
        if (!$context->isAuthenticated()) {
            return false;
        }

        return ($type === 'record' && (is_array($subject) || is_object($subject)))
            ? $this->canRecord($context, $subject, $target)
            : $this->evaluator->can($context, $type, $target, $subject);
    }

    private function isSuperuserTargetRecord(object|array $record): bool
    {
        if (is_array($record)) {
            return !empty($record['is_superuser'])
                || (isset($record['entity']) && is_object($record['entity'])
                    && $this->isSuperuserTargetRecord($record['entity']));
        }

        return (method_exists($record, 'isSuperuser') && (bool) $record->isSuperuser())
            || (property_exists($record, 'is_superuser') && !empty($record->is_superuser))
            || (property_exists($record, 'isSuperuser') && !empty($record->isSuperuser));
    }

    private function canPerformModuleAction(int $profileId, string $moduleName, string $action): bool
    {
        return match ($action) {
            'create' => $this->profileRepo?->canCreateInModule($profileId, $moduleName) ?? false,
            'delete' => $this->profileRepo?->canDeleteInModule($profileId, $moduleName) ?? false,
            default  => $this->profileRepo?->canEditInModule($profileId, $moduleName) ?? false,
        };
    }
}
