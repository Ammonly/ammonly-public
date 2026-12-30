<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Folder\WebmailFolderCacheManagerInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailMessageCacheManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderStatusDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailMailboxSettingsRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client\ImapConcurrentStatusProber;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\ImapProtocolDriver;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailMailboxSettingsRepository;
use Exception;
use PDO;

/** Webmail High-Scale Lightweight Synchronization Service (CONDSTORE / UIDNEXT / Concurrent Multi-Mailbox Probing). */
final readonly class WebmailSyncService
{
    private string $tablePrefix;
    private ImapConcurrentStatusProber $concurrentProber;
    private WebmailMailboxSettingsRepositoryInterface $settingsRepo;

    public function __construct(
        private PDO $pdo, private MailRepositoryInterface $mailRepo,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry, ?string $tablePrefix = null,
        private ?WebmailOAuth2TokenService $oauthTokenService = null,
        private ?WebmailFolderCacheManagerInterface $folderCache = null,
        private ?WebmailMessageCacheManager $messageCache = null,
        ?ImapConcurrentStatusProber $concurrentProber = null,
        ?WebmailMailboxSettingsRepositoryInterface $settingsRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver(AppTier::from('workspace')))->resolvePrefix();
        $this->concurrentProber = $concurrentProber ?? new ImapConcurrentStatusProber();
        $this->settingsRepo = $settingsRepo ?? new SqlWebmailMailboxSettingsRepository($this->pdo, $this->tablePrefix);
    }

    /** @return array{hasChanged: bool, unseenCount: int, highestModseq: ?int, uidNext: ?int, error: ?string} */
    public function checkMailboxChanges(UserMailbox $mailbox): array
    {
        try {
            $server = $this->mailRepo->findMailServerById($mailbox->mailServerId);
            $driver = $this->driverRegistry->getDriver($mailbox->protocolType);
            $driver->connect($this->prepareAuthenticatedMailbox($mailbox, $server), $server);
            try {
                $status = $driver->getFolderStatus($mailbox->folderInbox);
            } finally {
                $driver->disconnect();
            }
            $hasChanged = $this->hasMailboxStateChanged($mailbox, $status);
            $this->settingsRepo->updateMailboxSyncCheckpoint(
                $mailbox->id, $status->highestModseq, $status->uidNext, $status->uidValidity
            );
            $this->syncCachesAfterStatusProbe($mailbox, $status, $hasChanged);

            return [
                'hasChanged' => $hasChanged, 'unseenCount' => $status->unseenMessages,
                'highestModseq' => $status->highestModseq, 'uidNext' => $status->uidNext, 'error' => null,
            ];
        } catch (Exception $e) {
            $this->markSyncError($mailbox->id, $e->getMessage());
            return [
                'hasChanged' => false, 'unseenCount' => 0,
                'highestModseq' => null, 'uidNext' => null, 'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param array<UserMailbox> $mailboxes
     * @return array{
     *     has_new: bool, new_count: int, total_unseen: int, badge_text: string,
     *     mailbox_counts: array<mixed>, messages: array<mixed>
     * }
     */
    public function syncMailboxes(array $mailboxes, bool $force = false): array
    {
        $activeList = array_values(array_filter($mailboxes, static fn(UserMailbox $m): bool => $m->isActive));
        $resultsByIndex = $this->executeBatchSync($activeList, $force);

        $newMessages = [];
        $mailboxCounts = [];
        $defaultMailboxUnseen = null;
        foreach ($activeList as $idx => $mailbox) {
            $mailboxResult = $resultsByIndex[$idx];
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

        return [
            'has_new' => $newMessages !== [], 'new_count' => count($newMessages),
            'total_unseen' => $badgeTotal, 'badge_text' => $badgeTotal > 99 ? '99+' : (string) $badgeTotal,
            'mailbox_counts' => $mailboxCounts, 'messages' => $newMessages,
        ];
    }

    /**
     * @param list<UserMailbox> $activeList
     * @return array<int, array{unseen: int, messages: array<int, array<string, mixed>>}>
     */
    private function executeBatchSync(array $activeList, bool $force): array
    {
        $results = [];
        $serverMemo = [];
        $concurrentItems = [];
        $preparedByIdx = [];

        foreach ($activeList as $idx => $mailbox) {
            if ($this->isSyncThrottled($mailbox, $force)) {
                $results[$idx] = ['unseen' => $this->extractCachedInboxUnseen($mailbox), 'messages' => []];
                continue;
            }
            try {
                if (!array_key_exists($mailbox->mailServerId, $serverMemo)) {
                    $serverMemo[$mailbox->mailServerId] = $this->mailRepo->findMailServerById($mailbox->mailServerId);
                }
                $server = $serverMemo[$mailbox->mailServerId];
                $driver = $this->driverRegistry->getDriver($mailbox->protocolType);
                $authMailbox = $this->prepareAuthenticatedMailbox($mailbox, $server);
                $preparedByIdx[$idx] = ['driver' => $driver, 'authMailbox' => $authMailbox, 'server' => $server];
                if ($driver instanceof ImapProtocolDriver) {
                    $concurrentItems[] = ['key' => $idx, 'mailbox' => $authMailbox, 'server' => $server];
                }
            } catch (Exception $e) {
                $this->markSyncError($mailbox->id, $e->getMessage());
                $results[$idx] = ['unseen' => $this->extractCachedInboxUnseen($mailbox), 'messages' => []];
            }
        }

        $probed = count($concurrentItems) >= 2 ? $this->concurrentProber->probeBatch($concurrentItems) : [];
        foreach ($preparedByIdx as $idx => $ctx) {
            $mailbox = $activeList[$idx];
            $results[$idx] = isset($probed[$idx])
                ? $this->finalizeConcurrentProbe($mailbox, $ctx, $probed[$idx])
                : $this->syncPreparedMailbox($mailbox, $ctx['driver'], $ctx['authMailbox'], $ctx['server']);
        }

        return $results;
    }

    /**
     * @param array{driver: MailProtocolDriverInterface, authMailbox: UserMailbox, server: ?MailServer} $ctx
     * @param array{status: ?MailFolderStatusDto, error: ?string}                                       $probe
     * @return array{unseen: int, messages: array<int, array<string, mixed>>}
     */
    private function finalizeConcurrentProbe(UserMailbox $mailbox, array $ctx, array $probe): array
    {
        $status = $probe['status'];
        if ($status === null) {
            $this->markSyncError($mailbox->id, (string) ($probe['error'] ?? 'Connection error'));
            return ['unseen' => $this->extractCachedInboxUnseen($mailbox), 'messages' => []];
        }

        $messages = [];
        if ($this->hasNewMessages($mailbox, $status)) {
            try {
                $prevUidNext = ($mailbox->uidValidity !== null && $status->uidValidity !== null
                    && $status->uidValidity !== $mailbox->uidValidity) ? 1 : $mailbox->uidNext;
                $ctx['driver']->connect($ctx['authMailbox'], $ctx['server']);
                try {
                    $messages = $this->fetchNewMessageHeaders($ctx['driver'], $mailbox, $prevUidNext);
                } finally {
                    $ctx['driver']->disconnect();
                }
            } catch (Exception $e) {
                $this->markSyncError($mailbox->id, $e->getMessage());
                return ['unseen' => $this->extractCachedInboxUnseen($mailbox), 'messages' => []];
            }
        }

        $this->persistStatusOutcome($mailbox, $status);

        return ['unseen' => $status->unseenMessages, 'messages' => $messages];
    }

    /** @return array{unseen: int, messages: array<int, array<string, mixed>>} */
    private function syncPreparedMailbox(
        UserMailbox $mailbox,
        MailProtocolDriverInterface $driver,
        UserMailbox $activeMailbox,
        ?MailServer $server,
    ): array {
        try {
            $driver->connect($activeMailbox, $server);
            try {
                $status = $driver->getFolderStatus($mailbox->folderInbox);
                $prevUidNext = ($mailbox->uidValidity !== null && $status->uidValidity !== null
                    && $status->uidValidity !== $mailbox->uidValidity) ? 1 : $mailbox->uidNext;
                $messages = $this->hasNewMessages($mailbox, $status)
                    ? $this->fetchNewMessageHeaders($driver, $mailbox, $prevUidNext)
                    : [];
            } finally {
                $driver->disconnect();
            }

            $this->persistStatusOutcome($mailbox, $status);

            return ['unseen' => $status->unseenMessages, 'messages' => $messages];
        } catch (Exception $e) {
            $this->markSyncError($mailbox->id, $e->getMessage());
            return ['unseen' => $this->extractCachedInboxUnseen($mailbox), 'messages' => []];
        }
    }

    private function persistStatusOutcome(UserMailbox $mailbox, MailFolderStatusDto $status): void
    {
        $hasChanged = $this->hasMailboxStateChanged($mailbox, $status);
        $this->settingsRepo->updateMailboxSyncCheckpoint(
            $mailbox->id, $status->highestModseq, $status->uidNext, $status->uidValidity
        );
        $this->syncCachesAfterStatusProbe($mailbox, $status, $hasChanged);
    }

    private function hasMailboxStateChanged(UserMailbox $mailbox, MailFolderStatusDto $status): bool
    {
        $modseqChanged = $status->highestModseq !== null
            && ($mailbox->highestModseq === null || $status->highestModseq !== $mailbox->highestModseq);
        $uidNextChanged = $status->uidNext !== null
            && ($mailbox->uidNext === null || $status->uidNext !== $mailbox->uidNext);
        $validityChanged = $status->uidValidity !== null && $mailbox->uidValidity !== null
            && $status->uidValidity !== $mailbox->uidValidity;
        $unseenFallbackChanged = $status->highestModseq === null && $mailbox->lastSyncAt !== null
            && !empty($mailbox->cachedFolders) && $status->unseenMessages !== $this->extractCachedInboxUnseen($mailbox);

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
        if ($mailbox->uidValidity !== null && $status->uidValidity !== null
            && $status->uidValidity !== $mailbox->uidValidity
        ) {
            return $status->unseenMessages > 0;
        }

        return $mailbox->uidNext !== null && $status->uidNext > $mailbox->uidNext;
    }

    /**
     * @return array<int, array{
     *     uid: string, subject: string, from_name: string, from_email: string,
     *     date: string, mailbox_id: int, mailbox_email: string
     * }>
     */
    private function fetchNewMessageHeaders(
        MailProtocolDriverInterface $driver,
        UserMailbox $mailbox,
        ?int $previousUidNext,
    ): array {
        $criteria = new MailSearchCriteriaDto($mailbox->folderInbox, isUnreadOnly: true, sortDirection: 'desc');
        $fetchResult = $driver->fetchMessages($mailbox->folderInbox, $criteria, 1, 10);

        $messages = [];
        foreach ($fetchResult['messages'] as $msg) {
            if ($previousUidNext !== null && (int) $msg->uid < $previousUidNext) {
                continue;
            }
            $messages[] = [
                'uid' => (string) $msg->uid,
                'subject' => $msg->subject !== '' ? $msg->subject : '(No subject)',
                'from_name' => $msg->fromName !== '' ? $msg->fromName : $msg->fromEmail,
                'from_email' => $msg->fromEmail, 'date' => $msg->date,
                'mailbox_id' => $mailbox->id, 'mailbox_email' => $mailbox->email,
            ];
        }

        return $messages;
    }

    private function markSyncError(int $mailboxId, string $error): void
    {
        $status = str_contains(strtolower($error), 'auth') ? 'auth_error' : 'connection_error';
        $this->settingsRepo->updateMailboxSyncStatus($mailboxId, $status);
    }

    /** @param array<int, array<string, mixed>> $counts @return array<int, array<string, mixed>> */
    private function collectBadgeCount(UserMailbox $mailbox, int $unseen, array $counts): array
    {
        if ($mailbox->showBadge) {
            $counts[] = [
                'mailbox_id' => $mailbox->id, 'email' => $mailbox->email,
                'name' => $mailbox->name, 'unseen' => $unseen, 'is_default' => $mailbox->isDefault,
            ];
        }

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

    private function prepareAuthenticatedMailbox(UserMailbox $mailbox, ?MailServer $server): UserMailbox
    {
        if ($mailbox->isOAuth2()) {
            $tokenSvc = $this->oauthTokenService ?? new WebmailOAuth2TokenService(
                $this->encryption, null, null, $this->pdo, $this->tablePrefix
            );

            return $mailbox->withDecryptedPassword($tokenSvc->resolveAccessToken($mailbox, $server));
        }

        return $mailbox->withDecryptedPassword(
            MailboxSecretCipher::decrypt($this->encryption, $mailbox->password, $this->tablePrefix, $mailbox->id)
        );
    }
}
