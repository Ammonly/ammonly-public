<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Contract\PostPersistActionHandlerInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowDomainLifecycleActionHandler;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowDomainActionRepository;
use PDO;

/**
 * Handles built-in Automation post-persist fallback actions registered outside Core Engine.
 */
final readonly class AutomationPostPersistActionHandler implements PostPersistActionHandlerInterface
{
    /** @var list<string> */
    private const array SUPPORTED = [
        'evaluate_ticket_sla',
        'recalculate_contract_budget',
        'sync_account_lockout',
    ];

    public function supportsAction(string $actionType): bool
    {
        return in_array($actionType, self::SUPPORTED, true);
    }

    /**
     * @param array{data: array<string, mixed>, snapshot: ?array<string, mixed>, actor_user_id: ?int} $eventPayload
     */
    public function handle(
        string $actionType,
        PDO $pdo,
        string $tablePrefix,
        ModuleMetadata $module,
        int $recordId,
        array $eventPayload,
    ): void {
        $snapshot = $eventPayload['snapshot'];
        $repo = new SqlWorkflowDomainActionRepository($pdo, $tablePrefix);
        $execContext = new WorkflowExecutionContext(
            runId: 'crud_hook_' . $module->name . '_' . $recordId,
            workflowId: 0,
            triggerType: $snapshot === null ? 'after_create' : 'after_update',
            moduleName: $module->name,
            recordId: $recordId,
            currentData: $eventPayload['data'],
            previousSnapshot: $snapshot,
            actorUserId: $eventPayload['actor_user_id']
        );
        $params = ['table_name' => $module->tableName, '_node_id' => $actionType];
        $handler = new WorkflowDomainLifecycleActionHandler($pdo, $tablePrefix, $repo);

        match ($actionType) {
            'evaluate_ticket_sla'         => $handler->executeEvaluateTicketSla($execContext, $params),
            'recalculate_contract_budget' => $handler->executeRecalculateContractBudget($execContext, $params),
            'sync_account_lockout'        => $handler->executeSyncAccountLockout($execContext, $params),
            default                       => $execContext,
        };
    }
}
