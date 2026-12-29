<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Folder;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;

/**
 * Webmail folder reorganization and position organizer.
 *
 * Provides operations for detecting system-protected folders, resolving
 * parent paths, extracting sibling nodes, and calculating swapped/adjacent positions.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Folder
 */
final readonly class WebmailFolderOrganizer
{
    /**
     * Checks if a folder is a standard system folder that cannot be deleted or nested.
     *
     * @param UserMailbox $mailbox    Mailbox configuration.
     * @param string        $folderPath Folder path.
     * @return bool True if system folder.
     */
    public function isSystemFolder(UserMailbox $mailbox, string $folderPath): bool
    {
        $lower = strtolower($folderPath);
        return $lower === 'inbox'
            || $folderPath === $mailbox->folderInbox
            || $folderPath === $mailbox->folderSent
            || $folderPath === $mailbox->folderTrash
            || $folderPath === $mailbox->folderDrafts
            || $folderPath === $mailbox->folderSpam
            || $folderPath === $mailbox->folderArchive;
    }

    /**
     * Slices and reorders siblings list by placing source before or after target.
     *
     * @param array<string> $siblings   List of sibling folder paths.
     * @param string        $sourcePath Path to move.
     * @param string        $targetPath Reference path.
     * @param string        $position   'before' or 'after'.
     * @return array<string> Reordered siblings.
     */
    public function reorderSiblings(
        array $siblings,
        string $sourcePath,
        string $targetPath,
        string $position
    ): array {
        $effectivePos = $position;
        if (strtolower($targetPath) === 'inbox' && $effectivePos === 'before') {
            $effectivePos = 'after';
        }

        $filtered = array_values(array_filter(
            $siblings,
            static fn(string $p): bool => $p !== $sourcePath
        ));

        $targetIdx = array_search($targetPath, $filtered, true);
        if ($targetIdx === false) {
            $filtered[] = $sourcePath;
            return $filtered;
        }

        $insertIdx = $effectivePos === 'before' ? (int) $targetIdx : ((int) $targetIdx + 1);
        array_splice($filtered, $insertIdx, 0, [$sourcePath]);

        return $filtered;
    }

    /**
     * Finds folder DTO by path in flat list.
     *
     * @param array<MailFolderDto> $flatList List of folder DTOs.
     * @param string $path Folder path.
     * @return MailFolderDto|null Matching folder or null.
     */
    public function findFolderByPath(array $flatList, string $path): ?MailFolderDto
    {
        return array_find(
            $flatList,
            static fn(MailFolderDto $f): bool => $f->path === $path
        );
    }

    /**
     * Resolves parent path for folder using its delimiter.
     *
     * @param string $path Target folder path.
     * @param string $delim Folder hierarchy delimiter.
     * @return string|null Parent path or null if top-level.
     */
    public function getParentPath(string $path, string $delim): ?string
    {
        $lastDelim = strrpos($path, $delim);
        return $lastDelim !== false ? substr($path, 0, $lastDelim) : null;
    }

    /**
     * Retrieves sibling folder paths sharing the same parent path.
     *
     * @param array<MailFolderDto> $flatList Flat list of folder DTOs.
     * @param string|null $parentPath Parent folder path.
     * @return array<string> List of sibling folder paths.
     */
    public function getFolderSiblings(array $flatList, ?string $parentPath): array
    {
        $siblings = [];
        foreach ($flatList as $f) {
            $fDelim = $f->delimiter !== '' ? $f->delimiter : '/';
            $fLastDelim = strrpos($f->path, $fDelim);
            $fParent = $fLastDelim !== false ? substr($f->path, 0, $fLastDelim) : null;
            if ($fParent === $parentPath) {
                $siblings[] = $f->path;
            }
        }

        return $siblings;
    }

    /**
     * Swaps sibling position based on direction ('up' or 'down').
     *
     * @param array<string> $siblings Array of sibling paths.
     * @param string $folderPath Folder path to move.
     * @param string $direction Direction to move ('up' or 'down').
     * @return array<string>|null Swapped siblings array or null if no move possible.
     */
    public function swapSiblingPosition(array $siblings, string $folderPath, string $direction): ?array
    {
        $idx = array_search($folderPath, $siblings, true);
        if ($idx === false) {
            return null;
        }

        $targetIdx = match ($direction) {
            'up'    => $idx > 0 ? $idx - 1 : null,
            'down'  => $idx < count($siblings) - 1 ? $idx + 1 : null,
            default => null,
        };

        if ($targetIdx === null) {
            return null;
        }

        $temp = $siblings[$targetIdx];
        $siblings[$targetIdx] = $folderPath;
        $siblings[$idx] = $temp;

        return $siblings;
    }
}
