<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailScannerMatchRepositoryInterface;
use PDO;

/**
 * SQL implementation for inbound email deduplication, message record persistence, and ownership lookup.
 */
final readonly class SqlEmailScannerMatchRepository implements EmailScannerMatchRepositoryInterface
{
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function findExistingImportedEmail(
        int $mailboxId,
        ?string $messageId,
        string $fromEmail,
        string $subject,
        string $bodyText,
        int $dedupWindowMinutes,
    ): ?array {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_emails_records');
        $cleanMessageId = $messageId !== null ? trim($messageId) : '';
        if ($cleanMessageId !== '') {
            $sql = "SELECT `id`, `owner` FROM {$table} "
                . 'WHERE `mailbox_id` = :mbid AND `message_id` = :mid AND `special_access` = 1 LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':mbid' => $mailboxId, ':mid' => $cleanMessageId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? ['id' => (int) $row['id'], 'owner' => (int) $row['owner']] : null;
        }

        return $this->findMissingMessageIdDuplicate(
            $table,
            $mailboxId,
            $fromEmail,
            $subject,
            $bodyText,
            $dedupWindowMinutes
        );
    }

    public function insertImportedEmail(array $record): int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_emails_records');
        $sql = "INSERT INTO {$table} (
            `mailbox_id`, `direction`, `email_status`, `subject`, `from_email`, `from_name`,
            `to_email`, `reply_to`, `body_html`, `body_text`, `message_id`, `received_at`,
            `has_attachments`, `special_access`, `owner`, `created_by`,
            `ticket_id`, `contact_id`, `company_id`
        ) VALUES (
            :mailbox_id, :direction, :email_status, :subject, :from_email, :from_name,
            :to_email, :reply_to, :body_html, :body_text, :message_id, :received_at,
            :has_attachments, 1, :owner, :created_by,
            :ticket_id, :contact_id, :company_id
        )";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':mailbox_id'      => $record['mailbox_id'],
            ':direction'       => $record['direction'],
            ':email_status'    => $record['email_status'],
            ':subject'         => $record['subject'],
            ':from_email'      => $record['from_email'],
            ':from_name'       => $record['from_name'],
            ':to_email'        => $record['to_email'],
            ':reply_to'        => $record['reply_to'],
            ':body_html'       => $record['body_html'],
            ':body_text'       => $record['body_text'],
            ':message_id'      => $record['message_id'],
            ':received_at'     => $record['received_at'],
            ':has_attachments' => $record['has_attachments'],
            ':owner'           => $record['owner'],
            ':created_by'      => $record['created_by'],
            ':ticket_id'       => $record['ticket_id'],
            ':contact_id'      => $record['contact_id'],
            ':company_id'      => $record['company_id'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function loadActiveUserEmailMap(?array $filterEmails = null): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_users_records');
        $stmt = $this->prepareActiveUsersStatement($table, $filterEmails);
        if ($stmt === null) {
            return [];
        }

        $map = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $email = $this->normalizeEmail((string) ($row['email'] ?? ''));
            if ($email !== '') {
                $map[$email] = (int) $row['id'];
            }
        }

        return $map;
    }

    public function findActiveMailboxOwnersByEmails(array $cleanEmails, int $fallbackOwner): array
    {
        $mbTbl = $this->tablePrefix . 'mod_user_mailboxes_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $mbTbl) === []) {
            return $fallbackOwner > 0 ? [$fallbackOwner] : [];
        }
        $normalized = array_values(array_unique(array_filter(
            array_map($this->normalizeEmail(...), $cleanEmails),
            static fn(string $e): bool => $e !== ''
        )));
        if ($normalized === []) {
            return [];
        }
        $ph = implode(', ', array_fill(0, count($normalized), '?'));
        $quotedMb = SqlIdentifierValidator::quote($mbTbl);
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT `owner` FROM {$quotedMb} WHERE `special_access` = 1 AND LOWER(`email`) IN ({$ph})"
        );

        return ($stmt !== false && $stmt->execute($normalized))
            ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))
            : [];
    }

    /**
     * @return array{id: int, owner: int}|null
     */
    private function findMissingMessageIdDuplicate(
        string $quotedTable,
        int $mailboxId,
        string $fromEmail,
        string $subject,
        string $bodyText,
        int $windowMin,
    ): ?array {
        $cutoff = date(self::SQL_DATETIME_FORMAT, time() - ($windowMin * 60));
        $sqlFb = "SELECT `id`, `owner`, `body_text` FROM {$quotedTable} "
            . 'WHERE `mailbox_id` = :mbid AND `from_email` = :from AND `subject` = :subj '
            . "AND (`message_id` IS NULL OR `message_id` = '') AND `received_at` >= :cutoff "
            . 'AND `special_access` = 1 ORDER BY `id` DESC LIMIT 5';
        $stmtFb = $this->pdo->prepare($sqlFb);
        $stmtFb->execute([':mbid' => $mailboxId, ':from' => $fromEmail, ':subj' => $subject, ':cutoff' => $cutoff]);
        $expectedHash = hash('sha256', trim($bodyText));
        while ($rowFb = $stmtFb->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($rowFb) && hash('sha256', trim((string) ($rowFb['body_text'] ?? ''))) === $expectedHash) {
                return ['id' => (int) $rowFb['id'], 'owner' => (int) $rowFb['owner']];
            }
        }

        return null;
    }

    /**
     * @param array<string>|null $filterEmails
     */
    private function prepareActiveUsersStatement(string $quotedTable, ?array $filterEmails): ?\PDOStatement
    {
        if ($filterEmails === null) {
            $sql = "SELECT `id`, `email` FROM {$quotedTable} "
                . "WHERE `status` = 'active' AND `special_access` = 1 LIMIT 5000";
            $stmt = $this->pdo->query($sql);

            return $stmt !== false ? $stmt : null;
        }

        $cleanEmails = array_values(array_unique(array_filter(
            array_map($this->normalizeEmail(...), $filterEmails),
            static fn(string $email): bool => $email !== ''
        )));
        $stmt = null;
        if ($cleanEmails !== []) {
            $placeholders = implode(', ', array_fill(0, count($cleanEmails), '?'));
            $sql = "SELECT `id`, `email` FROM {$quotedTable} "
                . "WHERE `status` = 'active' AND `special_access` = 1 AND LOWER(`email`) IN ({$placeholders})";
            $prepared = $this->pdo->prepare($sql);
            if ($prepared !== false) {
                $prepared->execute($cleanEmails);
                $stmt = $prepared;
            }
        }

        return $stmt;
    }

    private function normalizeEmail(string $value): string
    {
        if (preg_match('/<([^>]+)>/', $value, $m) === 1) {
            $value = $m[1];
        }

        return strtolower(trim($value));
    }
}
