<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Folder;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailFolderCacheRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailFolderCacheRepository;
use Exception;
use PDO;
use Yiisoft\Cache\CacheInterface;

/**
 * Webmail folder persistence and caching manager.
 *
 * Handles database record synchronization, JSON serialization/deserialization,
 * and memory cache lifecycle for client mailbox folder trees across tiers (`t1_`, `t2_`, `t3_`).
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Folder
 */
final readonly class WebmailFolderCacheManager implements WebmailFolderCacheManagerInterface
{
    private WebmailFolderCacheRepositoryInterface $folderCacheRepo;

    /**
     * @param PDO                                        $pdo             Database connection.
     * @param CacheInterface|null                        $cache           Optional cache implementation.
     * @param string|null                                $tierPrefix      Optional explicit tier prefix (t1_/t2_/t3_).
     * @param WebmailFolderCacheRepositoryInterface|null $folderCacheRepo Optional folder cache repository.
     */
    public function __construct(
        PDO $pdo,
        private ?CacheInterface $cache = null,
        private ?string $tierPrefix = null,
        ?WebmailFolderCacheRepositoryInterface $folderCacheRepo = null,
    ) {
        $this->folderCacheRepo = $folderCacheRepo ?? new SqlWebmailFolderCacheRepository($pdo, $this->tierPrefix);
    }

    private function folderCacheKey(int $mailboxId): string
    {
        $prefix = (new TierPrefixResolver())->resolvePrefix($this->tierPrefix);

        return $prefix . 'webmail_folders_' . $mailboxId;
    }

    /**
     * Saves folder tree hierarchy into database row and cache backend.
     *
     * @param array<MailFolderDto> $folders
     */
    public function saveCachedAccountFolders(int $mailboxId, array $folders): void
    {
        $serialized = [];
        foreach ($folders as $folder) {
            $serialized[] = $folder->toArray();
        }

        try {
            $json = json_encode($serialized, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->folderCacheRepo->writeCachedFoldersJson($mailboxId, $json);
        } catch (Exception $e) {
            error_log('[WebmailFolderCacheManager] saveCachedAccountFolders notice: ' . $e->getMessage());
        }

        $this->storeFoldersInMemoryCache($mailboxId, $folders, true);
    }

    /**
     * Retrieves cached folder hierarchy from memory cache or database.
     *
     * @return array<MailFolderDto>|null
     */
    public function getCachedAccountFolders(int $mailboxId): ?array
    {
        return $this->getFoldersFromMemoryCache($mailboxId) ?? $this->getFoldersFromDatabaseCache($mailboxId);
    }

    /**
     * @return array<MailFolderDto>|null
     */
    private function getFoldersFromMemoryCache(int $mailboxId): ?array
    {
        if ($this->cache === null) {
            return null;
        }

        try {
            /** @var array<MailFolderDto>|null $cached */
            $cached = $this->cache->psr()->get($this->folderCacheKey($mailboxId));
            return (is_array($cached) && $cached !== []) ? $cached : null;
        } catch (Exception $e) {
            error_log('[WebmailFolderCacheManager] Memory cache read failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @return array<MailFolderDto>|null
     */
    private function getFoldersFromDatabaseCache(int $mailboxId): ?array
    {
        $folders = null;
        try {
            $rawJson = $this->folderCacheRepo->readCachedFoldersJson($mailboxId);
            $folders = $rawJson !== null ? $this->parseFoldersJson($rawJson) : null;
            if ($folders !== null) {
                $this->storeFoldersInMemoryCache($mailboxId, $folders);
            }
        } catch (Exception $e) {
            error_log('[WebmailFolderCacheManager] Database cache read failed: ' . $e->getMessage());
        }

        return $folders;
    }

    /**
     * @return array<MailFolderDto>|null
     */
    private function parseFoldersJson(string $json): ?array
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            return null;
        }

        $folders = [];
        foreach ($data as $folderData) {
            if (is_array($folderData)) {
                $folders[] = MailFolderDto::fromArray($folderData);
            }
        }

        return $folders;
    }

    /**
     * @param array<MailFolderDto> $folders
     */
    private function storeFoldersInMemoryCache(int $mailboxId, array $folders, bool $allowEmpty = false): void
    {
        if ($this->cache !== null && ($allowEmpty || $folders !== [])) {
            try {
                $this->cache->psr()->set($this->folderCacheKey($mailboxId), $folders, 86400);
            } catch (Exception $e) {
                error_log('[WebmailFolderCacheManager] storeFoldersInMemoryCache notice: ' . $e->getMessage());
            }
        }
    }

    /**
     * Updates configurable special folders mapping for a specific mailbox.
     *
     * @param array<string, ?string> $mapping
     */
    public function updateSpecialFoldersMapping(int $mailboxId, array $mapping): void
    {
        $this->folderCacheRepo->updateSpecialFoldersMapping($mailboxId, $mapping);
    }

    /**
     * Updates folder order array in database and invalidates folder cache.
     *
     * @param array<string> $folderOrder
     */
    public function updateFolderOrder(int $mailboxId, array $folderOrder): void
    {
        $orderJson = (string) json_encode(array_values(array_unique($folderOrder)));
        $this->folderCacheRepo->updateFolderOrderJson($mailboxId, $orderJson);
        $this->deleteFoldersFromMemoryCache($mailboxId);
    }

    /**
     * Updates the cached unseen message counter for a specific folder path in memory and database.
     */
    public function setFolderUnseenCount(int $mailboxId, string $folderPath, int $unseenCount): void
    {
        $cached = $this->getCachedAccountFolders($mailboxId);
        if ($cached === null || $cached === []) {
            return;
        }
        $changed = false;
        $updated = $this->updateNodesUnseenRecursive($cached, $folderPath, max(0, $unseenCount), $changed, false);
        if ($changed) {
            $this->saveCachedAccountFolders($mailboxId, $updated);
        }
    }

    /**
     * Adjusts the cached unseen message counter by a signed delta without wiping `cached_folders`.
     */
    public function adjustFolderUnseenDelta(int $mailboxId, string $folderPath, int $delta): void
    {
        if ($delta === 0) {
            return;
        }
        $cached = $this->getCachedAccountFolders($mailboxId);
        if ($cached === null || $cached === []) {
            return;
        }
        $changed = false;
        $updated = $this->updateNodesUnseenRecursive($cached, $folderPath, $delta, $changed, true);
        if ($changed) {
            $this->saveCachedAccountFolders($mailboxId, $updated);
        }
    }

    /**
     * Invalidates cached folder hierarchy for a mailbox in memory and database.
     */
    public function invalidateCachedAccountFolders(int $mailboxId): void
    {
        $this->deleteFoldersFromMemoryCache($mailboxId);
        try {
            $this->folderCacheRepo->writeCachedFoldersJson($mailboxId, null);
        } catch (Exception $e) {
            error_log('[WebmailFolderCacheManager] invalidate db cache notice: ' . $e->getMessage());
        }
    }

    private function deleteFoldersFromMemoryCache(int $mailboxId): void
    {
        if ($this->cache !== null) {
            try {
                $this->cache->psr()->delete($this->folderCacheKey($mailboxId));
            } catch (Exception $e) {
                error_log('[WebmailFolderCacheManager] cache delete notice: ' . $e->getMessage());
            }
        }
    }

    /**
     * @param array<MailFolderDto> $nodes
     * @return array<MailFolderDto>
     */
    private function updateNodesUnseenRecursive(
        array $nodes,
        string $targetPath,
        int $valueOrDelta,
        bool &$changed,
        bool $isDelta = false,
    ): array {
        $result = [];
        foreach ($nodes as $node) {
            $children = $node->hasChildren()
                ? $this->updateNodesUnseenRecursive($node->children, $targetPath, $valueOrDelta, $changed, $isDelta)
                : $node->children;
            $isMatch = strcasecmp($node->path, $targetPath) === 0;
            $targetUnseen = $isDelta ? ($node->unseenMessages + $valueOrDelta) : $valueOrDelta;
            $nextUnseen = $isMatch ? max(0, $targetUnseen) : $node->unseenMessages;
            if ($isMatch && $node->unseenMessages !== $nextUnseen) {
                $changed = true;
            }
            $result[] = ($isMatch || $children !== $node->children)
                ? new MailFolderDto(
                    $node->id,
                    $node->name,
                    $node->path,
                    $node->delimiter,
                    $node->attributes,
                    $node->specialUse,
                    $node->totalMessages,
                    $nextUnseen,
                    $node->uidNext,
                    $node->uidValidity,
                    $node->highestModseq,
                    $children
                )
                : $node;
        }

        return $result;
    }
}
