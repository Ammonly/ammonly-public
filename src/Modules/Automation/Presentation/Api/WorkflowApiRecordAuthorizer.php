<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\ModuleAccessAuthorizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Automation\Domain\Model\Workflow;
use App\Modules\Automation\Domain\Repository\WorkflowRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Centralizes module-level and record-level CBAC (`canRecord`) authorization for Workflow API endpoints.
 */
final readonly class WorkflowApiRecordAuthorizer
{
    use ApiResponseTrait;

    public const string WORKFLOWS_MODULE = 'workflows';
    public const string ERROR_WORKFLOW_NOT_FOUND = 'Workflow not found.';
    public const string ERROR_WORKFLOW_FORBIDDEN = 'Access denied to workflow record.';

    /** @var list<string> Privileged node types requiring explicit workflows manage/sync authorization. */
    private const array PRIVILEGED_NODE_TYPES = [
        'action_sync_script',
        'action_execute_sync_pipeline',
        'action_domain_lifecycle',
        'evaluate_ticket_sla',
        'action_evaluate_ticket_sla',
        'recalculate_contract_budget',
        'action_recalculate_contract_budget',
        'sync_account_lockout',
        'action_sync_account_lockout',
        'provision_sold_items',
        'action_provision_sold_items',
    ];

    private ?PermissionGuard $guard;

    public function __construct(
        private WorkflowRepositoryInterface $workflowRepo,
        private ModuleAccessAuthorizer $authorizer,
        private UniversalCrudServiceInterface $crudService,
        private ResponseFactoryInterface $psr17,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->guard = $permissionGuard;
    }

    public function assertModuleAccess(PermissionContext $context, bool $requiresWrite): ?ResponseInterface
    {
        return $this->authorizer->isAllowed(self::WORKFLOWS_MODULE, $context, $requiresWrite)
            ? null
            : $this->jsonError($this->psr17, 'Permission denied for workflows module.', 403);
    }

    /** @param array<string, mixed> $normalized */
    public function assertWorkflowDefinitionAllowed(array $normalized, PermissionContext $context): ?ResponseInterface
    {
        return $this->assertTargetModuleAccess((string) ($normalized['target_module'] ?? ''), $context, true)
            ?? $this->assertGraphActionsAuthorized($normalized['graph_data'] ?? null, $context);
    }

    public function assertTargetModuleAccess(
        string $targetModule,
        PermissionContext $context,
        bool $requiresWrite = true
    ): ?ResponseInterface {
        $mod = trim($targetModule);
        if ($mod === '' || !$this->authorizer->isAllowed($mod, $context, $requiresWrite)) {
            return $this->jsonError($this->psr17, 'Permission denied for workflow target module.', 403);
        }

        return null;
    }

    public function assertGraphActionsAuthorized(mixed $graphData, PermissionContext $context): ?ResponseInterface
    {
        $raw = is_string($graphData) ? $graphData : (string) json_encode($graphData);
        $hasPrivileged = false;
        foreach (self::PRIVILEGED_NODE_TYPES as $nodeType) {
            if (str_contains($raw, $nodeType)) {
                $hasPrivileged = true;
                break;
            }
        }
        if (!$hasPrivileged) {
            return null;
        }
        $allowed = $this->guard !== null
            && $this->guard->canAction($context, 'manage', self::WORKFLOWS_MODULE);

        return $allowed
            ? null
            : $this->jsonError($this->psr17, 'Permission denied for privileged workflow actions.', 403);
    }

    /** @return array{0: ?Workflow, 1: ?ResponseInterface} */
    public function requireWorkflow(
        int $id,
        PermissionContext $context,
        bool $requiresWrite,
        string $recordOperation
    ): array {
        $denied = $this->assertModuleAccess($context, $requiresWrite);

        return $denied !== null ? [null, $denied] : $this->resolveWorkflow($id, $context, $recordOperation);
    }

    /** @return array{0: ?Workflow, 1: ?ResponseInterface} */
    public function resolveWorkflow(int $id, PermissionContext $context, string $recordOperation): array
    {
        $workflow = $this->workflowRepo->findById($id);
        if ($workflow === null || $workflow->specialAccess !== 1) {
            return [null, $this->jsonError($this->psr17, self::ERROR_WORKFLOW_NOT_FOUND, 404)];
        }
        $subject = [
            'module'         => self::WORKFLOWS_MODULE,
            'module_name'    => self::WORKFLOWS_MODULE,
            'id'             => $workflow->id,
            'owner'          => $workflow->owner,
            'created_by'     => $workflow->createdBy,
            'special_access' => $workflow->specialAccess,
        ];
        $allowed = $this->guard !== null
            ? $this->guard->canRecord($context, $subject, $recordOperation)
            : $this->authorizer->isAllowed(self::WORKFLOWS_MODULE, $context, $recordOperation !== 'read');

        return $allowed
            ? [$workflow, null]
            : [null, $this->jsonError($this->psr17, self::ERROR_WORKFLOW_FORBIDDEN, 403)];
    }

    public function assertOverwriteAllowed(?int $targetId, PermissionContext $context): ?ResponseInterface
    {
        if ($targetId === null || $targetId <= 0 || $this->workflowRepo->findById($targetId) === null) {
            return null;
        }

        return $this->resolveWorkflow($targetId, $context, 'edit')[1];
    }

    /** @return array<string, mixed>|null */
    public function readAuthorizedTargetRecord(
        string $module,
        int $recordId,
        PermissionContext $context,
        bool $requiresWrite = false
    ): ?array {
        if ($requiresWrite && !$this->authorizer->isAllowed($module, $context, true)) {
            return null;
        }
        $result = null;
        try {
            $record = $this->crudService->read($module, $recordId, $context);
            $result = (!$requiresWrite || $this->canEditTargetRecord($module, $recordId, $record, $context))
                ? $record
                : null;
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $result;
    }

    /** @param array<string, mixed> $record */
    private function canEditTargetRecord(
        string $module, int $recordId, array $record, PermissionContext $context
    ): bool {
        if ($this->guard === null) {
            return true;
        }
        $subject = [
            'module'         => $module,
            'id'             => $recordId,
            'owner'          => (int) ($record['owner'] ?? 0),
            'created_by'     => (int) ($record['created_by'] ?? 0),
            'special_access' => (int) ($record['special_access'] ?? 1),
        ];

        return $this->guard->canRecord($context, $subject, 'edit');
    }
}
