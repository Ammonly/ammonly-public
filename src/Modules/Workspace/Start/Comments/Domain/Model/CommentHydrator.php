<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Hydrator and state transformation helper for Comment domain entities.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Model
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
     * Formats creation timestamp into locale- and timezone-aware relative string without outer layer dependencies.
     */
    public static function formatRelativeTime(
        string $createdAt,
        ?int $referenceTs = null,
        ?string $locale = null,
        ?string $timezone = null,
    ): string {
        $parsed = self::parseTimestamp($createdAt, $timezone);
        if ($createdAt === '' || $parsed === null) {
            return $createdAt;
        }

        $now = $referenceTs ?? time();
        $diff = max(0, $now - $parsed->getTimestamp());
        if ($diff >= 172800) {
            return $parsed->format('Y-m-d H:i');
        }

        $lang = strtolower(substr(trim((string) ($locale ?? 'en')), 0, 2));

        return self::renderRelativeDuration($diff, preg_match('/^[a-z]{2}$/', $lang) === 1 ? $lang : 'en');
    }

    private static function parseTimestamp(string $raw, ?string $timezone): ?DateTimeImmutable
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($trimmed);
            if ($timezone !== null && $timezone !== '') {
                $dt = $dt->setTimezone(new DateTimeZone($timezone));
            }

            return $dt;
        } catch (Exception $e) {
            error_log('[CommentHydrator] Invalid timestamp or timezone: ' . $e->getMessage());

            return null;
        }
    }

    private static function renderRelativeDuration(int $diffSeconds, string $lang): string
    {
        if ($diffSeconds < 45) {
            [$key, $count, $fallback] = ['datetime.relative.just_now', 0, 'just now'];
        } elseif ($diffSeconds < 3600) {
            $mins = max(1, (int) floor($diffSeconds / 60));
            [$key, $count, $fallback] = ['datetime.relative.minutes_ago', $mins, $mins . ' min ago'];
        } elseif ($diffSeconds < 86400) {
            $hours = max(1, (int) floor($diffSeconds / 3600));
            $enFallback = $hours === 1 ? '1 hour ago' : ($hours . ' hours ago');
            [$key, $count, $fallback] = ['datetime.relative.hours_ago', $hours, $enFallback];
        } else {
            [$key, $count, $fallback] = ['datetime.relative.yesterday', 1, 'yesterday'];
        }

        return self::translateRelativeKey($key, $count, $lang, $fallback);
    }

    private static function translateRelativeKey(string $key, int $count, string $lang, string $fallback): string
    {
        $file = $lang !== 'en' ? dirname(__DIR__, 7) . "/resources/translations/{$lang}/app_part18.php" : '';
        $catalog = ($file !== '' && is_file($file)) ? require $file : null;
        $tpl = is_array($catalog) && isset($catalog[$key]) && is_string($catalog[$key]) ? $catalog[$key] : '';
        if ($tpl === '') {
            return $fallback;
        }
        $icu = (str_contains($tpl, 'plural') && class_exists(\MessageFormatter::class))
            ? \MessageFormatter::formatMessage($lang, $tpl, ['count' => $count])
            : false;

        return (is_string($icu) && $icu !== '')
            ? $icu
            : strtr($tpl, ['{count}' => (string) $count, '%count%' => (string) $count]);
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
