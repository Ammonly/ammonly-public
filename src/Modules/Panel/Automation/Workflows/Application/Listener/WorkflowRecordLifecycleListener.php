<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Event\RecordDeletedEvent;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowDagEngine;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRecordHydratorRepositoryInterface;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowRecordHydratorRepository;
use PDO;

/**
 * Workflow Record Lifecycle Listener.
 *
 * Listens to record creation, update, and deletion events to trigger afterSave workflows,
 * enriching update payloads with the full database row so conditions and templates can
 * reference unchanged fields (e.g. ticket_no, subject, company_id, owner).
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Listener
 */
final readonly class WorkflowRecordLifecycleListener
{
    private WorkflowRecordHydratorRepositoryInterface $hydratorRepository;
    private ?PDO $pdoHandle;

    /**
     * WorkflowRecordLifecycleListener constructor.
     *
     * @param WorkflowDagEngine                                  $engine Workflow DAG execution engine.
     * @param WorkflowRecordHydratorRepositoryInterface|PDO|null $pdo    Optional hydrator repository or PDO handle.
     */
    public function __construct(
        private WorkflowDagEngine $engine,
        WorkflowRecordHydratorRepositoryInterface|PDO|null $pdo = null
    ) {
        $this->pdoHandle = $pdo instanceof PDO ? $pdo : null;
        $this->hydratorRepository = $pdo instanceof WorkflowRecordHydratorRepositoryInterface
            ? $pdo
            : new SqlWorkflowRecordHydratorRepository($pdo);
    }

    /**
     * Handles RecordCreatedEvent.
     */
    public function onRecordCreated(RecordCreatedEvent $event): void
    {
        SqlTransactionManager::scheduleAfterCommit($this->pdoHandle, function () use ($event): void {
            $this->engine->executeAfterHook(
                $event->moduleName,
                'after_create',
                $event->recordId,
                $event->payload,
                null,
                $event->context
            );
        });
    }

    /**
     * Handles RecordUpdatedEvent.
     */
    public function onRecordUpdated(RecordUpdatedEvent $event): void
    {
        SqlTransactionManager::scheduleAfterCommit($this->pdoHandle, function () use ($event): void {
            $fullRow = $this->hydratorRepository->loadFullRecordRow($event->moduleName, $event->recordId);
            $data = $fullRow;
            $snapshot = $fullRow;

            foreach ($event->diff as $fieldKey => $change) {
                $snapshot[$fieldKey] = $change['old'] ?? null;
                $data[$fieldKey] = $change['new'] ?? null;
            }

            $this->engine->executeAfterHook(
                $event->moduleName,
                'after_update',
                $event->recordId,
                $data,
                $snapshot,
                $event->context
            );
        });
    }

    /**
     * Handles RecordDeletedEvent.
     */
    public function onRecordDeleted(RecordDeletedEvent $event): void
    {
        SqlTransactionManager::scheduleAfterCommit($this->pdoHandle, function () use ($event): void {
            $this->engine->executeAfterHook(
                $event->moduleName,
                'after_delete',
                $event->recordId,
                $event->snapshot,
                $event->snapshot,
                $event->context
            );
        });
    }
}
