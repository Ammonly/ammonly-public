<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailMailboxAccountRepositoryInterface;
use Exception;
use PDO;
use PDOStatement;

/**
 * SQL implementation for Webmail mailbox account queries, OAuth2 token persistence, and inbound polling lookups.
 */
final readonly class SqlWebmailMailboxAccountRepository implements WebmailMailboxAccountRepositoryInterface
{
    private const string MODULE_NAME = 'user_mailboxes';
    private const string TABLE_MAILBOXES = 'mod_user_mailboxes_records';

    private const string MAILBOX_COLUMNS = '`m`.`id`, `m`.`name`, `m`.`email`, `m`.`from_name`, '
        . '`m`.`mail_server_id`, `m`.`protocol_type`, `m`.`username`, `m`.`password`, `m`.`smtp_host`, '
        . '`m`.`smtp_port`, `m`.`smtp_encryption`, `m`.`smtp_auth_method`, `m`.`smtp_username`, '
        . '`m`.`smtp_password`, `m`.`smtp_from_email`, `m`.`smtp_from_name`, `m`.`smtp_reply_to_email`, '
        . '`m`.`folder_inbox`, `m`.`folder_sent`, `m`.`folder_drafts`, `m`.`folder_trash`, '
        . '`m`.`folder_spam`, `m`.`folder_archive`, `m`.`signature_html`, `m`.`folder_order`, '
        . '`m`.`highest_modseq`, `m`.`uid_next`, `m`.`uid_validity`, `m`.`is_shared`, `m`.`is_default`, '
        . '`m`.`show_badge`, `m`.`notify_new_mail`, `m`.`sort_order`, `m`.`sync_status`, `m`.`last_sync_at`, '
        . '`m`.`status`, `m`.`special_access`, `m`.`owner`, `m`.`default_for_users`, `m`.`cached_folders`';

    private const array EXTENDED_COLUMNS = [
        'auth_method',
        'oauth_integration_id',
        'oauth_access_token_encrypted',
        'oauth_refresh_token_encrypted',
        'oauth_token_expires_at',
        'smime_cert_pem',
        'smime_private_key_encrypted',
        'smime_passphrase_encrypted',
        'smime_sign_default',
        'require_mfa_unlock',
        'pending_password_request_uuid',
        'pending_password_expires_at',
    ];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function findAccessibleMailboxRows(int $userId): array
    {
        $coOwnersTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_record_co_owners');
        $sql = $this->selectFrom()
            . 'WHERE `m`.`status` = "active" AND `m`.`special_access` = 1 AND ('
            . '`m`.`owner` = :owner_id OR `m`.`is_shared` = 1 OR EXISTS ('
            . "SELECT 1 FROM {$coOwnersTable} AS `co` "
            . 'WHERE `co`.`module_name` = :mod AND `co`.`record_id` = `m`.`id` AND `co`.`user_id` = :co_user_id'
            . ')) ORDER BY `m`.`sort_order` ASC, `m`.`is_default` DESC, `m`.`id` ASC';

        $stmt = $this->pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement) {
            return [];
        }
        $stmt->execute([':owner_id' => $userId, ':co_user_id' => $userId, ':mod' => self::MODULE_NAME]);

        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function findMailboxRowById(int $mailboxId): ?array
    {
        $stmt = $this->pdo->prepare($this->selectFrom() . 'WHERE `m`.`id` = :id LIMIT 1');
        if (!$stmt instanceof PDOStatement) {
            return null;
        }
        $stmt->execute([':id' => $mailboxId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findActiveInboundMailboxes(?string $filterEmail = null): array
    {
        $table = SqlIdentifierValidator::quote($this->mailboxTable());
        $columns = SqlMailRepository::USER_MAILBOX_COLUMNS;

        try {
            if ($filterEmail !== null && trim($filterEmail) !== '') {
                $sql = "SELECT {$columns} FROM {$table} "
                    . "WHERE `status` = 'active' AND `special_access` = 1 AND `email` = :email LIMIT 1";
                $stmt = $this->pdo->prepare($sql);
                if ($stmt instanceof PDOStatement) {
                    $stmt->execute([':email' => trim($filterEmail)]);
                }
            } else {
                $sql = "SELECT {$columns} FROM {$table} "
                    . "WHERE `status` = 'active' AND `special_access` = 1 AND `is_shared` = 1 ORDER BY `id` ASC";
                $stmt = $this->pdo->query($sql);
            }
            if (!$stmt instanceof PDOStatement) {
                return [];
            }

            $mailboxes = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (is_array($row)) {
                    $mailboxes[] = UserMailbox::fromRow($row);
                }
            }
            $stmt->closeCursor();

            return $mailboxes;
        } catch (Exception $e) {
            error_log('[SqlWebmailMailboxAccountRepository] findActiveInboundMailboxes failed: ' . $e->getMessage());
            return [];
        }
    }

    public function createMailboxRecord(
        int $userId,
        string $email,
        string $encryptedPassword,
        MailServer $server,
    ): int {
        $quotedTbl = SqlIdentifierValidator::quote($this->mailboxTable());
        $sql = "INSERT INTO {$quotedTbl} (`name`, `email`, `from_name`, `mail_server_id`, "
            . '`protocol_type`, `username`, `password`, `smtp_host`, `smtp_port`, `smtp_encryption`, '
            . '`smtp_auth_method`, `smtp_username`, `smtp_password`, `folder_inbox`, `is_shared`, `sync_status`, '
            . '`status`, `special_access`, `created_by`, `owner`) VALUES (:name, :email, :from_name, :mail_server_id, '
            . '"imap", :username, :password, :smtp_host, :smtp_port, :smtp_encryption, "login", :smtp_username, '
            . ':smtp_password, "INBOX", 0, "ok", "active", 1, :created_by, :owner)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':name'           => $email,
            ':email'          => $email,
            ':from_name'      => $email,
            ':mail_server_id' => $server->id,
            ':username'       => $email,
            ':password'       => $encryptedPassword,
            ':smtp_host'      => $server->smtpHost,
            ':smtp_port'      => $server->smtpPort,
            ':smtp_encryption' => $server->smtpEncryption,
            ':smtp_username'  => $email,
            ':smtp_password'  => $encryptedPassword,
            ':created_by'     => $userId,
            ':owner'          => $userId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function updateMailboxCredentials(int $mailboxId, string $encryptedPassword): void
    {
        $table = SqlIdentifierValidator::quote($this->mailboxTable());
        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET `password` = :pwd, "
            . '`smtp_password` = CASE WHEN `smtp_username` IS NULL OR `smtp_username` = `username` '
            . "THEN :smtp_pwd ELSE `smtp_password` END, `sync_status` = 'ok' WHERE `id` = :id"
        );
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([
                ':pwd'      => $encryptedPassword,
                ':smtp_pwd' => $encryptedPassword,
                ':id'       => $mailboxId,
            ]);
        }
    }

    public function reassignOrDeactivateMailbox(int $mailboxId, ?int $newOwnerId): void
    {
        $quotedTbl = SqlIdentifierValidator::quote($this->mailboxTable());
        if ($newOwnerId !== null) {
            $stmt = $this->pdo->prepare("UPDATE {$quotedTbl} SET `owner` = :new_owner WHERE `id` = :id");
            $stmt->execute([':new_owner' => $newOwnerId, ':id' => $mailboxId]);
            return;
        }

        $stmt = $this->pdo->prepare("UPDATE {$quotedTbl} SET `owner` = 0, `status` = \"inactive\" WHERE `id` = :id");
        $stmt->execute([':id' => $mailboxId]);
    }

    public function saveOAuthTokens(
        int $mailboxId,
        string $encryptedAccess,
        ?string $encryptedRefresh,
        string $expiresAt,
        ?int $ownerUserId = null,
        ?int $integrationId = null,
    ): bool {
        $table = SqlIdentifierValidator::quote($this->mailboxTable());
        if ($ownerUserId !== null && $integrationId !== null) {
            $sql = "UPDATE {$table} SET `auth_method` = 'oauth2', `oauth_integration_id` = :int_id, "
                . '`oauth_access_token_encrypted` = :acc, '
                . '`oauth_refresh_token_encrypted` = COALESCE(:ref, `oauth_refresh_token_encrypted`), '
                . "`oauth_token_expires_at` = :exp, `sync_status` = 'ok' "
                . 'WHERE `id` = :id AND `owner` = :owner_id AND `special_access` = 1';
            $stmt = $this->pdo->prepare($sql);
            if (!$stmt instanceof PDOStatement) {
                throw new WebmailAuthException('Failed to prepare mailbox OAuth 2.0 token update.');
            }
            $stmt->execute([
                ':int_id'   => $integrationId,
                ':acc'      => $encryptedAccess,
                ':ref'      => $encryptedRefresh,
                ':exp'      => $expiresAt,
                ':id'       => $mailboxId,
                ':owner_id' => $ownerUserId,
            ]);

            return $stmt->rowCount() > 0;
        }

        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET `oauth_access_token_encrypted` = :acc, "
            . '`oauth_refresh_token_encrypted` = :ref, `oauth_token_expires_at` = :exp, '
            . "`sync_status` = 'ok' WHERE `id` = :id"
        );
        if (!$stmt instanceof PDOStatement) {
            return false;
        }

        return $stmt->execute([
            ':acc' => $encryptedAccess,
            ':ref' => $encryptedRefresh,
            ':exp' => $expiresAt,
            ':id'  => $mailboxId,
        ]);
    }

    private function mailboxTable(): string
    {
        return $this->tablePrefix . self::TABLE_MAILBOXES;
    }

    private function selectFrom(): string
    {
        $table = $this->mailboxTable();
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $available = $driver === 'mysql'
            ? self::EXTENDED_COLUMNS
            : SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $cols = self::MAILBOX_COLUMNS;
        foreach (self::EXTENDED_COLUMNS as $col) {
            if ($driver === 'mysql' || isset($available[$col]) || in_array($col, $available, true)) {
                $cols .= ', `m`.`' . $col . '`';
            }
        }

        return 'SELECT ' . $cols . ' FROM ' . SqlIdentifierValidator::quote($table) . ' AS `m` ';
    }
}
