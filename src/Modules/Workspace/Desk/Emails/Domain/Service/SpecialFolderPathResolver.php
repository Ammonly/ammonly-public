<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;

/**
 * Resolves mailbox special-purpose folder paths (RFC 6154 SPECIAL-USE, cached trees, and localized aliases).
 */
final readonly class SpecialFolderPathResolver
{
    public const string ROLE_INBOX = 'inbox';
    public const string ROLE_SENT = 'sent';
    public const string ROLE_DRAFTS = 'drafts';
    public const string ROLE_TRASH = 'trash';
    public const string ROLE_SPAM = 'spam';
    public const string ROLE_ARCHIVE = 'archive';

    /** @var array<string, string> */
    private const array ROLE_DEFAULTS = [
        self::ROLE_INBOX   => 'INBOX',
        self::ROLE_SENT    => 'Sent',
        self::ROLE_DRAFTS  => 'Drafts',
        self::ROLE_TRASH   => 'Trash',
        self::ROLE_SPAM    => 'Spam',
        self::ROLE_ARCHIVE => 'Archive',
    ];

    /** @var array<string, list<string>> */
    private const array ROLE_IMAP_ATTRIBUTES = [
        self::ROLE_INBOX   => ['\\inbox'],
        self::ROLE_SENT    => ['\\sent'],
        self::ROLE_DRAFTS  => ['\\drafts'],
        self::ROLE_TRASH   => ['\\trash'],
        self::ROLE_SPAM    => ['\\junk', '\\spam'],
        self::ROLE_ARCHIVE => ['\\archive', '\\all'],
    ];

    /** @var array<string, list<string>> */
    private const array ROLE_NAME_ALIASES = [
        self::ROLE_INBOX   => ['inbox'],
        self::ROLE_SENT    => ['sent', 'sent items', 'sent messages', 'sent mail'],
        self::ROLE_DRAFTS  => ['drafts', 'draft'],
        self::ROLE_TRASH   => ['trash', 'deleted items', 'deleted messages', 'deleted', 'bin'],
        self::ROLE_SPAM    => ['junk', 'spam', 'junk email', 'junk e-mail', 'bulk mail'],
        self::ROLE_ARCHIVE => ['archive', 'archives', 'all mail'],
    ];

    /** @param array<int|string, mixed> $liveFolders */
    public function resolve(?UserMailbox $mailbox, string $role, array $liveFolders = []): string
    {
        $normalizedRole = strtolower(trim($role));
        $defaultPath = self::ROLE_DEFAULTS[$normalizedRole] ?? 'INBOX';
        if ($mailbox === null) {
            return $this->detectFromFolders($normalizedRole, $liveFolders) ?? $defaultPath;
        }

        $configured = $this->readConfiguredPath($mailbox, $normalizedRole);
        if ($configured !== null) {
            return $configured;
        }

        $candidates = $liveFolders !== [] ? $liveFolders : ($mailbox->cachedFolders ?? []);

        return $this->detectFromFolders($normalizedRole, $candidates) ?? $defaultPath;
    }

    /** @param array<int|string, mixed> $liveFolders */
    public function resolveSent(?UserMailbox $mailbox, array $liveFolders = []): string
    {
        return $this->resolve($mailbox, self::ROLE_SENT, $liveFolders);
    }

    /** @param array<int|string, mixed> $liveFolders */
    public function resolveDrafts(?UserMailbox $mailbox, array $liveFolders = []): string
    {
        return $this->resolve($mailbox, self::ROLE_DRAFTS, $liveFolders);
    }

    /** @param array<int|string, mixed> $liveFolders */
    public function resolveTrash(?UserMailbox $mailbox, array $liveFolders = []): string
    {
        return $this->resolve($mailbox, self::ROLE_TRASH, $liveFolders);
    }

    /** @param array<int|string, mixed> $liveFolders */
    public function resolveSpam(?UserMailbox $mailbox, array $liveFolders = []): string
    {
        return $this->resolve($mailbox, self::ROLE_SPAM, $liveFolders);
    }

    /** @param array<int|string, mixed> $liveFolders */
    public function resolveArchive(?UserMailbox $mailbox, array $liveFolders = []): string
    {
        return $this->resolve($mailbox, self::ROLE_ARCHIVE, $liveFolders);
    }

    /**
     * Builds a mapping payload when one or more unset (`null`) special-folder columns can be populated from live tree.
     *
     * @param array<int, MailFolderDto> $folders
     * @return array<string, ?string>|null
     */
    public function extractUnsetMappings(UserMailbox $mailbox, array $folders): ?array
    {
        $current = [
            self::ROLE_INBOX   => $this->readConfiguredPath($mailbox, self::ROLE_INBOX) ?? 'INBOX',
            self::ROLE_SENT    => $this->readConfiguredPath($mailbox, self::ROLE_SENT),
            self::ROLE_DRAFTS  => $this->readConfiguredPath($mailbox, self::ROLE_DRAFTS),
            self::ROLE_TRASH   => $this->readConfiguredPath($mailbox, self::ROLE_TRASH),
            self::ROLE_SPAM    => $this->readConfiguredPath($mailbox, self::ROLE_SPAM),
            self::ROLE_ARCHIVE => $this->readConfiguredPath($mailbox, self::ROLE_ARCHIVE),
        ];

        $changed = false;
        foreach ([self::ROLE_SENT, self::ROLE_DRAFTS, self::ROLE_TRASH, self::ROLE_SPAM, self::ROLE_ARCHIVE] as $role) {
            if ($current[$role] === null) {
                $detected = $this->detectFromFolders($role, $folders);
                if ($detected !== null) {
                    $current[$role] = $detected;
                    $changed = true;
                }
            }
        }

        return $changed ? $current : null;
    }

    /** @return list<array{path: string, name: string}> */
    public function flattenTargetFolders(?UserMailbox $mailbox): array
    {
        if ($mailbox === null || !is_array($mailbox->cachedFolders) || $mailbox->cachedFolders === []) {
            return [];
        }

        $dtos = [];
        foreach ($mailbox->cachedFolders as $entry) {
            if ($entry instanceof MailFolderDto) {
                $dtos[] = $entry;
            } elseif (is_array($entry)) {
                $dtos[] = MailFolderDto::fromArray($entry);
            }
        }

        return $this->flattenDtos($dtos);
    }

    /**
     * @param list<MailFolderDto> $nodes
     * @return list<array{path: string, name: string}>
     */
    private function flattenDtos(array $nodes, string $prefix = ''): array
    {
        $flat = [];
        foreach ($nodes as $node) {
            $label = $prefix !== '' ? ($prefix . ' / ' . $node->getDisplayName()) : $node->getDisplayName();
            $flat[] = ['path' => $node->path, 'name' => $label];
            if ($node->children !== []) {
                $flat = array_merge($flat, $this->flattenDtos($node->children, $label));
            }
        }

        return $flat;
    }

    private function readConfiguredPath(UserMailbox $mailbox, string $role): ?string
    {
        $raw = match ($role) {
            self::ROLE_INBOX   => $mailbox->folderInbox,
            self::ROLE_SENT    => $mailbox->folderSent,
            self::ROLE_DRAFTS  => $mailbox->folderDrafts,
            self::ROLE_TRASH   => $mailbox->folderTrash,
            self::ROLE_SPAM    => $mailbox->folderSpam,
            self::ROLE_ARCHIVE => $mailbox->folderArchive,
            default            => null,
        };
        $trimmed = $raw !== null ? trim($raw) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    /** @param array<int|string, mixed> $folders */
    private function detectFromFolders(string $role, array $folders): ?string
    {
        $flat = $this->collectFolderDtos($folders);
        foreach ($flat as $dto) {
            if ($this->matchesRfc6154Role($dto, $role)) {
                return $dto->path;
            }
        }

        $aliases = self::ROLE_NAME_ALIASES[$role] ?? [];
        $matchedByAlias = null;
        foreach ($flat as $dto) {
            $leaf = strtolower(trim($dto->name !== '' ? $dto->name : basename(str_replace('\\', '/', $dto->path))));
            if (in_array($leaf, $aliases, true) || in_array(strtolower(trim($dto->path)), $aliases, true)) {
                $matchedByAlias = $dto->path;
                break;
            }
        }

        return $matchedByAlias;
    }

    private function matchesRfc6154Role(MailFolderDto $dto, string $role): bool
    {
        $special = $dto->specialUse !== null ? strtolower(trim($dto->specialUse)) : '';
        if ($special === $role || ($role === self::ROLE_SPAM && $special === 'junk')) {
            return true;
        }

        $expectedAttrs = self::ROLE_IMAP_ATTRIBUTES[$role] ?? [];
        foreach ($dto->attributes as $attr) {
            if (in_array(strtolower(trim((string) $attr)), $expectedAttrs, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $nodes
     * @return list<MailFolderDto>
     */
    private function collectFolderDtos(array $nodes): array
    {
        $collected = [];
        foreach ($nodes as $entry) {
            $dto = $this->toFolderDto($entry);
            if ($dto !== null && trim($dto->path) !== '') {
                $collected[] = $dto;
                if ($dto->children !== []) {
                    $collected = array_merge($collected, $this->collectFolderDtos($dto->children));
                }
            }
        }

        return $collected;
    }

    private function toFolderDto(mixed $entry): ?MailFolderDto
    {
        if ($entry instanceof MailFolderDto) {
            return $entry;
        }

        return is_array($entry) ? MailFolderDto::fromArray($entry) : null;
    }
}
