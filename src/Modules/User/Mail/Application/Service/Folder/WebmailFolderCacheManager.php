<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Folder;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Domain\Model\MailFolderDto;
use PDO;
use Exception;
use Yiisoft\Cache\CacheInterface;

/**
 * Webmail folder persistence and caching manager.
 *
 * Handles database record synchronization, JSON serialization/deserialization,
 * and memory cache lifecycle for client mailbox folder trees.
 *
 * @package App\Modules\Mail\Application\Service\Folder
 */
final class WebmailFolderCacheManager implements WebmailFolderCacheManagerInterface
{
    /** @var array<string, bool> */
    private static array $verifiedTables = [];

    /**
     * WebmailFolderCacheManager constructor.
     *
     * @param PDO                 $pdo        Database connection.
     * @param CacheInterface|null $cache      Optional cache implementation.
     * @param string|null         $tierPrefix Optional explicit tier prefix (p_/h_/c_/s_).
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?CacheInterface $cache = null,
        private readonly ?string $tierPrefix = null
    ) {
    }

    private function resolveTierPrefix(): string
    {
        return (new TierPrefixResolver())->resolvePrefix($this->tierPrefix);
    }

    private function folderCacheKey(int $mailboxId): string
    {
        return $this->resolveTierPrefix() . 'webmail_folders_' . $mailboxId;
    }

    /**
     * Saves folder tree hierarchy into database row and cache backend.
     *
     * @param int                  $mailboxId Mailbox primary key.
     * @param array<MailFolderDto> $folders   Folder hierarchy.
     */
    public function saveCachedAccountFolders(int $mailboxId, array $folders): void
    {
        $serialized = [];
        foreach ($folders as $folder) {
            $serialized[] = $folder->toArray();
        }

        try {
            $json = json_encode($serialized, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $tbl = $this->resolveMailboxesTable();
            if ($tbl !== null) {
                $quotedTbl = SqlIdentifierValidator::quote($tbl);
                $sql = "UPDATE {$quotedTbl} SET `cached_folders` = :folders WHERE `id` = :id";
                $stmt = $this->pdo->prepare($sql);
                if ($stmt !== false) {
                    $stmt->execute([
                        ':folders' => $json,
                        ':id'      => $mailboxId,
                    ]);
                }
            }
        } catch (Exception $e) {
            error_log('[WebmailFolderCacheManager] saveCachedAccountFolders notice: ' . $e->getMessage());
        }

        if ($this->cache !== null) {
            try {
                $this->cache->psr()->set($this->folderCacheKey($mailboxId), $folders, 86400);
            } catch (Exception $e) {
                error_log('[WebmailFolderCacheManager] memory cache write notice: ' . $e->getMessage());
            }
        }
    }

    /**
     * Retrieves cached folder hierarchy from memory cache or database.
     *
     * @param int $mailboxId Mailbox primary key.
     * @return array<MailFolderDto>|null Cached folder tree or null if none.
     */
    public function getCachedAccountFolders(int $mailboxId): ?array
    {
        $cached = $this->getFoldersFromMemoryCache($mailboxId);
        if ($cached !== null) {
            return $cached;
        }

        return $this->getFoldersFromDatabaseCache($mailboxId);
    }

    /**
     * Retrieves cached folders from PSR memory cache.
     *
     * @param int $mailboxId Mailbox ID.
     * @return array<MailFolderDto>|null Cached folders or null.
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
     * Retrieves cached folders from database and syncs to memory cache.
     *
     * @param int $mailboxId Mailbox ID.
     * @return array<MailFolderDto>|null Cached folders or null.
     */
    private function getFoldersFromDatabaseCache(int $mailboxId): ?array
    {
        $folders = null;
        try {
            $tbl = $this->resolveMailboxesTable();
            $sql = $tbl !== null
                ? ('SELECT `cached_folders` FROM ' . SqlIdentifierValidator::quote($tbl) . ' WHERE `id` = :id')
                : null;
            $stmt = $sql !== null ? $this->pdo->prepare($sql) : false;
            if ($stmt !== false) {
                $stmt->execute([':id' => $mailboxId]);
                $val = $stmt->fetchColumn();
                $folders = is_string($val) && $val !== '' ? $this->parseFoldersJson($val) : null;
                if ($folders !== null) {
                    $this->storeFoldersInMemoryCache($mailboxId, $folders);
                }
            }
        } catch (Exception $e) {
            error_log('[WebmailFolderCacheManager] Database cache read failed: ' . $e->getMessage());
        }

        return $folders;
    }

    /**
     * Decodes and maps JSON string to MailFolderDto list.
     *
     * @param string $json JSON encoded folder records.
     * @return array<MailFolderDto>|null List of folder DTOs or null on invalid format.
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
     * Stores folder array in memory cache.
     *
     * @param int $mailboxId Mailbox ID.
     * @param array<MailFolderDto> $folders Folder DTOs.
     */
    private function storeFoldersInMemoryCache(int $mailboxId, array $folders): void
    {
        if ($this->cache !== null && $folders !== []) {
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
     * @param int                    $mailboxId Mailbox primary key.
     * @param array<string, ?string> $mapping   Folder mappings ['sent' => '...', 'trash' => '...'].
     */
    public function updateSpecialFoldersMapping(int $mailboxId, array $mapping): void
    {
        $tbl = $this->resolveMailboxesTable();
        if ($tbl === null) {
            return;
        }
        $quotedTbl = SqlIdentifierValidator::quote($tbl);
        $sql = "UPDATE {$quotedTbl} SET "
            . '`folder_inbox` = :inbox, `folder_sent` = :sent, `folder_drafts` = :drafts, '
            . '`folder_trash` = :trash, `folder_spam` = :spam, `folder_archive` = :archive '
            . 'WHERE `id` = :id';

        $resolveMapping = static fn(?string $val): ?string => isset($val) && $val !== '' ? (string) $val : null;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':inbox'   => (string) ($mapping['inbox'] ?? 'INBOX'),
            ':sent'    => $resolveMapping($mapping['sent'] ?? null),
            ':drafts'  => $resolveMapping($mapping['drafts'] ?? null),
            ':trash'   => $resolveMapping($mapping['trash'] ?? null),
            ':spam'    => $resolveMapping($mapping['spam'] ?? null),
            ':archive' => $resolveMapping($mapping['archive'] ?? null),
            ':id'      => $mailboxId,
        ]);
    }

    /**
     * Updates folder order array in database.
     *
     * @param int $mailboxId Mailbox primary key.
     * @param array<string> $folderOrder Ordered folder paths.
     */
    public function updateFolderOrder(int $mailboxId, array $folderOrder): void
    {
        $tbl = $this->resolveMailboxesTable();
        if ($tbl === null) {
            return;
        }
        $quotedTbl = SqlIdentifierValidator::quote($tbl);
        $sql = "UPDATE {$quotedTbl} SET `folder_order` = :order WHERE `id` = :id";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':order' => json_encode(array_values(array_unique($folderOrder))),
            ':id'    => $mailboxId,
        ]);

