<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Message;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderStatusDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use Exception;
use Yiisoft\Cache\CacheInterface;

/**
 * Webmail Message Cache Manager.
 *
 * Handles query result caching and versioned invalidation for mailbox folder message lists.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Message
 */
final readonly class WebmailMessageCacheManager
{
    public const int FAST_CACHE_WINDOW_SECONDS = 300;

    /**
     * WebmailMessageCacheManager constructor.
     *
     * @param CacheInterface|null $cache      Cache backend implementation.
     * @param string|null         $tierPrefix Optional explicit tier prefix (p_/h_/c_/s_).
     */
    public function __construct(
        private ?CacheInterface $cache = null,
        private ?string $tierPrefix = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->cache !== null;
    }

    private function resolveTierPrefix(): string
    {
        return (new TierPrefixResolver())->resolvePrefix($this->tierPrefix);
    }

    /**
     * Builds unique cache key for message list query.
     *
     * @param int                   $mailboxId Mailbox identifier.
     * @param MailSearchCriteriaDto $criteria  Search and filter criteria.
     * @param int                   $page      Page index.
     * @param int                   $perPage   Items per page.
     * @return string Unique cache key.
     */
    public function buildMessagesCacheKey(
        int $mailboxId,
        MailSearchCriteriaDto $criteria,
        int $page,
        int $perPage,
    ): string {
        $ver = $this->getMailboxCacheVersion($mailboxId);
        $criteriaHash = hash('sha256', serialize([
            $criteria->folder,
            $criteria->query,
            $criteria->from,
            $criteria->to,
            $criteria->cc,
            $criteria->subject,
            $criteria->body,
            $criteria->sinceDate,
            $criteria->beforeDate,
            $criteria->minSizeKb,
            $criteria->maxSizeKb,
            $criteria->isUnreadOnly,
            $criteria->isFlaggedOnly,
            $criteria->isAnsweredOnly,
            $criteria->hasAttachmentsOnly,
            $criteria->sortField,
            $criteria->sortDirection,
            $criteria->listMode,
        ]));

        return sprintf(
            '%swebmail_msgs_%d_v%d_%s_p%d_l%d',
            $this->resolveTierPrefix(),
            $mailboxId,
            $ver,
            $criteriaHash,
            $page,
            $perPage
        );
    }

    /**
     * Retrieves current cache invalidation version for a mailbox.
     *
     * @param int $mailboxId Mailbox identifier.
     * @return int Invalidation version integer.
     */
    public function getMailboxCacheVersion(int $mailboxId): int
    {
        if ($this->cache === null) {
            return 1;
        }

        try {
            $ver = $this->cache->psr()->get($this->resolveTierPrefix() . 'webmail_ver_' . $mailboxId);
            return is_int($ver) ? $ver : 1;
        } catch (Exception) {
            return 1;
        }
    }

    /**
     * Invalidates all cached message lists for a mailbox.
     *
     * @param int $mailboxId Mailbox identifier.
     */
    public function invalidateMailboxMessagesCache(int $mailboxId): void
    {
        if ($this->cache !== null) {
            try {
                $ver = $this->getMailboxCacheVersion($mailboxId);
                $key = $this->resolveTierPrefix() . 'webmail_ver_' . $mailboxId;
                $this->cache->psr()->set($key, $ver + 1, 86400 * 30);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }
    }

    /**
     * Retrieves cached message list payload.
     *
     * @param string $cacheKey Cache key.
     * @return array{messages: array<MailMessageSummaryDto>, total: int, is_cached: bool}|null Cached data or null.
     */
    public function getCachedMessages(string $cacheKey): ?array
    {
        if ($this->cache === null) {
            return null;
        }

        try {
            /** @var array{messages: array<MailMessageSummaryDto>, total: int, is_cached: bool}|null $data */
            $data = $this->cache->psr()->get($cacheKey);
            return is_array($data) ? $data : null;
        } catch (Exception $e) {
            error_log('WebmailMessageCacheManager: Cache read failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Stores message list payload into cache backend with 1 hour TTL.
     *
     * @param string               $cacheKey Cache key.
     * @param array<string, mixed> $payload Cached payload.
     */
    public function saveCachedMessages(string $cacheKey, array $payload): void
    {
        if ($this->cache === null) {
            return;
        }

        try {
            $this->cache->psr()->set($cacheKey, $payload, 3600);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * Builds versioned cache key for a single message detail payload.
     */
    public function buildMessageDetailCacheKey(
        int $mailboxId,
        string $folder,
        string $messageUid,
    ): string {
        $ver = $this->getMailboxCacheVersion($mailboxId);
        $hash = hash('sha256', $folder . "\0" . $messageUid);

        return sprintf('%swebmail_detail_%d_v%d_%s', $this->resolveTierPrefix(), $mailboxId, $ver, $hash);
    }

    /**
     * Retrieves cached raw MailMessageDetailDto when available.
     */
    public function getCachedMessageDetail(string $cacheKey): ?MailMessageDetailDto
    {
        if ($this->cache === null) {
            return null;
        }

        try {
            $data = $this->cache->psr()->get($cacheKey);
            return $data instanceof MailMessageDetailDto ? $data : null;
        } catch (Exception $e) {
            error_log('WebmailMessageCacheManager: Detail cache read failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Stores raw MailMessageDetailDto in short-lived cache to avoid redundant IMAP UID FETCH calls.
     */
    public function saveCachedMessageDetail(
        string $cacheKey,
        MailMessageDetailDto $detail,
        int $ttl = 300,
    ): void {
        if ($this->cache === null) {
            return;
        }

        try {
            $this->cache->psr()->set($cacheKey, $detail, $ttl);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /** @param array<string, mixed> $cached */
    public function isWithinFastCacheWindow(
        array $cached,
        int $ttlSeconds = self::FAST_CACHE_WINDOW_SECONDS
    ): bool {
        $cachedAt = $cached['cached_at'] ?? null;
        if (!is_int($cachedAt) || $cachedAt <= 0 || $ttlSeconds <= 0) {
            return false;
        }

        return (time() - $cachedAt) < $ttlSeconds;
    }

    /** @param array<string, mixed> $cached */
    public function isCachedFolderStateFresh(array $cached, MailFolderStatusDto $status): bool
    {
        $state = $cached['folder_state'] ?? null;
        $hasValidBase = is_array($state)
            && $status->uidValidity !== null
            && $status->uidNext !== null
            && ($state['uid_validity'] ?? null) === $status->uidValidity
            && ($state['uid_next'] ?? null) === $status->uidNext;
        if (!$hasValidBase) {
            return false;
        }

        $hasModseq = $status->highestModseq !== null && ($state['highest_modseq'] ?? null) !== null;

        return $hasModseq
            ? $state['highest_modseq'] === $status->highestModseq
            : (array_key_exists('total_messages', $state)
                && $state['total_messages'] === $status->totalMessages
                && ($state['unseen_messages'] ?? null) === $status->unseenMessages);
    }

    /**
     * @param array<string, mixed> $cached
     * @return array{messages: array<mixed>, total: int, is_cached: bool}
     */
    public function finalizeCachedPayload(array $cached, bool $isOfflineFallback = true): array
    {
        unset($cached['folder_state'], $cached['cached_at']);
        $cached['is_cached'] = $isOfflineFallback;

        /** @var array{messages: array<mixed>, total: int, is_cached: bool} $cached */
        return $cached;
    }
}
