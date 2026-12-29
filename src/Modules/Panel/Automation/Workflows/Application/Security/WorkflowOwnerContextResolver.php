<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\PermissionContextIdentityHydrator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use PDO;

/**
 * Resolves and enforces runtime `#65 Workflows` execution capabilities strictly from `workflow.owner` (`#174`).
 *
 * - `workflow.owner <= 0`: Fails closed (`null`) — unassigned workflows cannot execute or mutate records.
 * - `workflow.owner === 1`: System Internal daemon — runs under tier-scoped system context (`actorTierId`).
 * - `workflow.owner > 1`: Hydrates human owner from `{prefix}mod_users_records`; fails closed (`null`) when
 *   missing, `special_access !== 1`, or `status !== 'active'`, and enforces `/system/profiles` & `/system/access`
 *   `PermissionGuard` capabilities (`canAction`, `canField`, `canRecord`) on every mutating action node.
 */
final readonly class WorkflowOwnerContextResolver
{
    private const string INTERNAL_LOOPBACK_IP = '127.0.0.1';

    private AppTier $tier;
    private ?PermissionGuard $guard;
    private PermissionContextIdentityHydrator $hydrator;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?PermissionGuard $permissionGuard = null,
        ?PermissionContextIdentityHydrator $hydrator = null,
    ) {
        $this->tier = ($tablePrefix !== null ? AppTier::tryFromPrefix($tablePrefix) : null) ?? AppTier::panel();
        $this->hydrator = $hydrator ?? new PermissionContextIdentityHydrator();
        $this->guard = $permissionGuard ?? $this->createBackedGuardIfSchemaPresent();
    }

    /**
     * Resolves the authoritative `PermissionContext` for `$workflow->owner`, or `null` (fail-close).
     */
    public function resolveOwnerContext(Workflow $workflow): ?PermissionContext
    {
        if ($workflow->owner <= 0 || $workflow->specialAccess !== 1) {
            return null;
        }
        if ($workflow->owner === 1) {
            return PermissionContext::createSuperuser(
                1,
                self::INTERNAL_LOOPBACK_IP,
                actorTierId: $this->tier->tierId()
            );
        }

        return $this->hasUsersTable()
            ? $this->hydrateActiveHumanOwner($workflow->owner)
            : $this->buildSchemaFallbackOwnerContext($workflow->owner);
    }

    private function buildSchemaFallbackOwnerContext(int $ownerId): PermissionContext
    {
        return $this->guard !== null
            ? new PermissionContext(
                $ownerId,
                self::INTERNAL_LOOPBACK_IP,
                false,
                true,
                actorTierId: $this->tier->tierId()
            )
            : PermissionContext::createSuperuser(
                $ownerId,
                self::INTERNAL_LOOPBACK_IP,
                actorTierId: $this->tier->tierId()
            );
    }

    /**
     * Evaluates whether `$workflow->owner` is authorized to execute a given DAG action node.
     *
     * @param array<string, mixed> $params
     */
    public function canExecuteActionNode(
        string $nodeType,
        array $params,
        WorkflowExecutionContext $execContext,
        Workflow $workflow,
    ): bool {
        $ownerCtx = $this->resolveOwnerContext($workflow);
        if ($ownerCtx === null) {
            return false;
        }
        if ($workflow->owner === 1 || $this->guard === null) {
            return true;
        }

        return $this->evaluateHumanOwnerNodePermission($nodeType, $params, $execContext, $ownerCtx);
    }

    private function hydrateActiveHumanOwner(int $ownerId): ?PermissionContext
    {
        $identity = $this->hydrator->loadUserIdentity($this->pdo, $this->tier, $ownerId);
        $isActiveStatus = !isset($identity['status'])
            || strtolower((string) $identity['status']) === 'active';
        $isEligible = ($identity['found'] ?? false) === true
            && ($identity['user_missing'] ?? false) !== true
            && (int) ($identity['special_access'] ?? 1) === 1
            && $isActiveStatus;
        if (!$isEligible) {
            return null;
        }

        $structures = $this->hydrator->loadUserStructureIds($this->pdo, $this->tier, $ownerId);
        $companyId = isset($identity['company_id']) && is_int($identity['company_id'])
            ? $identity['company_id']
            : null;
        $email = isset($identity['email']) && is_string($identity['email']) ? $identity['email'] : null;

        return new PermissionContext(
            actorUserId:       $ownerId,
            actorIp:           self::INTERNAL_LOOPBACK_IP,
            isSuperuser:       (bool) ($identity['is_superuser'] ?? false),
            ownerScopeEnabled: true,
            actorStructureIds: $structures,
            actorProfileId:    (int) ($identity['profile_id'] ?? 0),
            actorTierId:       $this->tier->tierId(),
            actorCompanyId:    $companyId,
            actorAccessId:     (int) ($identity['access_id'] ?? 0),
            actorEmail:        $email,
        );
    }

    /** @param array<string, mixed> $params */
    private function evaluateHumanOwnerNodePermission(
        string $nodeType,
        array $params,
        WorkflowExecutionContext $execContext,
        PermissionContext $ownerCtx,
    ): bool {
        assert($this->guard !== null);

        return match (true) {
            in_array($nodeType, ['action_set_field', 'action_update_field'], true) =>
                $this->canWriteNodeField($execContext, $ownerCtx, trim((string) ($params['field_key'] ?? ''))),
            in_array($nodeType, ['apply_stage_completion_fields', 'action_apply_stage_completion_fields'], true) =>
                $this->canWriteNodeField(
                    $execContext,
                    $ownerCtx,
                    trim((string) ($params['progress_field'] ?? 'progress'))
                ),
            $nodeType === 'action_convert_record' => $this->canConvertRecordNode($execContext, $ownerCtx, $params),
            default => $this->evaluateCrossModuleOrSystemNode($nodeType, $execContext, $ownerCtx),
        };
    }

    private function canWriteNodeField(
        WorkflowExecutionContext $execContext,
        PermissionContext $ownerCtx,
        string $field,
    ): bool {
        assert($this->guard !== null);

        return $field !== ''
            && $this->canEditTargetRecord($execContext, $ownerCtx)
            && $this->guard->canField($ownerCtx, $execContext->moduleName, $field, 'write');
    }

    /** @param array<string, mixed> $params */
    private function canConvertRecordNode(
        WorkflowExecutionContext $execContext,
        PermissionContext $ownerCtx,
        array $params,
    ): bool {
        assert($this->guard !== null);
        $sourceMod = strtolower(trim((string) ($params['source_module'] ?? $execContext->moduleName)));
        $targetMod = strtolower(trim((string) ($params['target_module'] ?? '')));

        return $sourceMod !== ''
            && $targetMod !== ''
            && $sourceMod !== $targetMod
            && $this->guard->canView($ownerCtx, 'module', $sourceMod)
            && $this->guard->canView($ownerCtx, 'module', $targetMod)
            && $this->guard->canAction($ownerCtx, 'create', $targetMod)
            && $this->canEditTargetRecord($execContext, $ownerCtx);
    }

    private function evaluateCrossModuleOrSystemNode(
        string $nodeType,
        WorkflowExecutionContext $execContext,
        PermissionContext $ownerCtx,
    ): bool {
        assert($this->guard !== null);
        $crossMap = [
            'action_create_ticket'          => ['tickets', 'create'],
            'action_set_pending_timer'      => ['tickets', 'edit'],
            'action_pause_resume_sla'       => ['tickets', 'edit'],
            'action_lock_ticket'            => ['tickets', 'edit'],
            'action_append_email_to_ticket' => ['tickets', 'edit'],
            'evaluate_ticket_sla'           => ['tickets', 'edit'],
            'action_evaluate_ticket_sla'    => ['tickets', 'edit'],
            'action_lookup_contact'         => ['contacts', 'view'],
            'action_create_comment'         => ['comments', 'create'],
            'action_archive_to_documents'         => ['documents', 'create'],
            'action_send_newsletter'              => ['forms', 'view'],
            'action_newsletter_resolve_contact'   => ['contacts', 'create'],
            'action_newsletter_evaluate_campaign' => ['campaigns', 'view'],
            'action_newsletter_link_campaign_mm'  => ['campaigns', 'edit'],
            'action_newsletter_finalize_status'   => ['forms', 'edit'],
            'action_materialize_form_submission'  => ['forms', 'view'],
            'cadence_step'                        => ['calendar', 'create'],
            'action_cadence_step'           => ['calendar', 'create'],
        ];
        if (isset($crossMap[$nodeType])) {
            [$mod, $cap] = $crossMap[$nodeType];

            return $cap === 'view'
                ? $this->guard->canView($ownerCtx, 'module', $mod)
                : ($this->guard->canView($ownerCtx, 'module', $mod)
                    && $this->guard->canAction($ownerCtx, $cap, $mod));
        }
        if (in_array($nodeType, ['action_sync_script', 'action_execute_sync_pipeline'], true)) {
            return $this->guard->canAction($ownerCtx, 'manage', WorkflowGraphDefinitionGuard::WORKFLOWS_MODULE);
        }

        return !in_array($nodeType, [
            'action_assign_round_robin', 'assign_round_robin',
            'recalculate_contract_budget', 'action_recalculate_contract_budget',
            'sync_account_lockout', 'action_sync_account_lockout',
            'provision_sold_items', 'action_provision_sold_items',
        ], true) || $this->canEditTargetRecord($execContext, $ownerCtx);
    }

    private function canEditTargetRecord(WorkflowExecutionContext $execContext, PermissionContext $ownerCtx): bool
    {
        assert($this->guard !== null);
        $mod = $execContext->moduleName;
        if (!$this->guard->canView($ownerCtx, 'module', $mod) || !$this->guard->canAction($ownerCtx, 'edit', $mod)) {
            return false;
        }
        $source = $execContext->previousSnapshot ?? $execContext->currentData;
        if (!isset($source['owner']) && !isset($source['created_by']) && !isset($source['company_id'])) {
            return true;
        }
        $subject = $source + [
            'module'         => $mod,
            'module_name'    => $mod,
            'id'             => $execContext->recordId ?? (int) ($source['id'] ?? 0),
            'special_access' => (int) ($source['special_access'] ?? 1),
        ];

        return $this->guard->canRecord($ownerCtx, $subject, 'edit');
    }

    private function hasUsersTable(): bool
    {
        return $this->pdo !== null
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tier->usersTable()) !== [];
    }

    private function createBackedGuardIfSchemaPresent(): ?PermissionGuard
    {
        if ($this->pdo === null) {
            return null;
        }
        $prefix = $this->tier->prefix();
        $hasAccess = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tier->coreTable('access_records')) !== [];
        $hasProfile = SqlTableSchemaHelper::getTableColumns(
            $this->pdo,
            $this->tier->coreTable('profile_module_perm_records')
        ) !== [];
        if (!$hasAccess && !$hasProfile) {
            return null;
        }

        return new PermissionGuard(
            accessRepo: $hasAccess ? new SqlAccessRepository($this->pdo, tablePrefix: $prefix) : null,
            profileRepo: $hasProfile ? new SqlProfilePermissionRepository($this->pdo, tablePrefix: $prefix) : null,
        );
    }
}
