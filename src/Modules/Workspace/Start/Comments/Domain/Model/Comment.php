<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use JsonSerializable;

/**
 * Pure Domain Entity representing a timeline conversation comment.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Model
 */
final readonly class Comment implements JsonSerializable
{
    /**
     * Comment constructor.
     *
     * @param array<int, CommentAttachment> $attachments List of attachments.
     */
    public function __construct(
        public int $id,
        public ?int $parentId,
        public string $content,
        public bool $isPinned,
        public bool $isVerified,
        public string $targetModule,
        public int $targetRecordId,
        public ?string $relatedPartyRef,
        public ?int $companyId,
        public ?int $partnerId,
        public ?int $contactId,
        public ?string $processRef,
        public ?int $projectId,
        public ?int $contractId,
        public ?string $subprocessRef,
        public ?int $ticketId,
        public ?int $taskId,
        public ?int $stageId,
        public int $owner,
        public string $authorName,
        public ?string $authorAvatar,
        public string $createdAt,
        public string $updatedAt,
        public array $attachments = [],
        public ?self $parentComment = null
    ) {
    }

    /**
     * Checks whether this comment is a threaded reply to another comment.
     */
    public function isReply(): bool
    {
        return $this->parentId !== null && $this->parentId > 0;
    }

    /**
     * Checks if this comment was authored by the specified user.
     */
    public function isMine(?int $userId): bool
    {
        return $userId !== null && $this->owner === $userId;
    }

    /**
     * Checks if comment has any attached files.
     */
    public function hasAttachments(): bool
    {
        return !empty($this->attachments);
    }

    /**
     * Author user ID alias for Twig.
     */
    public function getAuthorId(): int
    {
        return $this->owner;
    }

    /**
     * Context badge text if this comment belongs to a different module in rollup.
     */
    public function getContextBadge(): ?string
    {
        $ref = $this->subprocessRef ?? $this->processRef ?? $this->relatedPartyRef;
        if ($ref === null) {
            return null;
        }

        return CommentHydrator::formatRefLabel($ref);
    }

    public function hasContextBadge(): bool
    {
        return $this->getContextBadge() !== null;
    }

    /**
     * Computes author initials for avatar rendering.
     */
    public function authorInitials(): string
    {
        $name = trim($this->authorName);
        if ($name === '') {
            return '?';
        }

        $parts = preg_split('/\s+/u', $name);
        if (empty($parts)) {
            return mb_strtoupper(mb_substr($name, 0, 1));
        }

        $first = mb_substr($parts[0], 0, 1);
        $second = isset($parts[1]) ? mb_substr($parts[1], 0, 1) : '';

        return mb_strtoupper($first . $second);
    }

    /**
     * Truncates content to specified max length with ellipsis.
     */
    public function contentSnippet(int $limit = 50): string
    {
        $clean = strip_tags($this->content);
        if (mb_strlen($clean) <= $limit) {
            return $clean;
        }

        return mb_substr($clean, 0, $limit) . '...';
    }

    /**
     * Relative time string alias for Twig.
     */
    public function relativeTime(): string
    {
        return $this->formatRelativeTime();
    }

    /**
     * Formatted created at date string.
     */
    public function formattedCreatedAt(): string
    {
        return $this->createdAt;
    }

    /**
     * Content HTML property access.
     */
    public function getContentHtml(): string
    {
        return htmlspecialchars($this->content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Parent author name if this is a reply.
     */
    public function getParentAuthorName(): ?string
    {
        return $this->parentComment?->authorName;
    }

    /**
     * Parent content snippet if this is a reply.
     */
    public function getParentSnippet(): ?string
    {
        return $this->parentComment?->contentSnippet(60);
    }

    /**
     * Magic getter for Twig property access.
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'authorId'         => $this->owner,
            'contentHtml'      => htmlspecialchars($this->content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'contextBadge'     => $this->getContextBadge(),
            'parentAuthorName' => $this->getParentAuthorName(),
            'parentSnippet'    => $this->getParentSnippet(),
            default            => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array(
            $name,
            ['authorId', 'contentHtml', 'contextBadge', 'parentAuthorName', 'parentSnippet'],
            true
        );
    }

    /**
     * Static factory creating entity from associative array.
     *
     * @param array<string, mixed>          $data
     * @param array<int, CommentAttachment> $attachments
     * @param self|null                     $parent
     */
    public static function fromArray(array $data, array $attachments = [], ?self $parent = null): self
    {
        return CommentHydrator::fromArray($data, $attachments, $parent);
    }

    /**
     * Formats comment creation timestamp into human-readable relative string.
     */
    public function formatRelativeTime(?int $referenceTs = null): string
    {
        return CommentHydrator::formatRelativeTime($this->createdAt, $referenceTs);
    }

    /**
     * Returns a clone with assigned parent comment reference.
     */
    public function withParent(?self $parent): self
    {
        return CommentHydrator::copyWith($this, ['parentComment' => $parent]);
    }

    /**
     * Returns a clone with attached files array.
     *
     * @param array<int, CommentAttachment> $attachments
     */
    public function withAttachments(array $attachments): self
    {
        return CommentHydrator::copyWith($this, ['attachments' => $attachments]);
    }

    /**
     * Exports comment entity state to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'parent_id'         => $this->parentId,
            'content'           => $this->content,
            'is_pinned'         => $this->isPinned,
            'is_verified'       => $this->isVerified,
            'target_module'     => $this->targetModule,
            'target_record_id'  => $this->targetRecordId,
            'related_party_ref' => $this->relatedPartyRef,
            'company_id'        => $this->companyId,
            'partner_id'        => $this->partnerId,
            'contact_id'        => $this->contactId,
            'process_ref'       => $this->processRef,
            'project_id'        => $this->projectId,
            'contract_id'       => $this->contractId,
            'subprocess_ref'    => $this->subprocessRef,
            'ticket_id'         => $this->ticketId,
            'task_id'           => $this->taskId,
            'stage_id'          => $this->stageId,
            'owner'             => $this->owner,
            'author_name'       => $this->authorName,
            'author_avatar'     => $this->authorAvatar,
            'created_at'        => $this->createdAt,
            'updated_at'        => $this->updatedAt,
            'relative_time'     => $this->formatRelativeTime(),
            'is_reply'          => $this->isReply(),
            'parent'            => $this->parentComment?->toArray(),
            'attachments'       => array_map(
                static fn(CommentAttachment $a): array => $a->toArray(),
                $this->attachments
            ),
        ];
    }

    /**
     * Serializes entity to JSON.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
