<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\MailboxSettingsManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailMailboxAccountRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlSmimeRecipientCertificateRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailMailboxAccountRepository;
use InvalidArgumentException;
use PDO;

/** Webmail Authentication and Mailbox Association Service. */
final readonly class WebmailAuthService implements WebmailAuthServiceInterface
{
    private const string MODULE_NAME = 'user_mailboxes';

    private string $tablePrefix;
    private MailboxSettingsManager $settingsManager;
    private WebmailMailboxAccountRepositoryInterface $accountRepo;

    public function __construct(
        private PDO $pdo,
        private MailRepositoryInterface $mailRepo,
        private RecordCoOwnerRepositoryInterface $coOwnerRepo,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
        ?MailboxSettingsManager $settingsManager = null,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
        ?WebmailMailboxAccountRepositoryInterface $accountRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver(AppTier::from('workspace')))->resolvePrefix();
        $this->settingsManager = $settingsManager
            ?? new MailboxSettingsManager($this->pdo, $this->tablePrefix, $this->permissionGuard, $this->encryption);
        $this->accountRepo = $accountRepo ?? new SqlWebmailMailboxAccountRepository($this->pdo, $this->tablePrefix);
    }

    /** @return array<UserMailbox> */
    public function getUserMailboxes(int $userId): array
    {
        $rows = $this->accountRepo->findAccessibleMailboxRows($userId);
        $mailboxes = [];
        foreach ($rows as $row) {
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
        $saved = $this->settingsManager->updateMailboxSettings(
            $this->getUserMailboxes($userId),
            $mailboxId,
            $userId,
            $data,
            $ctx
        );
        $recipientPem = trim((string) ($data['smime_recipient_cert_pem'] ?? ''));
        if ($saved && $recipientPem !== '') {
            $rcptEmail = trim((string) ($data['smime_recipient_email'] ?? ''));
            (new SqlSmimeRecipientCertificateRepository($this->pdo, $this->tablePrefix))
                ->storeCertificate($userId, $recipientPem, $rcptEmail !== '' ? $rcptEmail : null);
        }

        return $saved;
    }

    /** {@inheritdoc} */
    public function reorderMailboxes(int $userId, array $mailboxIds): bool
    {
        return $this->settingsManager->reorderMailboxes($this->getUserMailboxes($userId), $mailboxIds);
    }

    /** {@inheritdoc} */
    public function moveMailbox(int $userId, int $mailboxId, string $direction): bool
    {
        $newIds = $this->settingsManager->computeMovedMailboxIds(
            $this->getUserMailboxes($userId),
            $mailboxId,
            $direction
        );

        return $newIds !== null && $this->reorderMailboxes($userId, $newIds);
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
            id: 0,
            name: $cleanEmail,
            email: $cleanEmail,
            fromName: $cleanEmail,
            mailServerId: $server->id,
            username: $cleanEmail,
            password: $password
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

        $newId = $this->accountRepo->createMailboxRecord($userId, $cleanEmail, '', $server);
        if ($rememberCredentials) {
            $boundPass = MailboxSecretCipher::encrypt($this->encryption, $password, $this->tablePrefix, $newId);
            $this->accountRepo->updateMailboxCredentials($newId, $boundPass);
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
        string $encryptedPass,
    ): UserMailbox {
        if ($existing->owner !== $userId && !$existing->isShared) {
            throw new WebmailAuthException('Cannot link a private mailbox owned by another user.');
        }

        if ($existing->owner !== $userId && !$this->coOwnerRepo->isCoOwner(self::MODULE_NAME, $existing->id, $userId)) {
            $this->coOwnerRepo->addCoOwner(self::MODULE_NAME, $existing->id, $userId);
        }

        $canStorePassword = $existing->owner === $userId || $existing->password === '';
        if ($rememberCredentials && $encryptedPass !== '' && $canStorePassword) {
            $this->accountRepo->updateMailboxCredentials($existing->id, $encryptedPass);
        }

        $coOwners = $this->coOwnerRepo->findCoOwnerIds(self::MODULE_NAME, $existing->id);

        return $this->getMailboxById($existing->id, $coOwners);
    }

    /** {@inheritdoc} */
    public function reauthenticateMailbox(
        int $mailboxId,
        int $userId,
        string $newPassword,
        bool $rememberCredentials = true,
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
            id: $mailbox->id,
            name: $mailbox->name,
            email: $mailbox->email,
            fromName: $mailbox->fromName,
            mailServerId: $mailbox->mailServerId,
            username: $mailbox->username,
            password: $newPassword
        );
        $driver->connect($probeMailbox, $server);
        $driver->disconnect();

        $encryptedPass = $rememberCredentials
            ? MailboxSecretCipher::encrypt($this->encryption, $newPassword, $this->tablePrefix, $mailboxId)
            : '';
        $this->accountRepo->updateMailboxCredentials($mailboxId, $encryptedPass);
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
            if ($coOwners !== []) {
                $newOwner = $coOwners[0];
                $this->accountRepo->reassignOrDeactivateMailbox($mailboxId, $newOwner);
                $this->coOwnerRepo->removeCoOwner(self::MODULE_NAME, $mailboxId, $newOwner);
            } else {
                $this->accountRepo->reassignOrDeactivateMailbox($mailboxId, null);
            }
        }

        $this->settingsManager->resetOtherDefaultMailboxes([$mailbox], 0, $userId);

        return true;
    }

    /**
     * Updates synchronization status for a mailbox (`ok`, `auth_error`, `connection_error`).
     */
    public function updateMailboxSyncStatus(int $mailboxId, string $status): void
    {
        $this->settingsManager->updateMailboxSyncStatus($mailboxId, $status);
    }

    /** @param array<int> $coOwners */
    private function getMailboxById(int $id, array $coOwners): UserMailbox
    {
        $row = $this->accountRepo->findMailboxRowById($id);
        if ($row === null) {
            throw new WebmailAuthException(sprintf('Failed to retrieve mailbox %d after save.', $id));
        }

        return UserMailbox::fromRow($row, $coOwners);
    }

    /** {@inheritdoc} */
    public function findAllActiveServers(): array
    {
        return $this->mailRepo->findAllActiveServers();
    }

    public function findMailServerById(int $serverId): ?MailServer
    {
        return $this->mailRepo->findMailServerById($serverId);
    }

    /** {@inheritdoc} */
    public function recordOutboundEmail(array $data): void
    {
        $this->mailRepo->recordOutboundEmail($data);
    }
}
