<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Service\SpecialFolderPathResolver;

/**
 * Mail Folder Data Transfer Object.
 *
 * Represents a mailbox folder node, its RFC 6154 special-use role,
 * unread counters, and hierarchical child subfolders.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailFolderDto
{
    /**
     * MailFolderDto constructor.
     *
     * @param string                  $id             Unique folder identifier / encoded path.
     * @param string                  $name           Display folder name.
     * @param string                  $path           Full protocol mailbox path (e.g. INBOX/Work).
     * @param string                  $delimiter      Hierarchy delimiter (e.g. '/' or '.').
     * @param array<string>           $attributes     IMAP folder attributes (\HasChildren, \Subscribed).
     * @param string|null             $specialUse     Special role: inbox, sent, drafts, trash, spam, archive.
     * @param int                     $totalMessages  Total message count in folder.
     * @param int                     $unseenMessages Unseen / unread message count in folder.
     * @param int|null                $uidNext        Expected next UID.
     * @param int|null                $uidValidity    Mailbox validity identifier.
     * @param int|null                $highestModseq  Highest modification sequence (CONDSTORE).
     * @param array<self>             $children       Subfolders list.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $path,
        public string $delimiter = '/',
        public array $attributes = [],
        public ?string $specialUse = null,
        public int $totalMessages = 0,
        public int $unseenMessages = 0,
        public ?int $uidNext = null,
        public ?int $uidValidity = null,
        public ?int $highestModseq = null,
        public array $children = []
    ) {
    }

    /**
     * Returns whether this folder is an inbox folder.
     *
     * @return bool True if inbox.
     */
    public function isInbox(): bool
    {
        $delim = $this->delimiter !== '' ? $this->delimiter : '/';
        $pattern = '/^inbox[' . preg_quote($delim, '/') . ']/i';
        $relative = preg_replace($pattern, '', $this->path) ?? $this->path;
        if (str_contains($relative, $delim) || ($relative !== '' && strtoupper($this->path) !== 'INBOX')) {
            return false;
        }

        return $this->specialUse === 'inbox' || strtoupper($this->path) === 'INBOX';
    }

    /**
     * Returns the localized display name of the folder for UI.
     *
     * @return string Human-friendly folder name in Polish.
     */
    public function getDisplayName(): string
    {
        $delim = $this->delimiter !== '' ? $this->delimiter : '/';
        $pattern = '/^inbox[' . preg_quote($delim, '/') . ']/i';
        $relative = preg_replace($pattern, '', $this->path) ?? $this->path;
        if (str_contains($relative, $delim)) {
            return $this->name;
        }

        $role = $this->specialUse !== null ? strtolower($this->specialUse) : null;
        if ($role === null) {
            $upperName = strtoupper($this->name);
            if (strtoupper($this->path) === 'INBOX' || $upperName === 'INBOX') {
                $role = 'inbox';
            } elseif (in_array($upperName, ['SENT', 'SENT MESSAGES', 'SENT ITEMS'], true)) {
                $role = 'sent';
            } elseif (in_array($upperName, ['DRAFTS'], true)) {
                $role = 'drafts';
            } elseif (in_array($upperName, ['TRASH', 'DELETED', 'DELETED ITEMS', 'BIN'], true)) {
                $role = 'trash';
            } elseif (in_array($upperName, ['SPAM', 'JUNK'], true)) {
                $role = 'spam';
            } elseif (in_array($upperName, ['ARCHIVE', 'ARCHIVES'], true)) {
                $role = 'archive';
            }
        }

        return match ($role) {
            'inbox' => 'Inbox',
            'sent' => 'Sent',
            'drafts' => 'Drafts',
            'trash' => 'Trash',
            'spam', 'junk' => 'Spam',
            'archive' => 'Archive',
            default => $this->name,
        };
    }

    /**
     * Returns whether this folder has subfolders.
     *
     * @return bool True if children exist.
     */
    public function hasChildren(): bool
    {
        return $this->children !== [];
    }

    /**
     * Converts DTO to array for JSON caching.
     *
     * @return array<string, mixed> Serialized data.
     */
    public function toArray(): array
    {
        $childrenArray = [];
        foreach ($this->children as $child) {
            $childrenArray[] = $child->toArray();
        }

        return [
            'id'             => $this->id,
            'name'           => $this->name,
            'displayName'    => $this->getDisplayName(),
            'path'           => $this->path,
            'delimiter'      => $this->delimiter,
            'attributes'     => $this->attributes,
            'specialUse'     => $this->specialUse,
            'isInbox'        => $this->isInbox(),
            'hasChildren'    => $this->hasChildren(),
            'totalMessages'  => $this->totalMessages,
            'unseenMessages' => $this->unseenMessages,
            'uidNext'        => $this->uidNext,
            'uidValidity'    => $this->uidValidity,
            'highestModseq'  => $this->highestModseq,
            'children'       => $childrenArray,
        ];
    }

    /**
     * Reconstructs DTO instance from cached array data.
     *
     * @param array<string, mixed> $data Cached data.
     * @return self Reconstructed DTO.
     */
    public static function fromArray(array $data): self
    {
        $children = [];
        if (isset($data['children']) && is_array($data['children'])) {
            foreach ($data['children'] as $childData) {
                if (is_array($childData)) {
                    $children[] = self::fromArray($childData);
                }
            }
        }

        return new self(
            id: (string) ($data['id'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            path: (string) ($data['path'] ?? ''),
            delimiter: (string) ($data['delimiter'] ?? '/'),
            attributes: (array) ($data['attributes'] ?? []),
            specialUse: isset($data['specialUse']) ? (string) $data['specialUse'] : null,
            totalMessages: (int) ($data['totalMessages'] ?? 0),
            unseenMessages: (int) ($data['unseenMessages'] ?? 0),
            uidNext: isset($data['uidNext']) ? (int) $data['uidNext'] : null,
            uidValidity: isset($data['uidValidity']) ? (int) $data['uidValidity'] : null,
            highestModseq: isset($data['highestModseq']) ? (int) $data['highestModseq'] : null,
            children: $children
        );
    }

    /**
     * Resolves active mailbox & folder header context (short label, display name, and Bootstrap icon) for UI headers.
     *
     * @return array{
     *     mailbox_email: string,
     *     mailbox_short_name: string,
     *     folder_display_name: string,
     *     folder_icon: string
     * }
     */
    public static function resolveHeaderContext(?UserMailbox $mailbox, string $folder): array
    {
        $email = $mailbox !== null ? $mailbox->email : '';
        $localPart = trim(explode('@', $email)[0]);
        $fallbackName = $mailbox !== null && $mailbox->name !== '' ? $mailbox->name : $email;
        $shortName = $localPart !== '' ? $localPart : $fallbackName;

        $role = self::resolveMappedRole($mailbox, $folder);
        $segments = preg_split('/[\/\.]/', $folder) ?: [$folder];
        $leaf = (string) $segments[array_key_last($segments)];
        $dto = new self(
            id: base64_encode($folder),
            name: $leaf !== '' ? $leaf : $folder,
            path: $folder,
            specialUse: $role
        );
        $effectiveRole = $role ?? ($dto->isInbox() ? 'inbox' : null);

        return [
            'mailbox_email'       => $email,
            'mailbox_short_name'  => $shortName,
            'folder_display_name' => $dto->getDisplayName(),
            'folder_icon'         => self::resolveRoleIconClass($effectiveRole),
        ];
    }

    private static function resolveMappedRole(?UserMailbox $mailbox, string $folder): ?string
    {
        $inboxPath = $mailbox !== null ? $mailbox->folderInbox : 'INBOX';
        if (strcasecmp($folder, $inboxPath) === 0 || strcasecmp($folder, 'INBOX') === 0) {
            return 'inbox';
        }
        $archive = (new SpecialFolderPathResolver())->resolveArchive($mailbox);
        $map = [
            'sent'    => $mailbox?->folderSent,
            'drafts'  => $mailbox?->folderDrafts,
            'trash'   => $mailbox?->folderTrash,
            'spam'    => $mailbox?->folderSpam,
            'archive' => $archive,
        ];
        foreach ($map as $role => $mappedPath) {
            if ($mappedPath !== null && $mappedPath !== '' && strcasecmp($folder, $mappedPath) === 0) {
                return $role;
            }
        }

        return null;
    }

    private static function resolveRoleIconClass(?string $role): string
    {
        return match ($role) {
            'inbox'   => 'bi-inbox text-primary',
            'sent'    => 'bi-send text-success',
            'drafts'  => 'bi-file-earmark-text text-warning',
            'trash'   => 'bi-trash text-danger',
            'spam'    => 'bi-shield-exclamation text-danger',
            'archive' => 'bi-archive text-success',
            default   => 'bi-folder text-secondary',
        };
    }
}
