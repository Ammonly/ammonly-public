<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Mail\Application\Service\Auth\MailboxSettingsManager;
use App\Modules\Mail\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Mail\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Mail\Domain\Exception\WebmailAuthException;
use App\Modules\Mail\Domain\Model\MailServer;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use InvalidArgumentException;
use PDO;
use PDOStatement;

/** Webmail Authentication and Mailbox Association Service. */
final readonly class WebmailAuthService implements WebmailAuthServiceInterface
{
    private const string MODULE_NAME = 'user_mailboxes';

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
        'auth_method', 'oauth_integration_id', 'oauth_access_token_encrypted',
        'oauth_refresh_token_encrypted', 'oauth_token_expires_at',
        'smime_cert_pem', 'smime_private_key_encrypted', 'smime_passphrase_encrypted', 'smime_sign_default',
    ];

    private string $tablePrefix;
    private MailboxSettingsManager $settingsManager;

    public function __construct(
        private PDO $pdo,
        private MailRepositoryInterface $mailRepo,
        private RecordCoOwnerRepositoryInterface $coOwnerRepo,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
        ?MailboxSettingsManager $settingsManager = null,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver(AppTier::from('crm')))->resolvePrefix();
        $this->settingsManager = $settingsManager
            ?? new MailboxSettingsManager($this->pdo, $this->tablePrefix, $this->permissionGuard, $this->encryption);
    }

    private function mailboxTable(): string
    {
        return $this->tablePrefix . 'mod_user_mailboxes_records';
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
            if ($driver === 'mysql' || in_array($col, $available, true)) {
                $cols .= ', `m`.`' . $col . '`';
            }
        }

        return 'SELECT ' . $cols . ' FROM `' . $table . '` AS `m` ';
    }

    /** @return array<UserMailbox> */
    public function getUserMailboxes(int $userId): array
    {
        $coOwnersTable = $this->tablePrefix . 'core_record_co_owners';
        $sql = $this->selectFrom()
            . 'WHERE `m`.`status` = "active" AND `m`.`special_access` = 1 AND ('
            . '`m`.`owner` = :owner_id OR `m`.`is_shared` = 1 OR EXISTS ('
            . "SELECT 1 FROM `{$coOwnersTable}` AS `co` "
            . 'WHERE `co`.`module_name` = :mod AND `co`.`record_id` = `m`.`id` AND `co`.`user_id` = :co_user_id'
            . ')) ORDER BY `m`.`sort_order` ASC, `m`.`is_default` DESC, `m`.`id` ASC';

        $stmt = $this->pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement) {
            return [];
        }
        $stmt->execute([':owner_id' => $userId, ':co_user_id' => $userId, ':mod' => self::MODULE_NAME]);

        $mailboxes = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $mboxId = (int) $row['id'];
            $mailboxes[] = UserMailbox::fromRow($row, $this->coOwnerRepo->findCoOwnerIds(self::MODULE_NAME, $mboxId));
        }

        return $this->settingsManager->resolveDefaultMailboxesForUser($mailboxes, $userId);
    }

    public function getMailboxForUser(int $mailboxId, int $userId): UserMailbox
    {
        foreach ($this->getUserMailboxes($userId) as $mbox) {
            if ($mbox->id === $mailboxId) {
                return $mbox;
            }
        }
        throw new WebmailAuthException('Access to mailbox is forbidden or mailbox does not exist.');
    }

    /** {@inheritdoc} */
    public function updateMailboxSettings(
        int $mailboxId,
        int $userId,
        array $data,
        ?PermissionContext $ctx = null,
    ): bool {
        $mailboxes = $this->getUserMailboxes($userId);
        return $this->settingsManager->updateMailboxSettings($mailboxes, $mailboxId, $userId, $data, $ctx);
    }

    /** {@inheritdoc} */
    public function reorderMailboxes(int $userId, array $mailboxIds): bool
    {
        $userMailboxes = $this->getUserMailboxes($userId);
        return $this->settingsManager->reorderMailboxes($userMailboxes, $mailboxIds);
    }

    /** {@inheritdoc} */
    public function moveMailbox(int $userId, int $mailboxId, string $direction): bool
    {
        $userMailboxes = $this->getUserMailboxes($userId);
        $newIds = $this->settingsManager->computeMovedMailboxIds($userMailboxes, $mailboxId, $direction);
        if ($newIds === null) {
            return false;
        }

        return $this->reorderMailboxes($userId, $newIds);
    }

    /** {@inheritdoc} */
    public function connectAndLinkMailbox(
        int $userId,
        string $email,
        string $password,
        int $mailServerId,
        bool $rememberCredentials = true,
        ?PermissionContext $ctx = null,
    ): UserMailbox {
        $cleanEmail = strtolower(trim($email));
        if (filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Invalid email address format.');
        }

        $server = $this->mailRepo->findMailServerById($mailServerId);
        if ($server === null) {
            throw new InvalidArgumentException(sprintf('Mail server with ID %d not found.', $mailServerId));
        }

        if (!$server->isPublicForUsers && !$this->canEditMailSmtp($ctx)) {
            throw new WebmailAuthException('Access to non-public mail server is forbidden.');
        }

        $driver = $this->driverRegistry->getDriver('imap');
        $probeMailbox = new UserMailbox(
            id: 0, name: $cleanEmail, email: $cleanEmail, fromName: $cleanEmail,
            mailServerId: $server->id, username: $cleanEmail, password: $password
        );

        $driver->connect($probeMailbox, $server);
        $driver->disconnect();

        $existing = $this->mailRepo->findMailboxByEmail($cleanEmail, $server->id);
        if ($existing !== null) {
            $boundPass = $rememberCredentials
                ? MailboxSecretCipher::encrypt($this->encryption, $password, $this->tablePrefix, $existing->id)
                : '';
            return $this->linkExistingMailbox($existing, $userId, $rememberCredentials, $boundPass);
        }

        $newId = $this->createMailboxRecord($userId, $cleanEmail, '', $server);
        if ($rememberCredentials) {
            $boundPass = MailboxSecretCipher::encrypt($this->encryption, $password, $this->tablePrefix, $newId);
            $this->updateMailboxPassword($newId, $boundPass);
        }
        return $this->getMailboxById($newId, []);
    }

    private function canEditMailSmtp(?PermissionContext $ctx): bool
    {
        if ($ctx === null || !$ctx->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canAction($ctx, 'edit', 'mail_smtp');
    }

    private function linkExistingMailbox(
        UserMailbox $existing,
        int $userId,
        bool $rememberCredentials,
        string $encryptedPass
    ): UserMailbox {
        if ($existing->owner !== $userId && !$existing->isShared) {
            throw new WebmailAuthException('Cannot link a private mailbox owned by another user.');
        }

        $isCoOwner = $this->coOwnerRepo->isCoOwner(self::MODULE_NAME, $existing->id, $userId);
        if ($existing->owner !== $userId && !$isCoOwner) {
            $this->coOwnerRepo->addCoOwner(self::MODULE_NAME, $existing->id, $userId);
        }

        $canStorePassword = $existing->owner === $userId || $existing->password === '';
        if ($rememberCredentials && $encryptedPass !== '' && $canStorePassword) {
            $this->updateMailboxPassword($existing->id, $encryptedPass);
        }

        $coOwners = $this->coOwnerRepo->findCoOwnerIds(self::MODULE_NAME, $existing->id);
        return $this->getMailboxById($existing->id, $coOwners);
    }

    /** {@inheritdoc} */
    public function reauthenticateMailbox(
        int $mailboxId,
        int $userId,
        string $newPassword,
        bool $rememberCredentials = true
    ): void {
        $mailbox = $this->mailRepo->findUserMailboxById($mailboxId);
        if ($mailbox === null) {
            throw new InvalidArgumentException(sprintf('Mailbox %d not found.', $mailboxId));
        }

        if ($mailbox->owner !== $userId && !$this->coOwnerRepo->isCoOwner(self::MODULE_NAME, $mailboxId, $userId)) {
            throw new WebmailAuthException('Access denied to mailbox.');
        }

        $server = $this->mailRepo->findMailServerById($mailbox->mailServerId);
        $driver = $this->driverRegistry->getDriver($mailbox->protocolType);

        $probeMailbox = new UserMailbox(
            id: $mailbox->id, name: $mailbox->name, email: $mailbox->email, fromName: $mailbox->fromName,
            mailServerId: $mailbox->mailServerId, username: $mailbox->username, password: $newPassword
        );

        $driver->connect($probeMailbox, $server);
        $driver->disconnect();

        $encryptedPass = $rememberCredentials
            ? MailboxSecretCipher::encrypt($this->encryption, $newPassword, $this->tablePrefix, $mailboxId)
            : '';
        $this->updateMailboxPassword($mailboxId, $encryptedPass);
    }

    /** {@inheritdoc} */
    public function unassignMailbox(int $mailboxId, int $userId): bool
    {
        $mailbox = $this->mailRepo->findUserMailboxById($mailboxId);
        if ($mailbox === null) {
            return false;
        }

        if ($this->coOwnerRepo->isCoOwner(self::MODULE_NAME, $mailboxId, $userId)) {
            $this->coOwnerRepo->removeCoOwner(self::MODULE_NAME, $mailboxId, $userId);
        }

        if ($mailbox->owner === $userId) {
            $coOwners = $this->coOwnerRepo->findCoOwnerIds(self::MODULE_NAME, $mailboxId);
            $tbl = $this->mailboxTable();
            if ($coOwners !== []) {
                $newOwner = $coOwners[0];
                $stmt = $this->pdo->prepare("UPDATE `{$tbl}` SET `owner` = :new_owner WHERE `id` = :id");
                $stmt->execute([':new_owner' => $newOwner, ':id' => $mailboxId]);
                $this->coOwnerRepo->removeCoOwner(self::MODULE_NAME, $mailboxId, $newOwner);
            } else {
                $sql = "UPDATE `{$tbl}` SET `owner` = 0, `status` = \"inactive\" WHERE `id` = :id";
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':id' => $mailboxId]);
            }
        }

        $this->settingsManager->resetOtherDefaultMailboxes([$mailbox], 0, $userId);

        return true;
    }

    /**
     * Updates synchronization status for a mailbox.
     *
     * @param int    $mailboxId Target mailbox ID.
     * @param string $status    New sync status (ok, auth_error, connection_error).
     */
    public function updateMailboxSyncStatus(int $mailboxId, string $status): void
    {
        $stmt = $this->pdo->prepare("UPDATE `{$this->mailboxTable()}` SET `sync_status` = :status WHERE `id` = :id");
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([':status' => $status, ':id' => $mailboxId]);
        }
    }

    /**
     * Updates encrypted password and resets sync status.
     */
    private function updateMailboxPassword(int $mailboxId, string $encryptedPassword): void
    {
        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->mailboxTable());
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

    private function createMailboxRecord(int $userId, string $email, string $encryptedPass, MailServer $server): int
    {
        $sql = "INSERT INTO `{$this->mailboxTable()}` (`name`, `email`, `from_name`, `mail_server_id`, "
            . '`protocol_type`, `username`, `password`, `smtp_host`, `smtp_port`, `smtp_encryption`, '
            . '`smtp_auth_method`, `smtp_username`, `smtp_password`, `folder_inbox`, `is_shared`, `sync_status`, '
            . '`status`, `special_access`, `created_by`, `owner`) VALUES (:name, :email, :from_name, :mail_server_id, '
            . '"imap", :username, :password, :smtp_host, :smtp_port, :smtp_encryption, "login", :smtp_username, '
            . ':smtp_password, "INBOX", 0, "ok", "active", 1, :created_by, :owner)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':name' => $email, ':email' => $email, ':from_name' => $email, ':mail_server_id' => $server->id,
            ':username' => $email, ':password' => $encryptedPass, ':smtp_host' => $server->smtpHost,
            ':smtp_port' => $server->smtpPort, ':smtp_encryption' => $server->smtpEncryption,
            ':smtp_username' => $email, ':smtp_password' => $encryptedPass,
            ':created_by' => $userId, ':owner' => $userId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<int> $coOwners */
    private function getMailboxById(int $id, array $coOwners): UserMailbox
    {
        $stmt = $this->pdo->prepare($this->selectFrom() . 'WHERE `m`.`id` = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new WebmailAuthException(sprintf('Failed to retrieve mailbox %d after save.', $id));
        }

        return UserMailbox::fromRow($row, $coOwners);
    }

    /** {@inheritdoc} */
    public function findAllActiveServers(): array { return $this->mailRepo->findAllActiveServers(); }

    public function findMailServerById(int $serverId): ?MailServer
    {
        return $this->mailRepo->findMailServerById($serverId);
    }

    /** {@inheritdoc} */
    public function recordOutboundEmail(array $data): void { $this->mailRepo->recordOutboundEmail($data); }
}
