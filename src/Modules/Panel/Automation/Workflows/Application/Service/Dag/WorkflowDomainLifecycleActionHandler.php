<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\AccountLockoutLifecycleHandler;
use App\Core\Engine\Application\Service\SoldItemsProvisioner;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowDomainActionRepository;
use App\Modules\Workspace\Support\Contracts\Application\Service\ContractHoursBudgetService;
use App\Modules\Workspace\Support\Tickets\Application\Service\TicketSlaAndPendingLifecycleService;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Reusable `#65 Workflows` domain lifecycle action handler executing:
 * - `evaluate_ticket_sla`
 * - `recalculate_contract_budget`
 * - `sync_account_lockout`
 * - `apply_stage_completion_fields`
 * - `provision_sold_items`
 */
final readonly class WorkflowDomainLifecycleActionHandler
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** @var list<string> Security columns forbidden from dynamic stage completion updates. */
    private const array PROTECTED_COLUMNS = [
        'id', 'password_hash', 'is_superuser', 'profile_id', 'access_id', 'owner',
        'co_owners', 'created_by', 'special_access', 'is_locked', 'mfa_secret',
        'mfa_enabled', 'is_mfa_enabled', 'mfa_recovery_codes', 'api_key_hash',
        'token_hash', 'scopes', 'company_id', 'role', 'auth_mode', 'is_system',
    ];

    private string $tablePrefix;
    private SqlWorkflowDomainActionRepository $repository;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?SqlWorkflowDomainActionRepository $repository = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $repository ?? new SqlWorkflowDomainActionRepository($this->pdo, $this->tablePrefix);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function executeEvaluateTicketSla(
        WorkflowExecutionContext $execContext,
        array $params = []
    ): WorkflowExecutionContext {
        $recordId = $execContext->recordId ?? 0;
        if ($this->pdo === null || $recordId <= 0 || $execContext->dryRun) {
            return $execContext;
        }
        $tableName = $this->resolveTargetTable($execContext, $params);
        $svc = new TicketSlaAndPendingLifecycleService($this->pdo);
        $isCreate = $execContext->previousSnapshot === null || $execContext->triggerType === 'after_create';
        if ($isCreate) {
            $svc->onTicketCreated($tableName, $recordId, $execContext->currentData);
        } else {
            $svc->onTicketUpdated($tableName, $recordId, $execContext->previousSnapshot, $execContext->currentData);
        }

        return $execContext->withNodeOutput((string) ($params['_node_id'] ?? 'evaluate_ticket_sla'), [
            'status'       => 'success',
            'table'        => $tableName,
            'ticket_id'    => $recordId,
            'trigger_mode' => $isCreate ? 'create' : 'update',
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function executeRecalculateContractBudget(
        WorkflowExecutionContext $execContext,
        array $params = []
    ): WorkflowExecutionContext {
        $recordId = $execContext->recordId ?? 0;
        if ($this->pdo === null || $recordId <= 0 || $execContext->dryRun) {
            return $execContext;
        }
        $this->resolveTargetTable($execContext, $params);
        $metrics = (new ContractHoursBudgetService($this->pdo))
            ->recalculateWorkTimeAndBudget($recordId, $this->tablePrefix);

        return $execContext
            ->withCurrentData(array_merge($execContext->currentData, $metrics))
            ->withNodeOutput((string) ($params['_node_id'] ?? 'recalculate_contract_budget'), $metrics);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function executeSyncAccountLockout(
        WorkflowExecutionContext $execContext,
        array $params = []
    ): WorkflowExecutionContext {
        if ($this->pdo === null || $execContext->dryRun) {
            return $execContext;
        }
        $tableName = $this->resolveTargetTable($execContext, $params);
        (new AccountLockoutLifecycleHandler($this->pdo))->handlePostPersist(
            $tableName,
            $execContext->currentData,
            $execContext->previousSnapshot
        );

        return $execContext->withNodeOutput((string) ($params['_node_id'] ?? 'sync_account_lockout'), [
            'status' => 'success',
            'table'  => $tableName,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function executeApplyStageCompletionFields(
        WorkflowExecutionContext $execContext,
        array $params = []
    ): WorkflowExecutionContext {
        $stageField = trim((string) ($params['stage_field'] ?? 'status'));
        $picklistName = trim((string) ($params['picklist_name'] ?? $stageField));
        $progressCol = trim((string) ($params['progress_field'] ?? 'progress'));
        $completedAtCol = trim((string) ($params['completed_at_field'] ?? 'actual_end_date'));
        if (!$this->isSafeWritableColumn($progressCol) || !$this->isSafeWritableColumn($completedAtCol)) {
            throw new InvalidArgumentException('Stage completion column is protected or invalid.');
        }

        $stageValue = trim((string) ($execContext->currentData[$stageField] ?? ''));
        $target = $stageValue !== '' ? $this->resolveStageProgressTarget($picklistName, $stageValue) : null;
        if ($target === null) {
            return $execContext;
        }

        [$progress, $stampEnd] = $target;
        $updated = $execContext->currentData;
        $updated[$progressCol] = $progress;
        if ($stampEnd && empty($updated[$completedAtCol])) {
            $updated[$completedAtCol] = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        }

        $recordId = $execContext->recordId ?? 0;
        if ($recordId > 0 && !$execContext->dryRun) {
            $this->repository->applyStageCompletionColumns(
                $this->resolveTargetTable($execContext, $params),
                $recordId,
                $progress,
                $stampEnd,
                $progressCol,
                $completedAtCol
            );
        }

        return $execContext->withCurrentData($updated);
    }

    /** @return array{0: int, 1: bool}|null */
    private function resolveStageProgressTarget(string $picklistName, string $stageValue): ?array
    {
        $opt = (new SqlPicklistSemanticsRepository($this->pdo, $this->tablePrefix))
            ->getOptionSemantics($picklistName, $stageValue);
        if ($opt === null) {
            return null;
        }

        $role = (string) ($opt['meta']['progress_role'] ?? '');
        $isCompleted = $role === 'completed'
            || ($opt['stage_category'] === 'won' && ($opt['default_probability'] ?? null) === 100);
        if ($isCompleted) {
            return [(int) ($opt['meta']['max_progress'] ?? $opt['default_probability'] ?? 100), true];
        }

        $isInitial = $role === 'initial'
            || ($opt['stage_category'] === 'open' && ($opt['default_probability'] ?? null) === 0);

        return $isInitial
            ? [(int) ($opt['meta']['min_progress'] ?? $opt['default_probability'] ?? 0), false]
            : null;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function executeProvisionSoldItems(
        WorkflowExecutionContext $execContext,
        array $params = []
    ): WorkflowExecutionContext {
        $recordId = $execContext->recordId ?? 0;
        if ($this->pdo === null || $recordId <= 0 || $execContext->dryRun) {
            return $execContext;
        }
        $rawItems = $execContext->currentData['items'] ?? ($params['items'] ?? null);
        $items = is_array($rawItems) && $rawItems !== []
            ? array_values(array_filter($rawItems, 'is_array'))
            : $this->repository->fetchInventoryItemsForRecord(
                $execContext->moduleName,
                $recordId,
                $this->tablePrefix
            );
        if ($items === []) {
            return $execContext;
        }

        $ownerId = max(1, (int) ($execContext->actorUserId ?? $execContext->currentData['owner'] ?? 1));
        (new SoldItemsProvisioner($this->tablePrefix))->provisionFromOrderItems(
            $this->pdo,
            $recordId,
            $execContext->currentData,
            $items,
            $ownerId,
            $this->tablePrefix
        );

        return $execContext->withNodeOutput((string) ($params['_node_id'] ?? 'provision_sold_items'), [
            'status'          => 'success',
            'provisioned_for' => $recordId,
            'items_count'     => count($items),
        ]);
    }

    /** @param array<string, mixed> $params */
    private function resolveTargetTable(WorkflowExecutionContext $execContext, array $params): string
    {
        $explicit = trim((string) ($params['table_name'] ?? ''));
        if ($explicit !== '') {
            $pattern = '/^' . preg_quote($this->tablePrefix, '/') . '(?:mod_[a-z0-9_]+_records|sys_account_lockouts)$/';
            if (!SqlIdentifierValidator::isValid($explicit) || preg_match($pattern, $explicit) !== 1) {
                throw new InvalidArgumentException('Target table is outside the active tier boundary.');
            }

            return $explicit;
        }
        $mod = trim((string) ($params['module'] ?? $execContext->moduleName));
        $candidate = $this->tablePrefix . 'mod_' . $mod . '_records';
        if (!SqlIdentifierValidator::isValid($candidate)) {
            throw new InvalidArgumentException('Invalid target module table identifier.');
        }

        return $candidate;
    }

    private function isSafeWritableColumn(string $column): bool
    {
        $normalized = strtolower(trim($column));

        return $normalized !== ''
            && !in_array($normalized, self::PROTECTED_COLUMNS, true)
            && SqlIdentifierValidator::isValid($column);
    }
}
