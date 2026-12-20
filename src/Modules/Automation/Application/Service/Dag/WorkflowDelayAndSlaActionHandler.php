<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Domain\Model\Support\ModuleMetadataHydrator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Domain\Model\{Workflow, WorkflowExecutionContext};
use App\Modules\Mail\Application\Service\Scanner\EmailEntityMatcher;
use App\Modules\User\Tickets\Application\Service\SlaPauseLifecycleService;
use DateTimeImmutable, Exception, PDO;

/** Handles workflow actions for Pending Timers, SLA Pause/Resume, Ticket Locking, Round-Robin, and Comments. */
final readonly class WorkflowDelayAndSlaActionHandler
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        private ?SlaPauseLifecycleService $slaPauseService = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** @param array<string, mixed> $params */
    public function executeActionSetPendingTimer(
        WorkflowExecutionContext $execContext,
        array $params,
        ?Workflow $workflow = null,
    ): WorkflowExecutionContext {
        unset($workflow);
        $pendingStatus = (string) ($params['pending_status'] ?? 'pending_reminder');
        $offsetHours = max(1, (int) ($params['offset_hours'] ?? 24));
        $pendingUntil = (new DateTimeImmutable())->modify("+{$offsetHours} hours")->format(self::DATETIME_FORMAT);

        $ticketId = $this->resolveTicketId($execContext);
        if ($this->pdo !== null && $ticketId > 0) {
            try {
                $stmt = $this->pdo->prepare(
                    "UPDATE {$this->tablePrefix}mod_tickets_records "
                    . "SET ticket_status = :status, pending_until = :until, pending_reminder_sent = 0 "
                    . "WHERE id = :id"
                );
                $stmt->execute([':status' => $pendingStatus, ':until' => $pendingUntil, ':id' => $ticketId]);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'ticket_status' => $pendingStatus,
            'pending_until' => $pendingUntil,
        ]));
    }

    /** @param array<string, mixed> $params */
    public function executeActionPauseResumeSla(
        WorkflowExecutionContext $execContext, array $params, ?Workflow $workflow = null,
    ): WorkflowExecutionContext {
        unset($workflow);
        $shouldPause = strtolower(trim((string) ($params['mode'] ?? 'pause'))) !== 'resume';
        $now = ($params['_now'] ?? null) instanceof DateTimeImmutable ? $params['_now'] : new DateTimeImmutable();
        $ticketId = $this->resolveTicketId($execContext);
        $tableName = $this->tablePrefix . 'mod_tickets_records';
        if (!$execContext->dryRun && $this->pdo !== null && $ticketId > 0) {
            return $this->applyPersistedSlaTransition($execContext, $tableName, $ticketId, $shouldPause, $now, $params);
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'sla_is_paused' => $shouldPause ? 1 : 0,
            'sla_paused_at' => $shouldPause ? $now->format(self::DATETIME_FORMAT) : null,
        ]));
    }

    /** @param array<string, mixed> $params */
    private function applyPersistedSlaTransition(
        WorkflowExecutionContext $execContext, string $tableName, int $ticketId,
        bool $shouldPause, DateTimeImmutable $now, array $params,
    ): WorkflowExecutionContext {
        assert($this->pdo !== null);
        $nowFormatted = $now->format(self::DATETIME_FORMAT);
        try {
            $hasFullSla = $this->slaPauseService !== null
                || SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'sla_paused_total_seconds');
            if ($hasFullSla) {
                return $this->delegateSlaLifecycleTransition(
                    $execContext, $tableName, $ticketId, $shouldPause, $now, $params
                );
            }
            $mod = (new ModuleMetadataHydrator())->hydrateFromRow([
                'id' => 0, 'type' => 'crud', 'name' => 'tickets', 'table_name' => $tableName,
            ]);
            (new UniversalPersistenceManager($this->pdo, null, $this->tablePrefix))->update(
                $mod, $ticketId,
                ['sla_is_paused' => $shouldPause ? 1 : 0, 'sla_paused_at' => $shouldPause ? $nowFormatted : null], []
            );
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'sla_is_paused' => $shouldPause ? 1 : 0,
            'sla_paused_at' => $shouldPause ? $nowFormatted : null,
        ]));
    }

    /** @param array<string, mixed> $params */
    private function delegateSlaLifecycleTransition(
        WorkflowExecutionContext $execContext, string $tableName, int $ticketId,
        bool $shouldPause, DateTimeImmutable $now, array $params,
    ): WorkflowExecutionContext {
        assert($this->pdo !== null);
        $svc = $this->slaPauseService ?? new SlaPauseLifecycleService($this->pdo, null, null, $this->tablePrefix);
        $schedule = isset($params['support_schedule']) ? (string) $params['support_schedule'] : null;
        $calendar = isset($params['calendar_code']) ? (string) $params['calendar_code'] : null;
        $state = $shouldPause
            ? $svc->pauseClock($tableName, $ticketId, $now)
            : $svc->resumeClock($tableName, $ticketId, $now, $schedule, $calendar);
        $pausedAt = null;
        if ($state['sla_is_paused']) {
            $pausedAt = $execContext->currentData['sla_paused_at'] ?? $now->format(self::DATETIME_FORMAT);
        }
        $extra = $state['resolution_due'] !== null ? ['resolution_due' => $state['resolution_due']] : [];

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'sla_is_paused'            => $state['sla_is_paused'] ? 1 : 0,
            'sla_paused_at'            => $pausedAt,
            'sla_status'               => $state['sla_status'],
            'sla_paused_total_seconds' => $state['paused_total_seconds'],
        ] + $extra));
    }

    /** @param array<string, mixed> $params */
    public function executeActionLockTicket(
        WorkflowExecutionContext $execContext,
        array $params,
        ?Workflow $workflow = null,
    ): WorkflowExecutionContext {
        unset($workflow);
        $lock = (bool) ($params['lock'] ?? true);
        $ownerId = (int) ($execContext->currentData['owner'] ?? 1);
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $ticketId = $this->resolveTicketId($execContext);

        if ($this->pdo !== null && $ticketId > 0) {
            try {
                $stmt = $this->pdo->prepare(
                    "UPDATE {$this->tablePrefix}mod_tickets_records "
                    . "SET is_locked = :locked, locked_by = :by, locked_at = :at WHERE id = :id"
                );
                $stmt->execute([
                    ':locked' => $lock ? 1 : 0,
                    ':by'     => $lock ? $ownerId : null,
                    ':at'     => $lock ? $now : null,
                    ':id'     => $ticketId,
                ]);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'is_locked' => $lock ? 1 : 0,
            'locked_by' => $lock ? $ownerId : null,
            'locked_at' => $lock ? $now : null,
        ]));
    }

    /** Assigns the ticket to the active agent with the fewest open tickets. */
    public function executeActionAssignRoundRobin(WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        if ($this->pdo === null) {
            return $execContext;
        }

        try {
            $uTable = "{$this->tablePrefix}mod_users_records";
            $uCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $uTable);
            $sysClause = isset($uCols['is_system']) ? ' AND u.is_system = 0' : '';
            $sql = "SELECT u.id FROM {$uTable} u "
                . "LEFT JOIN {$this->tablePrefix}mod_tickets_records t "
                . "ON t.owner = u.id AND t.special_access = 1 AND t.ticket_status NOT IN ('resolved', 'closed') "
                . "WHERE u.special_access = 1 AND u.username NOT IN ('system', 'sync', 'synchronizacja'){$sysClause} "
                . "GROUP BY u.id ORDER BY COUNT(t.id) ASC, u.id ASC LIMIT 1";
            $stmt = $this->pdo->query($sql);
            $userId = $stmt !== false ? (int) $stmt->fetchColumn() : 0;

            $ticketId = $this->resolveTicketId($execContext);
            if ($userId > 0 && $ticketId > 0) {
                $upd = $this->pdo->prepare(
                    "UPDATE {$this->tablePrefix}mod_tickets_records SET owner = :uid WHERE id = :id"
                );
                $upd->execute([':uid' => $userId, ':id' => $ticketId]);

                return $execContext->withCurrentData(array_merge($execContext->currentData, [
                    'owner' => $userId,
                ]));
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $execContext;
    }

    /** @param array<string, mixed> $params */
    public function executeActionCreateComment(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        $rawBody = trim((string) ($params['body'] ?? ($params['comment_body'] ?? '')));
        $body = $rawBody !== '' ? trim(HtmlSanitizerService::sanitize($rawBody)) : '';
        $targetId = $this->resolveTicketId($execContext);
        if ($body === '' || $this->pdo === null || $targetId <= 0) {
            return $execContext;
        }

        $targetModule = isset($execContext->currentData['ticket_id']) ? 'tickets' : $execContext->moduleName;
        $actorId = max(1, (int) ($execContext->actorUserId ?? 1));
        $cTable = SqlIdentifierValidator::quote("{$this->tablePrefix}mod_comments_records");
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$cTable} (target_module, target_record_id, ticket_id, subprocess_ref, "
                . "content, created_by, owner, special_access) "
                . "VALUES (:mod, :rid, :tid, :sref, :body, :created_by, :owner, 1)"
            );
            $stmt->execute([
                ':mod'        => $targetModule,
                ':rid'        => $targetId,
                ':tid'        => $targetModule === 'tickets' ? $targetId : null,
                ':sref'       => "{$targetModule}:{$targetId}",
                ':body'       => $body,
                ':created_by' => $actorId,
                ':owner'      => $actorId,
            ]);
        } catch (Exception) {
            try {
                $stmtFallback = $this->pdo->prepare(
                    "INSERT INTO {$cTable} (module_name, record_id, body, created_by, owner, special_access) "
                    . "VALUES (:mod, :rid, :body, :created_by, :owner, 1)"
                );
                $stmtFallback->execute([
                    ':mod'        => $targetModule,
                    ':rid'        => $targetId,
                    ':body'       => $body,
                    ':created_by' => $actorId,
                    ':owner'      => $actorId,
                ]);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return $execContext;
    }

    /** @param array<string, mixed> $params */
    public function executeNodeDelayTimer(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        $amount = max(1, (int) ($params['delay_amount'] ?? ($params['offset_hours'] ?? 1)));
        $unit = (string) ($params['delay_unit'] ?? 'hours');
        $modifier = match ($unit) {
            'minutes' => "+{$amount} minutes",
            'days'    => "+{$amount} days",
            default   => "+{$amount} hours",
        };
        $resumeAt = (new DateTimeImmutable())->modify($modifier)->format(self::DATETIME_FORMAT);

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'workflow_resume_at' => $resumeAt,
        ]));
    }

    /** @param array<string, mixed> $params */
    public function executeActionAppendEmailToTicket(
        WorkflowExecutionContext $execContext,
        array $params = [],
    ): WorkflowExecutionContext {
        if ($this->pdo === null) {
            return $execContext;
        }
        $ticketId = (new EmailEntityMatcher($this->pdo, $this->tablePrefix))->resolveAuthorizedWorkflowTicketId(
            $this->resolveTicketId($execContext),
            (int) ($execContext->currentData['candidate_ticket_id'] ?? 0),
            $execContext->currentData,
            $params
        );
        if ($ticketId <= 0) {
            return $execContext;
        }
        $activeContext = $execContext->withCurrentData(array_merge($execContext->currentData, [
            'ticket_id' => $ticketId,
        ]));
        $body = trim((string) ($activeContext->currentData['body_text']
            ?? ($activeContext->currentData['body_html'] ?? '')));
        if ($body !== '') {
            $this->executeActionCreateComment($activeContext, ['body' => $body]);
        }

        try {
            $emailId = $activeContext->moduleName === 'emails' ? (int) $activeContext->recordId : 0;
            $rawEmailTbl = "{$this->tablePrefix}mod_emails_records";
            if ($emailId > 0 && SqlTableSchemaHelper::hasColumn($this->pdo, $rawEmailTbl, 'ticket_id')) {
                $eTbl = SqlIdentifierValidator::quote($rawEmailTbl);
                $this->pdo->prepare("UPDATE {$eTbl} SET `ticket_id` = :tid WHERE `id` = :eid")
                    ->execute([':tid' => $ticketId, ':eid' => $emailId]);
            }
            $ticketsTable = $this->tablePrefix . 'mod_tickets_records';
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $ticketsTable, 'sla_paused_total_seconds')) {
                (new SlaPauseLifecycleService($this->pdo, null, null, $this->tablePrefix))
                    ->resumeClock($ticketsTable, $ticketId);
            }
            $stmt = $this->pdo->prepare(
                "UPDATE {$ticketsTable} "
                . "SET ticket_status = CASE WHEN ticket_status LIKE 'pending%' "
                . "OR ticket_status = 'awaiting_response' THEN 'in_progress' ELSE ticket_status END, "
                . "pending_until = NULL, sla_is_paused = 0, updated_at = :now WHERE id = :id"
            );
            $stmt->execute([':now' => (new DateTimeImmutable())->format(self::DATETIME_FORMAT), ':id' => $ticketId]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $activeContext;
    }

    /** @param array<string, mixed> $params */
    public function executeActionSendNotification(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        if ($this->pdo === null) {
            return $execContext;
        }
        $userId = (int) ($params['recipient_user_id'] ?? ($execContext->currentData['owner'] ?? 1));
        $title = trim((string) ($params['title'] ?? ($params['value'] ?? 'Workflow Alert')));
        $message = trim((string) ($params['message'] ?? ($params['body'] ?? $title)));

        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$this->tablePrefix}mod_notifications_records "
                . "(user_id, title, message, type, is_read, created_at) "
                . "VALUES (:uid, :title, :msg, 'workflow', 0, :now)"
            );
            $stmt->execute([
                ':uid'   => max(1, $userId),
                ':title' => $title,
                ':msg'   => $message,
                ':now'   => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
            ]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $execContext;
    }

    private function resolveTicketId(WorkflowExecutionContext $execContext): int
    {
        if (isset($execContext->currentData['ticket_id']) && (int) $execContext->currentData['ticket_id'] > 0) {
            return (int) $execContext->currentData['ticket_id'];
        }

        return (int) ($execContext->recordId ?? 0);
    }
}
