<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Connection\WebmailConnectionManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Connection\WebmailConnectionManagerInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailMessageCacheManager;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailMessageDetailReader;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailMessageMutationService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailThreadGroupingService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailTrustedSenderService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailHtmlSanitizerInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverRegistryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\WebmailMessageServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderStatusDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMimePartDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use Exception;
use Yiisoft\Cache\CacheInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService;

/**
 * Webmail Message Operations Application Service.
 */
readonly class WebmailMessageService implements WebmailMessageServiceInterface
{
    public const string TRUSTED_IMAGES_CACHE_PREFIX = WebmailTrustedSenderService::TRUSTED_IMAGES_CACHE_PREFIX;
    public const int TRUSTED_IMAGES_CACHE_TTL = WebmailTrustedSenderService::TRUSTED_IMAGES_CACHE_TTL;
    public const array PUBLIC_FREEMAIL_DOMAINS = WebmailTrustedSenderService::PUBLIC_FREEMAIL_DOMAINS;

    private WebmailTrustedSenderService $trustedSenderService;
    private WebmailMessageCacheManager $cacheManager;
    private WebmailCircuitBreakerService $circuitBreaker;
    private WebmailConnectionManagerInterface $connectionManager;
    private WebmailMessageMutationService $mutationService;
    private WebmailMessageDetailReader $detailReader;
    private WebmailThreadGroupingService $threadGroupingService;

    public function __construct(
        private MailRepositoryInterface $mailRepo,
        private RecordCoOwnerRepositoryInterface $coOwnerRepo,
        private EncryptionServiceInterface $encryption,
        private MailProtocolDriverRegistryInterface $driverRegistry,
        private MailHtmlSanitizerInterface $sanitizer,
        private ?MailDateFormatService $dateFormatService = null,
        private ?SqlUserRepository $userRepository = null,
        private ?CacheInterface $cache = null,
        ?WebmailTrustedSenderService $trustedSenderService = null,
        ?WebmailMessageCacheManager $cacheManager = null,
        ?WebmailCircuitBreakerService $circuitBreaker = null,
        ?WebmailConnectionManagerInterface $connManager = null,
        ?WebmailMessageMutationService $mutationService = null,
        ?WebmailMessageDetailReader $detailReader = null,
        ?WebmailThreadGroupingService $threadGroupingService = null,
        private ?WebmailOAuth2TokenService $oauthTokenService = null,
        private ?\App\Modules\Workspace\Desk\Emails\Application\Service\Security\SmimeCryptoService $smimeCrypto = null,
    ) {
        $this->trustedSenderService = $trustedSenderService ?? new WebmailTrustedSenderService($this->cache);
        $this->cacheManager         = $cacheManager ?? new WebmailMessageCacheManager($this->cache);
        $this->circuitBreaker       = $circuitBreaker ?? new WebmailCircuitBreakerService($this->cache);
        $this->connectionManager    = $connManager ?? new WebmailConnectionManager(
            $this->mailRepo, $this->encryption, $this->driverRegistry, $this->oauthTokenService
        );
        $this->mutationService      = $mutationService ?? new WebmailMessageMutationService(
            $this->connectionManager, $this->cacheManager, $this->mailRepo, $this->coOwnerRepo
        );
        $this->detailReader         = $detailReader ?? new WebmailMessageDetailReader(
            $this->connectionManager, $this->mutationService, $this->trustedSenderService,
            $this->sanitizer, $this->dateFormatService, $this->userRepository,
            $this->cacheManager, $this->encryption, $this->smimeCrypto
        );
        $this->threadGroupingService = $threadGroupingService ?? new WebmailThreadGroupingService();
    }

    /** {@inheritdoc} */
    public function fetchMessages(
        int $mailboxId, int $userId, MailSearchCriteriaDto $criteria,
        int $page = 1, int $perPage = 25, bool $forceRefresh = false
    ): array {
        $mailbox = $this->assertMailboxAccess($mailboxId, $userId);
        $cacheKey = $this->cacheManager->buildMessagesCacheKey($mailboxId, $criteria, $page, $perPage);
        $cached = $this->cacheManager->getCachedMessages($cacheKey);
        $fastHit = $this->resolveImmediateCachedPayload($mailboxId, $cached, $forceRefresh);
        if ($fastHit !== null) {
            return $this->attachResolvedFolderUnseen($mailboxId, $criteria, $page, $perPage, $fastHit, $cached);
        }

        try {
            $driver = $this->connectDriver($mailbox);
            try {
                $status = ($cached !== null && $this->cacheManager->isEnabled())
                    ? $this->tryProbeFolderStatus($driver, $criteria->folder)
                    : null;
                if ($cached !== null && $status !== null
                    && $this->cacheManager->isCachedFolderStateFresh($cached, $status)
                ) {
                    $cached['cached_at'] = time();
                    $this->cacheManager->saveCachedMessages($cacheKey, $cached);
                    $payload = $this->cacheManager->finalizeCachedPayload($cached, false);
                } else {
                    $payload = $this->fetchLiveMessagesPayload($driver, $userId, $criteria, $page, $perPage, $status);
                    $this->cacheManager->saveCachedMessages($cacheKey, $payload);
                    unset($payload['folder_state'], $payload['cached_at']);
                }
                $this->circuitBreaker->recordSuccess($mailboxId);
            } finally {
                $driver->disconnect();
            }
        } catch (Exception $e) {
            $this->circuitBreaker->recordFailure($mailboxId, $e->getMessage());
            if ($cached === null) {
                throw $e;
            }
            $payload = $this->cacheManager->finalizeCachedPayload($cached, true);
            return $this->attachResolvedFolderUnseen($mailboxId, $criteria, $page, $perPage, $payload, $cached);
        }

        return $this->attachResolvedFolderUnseen(
            $mailboxId, $criteria, $page, $perPage, $payload, $cached, $status ?? null
        );
    }

    /**
     * @param array<string, mixed>|null $cached
     * @return array{messages: array<mixed>, total: int, is_cached: bool}|null
     */
    private function resolveImmediateCachedPayload(int $mailboxId, ?array $cached, bool $forceRefresh): ?array
    {
        if ($cached === null) {
            return null;
        }
        if (!$this->circuitBreaker->isAvailable($mailboxId)) {
            return $this->cacheManager->finalizeCachedPayload($cached, true);
        }
        return (!$forceRefresh && $this->cacheManager->isWithinFastCacheWindow($cached))
            ? $this->cacheManager->finalizeCachedPayload($cached, false)
            : null;
    }

    /** @param array<string, mixed> $payload @param array<string, mixed>|null $cached @return array<string, mixed> */
    private function attachResolvedFolderUnseen(
        int $mailboxId, MailSearchCriteriaDto $criteria, int $page, int $perPage,
        array $payload, ?array $cached = null, ?MailFolderStatusDto $status = null,
    ): array {
        $hasQuickFilter = $criteria->isUnreadOnly || $criteria->isFlaggedOnly
            || $criteria->hasAttachmentsOnly || ($criteria->query ?? '') !== '';
        if ($hasQuickFilter || $criteria->hasAdvancedFilters()) {
            $payload['folder_unseen'] = null;
            return $payload;
        }
        $unseen = $status?->unseenMessages;
        if ($unseen === null && strtolower($criteria->listMode) === 'list'
            && $page === 1 && (int) ($payload['total'] ?? 0) <= $perPage
        ) {
            $msgs = is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
            $unseen = count(array_filter($msgs, static fn($m): bool => is_object($m) && !($m->isSeen ?? true)));
        }
        $cachedUnseen = is_array($cached['folder_state'] ?? null)
            ? ($cached['folder_state']['unseen_messages'] ?? null)
            : null;
        $unseen ??= is_int($cachedUnseen) ? $cachedUnseen : null;
        if ($unseen !== null) {
            $this->mutationService->syncFolderUnseenCount($mailboxId, $criteria->folder, $unseen);
        }
        $payload['folder_unseen'] = $unseen;
        return $payload;
    }

    private function tryProbeFolderStatus(
        MailProtocolDriverInterface $driver,
        string $folder
    ): ?MailFolderStatusDto {
        try {
            return $driver->getFolderStatus($folder);
        } catch (Exception $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    /**
     * @return array{
     *     messages: array<mixed>, total: int, is_cached: bool, cached_at: int, folder_state: array<string, ?int>
     * }
     */
    private function fetchLiveMessagesPayload(
        MailProtocolDriverInterface $driver, int $userId, MailSearchCriteriaDto $criteria,
        int $page, int $perPage, ?MailFolderStatusDto $status,
    ): array {
        $result = $driver->fetchMessages($criteria->folder, $criteria, $page, $perPage);
        $selectStatus = ($status === null
            && $driver instanceof \App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\ImapProtocolDriver)
            ? $driver->getSelectedFolderStatus($criteria->folder)
            : null;
        $stateSource = $status ?? $selectStatus;
        $timezone = $this->detailReader->resolveUserTimezone($userId);
        $dateFormat = $this->dateFormatService ?? new MailDateFormatService();
        $enriched = [];
        foreach ($result['messages'] as $msg) {
            $enriched[] = $dateFormat->enrichSummary($msg, $timezone);
        }
        $unseenSnapshot = $status?->unseenMessages;
        $isUnfiltered = !$criteria->isUnreadOnly && !$criteria->isFlaggedOnly
            && !$criteria->hasAttachmentsOnly && ($criteria->query ?? '') === '' && !$criteria->hasAdvancedFilters();
        if ($unseenSnapshot === null && $isUnfiltered && $page === 1 && $result['total'] <= $perPage) {
            $unseenSnapshot = count(array_filter($enriched, static fn($m): bool => !$m->isSeen));
        }
        if (strtolower($criteria->listMode) === 'threads') {
            $enriched = $this->threadGroupingService->groupIntoThreads($enriched);
        }

        return [
            'messages'     => $enriched,
            'total'        => $result['total'],
            'is_cached'    => false,
            'cached_at'    => time(),
            'folder_state' => [
                'uid_validity'    => $stateSource?->uidValidity,
                'uid_next'        => $stateSource?->uidNext,
                'highest_modseq'  => $stateSource?->highestModseq,
                'total_messages'  => $status !== null ? $status->totalMessages : $result['total'],
                'unseen_messages' => $unseenSnapshot,
            ],
        ];
    }

    /** @return array<string> */
    public function getAllFolderUids(
        int $mailboxId,
        int $userId,
        string $folder,
        ?MailSearchCriteriaDto $criteria = null
    ): array {
        $criteria ??= new MailSearchCriteriaDto(folder: $folder);
        $driver = $this->connectDriver($this->assertMailboxAccess($mailboxId, $userId));
        try {
            $result = $driver->fetchMessages($folder, $criteria, 1, 10000);
            return array_map(static fn($msg): string => $msg->uid, $result['messages']);
        } finally {
            $driver->disconnect();
        }
    }

    public function getMessageDetail(
        int $mailboxId, int $userId, string $folder, string $messageUid,
        bool $markAsSeen = true, bool $allowRemoteImages = false, ?string $charsetOverride = null
    ): MailMessageDetailDto {
        return $this->detailReader->getMessageDetail(
            $mailboxId, $userId, $folder, $messageUid, $markAsSeen, $allowRemoteImages, $charsetOverride
        );
    }

    public function getMimePart(
        int $mailboxId, int $userId, string $folder, string $messageUid, string $partId
    ): MailMimePartDto {
        return $this->detailReader->getMimePart($mailboxId, $userId, $folder, $messageUid, $partId);
    }

    public function getRawMessageSource(int $mailboxId, int $userId, string $folder, string $messageUid): string
    {
        return $this->detailReader->getRawMessageSource($mailboxId, $userId, $folder, $messageUid);
    }

    /** @param array<string> $uids @param array<string> $flags */
    public function setFlags(
        int $mailboxId, int $userId, string $folder, array $uids, array $flags, bool $add = true
    ): void {
        $this->mutationService->setFlags($mailboxId, $userId, $folder, $uids, $flags, $add);
    }

    /** @param array<string> $uids */
    public function toggleKeyword(
        int $mailboxId, int $userId, string $folder, array $uids, string $keyword, bool $add = true
    ): void {
        $this->mutationService->toggleKeyword($mailboxId, $userId, $folder, $uids, $keyword, $add);
    }

    /** @param array<string> $uids */
    public function moveMessages(
        int $mailboxId, int $userId, string $sourceFolder, string $targetFolder, array $uids
    ): void {
        $this->mutationService->moveMessages($mailboxId, $userId, $sourceFolder, $targetFolder, $uids);
    }

    /** @param array<string> $uids */
    public function copyMessages(
        int $mailboxId, int $userId, string $sourceFolder, string $targetFolder, array $uids
    ): void {
        $this->mutationService->copyMessages($mailboxId, $userId, $sourceFolder, $targetFolder, $uids);
    }

    /** @param array<string> $uids */
    public function moveMessagesCrossMailbox(
        int $sourceMailboxId, int $targetMailboxId, int $userId, string $sourceFolder, string $targetFolder, array $uids
    ): void {
        $this->mutationService->moveMessagesCrossMailbox(
            $sourceMailboxId, $targetMailboxId, $userId, $sourceFolder, $targetFolder, $uids
        );
    }

    /** @param array<string> $uids */
    public function deleteMessages(int $mailboxId, int $userId, string $folder, array $uids): void
    {
        $this->mutationService->deleteMessages($mailboxId, $userId, $folder, $uids);
    }

    public function markFolderAsRead(int $mailboxId, int $userId, string $folder): int
    {
        return $this->mutationService->markFolderAsRead($mailboxId, $userId, $folder);
    }

    public function compactFolder(int $mailboxId, int $userId, string $folder): void
    {
        $this->mutationService->compactFolder($mailboxId, $userId, $folder);
    }

    public function emptyFolder(int $mailboxId, int $userId, string $folder): int
    {
        return $this->mutationService->emptyFolder($mailboxId, $userId, $folder);
    }

    /** @param array<string> $flags */
    public function importRawMessage(
        int $mailboxId, int $userId, string $folder, string $rawEml, array $flags = ['\\Seen']
    ): ?string {
        return $this->mutationService->importRawMessage($mailboxId, $userId, $folder, $rawEml, $flags);
    }

    private function assertMailboxAccess(int $mailboxId, int $userId): UserMailbox
    {
        return $this->mutationService->assertMailboxAccess($mailboxId, $userId);
    }

    private function connectDriver(UserMailbox $mailbox): MailProtocolDriverInterface
    {
        return $this->connectionManager->connectDriver($mailbox);
    }

    public function invalidateMailboxMessagesCache(int $mailboxId): void
    {
        $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
    }

    public function normalizeSenderEmail(string $rawEmail): string
    {
        return $this->trustedSenderService->normalizeSenderEmail($rawEmail);
    }

    public function extractDomainFromEmail(string $email): string
    {
        return $this->trustedSenderService->extractDomainFromEmail($email);
    }

    public function isSenderImagesTrusted(int $userId, string $cleanEmail, ?string $senderIp = null): bool
    {
        return $this->trustedSenderService->isSenderImagesTrusted($userId, $cleanEmail, $senderIp);
    }

    public function forgetTrustedSenderImages(int $userId, string $cleanEmail): void
    {
        $this->trustedSenderService->forgetTrustedSenderImages($userId, $cleanEmail);
    }

    public function trustSenderImages(
        int $userId,
        string $cleanEmail,
        int $ttl = self::TRUSTED_IMAGES_CACHE_TTL,
        ?int $mailboxId = null,
        ?string $messageUid = null,
        ?string $senderIp = null,
    ): void {
        $this->trustedSenderService->trustSenderImages(
            $userId, $cleanEmail, $ttl, $mailboxId, $messageUid, $senderIp
        );
    }

    /** @param array<string, mixed> $security */
    public function promoteScanThreatsToReputation(
        array $security, string $cleanEmail, ?string $senderIp, int $actorUserId, int $mailboxId, string $messageUid
    ): void {
        $this->trustedSenderService->promoteScanThreatsToReputation(
            $security, $cleanEmail, $senderIp, $actorUserId, $mailboxId, $messageUid
        );
    }
}
