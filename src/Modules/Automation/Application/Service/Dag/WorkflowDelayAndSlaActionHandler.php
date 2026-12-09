<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Domain\Model\WorkflowExecutionContext;
use DateTimeImmutable;
use Exception;
use PDO;

/**
 * Handles specialized workflow actions for Pending Timers, SLA Clock Pause/Resume,
 * Ticket Locking, Round-Robin Assignment, and Automated Comment Creation.
 */
final readonly class WorkflowDelayAndSlaActionHandler
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** @param array<string, mixed> $params */
    public function executeActionSetPendingTimer(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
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
                $stmt->execute([
                    ':status' => $pendingStatus,
                    ':until'  => $pendingUntil,
                    ':id'     => $ticketId,
                ]);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'ticket_status' => $pendingStatus,
            'pending_until' => $pendingUntil,
        ]));
    }

    /**
     * Pauses or resumes the SLA clock on the active ticket.
     *
     * @param WorkflowExecutionContext $execContext Active context.
     * @param array<string, mixed>     $params      Node parameters (mode: pause|resume).
     * @return WorkflowExecutionContext
     */
    public function executeActionPauseResumeSla(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        $mode = (string) ($params['mode'] ?? 'pause');
        $isPaused = $mode === 'pause' ? 1 : 0;
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $ticketId = $this->resolveTicketId($execContext);

        if ($this->pdo !== null && $ticketId > 0) {
            try {
                if ($isPaused === 1) {
                    $stmt = $this->pdo->prepare(
                        "UPDATE {$this->tablePrefix}mod_tickets_records "
                        . "SET sla_is_paused = 1, sla_paused_at = :now WHERE id = :id"
                    );
                    $stmt->execute([':now' => $now, ':id' => $ticketId]);
                } else {
                    $stmt = $this->pdo->prepare(
                        "UPDATE {$this->tablePrefix}mod_tickets_records "
                        . "SET sla_is_paused = 0, sla_paused_at = NULL WHERE id = :id"
                    );
                    $stmt->execute([':id' => $ticketId]);
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'sla_is_paused' => $isPaused,
            'sla_paused_at' => $isPaused === 1 ? $now : null,
        ]));
    }

    /**
     * Locks or unlocks the ticket record for exclusive agent handling.
     *
     * @param WorkflowExecutionContext $execContext Active context.
     * @param array<string, mixed>     $params      Node parameters (lock: true|false).
     * @return WorkflowExecutionContext
     */
    public function executeActionLockTicket(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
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

    /**
     * Assigns the ticket to the active agent with the fewest open tickets.
     *
     * @param WorkflowExecutionContext $execContext Active context.
     * @return WorkflowExecutionContext
     */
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

    /**
     * Creates an automated comment on the target record.
     *
     * @param WorkflowExecutionContext $execContext Active context.
     * @param array<string, mixed>     $params      Node parameters (body, is_private).
     * @return WorkflowExecutionContext
     */
    public function executeActionCreateComment(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        $rawBody = trim((string) ($params['body'] ?? ($params['comment_body'] ?? '')));
        $body = $rawBody !== '' ? trim(HtmlSanitizerService::sanitize($rawBody)) : '';
        if ($body === '' || $this->pdo === null) {
            return $execContext;
        }

        $targetModule = isset($execContext->currentData['ticket_id']) ? 'tickets' : $execContext->moduleName;
        $targetId = $this->resolveTicketId($execContext);
        if ($targetId <= 0) {
            return $execContext;
        }

        $actorId = max(1, (int) ($execContext->actorUserId ?? 1));
        try {
            $cTable = SqlIdentifierValidator::quote("{$this->tablePrefix}mod_comments_records");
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
                $cTable = SqlIdentifierValidator::quote("{$this->tablePrefix}mod_comments_records");
                $stmtFallback = $this->pdo->prepare(
                    "INSERT INTO {$cTable} "
                    . "(module_name, record_id, body, created_by, owner, special_access) "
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

    /**
     * Records a delayed resume timestamp in workflow context (`delay_amount`, `delay_unit`).
     *
     * @param WorkflowExecutionContext $execContext Active context.
     * @param array<string, mixed>     $params      Node parameters.
     */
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

    /**
     * Appends an incoming email body as a timeline comment on the linked ticket and wakes pending state.
     *
     * @param array<string, mixed> $params
     */
    public function executeActionAppendEmailToTicket(
        WorkflowExecutionContext $execContext,
        array $params = [],
    ): WorkflowExecutionContext {
        if ($this->pdo === null) {
            return $execContext;
        }
        $ticketId = (new \App\Modules\Mail\Application\Service\Scanner\EmailEntityMatcher(
            $this->pdo,
            $this->tablePrefix
        ))->resolveAuthorizedWorkflowTicketId(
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
            $stmt = $this->pdo->prepare(
                "UPDATE {$this->tablePrefix}mod_tickets_records "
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

    /**
     * Dispatches an in-app notification record (`mod_notifications_records`) to the ticket owner or target recipient.
     *
     * @param WorkflowExecutionContext $execContext Active context.
     * @param array<string, mixed>     $params      Node parameters (`title`, `message`, `recipient_user_id`).
     */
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

    /**
     * Resolves active ticket ID or record ID from context.
     *
     * @param WorkflowExecutionContext $execContext
     * @return int
     */
    private function resolveTicketId(WorkflowExecutionContext $execContext): int
    {
        if (isset($execContext->currentData['ticket_id']) && (int) $execContext->currentData['ticket_id'] > 0) {
            return (int) $execContext->currentData['ticket_id'];
        }

        return (int) ($execContext->recordId ?? 0);
    }
}
