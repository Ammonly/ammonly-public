<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionActivityRepositoryInterface;
use Exception;
use PDO;

/**
 * PDO-backed implementation of {@see EngineRecordCompanionActivityRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineRecordCompanionActivityRepository implements
    EngineRecordCompanionActivityRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function isScopedMailboxAccessible(
        string $mboxTable,
        int $mailboxId,
        string $scopeSql,
        array $params,
    ): bool {
        $safeTable = SqlIdentifierValidator::quote($mboxTable);
        $sql = "SELECT `id` FROM {$safeTable} WHERE `id` = :_mb_id AND `special_access` = 1{$scopeSql} LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':_mb_id' => $mailboxId] + $params);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }

    /** {@inheritdoc} */
    public function fetchContactRescanSnapshot(string $contactsTable, int $recordId): ?array
    {
        $safeTable = SqlIdentifierValidator::quote($contactsTable);
        $stmt = $this->pdo->prepare(
            "SELECT id, email, secondary_email, parent_id FROM {$safeTable} WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function linkUnlinkedEmailsToContact(
        string $emailsTable,
        int $contactId,
        ?int $companyId,
        string $email,
        string $scopeSql,
        array $scopeParams,
    ): int {
        $safeEmails = SqlIdentifierValidator::quote($emailsTable);
        $updSql = "UPDATE {$safeEmails} SET contact_id = :cid, "
            . 'company_id = COALESCE(company_id, :coid) '
            . 'WHERE (`from_email` = :em OR `to_email` LIKE :em_like) '
            . "AND (`contact_id` IS NULL OR `contact_id` = 0){$scopeSql}";
        $updStmt = $this->pdo->prepare($updSql);
        $updStmt->execute(array_merge([
            ':cid'     => $contactId,
            ':coid'    => $companyId,
            ':em'      => $email,
            ':em_like' => SqlParameterSanitizer::likeContains($email),
        ], $scopeParams));

        return $updStmt->rowCount();
    }

    /** {@inheritdoc} */
    public function fetchCompanyCandidateEmails(
        string $companiesTable,
        string $contactsTable,
        int $recordId,
    ): ?array {
        $safeCompanies = SqlIdentifierValidator::quote($companiesTable);
        $stmt = $this->pdo->prepare(
            "SELECT id, email, secondary_email FROM {$safeCompanies} WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $company = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($company)) {
            return null;
        }

        $candidateEmails = array_values(array_filter([
            strtolower(trim((string) ($company['email'] ?? ''))),
            strtolower(trim((string) ($company['secondary_email'] ?? ''))),
        ]));

        $safeContacts = SqlIdentifierValidator::quote($contactsTable);
        $cStmt = $this->pdo->prepare("SELECT email, secondary_email FROM {$safeContacts} WHERE parent_id = :cid");
        $cStmt->execute([':cid' => $recordId]);
        while ($cRow = $cStmt->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($cRow['email'])) {
                $candidateEmails[] = strtolower(trim((string) $cRow['email']));
            }
            if (!empty($cRow['secondary_email'])) {
                $candidateEmails[] = strtolower(trim((string) $cRow['secondary_email']));
            }
        }

        return array_values(array_unique($candidateEmails));
    }

    /** {@inheritdoc} */
    public function linkUnlinkedEmailsToCompany(
        string $emailsTable,
        int $companyId,
        string $email,
        string $scopeSql,
        array $scopeParams,
    ): int {
        $safeEmails = SqlIdentifierValidator::quote($emailsTable);
        $updSql = "UPDATE {$safeEmails} SET company_id = :coid "
            . 'WHERE (`from_email` = :em OR `to_email` LIKE :em_like) '
            . "AND (`company_id` IS NULL OR `company_id` = 0){$scopeSql}";
        $updStmt = $this->pdo->prepare($updSql);
        $updStmt->execute(array_merge([
            ':coid'    => $companyId,
            ':em'      => $email,
            ':em_like' => SqlParameterSanitizer::likeContains($email),
        ], $scopeParams));

        return $updStmt->rowCount();
    }

    /** {@inheritdoc} */
    public function fetchTicketRescanSnapshot(string $ticketsTable, int $recordId): ?array
    {
        $safeTickets = SqlIdentifierValidator::quote($ticketsTable);
        $stmt = $this->pdo->prepare(
            "SELECT id, ticket_no, company_id FROM {$safeTickets} WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($ticket) ? $ticket : null;
    }

    /** {@inheritdoc} */
    public function linkUnlinkedEmailsToTicket(
        string $emailsTable,
        int $ticketId,
        ?int $companyId,
        string $ticketNo,
        string $scopeSql,
        array $scopeParams,
    ): int {
        $safeEmails = SqlIdentifierValidator::quote($emailsTable);
        $updSql = "UPDATE {$safeEmails} SET ticket_id = :tid, "
            . 'company_id = COALESCE(company_id, :coid) '
            . 'WHERE (`subject` LIKE :tno_like1 OR `body_text` LIKE :tno_like2) '
            . "AND (`ticket_id` IS NULL OR `ticket_id` = 0){$scopeSql}";
        $updStmt = $this->pdo->prepare($updSql);
        $updStmt->execute(array_merge([
            ':tid'       => $ticketId,
            ':coid'      => $companyId,
            ':tno_like1' => SqlParameterSanitizer::likeContains($ticketNo),
            ':tno_like2' => SqlParameterSanitizer::likeContains($ticketNo),
        ], $scopeParams));

        return $updStmt->rowCount();
    }

    /** {@inheritdoc} */
    public function fetchRelatedWorkTimeRows(
        string $wtTable,
        string $usersTable,
        string $whereClause,
        array $wtParams,
        int $limit,
    ): ?array {
        $safeWtTable = SqlIdentifierValidator::quote($wtTable);
        $safeUsersTable = SqlIdentifierValidator::quote($usersTable);
        $safeLimit = max(1, min(5000, $limit));
        $sql = 'SELECT `wt`.`id`, `wt`.`subject`, `wt`.`start_date`, `wt`.`end_date`, '
            . '`wt`.`duration_hours`, `wt`.`duration_minutes`, `wt`.`work_time_type`, '
            . '`wt`.`status`, `wt`.`is_billable`, `wt`.`hourly_rate`, `wt`.`total_amount`, '
            . '`wt`.`description`, `u`.`username` AS `owner_name` '
            . "FROM {$safeWtTable} `wt` "
            . "LEFT JOIN {$safeUsersTable} `u` ON `u`.`id` = `wt`.`owner` "
            . "WHERE {$whereClause} "
            . "ORDER BY `wt`.`start_date` DESC LIMIT {$safeLimit}";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($wtParams);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Failed to fetch related work time records: ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function fetchChunkedRecordLabelRows(
        string $sqlHead,
        string $scopeSql,
        array $chunk,
        array $scopeParams,
    ): array {
        if ($chunk === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
        $stmt = $this->pdo->prepare($sqlHead . "({$placeholders})" . $scopeSql);
        if ($stmt === false) {
            return [];
        }
        $stmt->execute(array_merge($chunk, $scopeParams));
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }
}
