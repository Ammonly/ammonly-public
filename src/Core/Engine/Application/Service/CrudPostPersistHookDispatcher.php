<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Event\SystemEventDispatcher;
use App\Modules\Admin\MailReputation\Application\Service\MailReputationLifecycleHandler;
use App\Modules\Automation\Application\Service\Dag\WorkflowDomainLifecycleActionHandler;
use App\Modules\Automation\Domain\Model\WorkflowExecutionContext;
use App\Modules\Automation\Infrastructure\Repository\SqlWorkflowDomainActionRepository;
use PDO;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Declarative CRUD post-persist hook bridge.
 *
 * Yields to `#65 Workflows` (`{prefix}mod_workflows_records` via `SystemEventDispatcher`) when
 * workflow definitions exist in the database, and falls back to `config/automation/domain_hooks.php`
 * in pre-DB or minimal unit-test schemas without seeded workflow tables.
 */
final readonly class CrudPostPersistHookDispatcher
{
    /** @var array<string, string> */
    private array $postPersistActions;

    /**
     * @param array<string, string>|null $postPersistActions
     */
    public function __construct(
        private ?PDO $pdo = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        ?array $postPersistActions = null,
        private ?RecordLifecycleHookRegistry $lifecycleHookRegistry = null,
    ) {
        $this->postPersistActions = $postPersistActions ?? self::loadPostPersistActions();
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    public function dispatch(
        ModuleMetadata $module,
        int $recordId,
        array $data,
        ?array $snapshot = null,
        ?int $actorUserId = null,
    ): void {
        \App\Modules\Mail\Application\Service\Security\MailCredentialAadMigrationService::rebindCrudRecordIfNeeded(
            $this->pdo,
            $module->tableName,
            $recordId,
            $data
        );
        $crmPrefix = AppTier::crm()->prefix();
        if ($this->lifecycleHookRegistry !== null && $recordId > 0) {
            $phase = $snapshot === null ? 'after_create' : 'after_update';
            $actorCtx = new PermissionContext(
                actorUserId: $actorUserId ?? 0,
                actorIp: '127.0.0.1',
                isSuperuser: false,
                ownerScopeEnabled: false,
                actorTierId: $module->getTier()->tierId()
            );
            $this->lifecycleHookRegistry->dispatchAfter(
                new RecordLifecycleHookContext($module, $phase, $recordId, $data, $snapshot, $actorCtx)
            );
        }

        $actionType = $this->postPersistActions[$module->name] ?? null;
        if ($actionType === null || $this->pdo === null || $recordId <= 0) {
            return;
        }

        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($module->tableName))) ?? $crmPrefix;
        $repo = new SqlWorkflowDomainActionRepository($this->pdo, $prefix);
        if (
            $this->eventDispatcher instanceof SystemEventDispatcher
            && $repo->hasConfiguredWorkflowForModule($module->name, $prefix)
        ) {
            return;
        }

        $triggerType = $snapshot === null ? 'after_create' : 'after_update';
        $execContext = new WorkflowExecutionContext(
            runId: 'crud_hook_' . $module->name . '_' . $recordId,
            workflowId: 0,
            triggerType: $triggerType,
            moduleName: $module->name,
            recordId: $recordId,
            currentData: $data,
            previousSnapshot: $snapshot,
            actorUserId: $actorUserId
        );
        $params = ['table_name' => $module->tableName, '_node_id' => $actionType];
        $handler = new WorkflowDomainLifecycleActionHandler($this->pdo, $prefix, $repo);

        match ($actionType) {
            'evaluate_ticket_sla'           => $handler->executeEvaluateTicketSla($execContext, $params),
            'recalculate_contract_budget'   => $handler->executeRecalculateContractBudget($execContext, $params),
            'sync_account_lockout'          => $handler->executeSyncAccountLockout($execContext, $params),
            'sync_mail_reputation_override' => MailReputationLifecycleHandler::handlePostPersist(
                $this->pdo,
                $prefix,
                $recordId,
                $data,
                $snapshot,
                $actorUserId
            ),
            default                         => $execContext,
        };
    }

    /**
     * Dispatches `after_delete` lifecycle hooks and API manifest invalidation.
     *
     * @param array<string, mixed> $snapshot
     */
    public function dispatchDelete(
        ModuleMetadata $module,
        int $recordId,
        array $snapshot,
        PermissionContext $context,
    ): void {
        if ($this->lifecycleHookRegistry === null || $recordId <= 0) {
            return;
        }
        $this->lifecycleHookRegistry->dispatchAfter(
            new RecordLifecycleHookContext($module, 'after_delete', $recordId, [], $snapshot, $context)
        );
    }

    /** @return array<string, string> */
    public static function loadPostPersistActions(): array
    {
        $file = dirname(__DIR__, 5) . '/config/automation/domain_hooks.php';
        $loaded = is_file($file) ? require $file : [];
        $actions = is_array($loaded['post_persist_actions'] ?? null) ? $loaded['post_persist_actions'] : [];
        $normalized = [];
        foreach ($actions as $mod => $act) {
            if (is_string($mod) && is_string($act) && $mod !== '' && $act !== '') {
                $normalized[$mod] = $act;
            }
        }

        return $normalized;
    }

    /** @return array<string, mixed> */
    public static function getCreateFieldDefaults(string $moduleName): array
    {
        $file = dirname(__DIR__, 5) . '/config/automation/domain_hooks.php';
        $loaded = is_file($file) ? require $file : [];
        $defaults = $loaded['create_field_defaults'][$moduleName] ?? [];

        return is_array($defaults) ? $defaults : [];
    }
}
