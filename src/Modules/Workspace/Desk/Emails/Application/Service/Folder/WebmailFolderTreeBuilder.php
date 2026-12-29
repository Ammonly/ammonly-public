<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Folder;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;

/**
 * Webmail folder hierarchy tree builder and ordering service.
 *
 * Constructs nested parent-child folder structures, applies special-use roles
 * (inbox, sent, drafts, archive, spam, trash), and orders siblings according
 * to system priorities and custom user arrangements.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Folder
 */
final readonly class WebmailFolderTreeBuilder
{
    /**
     * Applies mailbox-specific configured special use roles to folder list.
     *
     * @param array<MailFolderDto> $folders Raw folder tree.
     * @param UserMailbox        $mailbox Mailbox definition with mappings.
     * @param bool                 $isChild Whether current recursion level is inside a parent folder.
     * @return array<MailFolderDto> Folders with updated special-use roles.
     */
    public function applySpecialUseMappings(
        array $folders,
        UserMailbox $mailbox,
        bool $isChild = false
    ): array {
        $result = [];

        foreach ($folders as $folder) {
            $role = $this->resolveSpecialUseRole($folder, $mailbox, $isChild);
            $children = $folder->children !== []
                ? $this->applySpecialUseMappings($folder->children, $mailbox, true)
                : [];

            $result[] = new MailFolderDto(
                id: $folder->id,
                name: $folder->name,
                path: $folder->path,
                delimiter: $folder->delimiter,
                attributes: $folder->attributes,
                specialUse: $role,
                totalMessages: $folder->totalMessages,
                unseenMessages: $folder->unseenMessages,
                uidNext: $folder->uidNext,
                uidValidity: $folder->uidValidity,
                highestModseq: $folder->highestModseq,
                children: $children
            );
        }

        return $result;
    }

    /**
     * Resolves special-use role for a folder based on mailbox configured mappings.
     *
     * @param MailFolderDto $folder Folder instance.
     * @param UserMailbox $mailbox Mailbox definition.
     * @param bool $isChild Whether folder is a child folder.
     * @return string|null Resolved role name.
     */
    public function resolveSpecialUseRole(
        MailFolderDto $folder,
        UserMailbox $mailbox,
        bool $isChild
    ): ?string {
        if ($isChild) {
            return null;
        }

        return match ($folder->path) {
            $mailbox->folderSent    => 'sent',
            $mailbox->folderDrafts  => 'drafts',
            $mailbox->folderTrash   => 'trash',
            $mailbox->folderSpam    => 'spam',
            $mailbox->folderArchive => 'archive',
            $mailbox->folderInbox   => 'inbox',
            default                 => $folder->specialUse,
        };
    }

    /**
     * Constructs recursive folder hierarchy and sorts sibling nodes by custom order.
     *
     * @param array<MailFolderDto> $flatFolders Flat list of folders.
     * @param array<string>|null   $orderConfig Saved folder order array.
     * @return array<MailFolderDto> Nested and sorted tree nodes.
     */
    public function buildFolderHierarchy(array $flatFolders, ?array $orderConfig = null): array
    {
        $byPath = [];
        foreach ($flatFolders as $f) {
            $byPath[$f->path] = $f;
        }

        $childrenMap = [];
        foreach ($flatFolders as $f) {
            $delim = $f->delimiter !== '' ? $f->delimiter : '/';
            $lastDelim = strrpos($f->path, $delim);
            $parentPath = $lastDelim !== false ? substr($f->path, 0, $lastDelim) : null;
            if ($parentPath !== null && !isset($byPath[$parentPath])) {
                $parentPath = null;
            }
            $childrenMap[$parentPath ?? ''][] = $f;
        }

        return $this->assembleHierarchyNode(null, $childrenMap, $orderConfig);
    }

    /**
     * Recursively builds tree nodes and applies sibling ordering.
     *
     * @param string|null                         $parentPath  Current parent path.
     * @param array<string, array<MailFolderDto>> $childrenMap Grouped children map.
     * @param array<string>|null                  $orderConfig Custom order list.
     * @return array<MailFolderDto> Sorted children DTOs with their nested subfolders.
     */
    private function assembleHierarchyNode(?string $parentPath, array $childrenMap, ?array $orderConfig): array
    {
        $items = $childrenMap[$parentPath ?? ''] ?? [];
        if ($items === []) {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            $children = $this->assembleHierarchyNode($item->path, $childrenMap, $orderConfig);
            $result[] = new MailFolderDto(
                id: $item->id,
                name: $item->name,
                path: $item->path,
                delimiter: $item->delimiter,
                attributes: $item->attributes,
                specialUse: $item->specialUse,
                totalMessages: $item->totalMessages,
                unseenMessages: $item->unseenMessages,
                uidNext: $item->uidNext,
                uidValidity: $item->uidValidity,
                highestModseq: $item->highestModseq,
                children: $children
            );
        }

        usort($result, fn (MailFolderDto $a, MailFolderDto $b): int => $this->compareFolderOrder(
            $a,
            $b,
            $orderConfig
        ));

        return $result;
    }

    /**
     * Compares two folder DTOs for sorting.
     *
     * @param MailFolderDto $a First folder.
     * @param MailFolderDto $b Second folder.
     * @param array<string>|null $orderConfig Custom order list.
     * @return int Comparison result.
     */
    public function compareFolderOrder(MailFolderDto $a, MailFolderDto $b, ?array $orderConfig): int
    {
        if ($orderConfig !== null && $orderConfig !== []) {
            $configDiff = $this->compareConfigOrder($a, $b, $orderConfig);
            if ($configDiff !== null) {
                return $configDiff;
            }
        }

        $priorityMap = [
            'inbox'   => 1,
            'sent'    => 2,
            'drafts'  => 3,
            'archive' => 4,
            'spam'    => 5,
            'trash'   => 6,
        ];

        $prioA = $a->isInbox() ? 1 : ($priorityMap[$a->specialUse ?? ''] ?? 100);
        $prioB = $b->isInbox() ? 1 : ($priorityMap[$b->specialUse ?? ''] ?? 100);

        if ($prioA !== $prioB) {
            return $prioA <=> $prioB;
        }

        return strcasecmp($a->name, $b->name);
    }

    /**
     * Compares folder positions within explicit configuration array.
     *
     * @param MailFolderDto $a First folder.
     * @param MailFolderDto $b Second folder.
     * @param array<string> $orderConfig Configured path order.
     * @return int|null Comparison result or null if neither configured.
     */
    private function compareConfigOrder(MailFolderDto $a, MailFolderDto $b, array $orderConfig): ?int
    {
        $posA = array_search($a->path, $orderConfig, true);
        $posB = array_search($b->path, $orderConfig, true);
        if ($posA !== false && $posB !== false) {
            return $posA <=> $posB;
        }
        if ($posA !== false) {
            return -1;
        }

        return $posB !== false ? 1 : null;
    }

    /**
     * Recursively extracts flat list of folder DTOs.
     *
     * @param array<MailFolderDto> $folders Hierarchy.
     * @return array<MailFolderDto> Flattened folders.
     */
    public function flattenFolderPaths(array $folders): array
    {
        $result = [];
        foreach ($folders as $f) {
            $result[] = $f;
            if ($f->hasChildren()) {
                $children = $this->flattenFolderPaths($f->children);
                if ($children !== []) {
                    array_push($result, ...$children);
                }
            }
        }

        return $result;
    }
}
