<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Application\Security\WorkflowOwnerContextResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use Closure;
use Exception;
use PDO;

/**
 * Handles `action_set_field` / `action_update_field` mutations strictly via `UniversalCrudServiceInterface::update()`
 * (with normalized recursion guard and workflow owner CBAC context), failing closed when CRUD service, workflow,
 * or owner context cannot be resolved.
 */
final class WorkflowSetFieldActionHandler
{
    /** @var array<string, bool> */
    private static array $activeUpdates = [];

    public function __construct(
        ?PDO $pdo,
        private readonly string $tablePrefix,
        private readonly WorkflowExpressionResolver $expressionResolver,
        private readonly WorkflowOwnerContextResolver $ownerResolver,
        private readonly ?UniversalCrudServiceInterface $crudService = null,
        private readonly ?Closure $crudServiceResolver = null,
    ) {
        unset($pdo);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function execute(
        WorkflowExecutionContext $execContext,
        array $params,
        bool $alreadyResolved = false,
        ?Workflow $workflow = null,
    ): WorkflowExecutionContext {
        $field = trim((string) ($params['field_key'] ?? ''));
        $normalizedField = strtolower($field);
        $skip = $normalizedField === ''
            || in_array($normalizedField, WorkflowActionExecutor::PROTECTED_COLUMNS, true)
            || !SqlIdentifierValidator::isValid($field);
        if ($skip) {
            return $execContext;
        }

        $nodeId = (string) ($params['_node_id'] ?? 'action_set_field');
        $rawVal = $params['field_value'] ?? ($params['value'] ?? null);
        $val = $alreadyResolved ? $rawVal : $this->expressionResolver->resolveValue($rawVal, $execContext);
        $isInMemoryOnly = $execContext->dryRun
            || str_starts_with($execContext->triggerType, 'before_')
            || $execContext->recordId === null
            || $execContext->recordId <= 0;
        if ($isInMemoryOnly) {
            $current = $execContext->currentData;
            $current[$field] = $val;

            return $execContext->withCurrentData($current);
        }

        return $this->applyPersistedFieldUpdate($execContext, $workflow, $nodeId, $field, $normalizedField, $val);
    }

    private function applyPersistedFieldUpdate(
        WorkflowExecutionContext $execContext,
        ?Workflow $workflow,
        string $nodeId,
        string $field,
        string $normalizedField,
        mixed $val,
    ): WorkflowExecutionContext {
        $guardKey = $this->buildRecursionGuardKey($execContext, $normalizedField);
        if (isset(self::$activeUpdates[$guardKey])) {
            return $execContext->withNodeOutput($nodeId, [
                'status' => 'skipped_recursion',
                'field'  => $field,
            ]);
        }

        self::$activeUpdates[$guardKey] = true;
        try {
            $error = $this->persistField($execContext, $workflow, $field, $val);
        } finally {
            unset(self::$activeUpdates[$guardKey]);
        }

        if ($error !== null) {
            return $execContext->withNodeOutput($nodeId, [
                'status'    => 'failed',
                'node_type' => 'action_set_field',
                'field'     => $field,
                'error'     => $error,
            ]);
        }

        $current = $execContext->currentData;
        $current[$field] = $val;

        return $execContext->withCurrentData($current);
    }

    private function buildRecursionGuardKey(WorkflowExecutionContext $execContext, string $normalizedField): string
    {
        $normalizedPrefix = strtolower(trim($this->tablePrefix));
        $normalizedModule = $this->normalizeModuleForGuardKey($execContext->moduleName);

        return sprintf(
            '%s:%s:%d:%s',
            $normalizedPrefix,
            $normalizedModule,
            (int) $execContext->recordId,
            $normalizedField
        );
    }

    private function normalizeModuleForGuardKey(string $moduleName): string
    {
        $clean = strtolower(trim($moduleName));
        if (str_contains($clean, '.')) {
            [$candidateTier, $baseModule] = explode('.', $clean, 2);
            if (AppTier::tryFromProfile($candidateTier) !== null && $baseModule !== '') {
                return $baseModule;
            }
        }

        return $clean;
    }

    private function persistField(
        WorkflowExecutionContext $execContext,
        ?Workflow $workflow,
        string $field,
        mixed $val,
    ): ?string {
        $crud = $this->resolveCrudService();
        $ownerCtx = ($crud !== null && $workflow !== null)
            ? $this->ownerResolver->resolveOwnerContext($workflow)
            : null;
        if ($crud === null || $workflow === null || $ownerCtx === null) {
            return $this->resolveMissingPrerequisiteError($crud, $workflow);
        }

        $error = null;
        try {
            $crud->update($execContext->moduleName, (int) $execContext->recordId, [$field => $val], $ownerCtx);
        } catch (Exception $e) {
            error_log('[WorkflowSetFieldActionHandler] CRUD update failed: ' . $e->getMessage());
            $error = $e->getMessage();
        }

        return $error;
    }

    private function resolveMissingPrerequisiteError(
        ?UniversalCrudServiceInterface $crud,
        ?Workflow $workflow,
    ): string {
        if ($crud === null) {
            return 'Workflow CRUD service is unavailable for persisted field mutation.';
        }

        return $workflow === null
            ? 'Workflow definition is required for persisted field mutation.'
            : 'Workflow owner context could not be resolved.';
    }

    private function resolveCrudService(): ?UniversalCrudServiceInterface
    {
        if ($this->crudService !== null) {
            return $this->crudService;
        }
        if ($this->crudServiceResolver === null) {
            return null;
        }
        $resolved = ($this->crudServiceResolver)();

        return $resolved instanceof UniversalCrudServiceInterface ? $resolved : null;
    }
}
