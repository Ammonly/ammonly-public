<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Folder;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Connection\WebmailConnectionManagerInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailFolderException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use Exception;

/**
 * Handles mutations of mailbox folder hierarchies: create, rename, delete, nest, and reorder.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Folder
 */
final readonly class WebmailFolderMutationService
{
    private WebmailFolderPositionService $positionService;

    /**
     * @param (callable(int, int): array<MailFolderDto>)|null $foldersFetcher
     */
    public function __construct(
        private WebmailAuthServiceInterface $authService,
        private WebmailConnectionManagerInterface $connectionManager,
        private WebmailFolderCacheManagerInterface $cacheManager,
        private WebmailFolderOrganizer $organizer,
        private WebmailFolderTreeBuilder $treeBuilder,
        private mixed $foldersFetcher = null,
        ?WebmailFolderPositionService $positionService = null,
    ) {
        $this->positionService = $positionService ?? new WebmailFolderPositionService(
            $this->cacheManager,
            $this->organizer,
            $this->treeBuilder
        );
    }

    /**
     * Creates new folder or nested subfolder in the mailbox.
     */
    public function createFolder(
        int $mailboxId,
        int $userId,
        string $folderName,
        ?string $parentFolder = null,
        ?callable $refreshCallback = null
    ): void {
        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $driver = $this->connectDriver($mailbox);
        $created = $driver->createFolder($folderName, $parentFolder);
        $driver->disconnect();

        $order = $mailbox->folderOrder ?? [];
        $order[] = $created->path;
        $this->cacheManager->updateFolderOrder($mailboxId, $order);
        $this->invokeRefresh($mailboxId, $userId, $refreshCallback);
    }

    /**
     * Moves a folder under a new parent or to the root level.
     */
    public function nestFolder(
        int $mailboxId,
        int $userId,
        string $folderPath,
        ?string $newParentFolder,
        ?callable $refreshCallback = null
    ): void {
        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);

        $baseName = basename(str_replace('\\', '/', $folderPath));
        $newPath = ($newParentFolder !== null && $newParentFolder !== '')
            ? sprintf('%s/%s', rtrim($newParentFolder, '/'), $baseName)
            : $baseName;

        if ($newPath === $folderPath) {
            return;
        }

        $driver = $this->connectDriver($mailbox);
        $driver->renameFolder($folderPath, $newPath);
        $driver->disconnect();

        $order = $mailbox->folderOrder ?? [];
        $updatedOrder = [];
        foreach ($order as $p) {
            if ($p === $folderPath) {
                $updatedOrder[] = $newPath;
            } elseif (str_starts_with($p, $folderPath . '/')) {
                $updatedOrder[] = $newPath . substr($p, strlen($folderPath));
            } else {
                $updatedOrder[] = $p;
            }
        }
        $this->cacheManager->updateFolderOrder($mailboxId, $updatedOrder);
        $this->invokeRefresh($mailboxId, $userId, $refreshCallback);
    }

    /**
     * Renames an existing mailbox folder.
     */
    public function renameFolder(
        int $mailboxId,
        int $userId,
        string $oldPath,
        string $newName,
        ?callable $refreshCallback = null
    ): void {
        $delim = '/';
        $lastDelim = strrpos($oldPath, $delim);
        $parent = $lastDelim !== false ? substr($oldPath, 0, $lastDelim) : null;
        $newPath = $parent !== null ? sprintf('%s/%s', $parent, $newName) : $newName;

        if ($newPath === $oldPath) {
            return;
        }

        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $driver = $this->connectDriver($mailbox);
        $driver->renameFolder($oldPath, $newPath);
        $driver->disconnect();

        $order = $mailbox->folderOrder ?? [];
        $updatedOrder = [];
        foreach ($order as $p) {
            if ($p === $oldPath) {
                $updatedOrder[] = $newPath;
            } elseif (str_starts_with($p, $oldPath . '/')) {
                $updatedOrder[] = $newPath . substr($p, strlen($oldPath));
            } else {
                $updatedOrder[] = $p;
            }
        }
        $this->cacheManager->updateFolderOrder($mailboxId, $updatedOrder);
        $this->invokeRefresh($mailboxId, $userId, $refreshCallback);
    }

    /**
     * Deletes folder from mailbox and updates custom order.
     */
    public function deleteFolder(
        int $mailboxId,
        int $userId,
        string $folderPath,
        ?callable $refreshCallback = null
    ): void {
        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $this->assertCanDeleteFolder($mailbox, $userId, $folderPath);

        $driver = $this->connectDriver($mailbox);
        $driver->deleteFolder($folderPath);
        $driver->disconnect();

        $order = $mailbox->folderOrder ?? [];
        $updatedOrder = array_values(array_filter($order, static fn(string $p): bool => $p !== $folderPath));
        $this->cacheManager->updateFolderOrder($mailboxId, $updatedOrder);
        $this->invokeRefresh($mailboxId, $userId, $refreshCallback);
    }

    /**
     * Deletes folder after migrating all existing messages to a target folder.
     */
    public function deleteFolderWithMigration(
        int $mailboxId,
        int $userId,
        string $sourceFolder,
        string $targetFolder,
        ?callable $refreshCallback = null
    ): void {
        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $this->assertCanDeleteFolder($mailbox, $userId, $sourceFolder);

        $driver = $this->connectDriver($mailbox);
        try {
            $criteria = new MailSearchCriteriaDto();
            $maxBatches = 100;
            for ($batch = 0; $batch < $maxBatches; $batch++) {
                $fetched = $driver->fetchMessages($sourceFolder, $criteria, 1, 1000);
                $uids = array_map(
                    static fn(MailMessageSummaryDto $m): string => $m->uid,
                    $fetched['messages'] ?? []
                );
                if ($uids === []) {
                    break;
                }
                $driver->moveMessages($sourceFolder, $targetFolder, $uids);
            }

            $remaining = $driver->fetchMessages($sourceFolder, $criteria, 1, 1);
            if (($remaining['messages'] ?? []) !== []) {
                throw new WebmailFolderException('Folder still contains messages after migration; delete aborted.');
            }

            $driver->deleteFolder($sourceFolder);
        } finally {
            $driver->disconnect();
        }

        $order = $mailbox->folderOrder ?? [];
        $updatedOrder = array_values(array_filter($order, static fn(string $p): bool => $p !== $sourceFolder));
        $this->cacheManager->updateFolderOrder($mailboxId, $updatedOrder);
        $this->invokeRefresh($mailboxId, $userId, $refreshCallback);
    }

    /**
     * Reorders a folder within its sibling group in the specified direction.
     */
    public function reorderFolder(
        int $mailboxId,
        int $userId,
        string $folderPath,
        string $direction,
        ?callable $getMailboxFoldersCallback = null
    ): void {
        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $flatList = $this->getFlatFolderList($mailboxId, $userId, $getMailboxFoldersCallback);

        $this->positionService->reorderFolder($mailboxId, $mailbox, $folderPath, $direction, $flatList);
    }

    /**
     * Moves a folder relative to another folder (before, after, or nested into).
     */
    public function moveFolderRelative(
        int $mailboxId,
        int $userId,
        string $sourcePath,
        string $targetPath,
        string $position,
        ?callable $getMailboxFoldersCallback = null
    ): void {
        if ($sourcePath === '' || $targetPath === '' || $sourcePath === $targetPath) {
            return;
        }

        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $flatList = $this->getFlatFolderList($mailboxId, $userId, $getMailboxFoldersCallback);

        $nestHandler = fn(int $mid, int $uid, string $src, ?string $parent) => $this->nestFolder(
            $mid,
            $uid,
            $src,
            $parent,
            $getMailboxFoldersCallback
        );

        $refreshFlatListHandler = fn(int $mid, int $uid) => $this->treeBuilder->flattenFolderPaths(
            $this->fetchRawFolders($mid, $uid, $getMailboxFoldersCallback)
        );

        $this->positionService->moveFolderRelative(
            $mailboxId,
            $userId,
            $mailbox,
            $sourcePath,
            $targetPath,
            $position,
            [
                'flatList'               => $flatList,
                'nestFolderHandler'      => $nestHandler,
                'refreshFlatListHandler' => $refreshFlatListHandler,
            ]
        );
    }

    /**
     * @return array<MailFolderDto>
     */
    public function getFlatFolderList(
        int $mailboxId,
        int $userId,
        ?callable $getMailboxFoldersCallback = null
    ): array {
        $rawFolders = $this->cacheManager->getCachedAccountFolders($mailboxId);
        if ($rawFolders === null || $rawFolders === []) {
            $rawFolders = $this->fetchRawFolders($mailboxId, $userId, $getMailboxFoldersCallback);
        }
        return $this->treeBuilder->flattenFolderPaths($rawFolders);
    }

    /**
     * @return array<MailFolderDto>
     */
    private function fetchRawFolders(int $mailboxId, int $userId, ?callable $callback): array
    {
        if ($callback !== null) {
            return $callback($mailboxId, $userId);
        }
        if (is_callable($this->foldersFetcher)) {
            return ($this->foldersFetcher)($mailboxId, $userId);
        }
        return [];
    }

    private function invokeRefresh(int $mailboxId, int $userId, ?callable $refreshCallback): void
    {
        $callback = $refreshCallback ?? (is_callable($this->foldersFetcher) ? $this->foldersFetcher : null);
        if ($callback !== null) {
            try {
                $rawFolders = $callback($mailboxId, $userId);
                $this->cacheManager->saveCachedAccountFolders($mailboxId, $rawFolders);
            } catch (Exception $e) {
                error_log('[WebmailFolderMutationService] Cache refresh error: ' . $e->getMessage());
            }
        }
    }

    /**
     * @param array<MailFolderDto> $flatList
     * @param array<string>        $newSiblings
     */
    public function applyNewOrder(
        int $mailboxId,
        UserMailbox $mailbox,
        array $flatList,
        array $newSiblings
    ): void {
        $this->positionService->applyNewOrder($mailboxId, $mailbox, $flatList, $newSiblings);
    }

    private function assertCanDeleteFolder(UserMailbox $mailbox, int $userId, string $folderPath): void
    {
        if ($this->organizer->isSystemFolder($mailbox, $folderPath)) {
            throw new WebmailFolderException('Cannot delete system mailbox folder.');
        }
        if ($mailbox->isShared && $mailbox->owner !== $userId && !in_array($userId, $mailbox->coOwners, true)) {
            throw new WebmailFolderException('Only the mailbox owner or co-owner can delete shared mailbox folders.');
        }
    }

    private function connectDriver(UserMailbox $mailbox): MailProtocolDriverInterface
    {
        return $this->connectionManager->connectDriver($mailbox);
    }
}
