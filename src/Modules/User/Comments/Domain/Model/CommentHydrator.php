<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Hydrator and state transformation helper for Comment domain entities.
 *
 * @package App\Modules\Comments\Domain\Model
 */
final class CommentHydrator
{
    /**
     * Resolves attachments from raw input data.
     *
     * @param array<string, mixed>          $data
     * @param array<int, CommentAttachment> $attachments
     * @return array<int, CommentAttachment>
     */
    public static function resolveAttachments(array $data, array $attachments): array
    {
        if ($attachments !== []) {
            return $attachments;
        }

        $rawAttachments = (array) ($data['attachments'] ?? []);
        $resolved = [];
        foreach ($rawAttachments as $att) {
            if ($att instanceof CommentAttachment) {
                $resolved[] = $att;
            } elseif (is_array($att)) {
                $resolved[] = CommentAttachment::fromArray($att);
            }
        }

        return $resolved;
    }

    /**
     * Resolves parent comment from input data.
     *
     * @param array<string, mixed> $data
     */
    public static function resolveParentComment(array $data, ?Comment $parent): ?Comment
    {
        if ($parent !== null || empty($data['parent']) || !is_array($data['parent'])) {
            return $parent;
        }

        return self::fromArray($data['parent']);
    }

    /**
     * Static factory creating entity from associative array.
     *
     * @param array<string, mixed>          $data
     * @param array<int, CommentAttachment> $attachments
     */
    public static function fromArray(array $data, array $attachments = [], ?Comment $parent = null): Comment
    {
        $resolvedAttachments = self::resolveAttachments($data, $attachments);
        $resolvedParent = self::resolveParentComment($data, $parent);

        return new Comment(
            id:              (int) ($data['id'] ?? 0),
            parentId:        !empty($data['parent_id']) ? (int) $data['parent_id'] : null,
            content:         (string) ($data['content'] ?? ''),
            isPinned:        (bool) ($data['is_pinned'] ?? false),
            isVerified:      (bool) ($data['is_verified'] ?? false),
            targetModule:    (string) ($data['target_module'] ?? ''),
            targetRecordId:  (int) ($data['target_record_id'] ?? 0),
            relatedPartyRef: !empty($data['related_party_ref']) ? (string) $data['related_party_ref'] : null,
            companyId:       !empty($data['company_id']) ? (int) $data['company_id'] : null,
            partnerId:       !empty($data['partner_id']) ? (int) $data['partner_id'] : null,
            contactId:       !empty($data['contact_id']) ? (int) $data['contact_id'] : null,
            processRef:      !empty($data['process_ref']) ? (string) $data['process_ref'] : null,
            projectId:       !empty($data['project_id']) ? (int) $data['project_id'] : null,
            contractId:      !empty($data['contract_id']) ? (int) $data['contract_id'] : null,
            subprocessRef:   !empty($data['subprocess_ref']) ? (string) $data['subprocess_ref'] : null,
            ticketId:        !empty($data['ticket_id']) ? (int) $data['ticket_id'] : null,
            taskId:          !empty($data['task_id']) ? (int) $data['task_id'] : null,
            stageId:         !empty($data['stage_id']) ? (int) $data['stage_id'] : null,
            owner:           (int) ($data['owner'] ?? $data['author_id'] ?? 0),
            authorName:      (string) ($data['author_name'] ?? ''),
            authorAvatar:    !empty($data['author_avatar']) ? (string) $data['author_avatar'] : null,
            createdAt:       (string) ($data['created_at'] ?? date('Y-m-d H:i:s')),
            updatedAt:       (string) ($data['updated_at'] ?? date('Y-m-d H:i:s')),
            attachments:     $resolvedAttachments,
            parentComment:   $resolvedParent
        );
    }

    /**
     * Formats reference string into human label.
     */
    public static function formatRefLabel(string $ref): string
    {
        $parts = explode(':', $ref, 2);
        $mod = $parts[0] ?? '';
        $id = $parts[1] ?? '';

        $modName = match ($mod) {
            'tickets'        => 'Ticket',
            'contracts'      => 'Contract',
            'projects'       => 'Project',
            'project_tasks'  => 'Task',
            'project_stages' => 'Stage',
            'companies'      => 'Company',
            'partners'       => 'Partner',
            'contacts'       => 'Contact',
            default          => ucfirst($mod),
        };

        return $modName . ' #' . $id;
    }

