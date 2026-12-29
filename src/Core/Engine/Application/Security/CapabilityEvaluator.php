<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Engine\Application\Security\Support\TierScopedSuperuserGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;

/**
 * Capability Evaluator answering the 5 binary authorization questions (view, tool, field, action, record)
 * across the 4 foundational pillars: Access, Profiles, Actions, and Users.
 *
 * @package App\Core\Engine\Application\Security
 */
final readonly class CapabilityEvaluator
{
    private const array ALLOWED_STANDARD_TOOLS = ['date_calculator', 'calendar', 'calculator'];
    private const array GOVERNANCE_FIELDS = ['owner', 'co_owners', 'shared_with'];

    private RecordCapabilityEvaluator $recordEvaluator;

    public function __construct(
        private ?AccessRepositoryInterface $accessRepo = null,
        private ?ProfilePermissionRepositoryInterface $profileRepo = null,
        private TierScopedSuperuserGuard $tierSuperuserGuard = new TierScopedSuperuserGuard(),
        ?RecordCapabilityEvaluator $recordEvaluator = null,
        private ?SharingFieldPolicyService $sharingPolicyService = null,
    ) {
        $this->recordEvaluator = $recordEvaluator
            ?? new RecordCapabilityEvaluator($this->accessRepo, $this->sharingPolicyService);
    }

    /**
     * Determines whether the actor has access to a specific view or page.
     */
    public function canView(PermissionContext $context, string $view, ?string $module = null): bool
    {
        if (!$context->isAuthenticated()) {
            return false;
        }
        if ($this->tierSuperuserGuard->isSuperuserForView($context, $view, $module)) {
            return true;
        }

        return !$this->hasMissingMandatoryAssignments($context)
            && $this->evaluateViewPolicy($context, $view, $module);
    }

    private function hasMissingMandatoryAssignments(PermissionContext $context): bool
    {
        return ($context->actorProfileId !== null && $context->actorProfileId <= 0)
            || ($context->actorAccessId !== null && $context->actorAccessId <= 0);
    }

    private function evaluateViewPolicy(PermissionContext $context, string $view, ?string $module): bool
    {
        if ($view === 'all_companies' && TierAccessPolicy::hasCompanyIsolationForContext($context)) {
            return $this->profileRepo !== null
                && $context->actorProfileId !== null
                && $context->actorProfileId > 0
                && $this->profileRepo->canActionInProfile($context->actorProfileId, 'all_companies', $module) === true;
        }
        $targetModule = ($module !== null && $module !== '') ? $module : $view;
        if ($targetModule === '' || in_array($view, TierScopedSuperuserGuard::RESTRICTED_VIEWS, true)) {
            return false;
        }

        return $this->profileRepo !== null
            ? $this->evaluateProfileBackedView($context, $targetModule)
            : $this->isModulePublicForContext($targetModule, $context->actorAccessId);
    }

    private function evaluateProfileBackedView(PermissionContext $context, string $targetModule): bool
    {
        $explicitRead = null;
        try {
            $explicitRead = $this->accessRepo?->hasModuleActionPermission(
                $targetModule,
                $context->actorUserId,
                $context->actorStructureIds,
                'read',
                $context->actorAccessId
            );
        } catch (\PDOException) {
            $explicitRead = null;
        }
        if ($explicitRead !== null) {
            return $explicitRead;
        }

        return $this->profileRepo !== null
            && $context->actorProfileId !== null
            && $context->actorProfileId > 0
            && $this->profileRepo->canViewModule($context->actorProfileId, $targetModule);
    }

    private function isModulePublicForContext(string $moduleName, ?int $actorAccessId): bool
    {
        if ($this->accessRepo === null) {
            return false;
        }
        $level = $actorAccessId !== null
            ? $this->accessRepo->getModuleLevel($moduleName, $actorAccessId)
            : $this->accessRepo->getModuleLevel($moduleName);

        return $level->isPublic();
    }

    /**
     * Determines whether the actor has access to a system tool.
     */
    public function canTool(PermissionContext $context, string $tool): bool
    {
        if (!$context->isAuthenticated()) {
            return false;
        }
        if ($this->tierSuperuserGuard->isSuperuserForTool($context, $tool)) {
            return true;
        }

        return !$this->isToolRestricted($context, $tool) && $this->resolveToolPermission($context, $tool);
    }

    private function isToolRestricted(PermissionContext $context, string $tool): bool
    {
        return ($this->profileRepo === null && $this->accessRepo === null)
            || $this->hasMissingMandatoryAssignments($context)
            || in_array($tool, TierScopedSuperuserGuard::RESTRICTED_TOOLS, true);
    }

    private function resolveToolPermission(PermissionContext $context, string $tool): bool
    {
        $actPerm = ($this->profileRepo !== null && $context->actorProfileId !== null)
            ? $this->profileRepo->canActionInProfile($context->actorProfileId, $tool, null)
            : null;

        return $actPerm ?? in_array($tool, self::ALLOWED_STANDARD_TOOLS, true);
    }

    /**
     * Determines whether the actor has access to inspect or edit a specific field.
     */
    public function canField(
        PermissionContext $context,
        string $module,
        string $field,
        string $mode = 'read'
    ): bool {
        if (!$context->isAuthenticated() || $this->isGovernanceFieldDisabled($context, $module, $field)) {
            return false;
        }
        if ($this->tierSuperuserGuard->isSuperuserForField($context, $module, $field, $mode)) {
            return true;
        }

        return !$this->hasMissingMandatoryAssignments($context)
            && $this->evaluateFieldPolicy($context, $module, $field, $mode);
    }

    private function isGovernanceFieldDisabled(PermissionContext $context, string $module, string $field): bool
    {
        return $this->sharingPolicyService !== null
            && $module !== ''
            && in_array($field, self::GOVERNANCE_FIELDS, true)
            && !$this->sharingPolicyService->getEffectivePolicy($context->actorTierId, $module)->isFieldEnabled($field);
    }

    private function evaluateFieldPolicy(
        PermissionContext $context,
        string $module,
        string $field,
        string $mode
    ): bool {
        if ($mode === 'write' && in_array($field, TierScopedSuperuserGuard::RESTRICTED_WRITE_FIELDS, true)) {
            return false;
        }
        if ($this->profileRepo === null || $context->actorProfileId === null || $context->actorProfileId <= 0) {
            return false;
        }

        $perm = $this->profileRepo->getFieldPermission($context->actorProfileId, $module, $field);

        return !$perm->isHidden() && ($mode !== 'write' || $perm->isEditable());
    }

    /**
     * Determines whether the actor has permission to execute an action.
     *
     * @param PermissionContext $context Actor security context.
     * @param string            $action  Action name (e.g. 'unlock', 'delete', 'create').
     * @param string|null       $module  Optional module machine name.
     * @return bool True if action execution is permitted.
     */
    public function canAction(PermissionContext $context, string $action, ?string $module = null): bool
    {
        if (!$context->isAuthenticated()) {
            return false;
        }
        if ($this->tierSuperuserGuard->isSuperuserForAction($context, $action, $module)) {
            return true;
        }

        return !$this->hasMissingMandatoryAssignments($context)
            && $this->evaluateActionPolicy($context, $action, $module);
    }

    private function evaluateActionPolicy(PermissionContext $context, string $action, ?string $module): bool
    {
        if (in_array($action, TierScopedSuperuserGuard::RESTRICTED_ACTIONS, true)) {
            return false;
        }

        $scopedModule = ($module !== null && $module !== '') ? $module : null;
        if ($scopedModule !== null) {
            $explicitDecision = $this->evaluateModuleActionRule($context, $scopedModule, $action)
                ?? $this->evaluateModuleProfileAction($context, $scopedModule, $action);
            if ($explicitDecision !== null) {
                return $explicitDecision;
            }
        }

        $actPerm = ($this->profileRepo !== null && $context->actorProfileId !== null)
            ? $this->profileRepo->canActionInProfile($context->actorProfileId, $action, $scopedModule)
            : null;

        return $actPerm ?? false;
    }

    private function evaluateModuleActionRule(PermissionContext $context, string $module, string $action): ?bool
    {
        if ($this->accessRepo === null) {
            return null;
        }

        return $this->accessRepo->hasModuleActionPermission(
            $module,
            $context->actorUserId,
            $context->actorStructureIds,
            $action,
            $context->actorAccessId
        );
    }

    private function evaluateModuleProfileAction(PermissionContext $context, string $module, string $action): ?bool
    {
        if ($this->profileRepo === null || $context->actorProfileId === null) {
            return null;
        }

        return match ($action) {
            'create'         => $this->profileRepo->canCreateInModule($context->actorProfileId, $module),
            'delete'         => $this->profileRepo->canDeleteInModule($context->actorProfileId, $module),
            'view', 'read'   => $this->profileRepo->canViewModule($context->actorProfileId, $module),
            'edit', 'update' => $this->profileRepo->canEditInModule($context->actorProfileId, $module),
            default          => null,
        };
    }

    /**
     * Determines whether the actor has permission to operate on a specific record entity.
     *
     * @param PermissionContext $context   Actor security context.
     * @param object|array      $record    Record entity or data dictionary.
     * @param string            $operation Access operation ('read', 'edit', 'delete').
     * @return bool True if record access is permitted.
     */
    public function canRecord(PermissionContext $context, object|array $record, string $operation = 'read'): bool
    {
        if (!$context->isAuthenticated()) {
            return false;
        }
        /** @var array<string, mixed> $data */
        $data = is_object($record) ? (array) $record : $record;

        if ($this->tierSuperuserGuard->isSuperuserForRecord($context, $data)) {
            return true;
        }

        return !$this->hasMissingMandatoryAssignments($context)
            && $this->recordEvaluator->evaluateRecordAccess(
                $context,
                $data,
                $operation,
                fn(string $view, ?string $mod): bool => $this->canView($context, $view, $mod),
                fn(string $act, ?string $mod): bool => $this->canAction($context, $act, $mod)
            );
    }

    /**
     * Checks direct, namespaced co-owner, or shared-email ownership for a record.
     *
     * @param array<int|string, mixed>|string|null $coOwners
     * @param array<int|string, mixed>|string|null $sharedWith
     */
    public function hasDirectOwnership(
        PermissionContext $context,
        string $module,
        ?int $ownerId,
        string $ownerType,
        array|string|null $coOwners = [],
        array|string|null $sharedWith = null
    ): bool {
        return $this->recordEvaluator->hasDirectOwnership(
            $context,
            $module,
            $ownerId,
            $ownerType,
            $coOwners,
            $sharedWith
        );
    }

    public function isRecordOwner(PermissionContext $context, object|array $record): bool
    {
        return $this->recordEvaluator->isRecordOwner($context, $record);
    }

    /**
     * Universal dispatcher answering any of the 5 authorization dimensions.
     *
     * @param PermissionContext $context Actor security context.
     * @param string            $type    Dimension ('view', 'tool', 'field', 'action', 'record').
     * @param string            $target  Target name or action.
     * @param mixed             $subject Optional subject (module name, record, mode).
     * @return bool True if permitted.
     */
    public function can(PermissionContext $context, string $type, string $target, mixed $subject = null): bool
    {
        return match ($type) {
            'view'   => $this->canView($context, $target, is_string($subject) ? $subject : null),
            'tool'   => $this->canTool($context, $target),
            'field'  => $this->canField($context, is_string($subject) ? $subject : '', $target, 'read'),
            'action' => $this->canAction($context, $target, is_string($subject) ? $subject : null),
            'record' => (is_array($subject) || is_object($subject))
                ? $this->canRecord($context, $subject, $target)
                : false,
            default  => false,
        };
    }
}
