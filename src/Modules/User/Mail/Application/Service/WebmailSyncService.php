<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Mail\Application\Service\Folder\WebmailFolderCacheManagerInterface;
use App\Modules\Mail\Application\Service\Message\WebmailMessageCacheManager;
use App\Modules\Mail\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Mail\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Mail\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Domain\Model\MailFolderStatusDto;
use App\Modules\Mail\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use PDO;
use Exception;

/**
 * Webmail High-Scale Lightweight Synchronization Service (CONDSTORE / UIDNEXT).
 */
final readonly class WebmailSyncService
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private MailRepositoryInterface $mailRepo,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
        ?string $tablePrefix = null,
        private ?\App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService $oauthTokenService = null,
        private ?WebmailFolderCacheManagerInterface $folderCache = null,
        private ?WebmailMessageCacheManager $messageCache = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver(AppTier::from('crm')))->resolvePrefix();
    }

    /**
     * Executes ultra-lightweight change detection query for a mailbox inbox folder.
     *
     * @param UserMailbox $mailbox Target mailbox.
     * @return array{hasChanged: bool, unseenCount: int, highestModseq: ?int, uidNext: ?int, error: ?string}
     */
    public function checkMailboxChanges(UserMailbox $mailbox): array
    {
        try {
            $server = $this->mailRepo->findMailServerById($mailbox->mailServerId);
            $driver = $this->driverRegistry->getDriver($mailbox->protocolType);
            $activeMailbox = $this->prepareAuthenticatedMailbox($mailbox, $server);

            $driver->connect($activeMailbox, $server);
            $status = $driver->getFolderStatus($mailbox->folderInbox);
            $driver->disconnect();

            $hasChanged = $this->hasMailboxStateChanged($mailbox, $status);
            $this->updateMailboxSyncState(
                $mailbox->id, $status->highestModseq, $status->uidNext, $status->uidValidity
            );
            $this->syncCachesAfterStatusProbe($mailbox, $status, $hasChanged);

            return [
                'hasChanged'    => $hasChanged,
                'unseenCount'   => $status->unseenMessages,
                'highestModseq' => $status->highestModseq,
                'uidNext'       => $status->uidNext,
                'error'         => null,
            ];
        } catch (Exception $e) {
            $this->markSyncError($mailbox->id, $e->getMessage());
            return [
                'hasChanged'    => false,
                'unseenCount'   => 0,
                'highestModseq' => null,
                'uidNext'       => null,
                'error'         => $e->getMessage(),
            ];
        }
    }

    /**
     * Synchronizes mailboxes and retrieves newly arrived unread messages for notifications.
     *
     * @param array<UserMailbox> $mailboxes Active user mailboxes.
     * @return array{
     *     has_new: bool, new_count: int, total_unseen: int, badge_text: string,
     *     mailbox_counts: array<array{mailbox_id: int, email: string, name: string, unseen: int}>,
     *     messages: array<array{
     *         uid: string, subject: string, from_name: string, from_email: string,
     *         date: string, mailbox_id: int, mailbox_email: string
     *     }>
     * }
     */
    public function syncMailboxes(array $mailboxes, bool $force = false): array
    {
        $newMessages = [];
        $mailboxCounts = [];
        $defaultMailboxUnseen = null;

        foreach ($mailboxes as $mailbox) {
            if (!$mailbox->isActive) {
                continue;
            }

            $mailboxResult = $this->syncSingleMailbox($mailbox, $force);
            $mailboxCounts = $this->collectBadgeCount($mailbox, $mailboxResult['unseen'], $mailboxCounts);

            if ($mailbox->showBadge && $mailbox->isDefault && $defaultMailboxUnseen === null) {
                $defaultMailboxUnseen = $mailboxResult['unseen'];
            }

            $newMessages = $this->collectNewMessages($mailbox, $mailboxResult['messages'], $newMessages);
        }

        if ($defaultMailboxUnseen === null && $mailboxCounts !== []) {
            $defaultMailboxUnseen = (int) $mailboxCounts[0]['unseen'];
        }

        $badgeTotal = $defaultMailboxUnseen ?? 0;
        $badgeText = $badgeTotal > 99 ? '99+' : (string) $badgeTotal;

        return [
            'has_new'        => $newMessages !== [],
            'new_count'      => count($newMessages),
            'total_unseen'   => $badgeTotal,
            'badge_text'     => $badgeText,
            'mailbox_counts' => $mailboxCounts,
            'messages'       => $newMessages,
        ];
    }

    /**
     * @return array{
     *     unseen: int,
     *     messages: array<int, array{
     *         uid: string, subject: string, from_name: string, from_email: string,
     *         date: string, mailbox_id: int, mailbox_email: string
     *     }>
     * }
     */
    private function syncSingleMailbox(UserMailbox $mailbox, bool $force): array
    {
        if ($this->isSyncThrottled($mailbox, $force)) {
            return [
                'unseen'   => $this->extractCachedInboxUnseen($mailbox),
                'messages' => [],
            ];
        }

        try {
            $server = $this->mailRepo->findMailServerById($mailbox->mailServerId);
            $driver = $this->driverRegistry->getDriver($mailbox->protocolType);
            $activeMailbox = $this->prepareAuthenticatedMailbox($mailbox, $server);

            $driver->connect($activeMailbox, $server);
            $status = $driver->getFolderStatus($mailbox->folderInbox);
            $prevUidNext = ($mailbox->uidValidity !== null
                && $status->uidValidity !== null
                && $status->uidValidity !== $mailbox->uidValidity)
                ? 1
                : $mailbox->uidNext;
            $messages = $this->hasNewMessages($mailbox, $status)
                ? $this->fetchNewMessageHeaders($driver, $mailbox, $prevUidNext)
                : [];
            $driver->disconnect();

            $hasChanged = $this->hasMailboxStateChanged($mailbox, $status);
            $this->updateMailboxSyncState(
                $mailbox->id, $status->highestModseq, $status->uidNext, $status->uidValidity
            );
            $this->syncCachesAfterStatusProbe($mailbox, $status, $hasChanged);

            return ['unseen' => $status->unseenMessages, 'messages' => $messages];
        } catch (Exception $e) {
            $this->markSyncError($mailbox->id, $e->getMessage());
            return ['unseen' => $this->extractCachedInboxUnseen($mailbox), 'messages' => []];
        }
    }

    private function hasMailboxStateChanged(UserMailbox $mailbox, MailFolderStatusDto $status): bool
    {
        $modseqChanged = $status->highestModseq !== null
            && ($mailbox->highestModseq === null || $status->highestModseq !== $mailbox->highestModseq);
        $uidNextChanged = $status->uidNext !== null
            && ($mailbox->uidNext === null || $status->uidNext !== $mailbox->uidNext);
        $validityChanged = $status->uidValidity !== null
            && $mailbox->uidValidity !== null
            && $status->uidValidity !== $mailbox->uidValidity;
        $unseenFallbackChanged = $status->highestModseq === null
            && $mailbox->lastSyncAt !== null
            && !empty($mailbox->cachedFolders)
            && $status->unseenMessages !== $this->extractCachedInboxUnseen($mailbox);

        return $modseqChanged || $uidNextChanged || $validityChanged || $unseenFallbackChanged;
    }

    private function syncCachesAfterStatusProbe(
        UserMailbox $mailbox,
        MailFolderStatusDto $status,
        bool $hasChanged,
    ): void {
        $this->folderCache?->setFolderUnseenCount($mailbox->id, $mailbox->folderInbox, $status->unseenMessages);
        if ($hasChanged) {
            $this->messageCache?->invalidateMailboxMessagesCache($mailbox->id);
        }
    }

    private function extractCachedInboxUnseen(UserMailbox $mailbox): int
    {
        if (empty($mailbox->cachedFolders) || !is_array($mailbox->cachedFolders)) {
            return 0;
        }
        foreach ($mailbox->cachedFolders as $folder) {
            $folderKey = is_array($folder) ? (string) ($folder['path'] ?? $folder['name'] ?? '') : '';
            if (strcasecmp($folderKey, $mailbox->folderInbox) === 0) {
                return (int) ($folder['unseenMessages'] ?? 0);
            }
        }

        return 0;
    }

    private function isSyncThrottled(UserMailbox $mailbox, bool $force): bool
    {
        if ($force || $mailbox->syncStatus !== 'ok' || $mailbox->lastSyncAt === null) {
            return false;
        }

        return (time() - (int) strtotime($mailbox->lastSyncAt)) < 15;
    }

    private function hasNewMessages(UserMailbox $mailbox, MailFolderStatusDto $status): bool
    {
        if ($status->uidNext === null) {
            return false;
        }
        if (
            $mailbox->uidValidity !== null
            && $status->uidValidity !== null
            && $status->uidValidity !== $mailbox->uidValidity
        ) {
            return $status->unseenMessages > 0;
        }

        return $mailbox->uidNext !== null && $status->uidNext > $mailbox->uidNext;
    }

    /**
     * Fetches headers of newly arrived unread messages exceeding previous UIDNEXT watermark.
     *
     * @return array<int, array{
     *     uid: string,
     *     subject: string,
     *     from_name: string,
     *     from_email: string,
     *     date: string,
     *     mailbox_id: int,
     *     mailbox_email: string
     * }>
     */
    private function fetchNewMessageHeaders(
        MailProtocolDriverInterface $driver,
        UserMailbox $mailbox,
        ?int $previousUidNext
    ): array {
        $criteria = new MailSearchCriteriaDto(
            folder: $mailbox->folderInbox,
            isUnreadOnly: true,
            sortDirection: 'desc'
        );
        $fetchResult = $driver->fetchMessages($mailbox->folderInbox, $criteria, 1, 10);

        $messages = [];
        foreach ($fetchResult['messages'] as $msg) {
            if ($previousUidNext !== null && (int) $msg->uid < $previousUidNext) {
                continue;
            }

            $messages[] = [
                'uid'           => (string) $msg->uid,
                'subject'       => $msg->subject !== '' ? $msg->subject : '(No subject)',
                'from_name'     => $msg->fromName !== '' ? $msg->fromName : $msg->fromEmail,
                'from_email'    => $msg->fromEmail,
                'date'          => $msg->date,
                'mailbox_id'    => $mailbox->id,
                'mailbox_email' => $mailbox->email,
            ];
        }

        return $messages;
    }

    /**
     * Updates synchronization metadata timestamps and sequence identifiers in database.
     */
    private function updateMailboxSyncState(
        int $mailboxId,
        ?int $highestModseq,
        ?int $uidNext,
        ?int $uidValidity
    ): void {
        $quotedTbl = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_user_mailboxes_records');
        $sql = "UPDATE {$quotedTbl} SET `highest_modseq` = :modseq, `uid_next` = :uid_next, "
            . '`uid_validity` = :validity, `sync_status` = "ok", `last_sync_at` = CURRENT_TIMESTAMP(6) '
            . 'WHERE `id` = :id';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':modseq'   => $highestModseq,
            ':uid_next' => $uidNext,
            ':validity' => $uidValidity,
            ':id'       => $mailboxId,
        ]);
    }

    /** Records sync error status. */
    private function markSyncError(int $mailboxId, string $error): void
    {
        $status = str_contains(strtolower($error), 'auth') ? 'auth_error' : 'connection_error';
        $quotedTbl = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_user_mailboxes_records');
        $stmt = $this->pdo->prepare("UPDATE {$quotedTbl} SET `sync_status` = :status WHERE `id` = :id");
        $stmt->execute([':status' => $status, ':id' => $mailboxId]);
    }

    /**
     * @param array<int, array<string, mixed>> $counts
     * @return array<int, array<string, mixed>>
     */
    private function collectBadgeCount(UserMailbox $mailbox, int $unseen, array $counts): array
    {
        if (!$mailbox->showBadge) {
            return $counts;
        }

        $counts[] = [
            'mailbox_id' => $mailbox->id,
            'email'      => $mailbox->email,
            'name'       => $mailbox->name,
            'unseen'     => $unseen,
            'is_default' => $mailbox->isDefault,
        ];

        return $counts;
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param array<int, array<string, mixed>> $accumulator
     * @return array<int, array<string, mixed>>
     */
    private function collectNewMessages(UserMailbox $mailbox, array $messages, array $accumulator): array
    {
        return $mailbox->notifyNewMail ? array_merge($accumulator, $messages) : $accumulator;
    }

    private function prepareAuthenticatedMailbox(
        UserMailbox $mailbox,
        ?\App\Modules\Mail\Domain\Model\MailServer $server
    ): UserMailbox {
        if ($mailbox->isOAuth2()) {
            $tokenSvc = $this->oauthTokenService
                ?? new \App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService(
                    $this->encryption, null, null, $this->pdo, $this->tablePrefix
                );
            return $mailbox->withDecryptedPassword($tokenSvc->resolveAccessToken($mailbox, $server));
        }

        $plainPass = MailboxSecretCipher::decrypt(
            $this->encryption, $mailbox->password, $this->tablePrefix, $mailbox->id
        );

        return $mailbox->withDecryptedPassword($plainPass);
    }
}
