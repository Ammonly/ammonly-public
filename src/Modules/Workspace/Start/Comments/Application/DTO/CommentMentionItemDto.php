<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use JsonSerializable;

/**
 * Data transfer object representing a single comment mention on the timeline.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\DTO
 */
final readonly class CommentMentionItemDto implements JsonSerializable
{
    /**
     * CommentMentionItemDto constructor.
     */
    public function __construct(
        public int $id,
        public string $content,
        public string $formattedContent,
        public string $createdAt,
        public string $createdAtRelative,
        public int $authorId,
        public string $authorName,
        public ?string $authorAvatar,
        public bool $isRead,
        public string $targetModule,
        public int $targetRecordId,
        public string $targetRecordTitle,
        public ?int $companyId = null,
        public ?string $companyTitle = null,
        public ?int $projectId = null,
        public ?string $projectTitle = null,
        public ?int $ticketId = null,
        public ?string $ticketTitle = null,
        public ?int $taskId = null,
        public ?string $taskTitle = null,
        public string $matchedMentionType = 'direct_user',
        public string $matchedMentionLabel = ''
    ) {
    }

    /**
     * Exports DTO state as associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                    => $this->id,
            'content'               => $this->content,
            'formatted_content'     => $this->formattedContent,
            'created_at'            => $this->createdAt,
            'created_at_relative'   => $this->createdAtRelative,
            'author_id'             => $this->authorId,
            'author_name'           => $this->authorName,
            'author_avatar'         => $this->authorAvatar,
            'is_read'               => $this->isRead,
            'target_module'         => $this->targetModule,
            'target_record_id'      => $this->targetRecordId,
            'target_record_title'   => $this->targetRecordTitle,
            'company_id'            => $this->companyId,
            'company_title'         => $this->companyTitle,
            'project_id'            => $this->projectId,
            'project_title'         => $this->projectTitle,
            'ticket_id'             => $this->ticketId,
            'ticket_title'          => $this->ticketTitle,
            'task_id'               => $this->taskId,
            'task_title'            => $this->taskTitle,
            'matched_mention_type'  => $this->matchedMentionType,
            'matched_mention_label' => $this->matchedMentionLabel,
        ];
    }

    /**
     * Serializes DTO to JSON.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