        if ($this->cache !== null) {
            try {
                $this->cache->psr()->delete($this->folderCacheKey($mailboxId));
            } catch (Exception $e) {
                error_log('[WebmailFolderCacheManager] cache delete notice: ' . $e->getMessage());
            }
        }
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
        if ($this->cache !== null) {
            try {
                $this->cache->psr()->delete($this->folderCacheKey($mailboxId));
            } catch (Exception $e) {
                error_log('[WebmailFolderCacheManager] invalidate memory cache notice: ' . $e->getMessage());
            }
        }
        try {
            $tbl = $this->resolveMailboxesTable();
            if ($tbl !== null) {
                $quotedTbl = SqlIdentifierValidator::quote($tbl);
                $stmt = $this->pdo->prepare("UPDATE {$quotedTbl} SET `cached_folders` = NULL WHERE `id` = :id");
                if ($stmt !== false) {
                    $stmt->execute([':id' => $mailboxId]);
                }
            }
        } catch (Exception $e) {
            error_log('[WebmailFolderCacheManager] invalidate db cache notice: ' . $e->getMessage());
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
                    $node->id, $node->name, $node->path, $node->delimiter, $node->attributes,
                    $node->specialUse, $node->totalMessages, $nextUnseen, $node->uidNext,
                    $node->uidValidity, $node->highestModseq, $children
                )
                : $node;
        }

        return $result;
    }

    private function resolveMailboxesTable(): ?string
    {
        $tbl = $this->resolveTierPrefix() . 'mod_user_mailboxes_records';
        $cacheKey = spl_object_id($this->pdo) . ':' . $tbl;
        if (array_key_exists($cacheKey, self::$verifiedTables)) {
            return self::$verifiedTables[$cacheKey] ? $tbl : null;
        }
        try {
            $quotedTbl = SqlIdentifierValidator::quote($tbl);
            if ($this->pdo->query("SELECT 1 FROM {$quotedTbl} LIMIT 1") !== false) {
                self::$verifiedTables[$cacheKey] = true;
                return $tbl;
            }
        } catch (Exception $e) {
            error_log('[WebmailFolderCacheManager] probeMailboxesTable notice: ' . $e->getMessage());
        }
        self::$verifiedTables[$cacheKey] = false;

        return null;
    }
}
