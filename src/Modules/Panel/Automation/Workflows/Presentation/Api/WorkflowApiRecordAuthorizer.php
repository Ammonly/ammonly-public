<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\ModuleAccessAuthorizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\Automation\Workflows\Application\Security\WorkflowGraphDefinitionGuard;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Exception;
use InvalidArgumentException;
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

    private ?PermissionGuard $guard;
    private WorkflowGraphDefinitionGuard $graphGuard;

    public function __construct(
        private WorkflowRepositoryInterface $workflowRepo,
        private ModuleAccessAuthorizer $authorizer,
        private UniversalCrudServiceInterface $crudService,
        private ResponseFactoryInterface $psr17,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->guard = $permissionGuard;
        $this->graphGuard = new WorkflowGraphDefinitionGuard($this->guard, $this->workflowRepo);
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
        return $this->normalizeAndAuthorizeDefinition($normalized, $context);
    }

    /** @param array<string, mixed> $normalized */
    public function normalizeAndAuthorizeDefinition(array &$normalized, PermissionContext $context): ?ResponseInterface
    {
        $targetModule = (string) ($normalized['target_module'] ?? '');
        $targetErr = $this->assertTargetModuleAccess($targetModule, $context, true);
        if ($targetErr !== null) {
            return $targetErr;
        }
        foreach (['graph_data', 'compiled_flow'] as $col) {
            if (!isset($normalized[$col]) || $normalized[$col] === '') {
                continue;
            }
            [$canonical, $err] = $this->normalizeAndAuthorizeGraph($normalized[$col], $targetModule, $context);
            if ($err !== null || $canonical === null) {
                return $err ?? $this->jsonError($this->psr17, 'Invalid workflow graph definition.', 422);
            }
            $normalized[$col] = $canonical;
        }

        return null;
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

    public function assertGraphActionsAuthorized(
        mixed $graphData,
        PermissionContext $context,
        string $targetModule = ''
    ): ?ResponseInterface {
        return $this->normalizeAndAuthorizeGraph($graphData, $targetModule, $context)[1];
    }

    /** @return array{0: ?string, 1: ?ResponseInterface} */
    public function normalizeAndAuthorizeGraph(
        mixed $graphData,
        string $targetModule,
        PermissionContext $context,
    ): array {
        $preErr = null;
        if ($graphData === null) {
            $preErr = $this->jsonError($this->psr17, 'Missing graph_data payload.', 422);
        } elseif ($targetModule !== '') {
            $preErr = $this->assertTargetModuleAccess($targetModule, $context, true);
        }
        if ($preErr !== null) {
            return [null, $preErr];
        }
        $canonical = null;
        $err = null;
        try {
            $canonical = $this->graphGuard->validateAndNormalize($graphData, $context, $targetModule);
        } catch (PermissionDeniedException $e) {
            $err = $this->jsonError($this->psr17, $e->getMessage(), 403);
        } catch (InvalidArgumentException $e) {
            $err = $this->jsonError($this->psr17, $e->getMessage(), 422);
        }

        return [$canonical, $err];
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
        if (!$this->authorizer->isAllowed($module, $context, $requiresWrite)) {
            return null;
        }
        $result = null;
        try {
            $record = $this->crudService->read($module, $recordId, $context);
            $needsExplicitCheck = $requiresWrite || (isset($record['owner']) && (int) $record['owner'] > 0);
            $op = $requiresWrite ? 'edit' : 'read';
            $result = (!$needsExplicitCheck || $this->canAccessTargetRecord($module, $recordId, $record, $context, $op))
                ? $record
                : null;
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $result;
    }

    /**
     * Strips raw `context_snapshot` strings and includes decoded record snapshots only when
     * the caller passes `canRecord(..., 'read')` for the run's target record, filtering fields via `canField`.
     *
     * @param list<array<string, mixed>> $runs
     * @return list<array<string, mixed>>
     */
    public function sanitizeMonitorRuns(Workflow $workflow, array $runs, PermissionContext $context): array
    {
        $targetModule = trim($workflow->targetModule);
        /** @var array<int, bool> $recordReadCache */
        $recordReadCache = [];
        $sanitized = [];

        foreach ($runs as $run) {
            unset($run['context_snapshot']);
            $recordId = isset($run['record_id']) ? (int) $run['record_id'] : 0;
            if ($targetModule === '' || $recordId <= 0) {
                $run['context_snapshot_decoded'] = [];
                $sanitized[] = $run;
                continue;
            }
            if (!array_key_exists($recordId, $recordReadCache)) {
                $recordReadCache[$recordId] = $this->readAuthorizedTargetRecord(
                    $targetModule,
                    $recordId,
                    $context,
                    false
                ) !== null;
            }
            $decoded = is_array($run['context_snapshot_decoded'] ?? null) ? $run['context_snapshot_decoded'] : [];
            $run['context_snapshot_decoded'] = $recordReadCache[$recordId]
                ? $this->filterSnapshotFields($targetModule, $decoded, $context)
                : [];
            $sanitized[] = $run;
        }

        return $sanitized;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function filterSnapshotFields(string $module, array $snapshot, PermissionContext $context): array
    {
        if ($this->guard === null) {
            return $snapshot;
        }
        $recordKeys = ['input_data', 'output_data', 'current_data', 'previous_data', 'record'];
        foreach ($snapshot as $key => $value) {
            if (in_array((string) $key, $recordKeys, true) && is_array($value)) {
                $filtered = [];
                foreach ($value as $fieldKey => $fieldVal) {
                    if ($this->guard->canField($context, $module, (string) $fieldKey, 'read')) {
                        $filtered[$fieldKey] = $fieldVal;
                    }
                }
                $snapshot[$key] = $filtered;
            } elseif (!is_scalar($value) && $value !== null && !in_array((string) $key, ['steps', 'trace'], true)) {
                unset($snapshot[$key]);
            }
        }

        return $snapshot;
    }

    /** @param array<string, mixed> $record */
    private function canAccessTargetRecord(
        string $module,
        int $recordId,
        array $record,
        PermissionContext $context,
        string $operation,
    ): bool {
        if ($this->guard === null) {
            return true;
        }
        $subject = $record + [
            'module'         => $module,
            'module_name'    => $module,
            'id'             => $recordId,
            'owner'          => (int) ($record['owner'] ?? 0),
            'created_by'     => (int) ($record['created_by'] ?? 0),
            'special_access' => (int) ($record['special_access'] ?? 1),
        ];

        return $this->guard->canRecord($context, $subject, $operation);
    }
}
