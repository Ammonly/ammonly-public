<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowTicketSupportRepositoryInterface;
use Exception;
use PDO;

/**
 * PDO-backed repository for workflow ticket prefix lookup, SLA timer/lock transitions, round-robin, and comments.
 *
 * @package App\Modules\Panel\Automation\Workflows\Infrastructure\Repository
 */
final readonly class SqlWorkflowTicketSupportRepository implements WorkflowTicketSupportRepositoryInterface
{
    private string $tablePrefix;
    private string $ticketsTable;
    private string $quotedTicketsTable;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $raw = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($raw);
        $this->ticketsTable = $this->tablePrefix . 'mod_tickets_records';
        $this->quotedTicketsTable = SqlIdentifierValidator::quote($this->ticketsTable);
    }

    /** {@inheritdoc} */
    public function findActivePrefixesForModule(string $moduleName): array
    {
        return SqlNumberingPrefixRepository::findActivePrefixesForModule($moduleName, $this->pdo, $this->tablePrefix);
    }

    /** {@inheritdoc} */
    public function resolveAndLinkTicketByNumber(string $ticketNo, ?int $emailRecordId, string $updatedAt): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$this->quotedTicketsTable} WHERE `ticket_no` = :no AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':no' => $ticketNo]);
        $val = $stmt->fetchColumn();
        if ($val === false) {
            return null;
        }
        $ticketId = (int) $val;
        if ($emailRecordId !== null && $emailRecordId > 0) {
            $emailsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_emails_records');
            $this->pdo->prepare(
                "UPDATE {$emailsTable} SET `ticket_id` = :tid WHERE `id` = :eid AND `special_access` = 1"
            )->execute([':tid' => $ticketId, ':eid' => $emailRecordId]);

            $this->pdo->prepare(
                "UPDATE {$this->quotedTicketsTable} SET `updated_at` = :now WHERE `id` = :tid AND `special_access` = 1"
            )->execute([':now' => $updatedAt, ':tid' => $ticketId]);
        }

        return $ticketId;
    }

    /** {@inheritdoc} */
    public function schedulePendingTimer(int $ticketId, string $pendingStatus, string $pendingUntil): void
    {
        if ($ticketId <= 0) {
            return;
        }
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE {$this->quotedTicketsTable} "
                . 'SET `ticket_status` = :status, `pending_until` = :until, `pending_reminder_sent` = 0 '
                . 'WHERE `id` = :id'
            );
            $stmt->execute([':status' => $pendingStatus, ':until' => $pendingUntil, ':id' => $ticketId]);
        } catch (Exception $e) {
            error_log('[SqlWorkflowTicketSupportRepository] schedulePendingTimer error: ' . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function setTicketLockState(int $ticketId, bool $locked, ?int $lockedBy, ?string $lockedAt): void
    {
        if ($ticketId <= 0) {
            return;
        }
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE {$this->quotedTicketsTable} "
                . 'SET `is_locked` = :locked, `locked_by` = :by, `locked_at` = :at WHERE `id` = :id'
            );
            $stmt->execute([
                ':locked' => $locked ? 1 : 0,
                ':by'     => $locked ? $lockedBy : null,
                ':at'     => $locked ? $lockedAt : null,
                ':id'     => $ticketId,
            ]);
        } catch (Exception $e) {
            error_log('[SqlWorkflowTicketSupportRepository] setTicketLockState error: ' . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function assignLeastLoadedAgent(int $ticketId): ?int
    {
        if ($ticketId <= 0) {
            return null;
        }
        try {
            $rawUsersTable = $this->tablePrefix . 'mod_users_records';
            $quotedUsers = SqlIdentifierValidator::quote($rawUsersTable);
            $uCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawUsersTable);
            $sysClause = isset($uCols['is_system']) ? ' AND u.`is_system` = 0' : '';
            $sql = "SELECT u.`id` FROM {$quotedUsers} u "
                . "LEFT JOIN {$this->quotedTicketsTable} t ON t.`owner` = u.`id` "
                . "AND t.`special_access` = 1 AND t.`ticket_status` NOT IN ('resolved', 'closed') "
                . 'WHERE u.`special_access` = 1 '
                . "AND u.`username` NOT IN ('system', 'sync', 'synchronizacja'){$sysClause} "
                . 'GROUP BY u.`id` ORDER BY COUNT(t.`id`) ASC, u.`id` ASC LIMIT 1';
            $stmt = $this->pdo->query($sql);
            $userId = $stmt !== false ? (int) $stmt->fetchColumn() : 0;
            if ($userId > 0) {
                $this->pdo->prepare("UPDATE {$this->quotedTicketsTable} SET `owner` = :uid WHERE `id` = :id")
                    ->execute([':uid' => $userId, ':id' => $ticketId]);

                return $userId;
            }
        } catch (Exception $e) {
            error_log('[SqlWorkflowTicketSupportRepository] assignLeastLoadedAgent error: ' . $e->getMessage());
        }

        return null;
    }

    /** {@inheritdoc} */
    public function appendSanitizedComment(
        string $targetModule,
        int $targetRecordId,
        int $actorUserId,
        string $sanitizedBody,
    ): void {
        if ($targetRecordId <= 0 || $sanitizedBody === '') {
            return;
        }
        $cTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_comments_records');
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$cTable} (`target_module`, `target_record_id`, `ticket_id`, `subprocess_ref`, "
                . '`content`, `created_by`, `owner`, `special_access`) '
                . 'VALUES (:mod, :rid, :tid, :sref, :body, :created_by, :owner, 1)'
            );
            $stmt->execute([
                ':mod'        => $targetModule,
                ':rid'        => $targetRecordId,
                ':tid'        => $targetModule === 'tickets' ? $targetRecordId : null,
                ':sref'       => "{$targetModule}:{$targetRecordId}",
                ':body'       => $sanitizedBody,
                ':created_by' => $actorUserId,
                ':owner'      => $actorUserId,
            ]);
        } catch (Exception) {
            try {
                $this->pdo->prepare(
                    "INSERT INTO {$cTable} "
                    . '(`module_name`, `record_id`, `body`, `created_by`, `owner`, `special_access`) '
                    . 'VALUES (:mod, :rid, :body, :created_by, :owner, 1)'
                )->execute([
                    ':mod'        => $targetModule,
                    ':rid'        => $targetRecordId,
                    ':body'       => $sanitizedBody,
                    ':created_by' => $actorUserId,
                    ':owner'      => $actorUserId,
                ]);
            } catch (Exception $e) {
                error_log('[SqlWorkflowTicketSupportRepository] appendSanitizedComment error: ' . $e->getMessage());
            }
        }
    }

    /** {@inheritdoc} */
    public function reopenTicketFromCustomerReply(int $ticketId, int $emailRecordId, string $updatedAt): bool
    {
        $hasFullSla = false;
        try {
            $rawEmailTbl = $this->tablePrefix . 'mod_emails_records';
            if ($emailRecordId > 0 && SqlTableSchemaHelper::hasColumn($this->pdo, $rawEmailTbl, 'ticket_id')) {
                $eTbl = SqlIdentifierValidator::quote($rawEmailTbl);
                $this->pdo->prepare("UPDATE {$eTbl} SET `ticket_id` = :tid WHERE `id` = :eid")
                    ->execute([':tid' => $ticketId, ':eid' => $emailRecordId]);
            }
            $hasFullSla = SqlTableSchemaHelper::hasColumn($this->pdo, $this->ticketsTable, 'sla_paused_total_seconds');
            $stmt = $this->pdo->prepare(
                "UPDATE {$this->quotedTicketsTable} "
                . "SET `ticket_status` = CASE WHEN `ticket_status` LIKE 'pending%' "
                . "OR `ticket_status` = 'awaiting_response' THEN 'in_progress' ELSE `ticket_status` END, "
                . '`pending_until` = NULL, `sla_is_paused` = 0, `updated_at` = :now WHERE `id` = :id'
            );
            $stmt->execute([':now' => $updatedAt, ':id' => $ticketId]);
        } catch (Exception $e) {
            error_log('[SqlWorkflowTicketSupportRepository] reopenTicket error: ' . $e->getMessage());
        }

        return $hasFullSla;
    }
}
