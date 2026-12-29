<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * SQL persistence adapter for ticket SLA deadlines, pause/resume state, pending timers, and monitor sweeps.
 *
 * @package App\Modules\Workspace\Support\Tickets\Infrastructure\Repository
 */
final readonly class SqlTicketSlaLifecycleRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function persistCreatedDeadlines(
        string $tableName,
        int $ticketId,
        string $firstResponseDue,
        string $resolutionDue,
        bool $hasSlaStatusCol,
    ): void {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $sets = [
            '`first_response_due` = COALESCE(`first_response_due`, :frd)',
            '`resolution_due` = COALESCE(`resolution_due`, :rd)',
        ];
        if ($hasSlaStatusCol) {
            $sets[] = "`sla_status` = COALESCE(`sla_status`, 'within_sla')";
        }

        $sql = sprintf('UPDATE `%s` SET %s WHERE `id` = :id', $safeTable, implode(', ', $sets));
        $this->pdo->prepare($sql)->execute([
            ':frd' => $firstResponseDue,
            ':rd'  => $resolutionDue,
            ':id'  => $ticketId,
        ]);
    }

    public function updatePendingUntil(string $tableName, int $ticketId, string $pendingUntil): void
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $this->pdo->prepare("UPDATE `{$safeTable}` SET `pending_until` = :pu WHERE `id` = :id")
            ->execute([':pu' => $pendingUntil, ':id' => $ticketId]);
    }

    public function unlockResolvedTicket(string $tableName, int $ticketId): void
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $this->pdo->prepare("UPDATE `{$safeTable}` SET `is_locked` = 0, `locked_by` = NULL WHERE `id` = :id")
            ->execute([':id' => $ticketId]);
    }

    public function fetchTicketStatus(string $tableName, int $ticketId): string
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $stmt = $this->pdo->prepare("SELECT `ticket_status` FROM `{$safeTable}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $ticketId]);

        return (string) $stmt->fetchColumn();
    }

    public function wakeUpTicket(
        string $tableName,
        int $ticketId,
        bool $hasPendingUntilCol,
        string $targetStatus = 'in_progress',
    ): void {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $sets = ['`ticket_status` = :target_status'];
        if ($hasPendingUntilCol) {
            $sets[] = '`pending_until` = NULL';
        }
        $this->pdo->prepare(sprintf('UPDATE `%s` SET %s WHERE `id` = :id', $safeTable, implode(', ', $sets)))
            ->execute([':target_status' => $targetStatus, ':id' => $ticketId]);
    }

    /** @return array<string, mixed>|null */
    public function fetchContractRow(string $ctrTable, int $contractId): ?array
    {
        if ($contractId <= 0 || !SqlIdentifierValidator::isValid($ctrTable)) {
            return null;
        }
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $ctrTable, 'support_hours')) {
            return null;
        }

        return (new \App\Core\Engine\Application\Persistence\RecordSecurityRowReader())->fetch(
            $this->pdo,
            $ctrTable,
            $contractId,
            ['support_hours', 'holiday_calendar']
        );
    }

    /** @return array<string, mixed>|null */
    public function fetchTicketSlaRow(string $tableName, int $ticketId): ?array
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            "SELECT `id`, `sla_is_paused`, `sla_paused_at`, `sla_paused_total_seconds`,
                    `resolution_due`, `first_response_due`, `first_response_at`, `sla_status`
             FROM `{$tableName}`
             WHERE `id` = :id
             LIMIT 1"
        );
        $stmt->execute([':id' => $ticketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markSlaPaused(string $tableName, int $ticketId, string $pausedAt): void
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$safeTable}`
             SET `sla_is_paused` = 1,
                 `sla_paused_at` = :paused_at,
                 `sla_status` = 'paused'
             WHERE `id` = :id AND `sla_is_paused` = 0"
        );
        $stmt->execute([':paused_at' => $pausedAt, ':id' => $ticketId]);
    }

    public function markSlaResumed(
        string $tableName,
        int $ticketId,
        int $totalPausedSeconds,
        ?string $resolutionDue,
        ?string $firstResponseDue,
        string $slaStatus,
    ): void {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$safeTable}`
             SET `sla_is_paused` = 0,
                 `sla_paused_at` = NULL,
                 `sla_paused_total_seconds` = :total_paused,
                 `resolution_due` = :resolution_due,
                 `first_response_due` = :first_response_due,
                 `sla_status` = :sla_status
             WHERE `id` = :id AND `sla_is_paused` = 1"
        );
        $stmt->execute([
            ':total_paused'       => $totalPausedSeconds,
            ':resolution_due'     => $resolutionDue,
            ':first_response_due' => $firstResponseDue,
            ':sla_status'         => $slaStatus,
            ':id'                 => $ticketId,
        ]);
    }

    /**
     * @param list<string> $pendingStatuses
     * @return list<array<string, mixed>>
     */
    public function fetchExpiredPendingTickets(
        string $tableName,
        string $nowStr,
        array $pendingStatuses,
        int $limit = 200,
    ): array {
        if (!SqlIdentifierValidator::isValid($tableName) || $pendingStatuses === []) {
            return [];
        }
        $safeLimit = max(1, min(2000, $limit));
        $ph = implode(', ', array_fill(0, count($pendingStatuses), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `ticket_status`, `pending_auto_action`
             FROM `{$tableName}`
             WHERE `special_access` = 1
               AND `pending_until` IS NOT NULL
               AND `pending_until` <= ?
               AND `ticket_status` IN ({$ph})
             ORDER BY `pending_until` ASC
             LIMIT {$safeLimit}"
        );
        $stmt->execute(array_merge([$nowStr], $pendingStatuses));

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function closeExpiredPendingTicket(
        string $tableName,
        int $ticketId,
        string $resolutionCode,
        string $nowStr,
        string $targetStatus = 'closed',
    ): void {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$safeTable}`
             SET `ticket_status` = :target_status,
                 `resolution_code` = :resolution_code,
                 `resolved_at` = COALESCE(`resolved_at`, :resolved_at),
                 `pending_notified_at` = :notified_at,
                 `pending_until` = NULL,
                 `sla_is_paused` = 0,
                 `sla_paused_at` = NULL
             WHERE `id` = :id AND `pending_until` IS NOT NULL AND `pending_until` <= :now_check"
        );
        $stmt->execute([
            ':target_status'   => $targetStatus,
            ':resolution_code' => $resolutionCode,
            ':resolved_at'     => $nowStr,
            ':notified_at'     => $nowStr,
            ':now_check'       => $nowStr,
            ':id'              => $ticketId,
        ]);
    }

    public function wakeExpiredPendingTicket(
        string $tableName,
        int $ticketId,
        string $nowStr,
        string $targetStatus = 'in_progress',
    ): void {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$safeTable}`
             SET `ticket_status` = :target_status,
                 `pending_notified_at` = :now,
                 `pending_until` = NULL
             WHERE `id` = :id AND `pending_until` IS NOT NULL AND `pending_until` <= :now_check"
        );
        $stmt->execute([
            ':target_status' => $targetStatus,
            ':now'           => $nowStr,
            ':now_check'     => $nowStr,
            ':id'            => $ticketId,
        ]);
    }

    /**
     * @param list<string> $terminalStatuses
     * @return list<array<string, mixed>>
     */
    public function fetchOpenTicketsForSlaRefresh(string $tableName, array $terminalStatuses, int $limit): array
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }
        $safeLimit = max(1, min(2000, $limit));
        $statusClause = '';
        $params = [];
        if ($terminalStatuses !== []) {
            $ph = implode(', ', array_fill(0, count($terminalStatuses), '?'));
            $statusClause = " AND `ticket_status` NOT IN ({$ph})";
            $params = $terminalStatuses;
        }

        $pausedCol = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'sla_is_paused')
            ? '`sla_is_paused`'
            : '0 AS `sla_is_paused`';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `resolution_due`, {$pausedCol}, `sla_status`
             FROM `{$tableName}`
             WHERE `special_access` = 1
               AND `resolution_due` IS NOT NULL{$statusClause}
             LIMIT {$safeLimit}"
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateTicketSlaStatus(string $tableName, int $ticketId, string $slaStatus): void
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $this->pdo->prepare("UPDATE `{$safeTable}` SET `sla_status` = :st WHERE `id` = :id")
            ->execute([':st' => $slaStatus, ':id' => $ticketId]);
    }
}
