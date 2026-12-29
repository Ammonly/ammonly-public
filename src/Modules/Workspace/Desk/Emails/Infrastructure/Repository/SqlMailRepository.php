<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Application\Service\RecordTimelineReadStateService;
use App\Core\Tier\{Application\Service\TierPrefixResolver, Domain\Model\AppTier};
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailQueueItem;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSmtp;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailTemplate;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use PDO;
use PDOException;

/** SQL Implementation of Mail Repository Interface (explicit columns, zero SELECT *). */
final readonly class SqlMailRepository implements MailRepositoryInterface
{
    private const MAIL_SERVER_COLUMNS = '`id`, `name`, `code`, `imap_host`, `imap_port`, `imap_encryption`, '
        . '`smtp_host`, `smtp_port`, `smtp_encryption`, `require_tls`, `allow_self_signed`, `is_public_for_users`, '
        . '`is_default`, `spf_status`, `dkim_status`, `dmarc_status`, `description`, `special_access`';
    private const array EXTENDED_SERVER_COLUMNS = [
        'sieve_enabled', 'sieve_host', 'sieve_port', 'sieve_encryption',
        'oauth_integration_id', 'password_integration_id', 'password_change_enabled',
    ];
    public const USER_MAILBOX_COLUMNS = '`id`, `name`, `email`, `from_name`, `mail_server_id`, `protocol_type`, '
        . '`username`, `password`, `smtp_host`, `smtp_port`, `smtp_encryption`, `smtp_auth_method`, '
        . '`smtp_username`, `smtp_password`, `smtp_from_email`, `smtp_from_name`, `smtp_reply_to_email`, '
        . '`folder_inbox`, `folder_sent`, `folder_drafts`, `folder_trash`, `folder_spam`, `folder_archive`, '
        . '`signature_html`, `folder_order`, `cached_folders`, `highest_modseq`, `uid_next`, `uid_validity`, '
        . '`is_shared`, `is_default`, `show_badge`, `notify_new_mail`, `sort_order`, `sync_status`, '
        . '`last_sync_at`, `status`, `special_access`, `owner`';
    private const array EXTENDED_MAILBOX_COLUMNS = [
        'auth_method', 'oauth_integration_id', 'oauth_access_token_encrypted',
        'oauth_refresh_token_encrypted', 'oauth_token_expires_at',
        'smime_cert_pem', 'smime_private_key_encrypted', 'smime_passphrase_encrypted', 'smime_sign_default',
        'require_mfa_unlock', 'pending_password_request_uuid', 'pending_password_expires_at',
    ];
    private const SMTP_COLUMNS = '`id`, `mail_server_id`, `name`, `host`, `port`, `security`, `auth_method`, '
        . '`username`, `password`, `from_email`, `from_name`, `reply_to_email`, `timeout_seconds`, `is_default`, '
        . '`special_access`';
    private const TEMPLATE_COLUMNS = '`id`, `code`, `name`, `subject`, `body_html`, `body_text`, '
        . '`smtp_id`, `language_code`, `dispatch_mode`, `description`, `status`, `special_access`';
    private const QUEUE_COLUMNS = '`id`, `template_id`, `smtp_id`, `recipient_email`, `recipient_name`, '
        . '`cc_emails`, `bcc_emails`, `subject`, `body_html`, `body_text`, `attachments_json`, '
        . '`status`, `priority`, `dispatch_mode`, `attempts_count`, `max_attempts`, `last_error`, '
        . '`scheduled_at`, `sent_at`, `created_at`';
    private const array EXTENDED_QUEUE_COLUMNS = ['headers_json'];
    private const SQL_SELECT = 'SELECT ';
    private const string TABLE_MAIL_SERVERS = 'mod_mail_servers_records';
    private const string TABLE_USER_MAILBOXES = 'mod_user_mailboxes_records';
    private const string TABLE_MAIL_QUEUE = 'mod_mail_queue_records';
    private const ZOMBIE_ERROR_MSG = 'Processing timed out. Automatically reset by zombie recovery.';

    private string $tablePrefix;
    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    { $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix(); }
    public function getTablePrefix(): string { return $this->tablePrefix; }
    public function forPrefix(string $prefix): self { return new self($this->pdo, $prefix); }
    public function forTier(AppTier $tier): self { return new self($this->pdo, $tier->prefix()); }
    /** @param array<string, mixed> $params @return array<string, mixed>|null */
    private function fetchRow(string $sql, array $params = []): ?array
    {
        if ($params === []) {
            $stmt = $this->pdo->query($sql);
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        } else {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        return is_array($row) ? $row : null;
    }

    /** @param list<string> $extended */
    private function resolveSelectColumns(
        string $rawTable, string $baseCols, array $extended, string $alias = ''
    ): string {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $available = $driver === 'mysql' ? $extended : SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $cols = $alias !== '' ? $alias . str_replace(', ', ', ' . $alias, $baseCols) : $baseCols;
        foreach ($extended as $col) {
            if ($driver === 'mysql' || isset($available[$col]) || in_array($col, $available, true)) {
                $cols .= ', ' . $alias . '`' . $col . '`';
            }
        }
        return $cols;
    }

    public function findMailServerById(int $id): ?MailServer
    {
        $rawTable = $this->tablePrefix . self::TABLE_MAIL_SERVERS;
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = $this->resolveSelectColumns($rawTable, self::MAIL_SERVER_COLUMNS, self::EXTENDED_SERVER_COLUMNS);
        $row = $this->fetchRow(
            self::SQL_SELECT . $cols . " FROM {$table} WHERE `id` = :id AND `special_access` = 1 LIMIT 1",
            [':id' => $id]
        );
        return $row !== null ? MailServer::fromRow($row) : null;
    }

    public function findDefaultMailServer(): ?MailServer
    {
        $rawTable = $this->tablePrefix . self::TABLE_MAIL_SERVERS;
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = $this->resolveSelectColumns($rawTable, self::MAIL_SERVER_COLUMNS, self::EXTENDED_SERVER_COLUMNS);
        $row = $this->fetchRow(
            self::SQL_SELECT . $cols
            . " FROM {$table} WHERE `special_access` = 1 ORDER BY `is_default` DESC, `id` ASC LIMIT 1"
        );
        return $row !== null ? MailServer::fromRow($row) : null;
    }

    public function findAllActiveServers(): array
    {
        $rawTable = $this->tablePrefix . self::TABLE_MAIL_SERVERS;
        $table = SqlIdentifierValidator::quote($rawTable);
        $cols = $this->resolveSelectColumns($rawTable, self::MAIL_SERVER_COLUMNS, self::EXTENDED_SERVER_COLUMNS);
        $stmt = $this->pdo->query(
            self::SQL_SELECT . $cols
            . " FROM {$table} WHERE `special_access` = 1 AND `is_public_for_users` = 1 "
            . 'ORDER BY `is_default` DESC, `name` ASC'
        );
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return array_map(static fn(array $r): MailServer => MailServer::fromRow($r), $rows);
    }

    public function findUserMailboxById(int $id): ?UserMailbox
    {
        $table = $this->tablePrefix . self::TABLE_USER_MAILBOXES;
        $cols = $this->resolveSelectColumns($table, self::USER_MAILBOX_COLUMNS, self::EXTENDED_MAILBOX_COLUMNS);
        $row = $this->fetchRow(
            self::SQL_SELECT . $cols
            . " FROM `{$table}` WHERE `id` = :id AND `status` = 'active' AND `special_access` = 1 LIMIT 1",
            [':id' => $id]
        );
        return $row !== null ? $this->hydrateMailboxRow($row) : null;
    }

    public function findMailboxByEmail(string $email, ?int $serverId = null): ?UserMailbox
    {
        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '') {
            return null;
        }
        $table = $this->tablePrefix . self::TABLE_USER_MAILBOXES;
        $cols = $this->resolveSelectColumns($table, self::USER_MAILBOX_COLUMNS, self::EXTENDED_MAILBOX_COLUMNS, '`m`.');
        $params = [':email' => $cleanEmail];
        $serverSql = '';
        if ($serverId !== null && $serverId > 0) {
            $serverSql = ' AND `m`.`mail_server_id` = :server_id';
            $params[':server_id'] = $serverId;
        }
        $row = $this->fetchRow(
            self::SQL_SELECT . "{$cols} FROM `{$table}` AS `m` "
            . "WHERE `m`.`email` = :email{$serverSql} AND `m`.`special_access` != 3 LIMIT 1",
            $params
        );
        return $row !== null ? $this->hydrateMailboxRow($row) : null;
    }

    /** @param array<string, mixed> $row */
    private function hydrateMailboxRow(array $row): UserMailbox
    {
        $coOwners = $this->fetchMailboxCoOwners((int) ($row['id'] ?? 0));
        $row['co_owners'] = $coOwners;
        return UserMailbox::fromRow($row, $coOwners);
    }

    /** @return array<int> */
    private function fetchMailboxCoOwners(int $mailboxId): array
    {
        $coTable = $this->tablePrefix . 'core_record_co_owners';
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $missingTable = $driver !== 'mysql' && SqlTableSchemaHelper::getTableColumns($this->pdo, $coTable) === [];
        if ($mailboxId <= 0 || $missingTable) {
            return [];
        }
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `user_id` FROM `{$coTable}` WHERE `module_name` = 'user_mailboxes' AND `record_id` = :id"
            );
            $stmt->execute([':id' => $mailboxId]);
            return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        } catch (PDOException $e) {
            error_log('[SqlMailRepository] Co-owners lookup failed: ' . $e->getMessage());
            return [];
        }
    }

    public function findSmtpById(int $id): ?MailSmtp
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_mail_smtp_records');
        $row = $this->fetchRow(
            self::SQL_SELECT . self::SMTP_COLUMNS . " FROM {$table} WHERE `id` = :id AND `special_access` = 1 LIMIT 1",
            [':id' => $id]
        );
        return $row !== null ? MailSmtp::fromRow($row) : null;
    }

    public function findDefaultSmtp(): ?MailSmtp
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_mail_smtp_records');
        $row = $this->fetchRow(
            self::SQL_SELECT . self::SMTP_COLUMNS
            . " FROM {$table} WHERE `special_access` = 1 ORDER BY `is_default` DESC, `id` ASC LIMIT 1"
        );
        return $row !== null ? MailSmtp::fromRow($row) : null;
    }

    public function findTemplateByCode(string $code, string $languageCode = 'en'): ?MailTemplate
    {
        $table = $this->tablePrefix . 'mod_mail_template_records';
        $sql = self::SQL_SELECT . self::TEMPLATE_COLUMNS . " FROM {$table}
                WHERE `code` = :code AND `status` = 'active' AND `special_access` = 1
                ORDER BY CASE WHEN `language_code` = :lang THEN 0 ELSE 1 END, `id` ASC LIMIT 1";
        $row = $this->fetchRow($sql, [':code' => $code, ':lang' => $languageCode]);
        return $row !== null ? MailTemplate::fromRow($row) : null;
    }

    public function enqueue(MailQueueItem $item): int
    {
        $table = $this->tablePrefix . self::TABLE_MAIL_QUEUE;
        $hasHdr = $item->headers !== [] && SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'headers_json');
        $hdrCol = $hasHdr ? ', `headers_json`' : '';
        $hdrVal = $hasHdr ? ', :headers_json' : '';
        $sql = "INSERT INTO {$table} (`template_id`, `smtp_id`, `recipient_email`, `recipient_name`, "
            . "`cc_emails`, `bcc_emails`, `subject`, `body_html`, `body_text`, `attachments_json`{$hdrCol}, "
            . '`status`, `priority`, `dispatch_mode`, `attempts_count`, `max_attempts`, `scheduled_at`, '
            . '`created_by`, `owner`) VALUES (:template_id, :smtp_id, :recipient_email, :recipient_name, '
            . ":cc_emails, :bcc_emails, :subject, :body_html, :body_text, :attachments_json{$hdrVal}, "
            . ':status, :priority, :dispatch_mode, :attempts_count, :max_attempts, :scheduled_at, 1, 1)';
        $params = [
            ':template_id'      => $item->templateId,
            ':smtp_id'          => $item->smtpId,
            ':recipient_email'  => $item->recipientEmail,
            ':recipient_name'   => $item->recipientName,
            ':cc_emails'        => $item->ccEmails,
            ':bcc_emails'       => $item->bccEmails,
            ':subject'          => $item->subject,
            ':body_html'        => $item->bodyHtml,
            ':body_text'        => $item->bodyText,
            ':attachments_json' => json_encode($item->attachments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':status'           => $item->status,
            ':priority'         => $item->priority,
            ':dispatch_mode'    => $item->dispatchMode,
            ':attempts_count'   => $item->attemptsCount,
            ':max_attempts'     => $item->maxAttempts,
            ':scheduled_at'     => $item->scheduledAt?->format('Y-m-d H:i:s.u'),
        ];
        if ($hasHdr) {
            $params[':headers_json'] = json_encode($item->headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $this->pdo->prepare($sql)->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    public function findPendingQueueItems(int $limit = 20): array
    {
        $table = $this->tablePrefix . self::TABLE_MAIL_QUEUE;
        $cols = $this->resolveSelectColumns($table, self::QUEUE_COLUMNS, self::EXTENDED_QUEUE_COLUMNS);
        $sql = self::SQL_SELECT . $cols . " FROM {$table}
                WHERE `status` IN ('pending', 'failed') AND `dispatch_mode` = 'automatic'
                  AND `attempts_count` < `max_attempts` AND (`scheduled_at` IS NULL OR `scheduled_at` <= NOW(6))
                ORDER BY CASE `priority` WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 ELSE 3 END ASC, `id` ASC LIMIT :limit";
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(
            static fn(array $row): MailQueueItem => MailQueueItem::fromRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []
        );
    }

    public function resetStuckToFailed(int $timeoutSeconds = 300): int
    {
        $table = $this->tablePrefix . self::TABLE_MAIL_QUEUE;
        $sql = "UPDATE {$table} SET `status` = 'failed', `last_error` = :err "
            . "WHERE `status` = 'processing' AND `updated_at` <= DATE_SUB(NOW(6), INTERVAL :timeout SECOND)";
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':timeout', $timeoutSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':err', self::ZOMBIE_ERROR_MSG);
        $stmt->execute();
        return (int) $stmt->rowCount();
    }

    public function markAsProcessing(int $id): bool
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . self::TABLE_MAIL_QUEUE);
        $sql = "UPDATE {$table} SET `status` = 'processing', `attempts_count` = `attempts_count` + 1 "
            . "WHERE `id` = :id AND `status` IN ('pending', 'failed') AND `special_access` = 1";
        $stmt = $this->pdo->prepare($sql);
        return $stmt !== false && $stmt->execute([':id' => $id]) && $stmt->rowCount() === 1;
    }

    public function markAsSent(int $id): bool
    {
        $table = $this->tablePrefix . self::TABLE_MAIL_QUEUE;
        return $this->pdo->prepare("UPDATE {$table} SET `status` = 'sent', `sent_at` = NOW(6) WHERE `id` = :id")
            ->execute([':id' => $id]);
    }

    public function markAsFailed(int $id, string $error): bool
    {
        $table = $this->tablePrefix . self::TABLE_MAIL_QUEUE;
        $sql = "UPDATE {$table} SET `status` = 'failed', `last_error` = :err WHERE `id` = :id";
        return $this->pdo->prepare($sql)->execute([':id' => $id, ':err' => mb_substr($error, 0, 2000)]);
    }

    /** {@inheritdoc} */
    public function recordOutboundEmail(array $data): int
    {
        $table = $this->tablePrefix . 'mod_emails_records';
        [$ctxMod, $ctxId, $companyId, $contactId, $ticketId] = $this->resolveOutboundContextIds($data);
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $actorId = (int) ($data['created_by'] ?? $data['owner'] ?? 1);
        $sql = "INSERT INTO `{$table}` (`subject`, `from_email`, `from_name`, `to_email`, `body_html`, "
            . "`body_text`, `message_id`, `mailbox_id`, `ticket_id`, `contact_id`, `company_id`, "
            . "`email_status`, `direction`, `received_at`, `has_attachments`, `owner`, `created_by`) VALUES ("
            . ":subject, :from_email, :from_name, :to_email, :body_html, :body_text, :message_id, "
            . ":mailbox_id, :ticket_id, :contact_id, :company_id, 'sent', 'outbound', :now, 0, :owner, :created_by)";
        $opt = static fn(mixed $v): ?string => ($v !== null && $v !== '') ? (string) $v : null;
        $this->pdo->prepare($sql)->execute([
            ':subject' => (string) ($data['subject'] ?? ''), ':from_email' => (string) ($data['from_email'] ?? ''),
            ':from_name' => $opt($data['from_name'] ?? null), ':to_email' => (string) ($data['to_email'] ?? ''),
            ':body_html' => $opt($data['body_html'] ?? null), ':body_text' => $opt($data['body_text'] ?? null),
            ':message_id' => $opt($data['message_id'] ?? null), ':mailbox_id' => (int) ($data['mailbox_id'] ?? 0),
            ':ticket_id' => $ticketId, ':contact_id' => $contactId, ':company_id' => $companyId, ':now' => $now,
            ':owner' => (int) ($data['owner'] ?? 1), ':created_by' => $actorId,
        ]);
        $insertedId = (int) $this->pdo->lastInsertId();
        if ($ticketId !== null) {
            $ticketsTable = $this->tablePrefix . 'mod_tickets_records';
            $this->pdo->prepare("UPDATE `{$ticketsTable}` SET `updated_at` = :now WHERE `id` = :tid")
                ->execute([':now' => $now, ':tid' => $ticketId]);
        }
        $this->stampOutboundRead($ctxMod, $ctxId, $ticketId, $actorId);
        return $insertedId;
    }

    /** @param array<string, mixed> $data @return array{0: string, 1: int, 2: ?int, 3: ?int, 4: ?int} */
    private function resolveOutboundContextIds(array $data): array
    {
        $ctxMod = strtolower(trim((string) ($data['context_module'] ?? '')));
        $ctxId = (int) ($data['context_record_id'] ?? 0);
        $pick = static function (array $d, string $k, string $m) use ($ctxMod, $ctxId): ?int {
            $v = (int) ($d[$k] ?? 0);
            if ($v <= 0 && $ctxMod === $m) { $v = $ctxId; }
            return $v > 0 ? $v : null;
        };
        [$coId, $ctId, $tkId] = [
            $pick($data, 'company_id', 'companies'), $pick($data, 'contact_id', 'contacts'),
            $pick($data, 'ticket_id', 'tickets'),
        ];
        if ($tkId !== null && ($coId === null || $ctId === null)) {
            $rel = $this->resolveTicketRelations($tkId, $coId, $ctId);
            [$coId, $ctId] = [$rel['company_id'], $rel['contact_id']];
        }
        return [$ctxMod, $ctxId, $coId, $ctId, $tkId];
    }
    private function stampOutboundRead(string $ctxMod, int $ctxId, ?int $ticketId, int $actorId): void
    {
        if ($actorId <= 0) { return; }
        $svc = new RecordTimelineReadStateService($this->pdo, $this->tablePrefix);
        if ($ctxMod !== '' && $ctxId > 0) { $svc->markRead($ctxMod, $ctxId, $actorId, $this->tablePrefix); }
        elseif ($ticketId !== null) { $svc->markRead('tickets', $ticketId, $actorId, $this->tablePrefix); }
    }
    /** @return array{company_id: ?int, contact_id: ?int} */
    private function resolveTicketRelations(int $ticketId, ?int $companyId, ?int $contactId): array
    {
        if ($companyId !== null && $contactId !== null) {
            return ['company_id' => $companyId, 'contact_id' => $contactId];
        }
        $ticketsTable = $this->tablePrefix . 'mod_tickets_records';
        $relTable = $this->tablePrefix . 'rel_tickets_contacts_records';
        $stmt = $this->pdo->prepare(
            "SELECT t.company_id, r.contact_id FROM `{$ticketsTable}` t "
            . "LEFT JOIN `{$relTable}` r ON r.ticket_id = t.id WHERE t.id = :tid LIMIT 1"
        );
        $stmt->execute([':tid' => $ticketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['company_id' => $companyId, 'contact_id' => $contactId];
        }
        return [
            'company_id' => $companyId ?? (!empty($row['company_id']) ? (int) $row['company_id'] : null),
            'contact_id' => $contactId ?? (!empty($row['contact_id']) ? (int) $row['contact_id'] : null),
        ];
    }
}
