<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Folder;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;

/**
 * Handles positioning, relative relocation, and sibling reordering of mailbox folders.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Folder
 */
final readonly class WebmailFolderPositionService
{
    public function __construct(
        private WebmailFolderCacheManagerInterface $cacheManager,
        private WebmailFolderOrganizer $organizer,
        private WebmailFolderTreeBuilder $treeBuilder
    ) {
    }

    /**
     * Reorders a folder within its sibling group in the specified direction.
     *
     * @param array<MailFolderDto> $flatList
     */
    public function reorderFolder(
        int $mailboxId,
        UserMailbox $mailbox,
        string $folderPath,
        string $direction,
        array $flatList
    ): void {
        $targetFolder = $this->organizer->findFolderByPath($flatList, $folderPath);
        if ($targetFolder === null) {
            return;
        }

        $delim = $targetFolder->delimiter !== '' ? $targetFolder->delimiter : '/';
        $parentPath = $this->organizer->getParentPath($folderPath, $delim);
        $siblings = $this->organizer->getFolderSiblings($flatList, $parentPath);

        $swapped = $this->organizer->swapSiblingPosition($siblings, $folderPath, $direction);
        if ($swapped === null) {
            return;
        }

        $this->applyNewOrder($mailboxId, $mailbox, $flatList, $swapped);
    }

    /**
     * Moves a folder relative to another folder (before, after, or nested into).
     *
     * @param array<string, mixed> $options Keys: flatList, nestFolderHandler, refreshFlatListHandler
     */
    public function moveFolderRelative(
        int $mailboxId,
        int $userId,
        UserMailbox $mailbox,
        string $sourcePath,
        string $targetPath,
        string $position,
        array $options
    ): void {
        if ($sourcePath === '' || $targetPath === '' || $sourcePath === $targetPath) {
            return;
        }

        /** @var callable(int, int, string, ?string): void $nestFolderHandler */
        $nestFolderHandler = $options['nestFolderHandler'];

        if ($position === 'into') {
            if ($this->organizer->isSystemFolder($mailbox, $sourcePath)
                || str_starts_with($targetPath, $sourcePath . '/')) {
                return;
            }
            $nestFolderHandler($mailboxId, $userId, $sourcePath, $targetPath);
            return;
        }

        if ($position === 'before' || $position === 'after') {
            $this->moveFolderAdjacent(
                $mailboxId,
                $userId,
                $mailbox,
                $sourcePath,
                $targetPath,
                $position,
                $options
            );
        }
    }

    /**
     * @param array<string, mixed> $options Keys: flatList, nestFolderHandler, refreshFlatListHandler
     */
    private function moveFolderAdjacent(
        int $mailboxId,
        int $userId,
        UserMailbox $mailbox,
        string $sourcePath,
        string $targetPath,
        string $position,
        array $options
    ): void {
        /** @var array<MailFolderDto> $flatList */
        $flatList = $options['flatList'];
        /** @var callable(int, int, string, ?string): void $nestFolderHandler */
        $nestFolderHandler = $options['nestFolderHandler'];
        /** @var callable(int, int): array<MailFolderDto> $refreshFlatListHandler */
        $refreshFlatListHandler = $options['refreshFlatListHandler'];

        $targetFolder = $this->organizer->findFolderByPath($flatList, $targetPath);
        $sourceFolder = $this->organizer->findFolderByPath($flatList, $sourcePath);
        if ($targetFolder === null || $sourceFolder === null) {
            return;
        }

        $delim = $targetFolder->delimiter !== '' ? $targetFolder->delimiter : '/';
        $targetParent = $this->organizer->getParentPath($targetPath, $delim);
        $sourceParent = $this->organizer->getParentPath($sourcePath, $delim);

        $effectiveSourcePath = $sourcePath;
        if ($sourceParent !== $targetParent) {
            $effectiveSourcePath = $this->relocateSourceFolder(
                $mailboxId,
                $userId,
                $mailbox,
                $sourcePath,
                $targetParent,
                $delim,
                $nestFolderHandler
            );
            if ($effectiveSourcePath === null) {
                return;
            }
            $flatList = $refreshFlatListHandler($mailboxId, $userId);
        }

        $siblings = $this->organizer->getFolderSiblings($flatList, $targetParent);
        $newSiblings = $this->organizer->reorderSiblings($siblings, $effectiveSourcePath, $targetPath, $position);

        $this->applyNewOrder($mailboxId, $mailbox, $flatList, $newSiblings);
    }

    /**
     * @param callable(int, int, string, ?string): void $nestFolderHandler
     */
    private function relocateSourceFolder(
        int $mailboxId,
        int $userId,
        UserMailbox $mailbox,
        string $sourcePath,
        ?string $targetParent,
        string $delim,
        callable $nestFolderHandler
    ): ?string {
        if ($this->organizer->isSystemFolder($mailbox, $sourcePath)) {
            return null;
        }
        if ($targetParent !== null && str_starts_with($targetParent, $sourcePath . $delim)) {
            return null;
        }

        $nestFolderHandler($mailboxId, $userId, $sourcePath, $targetParent);
        $baseName = basename(str_replace('\\', '/', $sourcePath));

        return ($targetParent !== null && $targetParent !== '')
            ? sprintf('%s%s%s', rtrim($targetParent, $delim), $delim, $baseName)
            : $baseName;
    }

    /**
     * Applies new custom folder ordering to database cache and updates folder hierarchy.
     *
     * @param array<MailFolderDto> $flatList
     * @param array<string>        $newSiblings
     */
    public function applyNewOrder(
        int $mailboxId,
        UserMailbox $mailbox,
        array $flatList,
        array $newSiblings
    ): void {
        $existingOrder = $mailbox->folderOrder ?? [];
        $remaining = array_values(array_diff($existingOrder, $newSiblings));
        $newOrder = array_merge($remaining, $newSiblings);

        $this->cacheManager->updateFolderOrder($mailboxId, $newOrder);
        $reorderedTree = $this->treeBuilder->buildFolderHierarchy($flatList, $newOrder);
        $this->cacheManager->saveCachedAccountFolders($mailboxId, $reorderedTree);
    }
}