    /**
     * Formats creation timestamp into human-readable relative string.
     */
    public static function formatRelativeTime(string $createdAt, ?int $referenceTs = null): string
    {
        if ($createdAt === '') {
            return '';
        }

        $createdTs = strtotime($createdAt);
        if ($createdTs === false) {
            return $createdAt;
        }

        $now = $referenceTs ?? time();
        $diff = max(0, $now - $createdTs);

        return match (true) {
            $diff < 60 => 'just now',
            $diff < 3600 => ((int) floor($diff / 60)) . ' min ago',
            $diff < 86400 => ((int) floor($diff / 3600)) . ' hours ago',
            $diff < 172800 => 'yesterday at ' . date('H:i', $createdTs),
            default => date('Y-m-d H:i', $createdTs),
        };
    }

    /**
     * Creates a mutated copy of a comment entity.
     *
     * @param array<string, mixed> $overrides Overridden properties.
     */
    public static function copyWith(Comment $comment, array $overrides): Comment
    {
        $d = $comment->toArray();
        $d['attachments'] = $comment->attachments;
        $d['parentComment'] = $comment->parentComment;
        $m = array_merge($d, $overrides);

        return new Comment(
            id:                $m['id'],
            parentId:          self::resolveNullableInt($overrides, 'parentId', 'parent_id', $comment->parentId),
            content:           $m['content'],
            isPinned:          (bool) ($m['isPinned'] ?? $m['is_pinned']),
            isVerified:        (bool) ($m['isVerified'] ?? $m['is_verified']),
            targetModule:      $m['targetModule'] ?? $m['target_module'],
            targetRecordId:    (int) ($m['targetRecordId'] ?? $m['target_record_id']),
            relatedPartyRef:   $m['relatedPartyRef'] ?? $m['related_party_ref'],
            companyId:         self::resolveNullableInt($overrides, 'companyId', 'company_id', $comment->companyId),
            partnerId:         self::resolveNullableInt($overrides, 'partnerId', 'partner_id', $comment->partnerId),
            contactId:         self::resolveNullableInt($overrides, 'contactId', 'contact_id', $comment->contactId),
            processRef:        $m['processRef'] ?? $m['process_ref'],
            projectId:         self::resolveNullableInt($overrides, 'projectId', 'project_id', $comment->projectId),
            contractId:        self::resolveNullableInt($overrides, 'contractId', 'contract_id', $comment->contractId),
            subprocessRef:     $m['subprocessRef'] ?? $m['subprocess_ref'],
            ticketId:          self::resolveNullableInt($overrides, 'ticketId', 'ticket_id', $comment->ticketId),
            taskId:            self::resolveNullableInt($overrides, 'taskId', 'task_id', $comment->taskId),
            stageId:           self::resolveNullableInt($overrides, 'stageId', 'stage_id', $comment->stageId),
            owner:             (int) $m['owner'],
            authorName:        $m['authorName'] ?? $m['author_name'],
            authorAvatar:      $m['authorAvatar'] ?? $m['author_avatar'],
            createdAt:         $m['createdAt'] ?? $m['created_at'],
            updatedAt:         $m['updatedAt'] ?? $m['updated_at'],
            attachments:       $m['attachments'],
            parentComment:     $m['parentComment']
        );
    }

    /**
     * Resolves an optional integer property from camelCase/snake_case overrides or preserves the existing value.
     *
     * @param array<string, mixed> $overrides
     */
    private static function resolveNullableInt(
        array $overrides,
        string $camelKey,
        string $snakeKey,
        ?int $current
    ): ?int {
        if (array_key_exists($camelKey, $overrides)) {
            return $overrides[$camelKey] !== null ? (int) $overrides[$camelKey] : null;
        }
        if (array_key_exists($snakeKey, $overrides)) {
            return $overrides[$snakeKey] !== null ? (int) $overrides[$snakeKey] : null;
        }

        return $current;
    }
}
