<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Exception\WorkflowValidationException;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Script\WorkflowSyncScriptRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Automation\Application\Security\WorkflowOwnerContextResolver;
use App\Modules\Automation\Domain\Model\{Workflow, WorkflowExecutionContext};
use App\Modules\Automation\Domain\Service\WorkflowNodeTypeRegistry;
use Exception;
use PDO;

/** Coordinates workflow DAG action node execution, dynamic expressions, and owner capability checks. */
final readonly class WorkflowActionExecutor
{
    /** @var list<string> System and security columns forbidden from workflow field mutation. */
    public const array PROTECTED_COLUMNS = [
        'id', 'password_hash', 'is_superuser', 'profile_id', 'access_id', 'owner', 'co_owners',
        'created_by', 'special_access', 'is_locked', 'mfa_secret', 'mfa_enabled', 'is_mfa_enabled',
        'mfa_recovery_codes', 'two_factor_secret', 'api_key_hash', 'token_hash', 'remember_token',
        'reset_token_hash', 'unlock_token_hash', 'scopes', 'company_id', 'role', 'auth_mode', 'is_system',
    ];

    /** @var list<string> Read-only or in-memory node types permitted to run during dry-run. */
    private const array DRY_RUN_SAFE_NODES = [
        'action_abort', 'action_update_field', 'action_set_field', 'action_lookup_contact',
        'node_delay_timer', 'action_merge_branches', 'node_merge', 'action_split_batches', 'node_split_in_batches',
    ];

    private string $tablePrefix;
    private WorkflowTicketActionHandler $ticketHandler;
    private WorkflowEmailActionHandler $emailHandler;
    private WorkflowDocumentActionHandler $documentHandler;
    private WorkflowDelayAndSlaActionHandler $delaySlaHandler;
    private WorkflowDomainLifecycleActionHandler $domainLifecycleHandler;
    private WorkflowSyncScriptRegistry $syncScriptRegistry;
    private WorkflowExpressionResolver $expressionResolver;
    private WorkflowDataTransformActionHandler $dataTransformHandler;
    private WorkflowOwnerContextResolver $ownerResolver;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?WorkflowTicketActionHandler $ticketHandler = null,
        ?WorkflowEmailActionHandler $emailHandler = null,
        ?WorkflowDocumentActionHandler $documentHandler = null,
        ?WorkflowDelayAndSlaActionHandler $delaySlaHandler = null,
        ?WorkflowExpressionResolver $expressionResolver = null,
        ?WorkflowDomainLifecycleActionHandler $domainLifecycleHandler = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->ticketHandler = $ticketHandler ?? new WorkflowTicketActionHandler($this->pdo, $this->tablePrefix);
        $this->emailHandler = $emailHandler ?? new WorkflowEmailActionHandler($this->pdo, $this->tablePrefix);
        $this->documentHandler = $documentHandler ?? new WorkflowDocumentActionHandler($this->pdo, $this->tablePrefix);
        $this->delaySlaHandler = $delaySlaHandler
            ?? new WorkflowDelayAndSlaActionHandler($this->pdo, $this->tablePrefix);
        $this->domainLifecycleHandler = $domainLifecycleHandler
            ?? new WorkflowDomainLifecycleActionHandler($this->pdo, $this->tablePrefix);
        $this->syncScriptRegistry = new WorkflowSyncScriptRegistry();
        $this->expressionResolver = $expressionResolver ?? new WorkflowExpressionResolver();
        $this->dataTransformHandler = new WorkflowDataTransformActionHandler($this->expressionResolver);
        $this->ownerResolver = new WorkflowOwnerContextResolver($this->pdo, $this->tablePrefix);
    }

    /** Executes action node logic with dynamic expression resolution (`{{ $json.field }}`). */
    public function executeActionNode(
        string $nodeType, array $node, WorkflowExecutionContext $execContext, Workflow $workflow
    ): WorkflowExecutionContext {
        $rawParams = is_array($node['data'] ?? null) ? $node['data'] : [];
        $nodeId = (string) ($node['id'] ?? $nodeType);
        $preResolved = $this->tryExecutePreResolvedNode($nodeType, $nodeId, $rawParams, $execContext, $workflow);
        if ($preResolved !== null) {
            return $preResolved;
        }

        $resolved = $this->expressionResolver->resolveValue($rawParams, $execContext, $workflow);
        $params = is_array($resolved) ? $resolved : [];
        $params['_node_id'] = $nodeId;

        $skipStatus = $this->resolveActionSkipStatus($nodeType, $params, $execContext, $workflow);
        if ($skipStatus !== null) {
            return $execContext->withNodeOutput($nodeId, ['status' => $skipStatus, 'node_type' => $nodeType]);
        }

        return match ($nodeType) {
            'action_abort' => $this->executeActionAbort($workflow, $params),
            'action_update_field', 'action_set_field' => $this->executeActionSetField($execContext, $params, true),
            'action_lookup_contact' => $this->executeActionLookupContact($execContext),
            'action_create_ticket' => $this->executeActionCreateTicket($execContext),
            'action_send_email_template', 'action_send_email'
                => $this->executeActionSendEmailTemplate($execContext, $params),
            'action_send_newsletter' => (new WorkflowNewsletterDispatchActionHandler(
                $this->pdo, $this->tablePrefix, $this->emailHandler
            ))->execute($execContext, $params),
            'action_newsletter_resolve_contact',
            'action_newsletter_evaluate_campaign',
            'action_newsletter_link_campaign_mm',
            'action_newsletter_finalize_status' => (new WorkflowNewsletterLifecycleActionHandler(
                $this->pdo, $this->tablePrefix
            ))->executeNode($nodeType, $execContext, $params),
            'action_generate_pdf' => $this->executeActionGeneratePdf($execContext, $params),
            'action_send_email_with_pdf', 'action_send_email_pdf'
                => $this->executeActionSendEmailWithPdf($execContext, $params),
            'action_archive_to_documents' => $this->executeActionArchiveToDocuments($execContext, $params),
            'action_set_pending_timer' => $this->delaySlaHandler->executeActionSetPendingTimer($execContext, $params),
            'action_pause_resume_sla' => $this->delaySlaHandler->executeActionPauseResumeSla($execContext, $params),
            'action_lock_ticket' => $this->delaySlaHandler->executeActionLockTicket($execContext, $params),
            'action_assign_round_robin' => $this->dispatchRoundRobin($execContext, $params),
            'assign_round_robin' => (new WorkflowProcessCadenceActionHandler($this->pdo, $this->tablePrefix))
                ->executeUniversalRoundRobin($execContext, $params),
            'cadence_step', 'action_cadence_step'
                => (new WorkflowProcessCadenceActionHandler($this->pdo, $this->tablePrefix))
                    ->executeCadenceStep($execContext, $params),
            'action_create_comment' => $this->delaySlaHandler->executeActionCreateComment($execContext, $params),
            'node_delay_timer' => $this->delaySlaHandler->executeNodeDelayTimer($execContext, $params),
            'action_append_email_to_ticket'
                => $this->delaySlaHandler->executeActionAppendEmailToTicket($execContext, $params),
            'action_send_notification' => $this->delaySlaHandler->executeActionSendNotification($execContext, $params),
            'action_sync_script', 'action_execute_sync_pipeline' => $this->executeActionSyncScript($node, $execContext),
            'action_merge_branches', 'node_merge'
                => $this->dataTransformHandler->executeMergeBranches($nodeId, $params, $execContext),
            'action_split_batches', 'node_split_in_batches'
                => $this->dataTransformHandler->executeSplitBatches($nodeId, $params, $execContext),
            'evaluate_ticket_sla', 'action_evaluate_ticket_sla'
                => $this->domainLifecycleHandler->executeEvaluateTicketSla($execContext, $params),
            'recalculate_contract_budget', 'action_recalculate_contract_budget'
                => $this->domainLifecycleHandler->executeRecalculateContractBudget($execContext, $params),
            'sync_account_lockout', 'action_sync_account_lockout'
                => $this->domainLifecycleHandler->executeSyncAccountLockout($execContext, $params),
            'apply_stage_completion_fields', 'action_apply_stage_completion_fields'
                => $this->domainLifecycleHandler->executeApplyStageCompletionFields($execContext, $params),
            'provision_sold_items', 'action_provision_sold_items'
                => $this->domainLifecycleHandler->executeProvisionSoldItems($execContext, $params),
            default => $this->markUnsupportedNodeFailed($nodeId, $nodeType, $execContext),
        };
    }

    /** @param array<string, mixed> $rawParams */
    private function tryExecutePreResolvedNode(
        string $nodeType, string $nodeId, array $rawParams, WorkflowExecutionContext $execContext, Workflow $workflow
    ): ?WorkflowExecutionContext {
        if (WorkflowNodeTypeRegistry::isTrigger($nodeType)) {
            return $execContext;
        }
        if (!WorkflowNodeTypeRegistry::isSupported($nodeType)) {
            return $this->markUnsupportedNodeFailed($nodeId, $nodeType, $execContext);
        }

        return match ($nodeType) {
            'action_edit_fields', 'node_set'
                => $this->dataTransformHandler->executeEditFields($nodeId, $rawParams, $execContext, $workflow),
            'action_code_transform', 'node_code'
                => $this->dataTransformHandler->executeCodeTransform($nodeId, $rawParams, $execContext, $workflow),
            default => null,
        };
    }

    private function markUnsupportedNodeFailed(
        string $nodeId, string $nodeType, WorkflowExecutionContext $execContext
    ): WorkflowExecutionContext {
        $err = sprintf('Unsupported workflow node type: %s', $nodeType);
        error_log('[WorkflowActionExecutor] ' . $err);

        return $execContext->withNodeOutput($nodeId, ['status' => 'failed', 'error' => $err, 'node_type' => $nodeType]);
    }

    /** @param array<string, mixed> $node */
    public function executeActionSyncScript(
        array $node,
        WorkflowExecutionContext $execContext
    ): WorkflowExecutionContext {
        $params = is_array($node['data'] ?? null) ? $node['data'] : [];
        $scriptKey = trim((string) ($params['script_key'] ?? ''));
        if ($scriptKey === '') {
            return $execContext;
        }
        $nodeId = (string) ($node['id'] ?? $scriptKey);

        if (!$execContext->dryRun && $this->pdo instanceof PDO) {
            $liveResult = $this->tryExecuteLiveSyncScript($nodeId, $scriptKey, $params, $execContext);
            if ($liveResult !== null) {
                return $liveResult;
            }
        }

        $trace = $this->syncScriptRegistry->executeScript($scriptKey, $execContext->currentData, $params);
        $updatedData = is_array($trace['target_payload'] ?? null) && $trace['target_payload'] !== []
            ? array_merge($execContext->currentData, $trace['target_payload'])
            : $execContext->currentData;

        return $execContext
            ->withCurrentData($updatedData)
            ->withNodeOutput($nodeId, $trace);
    }

    /** @param array<string, mixed> $params */
    private function tryExecuteLiveSyncScript(
        string $nodeId, string $scriptKey, array $params, WorkflowExecutionContext $execContext,
    ): ?WorkflowExecutionContext {
        if (!$this->pdo instanceof PDO) {
            return null;
        }
        if (
            in_array($this->tablePrefix, [AppTier::panel()->prefix(), AppTier::crm()->prefix()], true)
            && in_array($scriptKey, ['sync.crm_shop', 'crm_shop_catalog_sync'], true)
        ) {
            $stats = (new \App\Core\Sync\Application\Service\WorkflowShopTierReplicator($this->pdo))
                ->replicateFromCrmToShop(3);

            return $execContext->withNodeOutput($nodeId, [
                'script_key' => $scriptKey, 'status' => 'success', 'stats' => $stats,
            ]);
        }

        return in_array($scriptKey, ['NewsletterCrossTierSyncScript', 'sync.newsletter'], true)
            ? $this->executeLiveNewsletterSyncScript($nodeId, $scriptKey, $params, $execContext)
            : null;
    }

    /** @param array<string, mixed> $params @return never */
    public function executeActionAbort(Workflow $workflow, array $params): never
    {
        $message = (string) ($params['error_message'] ?? 'Operation blocked by workflow rule.');
        throw new WorkflowValidationException($workflow->name, $message);
    }

    /** @param array<string, mixed> $params */
    public function executeActionSetField(
        WorkflowExecutionContext $execContext, array $params, bool $alreadyResolved = false
    ): WorkflowExecutionContext {
        $field = trim((string) ($params['field_key'] ?? ''));
        $normalizedField = strtolower($field);
        if (
            $normalizedField === ''
            || in_array($normalizedField, self::PROTECTED_COLUMNS, true)
            || !SqlIdentifierValidator::isValid($field)
        ) {
            return $execContext;
        }

        $rawVal = $params['field_value'] ?? ($params['value'] ?? null);
        $val = $alreadyResolved ? $rawVal : $this->expressionResolver->resolveValue($rawVal, $execContext);
        $current = $execContext->currentData;
        $current[$field] = $val;

        if (
            !$execContext->dryRun
            && $this->pdo !== null
            && $execContext->recordId !== null
            && $execContext->recordId > 0
        ) {
            $rawTable = $this->tablePrefix . 'mod_' . $execContext->moduleName . '_records';
            if (SqlIdentifierValidator::isValid($rawTable)) {
                try {
                    $quotedTable = SqlIdentifierValidator::quote($rawTable);
                    $quotedField = SqlIdentifierValidator::quote($field);
                    $stmt = $this->pdo->prepare("UPDATE {$quotedTable} SET {$quotedField} = :val WHERE `id` = :id");
                    $stmt->execute([':val' => $val, ':id' => $execContext->recordId]);
                } catch (Exception $e) {
                    error_log($e->getMessage());
                }
            }
        }

        return $execContext->withCurrentData($current);
    }

    public function executeActionLookupContact(WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        return $this->ticketHandler->executeActionLookupContact($execContext);
    }

    public function executeActionCreateTicket(WorkflowExecutionContext $execContext): WorkflowExecutionContext {
        return $this->ticketHandler->executeActionCreateTicket($execContext);
    }
    public function generateTicketNumber(): string {
        return $this->ticketHandler->generateTicketNumber();
    }
    /** @param array<string, mixed> $params */
    public function executeActionSendEmailTemplate(
        WorkflowExecutionContext $execContext, array $params
    ): WorkflowExecutionContext { return $this->emailHandler->executeActionSendEmailTemplate($execContext, $params); }
    /** @return array<string, mixed>|null */
    public function loadActiveEmailTemplate(string $tplCode): ?array {
        return $this->emailHandler->loadActiveEmailTemplate($tplCode);
    }
    /** @param array<string, string> $vars */
    public function renderTemplateText(string $text, array $vars, bool $escapeHtml = true): string {
        return $this->emailHandler->renderTemplateText($text, $vars, $escapeHtml);
    }
    /** @param array<string, mixed> $params */
    public function executeActionGeneratePdf(
        WorkflowExecutionContext $execContext, array $params
    ): WorkflowExecutionContext { return $this->documentHandler->executeActionGeneratePdf($execContext, $params); }
    /** @param array<string, mixed> $params */
    public function executeActionSendEmailWithPdf(
        WorkflowExecutionContext $execContext, array $params
    ): WorkflowExecutionContext { return $this->documentHandler->executeActionSendEmailWithPdf($execContext, $params); }
    /** @param array<string, mixed> $params */
    public function executeActionArchiveToDocuments(
        WorkflowExecutionContext $execContext, array $params
    ): WorkflowExecutionContext {
        return $this->documentHandler->executeActionArchiveToDocuments($execContext, $params);
    }

    /** @param array<string, mixed> $params */
    private function dispatchRoundRobin(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        $driver = strtolower(trim((string) ($params['driver'] ?? '')));
        $rawTable = $this->tablePrefix . 'mod_' . $execContext->moduleName . '_records';
        $hasTicketCols = $this->pdo !== null
            && SqlModuleCatalogReader::isRealDriver($this->pdo)
            && SqlIdentifierValidator::isValid($rawTable)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'ticket_status');

        if ($driver === 'ticket_sla' || ($driver === '' && $hasTicketCols)) {
            return $this->delaySlaHandler->executeActionAssignRoundRobin($execContext);
        }

        return (new WorkflowProcessCadenceActionHandler($this->pdo, $this->tablePrefix))
            ->executeUniversalRoundRobin($execContext, $params);
    }

    /** @param array<string, mixed> $params */
    private function executeLiveNewsletterSyncScript(
        string $nodeId,
        string $scriptKey,
        array $params,
        WorkflowExecutionContext $execContext,
    ): WorkflowExecutionContext {
        $trace = $this->syncScriptRegistry->executeScript($scriptKey, $execContext->currentData, $params);
        $service = $this->pdo instanceof PDO
            ? \App\Core\Sync\Application\Service\WorkflowNewsletterSyncService::createFromPdo($this->pdo)
            : null;
        $recordId = (int) ($execContext->recordId ?? ($execContext->currentData['id'] ?? 0));

        $syncStats = ['mode' => 'noop'];
        if ($service !== null) {
            if ($recordId > 0 && $execContext->moduleName === 'newsletter') {
                $ok = $service->syncCrmRecordToShop($recordId);
                $syncStats = ['mode' => 'crm_to_shop', 'record_id' => $recordId, 'synced' => $ok];
            } elseif ($recordId > 0 && $execContext->moduleName === 'shop_newsletter') {
                $crmId = $service->syncShopSubscriptionToCrm($recordId);
                $syncStats = ['mode' => 'shop_to_crm', 'record_id' => $recordId, 'crm_id' => $crmId];
            } else {
                $syncStats = ['mode' => 'batch'] + $service->reconcileNewsletterBatch(100);
            }
        }

        $trace['live_sync'] = $syncStats;
        $updatedData = is_array($trace['target_payload'] ?? null) && $trace['target_payload'] !== []
            ? array_merge($execContext->currentData, $trace['target_payload'])
            : $execContext->currentData;

        return $execContext->withCurrentData($updatedData)->withNodeOutput($nodeId, $trace);
    }

    /** @param array<string, mixed> $params */
    private function resolveActionSkipStatus(
        string $nodeType,
        array $params,
        WorkflowExecutionContext $execContext,
        Workflow $workflow,
    ): ?string {
        if ($execContext->dryRun && !in_array($nodeType, self::DRY_RUN_SAFE_NODES, true)) {
            return 'dry_run_skipped';
        }

        return $this->ownerResolver->canExecuteActionNode($nodeType, $params, $execContext, $workflow)
            ? null
            : 'blocked_by_owner_guard';
    }
}
