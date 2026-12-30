<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Hydrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Comments\Domain\Model\Comment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentAttachment;
use PDO;

/**
 * Hydrates Comment domain aggregates with attachments, author profiles, and active parent threads across tiers.
 *
 * Soft-deleted/hidden parent comments (`special_access !== 1`) are never leaked and instead produce a
 * redacted placeholder parent summary.
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Hydrator
 */
final readonly class CommentRelationHydrator
{
    public const string REDACTED_PARENT_CONTENT = '[Deleted comment]';
    public const string REDACTED_PARENT_AUTHOR = '[Deleted]';

    private string $tableComments;
    private string $safeAttachments;
    private string $safeComments;
    private string $safeUsers;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $prefix = ($tablePrefix !== null && $tablePrefix !== '')
            ? $tablePrefix
            : (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix('comments');
        $this->tableComments = $prefix . 'mod_comments_records';
        $this->safeAttachments = SqlIdentifierValidator::quote($prefix . 'mod_comment_attachments_records');
        $this->safeComments = SqlIdentifierValidator::quote($this->tableComments);
        $this->safeUsers = SqlIdentifierValidator::quote(AppTier::requireFromPrefix($prefix)->usersTable());
    }

    private function getSelectCommentsBase(): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tableComments);
        $originCols = isset($cols['author_display_name'], $cols['author_origin_type'])
            ? 'c.author_display_name, c.author_origin_type, '
            : '';

        return 'SELECT c.id, c.parent_id, c.content, c.is_pinned, c.is_verified, '
            . 'c.target_module, c.target_record_id, c.related_party_ref, c.company_id, '
            . 'c.partner_id, c.contact_id, c.process_ref, c.project_id, c.contract_id, '
            . 'c.subprocess_ref, c.ticket_id, c.task_id, c.stage_id, c.owner, '
            . $originCols
            . 'c.created_at, c.updated_at, u.username, u.first_name, u.last_name '
            . 'FROM ' . $this->safeComments . ' c '
            . 'LEFT JOIN ' . $this->safeUsers . ' u ON u.id = c.owner';
    }

    private function getSelectAttachmentsBase(): string
    {
        return 'SELECT id, comment_id, file_name, file_path, file_size, '
            . 'file_extension, mime_type, token, created_by, created_at '
            . 'FROM ' . $this->safeAttachments;
    }

    /**
     * Hydrates comments and batch-loads related attachments and active parent threads.
     *
     * @param array<int, array<string, mixed>> $rows Database result rows.
     * @return array<int, Comment> Hydrated comment domain models.
     */
    public function hydrateCommentsWithRelations(array $rows): array
    {
        $commentIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $attachmentsMap = $this->loadAttachmentsForCommentIds($commentIds);
        $parentMap = $this->loadParentsForRows($rows);

        $comments = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $parentId = !empty($row['parent_id']) ? (int) $row['parent_id'] : null;
            $parent = $parentId !== null
                ? ($parentMap[$parentId] ?? $this->buildRedactedParent($parentId, $row))
                : null;
            $row['author_name'] = $this->formatAuthorName($row);

            $comments[] = Comment::fromArray($row, $attachmentsMap[$id] ?? [], $parent);
        }

        return $comments;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, Comment>
     */
    public function hydrateStream(array $rows): array
    {
        return $this->hydrateCommentsWithRelations($rows);
    }

    /** @param array<string, mixed> $row */
    public function hydrateSingle(array $row): ?Comment
    {
        $comments = $this->hydrateCommentsWithRelations([$row]);

        return $comments[0] ?? null;
    }

    /**
     * @param array<int, int> $commentIds
     * @return array<int, array<int, CommentAttachment>>
     */
    public function loadAttachmentsForCommentIds(array $commentIds): array
    {
        if ($commentIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($commentIds), '?'));
        $sql = $this->getSelectAttachmentsBase() . " WHERE comment_id IN ({$placeholders})";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($commentIds));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $map = [];
        foreach ($rows as $row) {
            $cid = (int) $row['comment_id'];
            $map[$cid][] = $this->hydrateAttachment($row);
        }

        return $map;
    }

    /**
     * Eager loads ONLY active parent comments (`special_access = 1`) for hierarchical thread display.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, Comment>
     */
    public function loadParentsForRows(array $rows): array
    {
        $parentIds = array_values(array_filter(array_unique(array_map(
            static fn(array $r): int => (int) ($r['parent_id'] ?? 0),
            $rows
        ))));

        if ($parentIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($parentIds), '?'));
        $sql = $this->getSelectCommentsBase()
            . " WHERE c.id IN ({$placeholders}) AND c.special_access = " . SpecialAccess::AVAILABLE;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($parentIds);
        $pRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $map = [];
        foreach ($pRows as $pRow) {
            $pid = (int) $pRow['id'];
            $map[$pid] = new Comment(
                id:              $pid,
                parentId:        null,
                content:         (string) $pRow['content'],
                isPinned:        (bool) ($pRow['is_pinned'] ?? false),
                isVerified:      (bool) ($pRow['is_verified'] ?? false),
                targetModule:    (string) $pRow['target_module'],
                targetRecordId:  (int) $pRow['target_record_id'],
                relatedPartyRef: null,
                companyId:       null,
                partnerId:       null,
                contactId:       null,
                processRef:      null,
                projectId:       null,
                contractId:      null,
                subprocessRef:   null,
                ticketId:        null,
                taskId:          null,
                stageId:         null,
                owner:           (int) $pRow['owner'],
                authorName:      $this->formatAuthorName($pRow),
                authorAvatar:    null,
                createdAt:       (string) $pRow['created_at'],
                updatedAt:       (string) $pRow['updated_at']
            );
        }

        return $map;
    }

    /** @param array<string, mixed> $childRow */
    private function buildRedactedParent(int $parentId, array $childRow): Comment
    {
        return new Comment(
            id:              $parentId,
            parentId:        null,
            content:         self::REDACTED_PARENT_CONTENT,
            isPinned:        false,
            isVerified:      false,
            targetModule:    (string) ($childRow['target_module'] ?? ''),
            targetRecordId:  (int) ($childRow['target_record_id'] ?? 0),
            relatedPartyRef: null,
            companyId:       null,
            partnerId:       null,
            contactId:       null,
            processRef:      null,
            projectId:       null,
            contractId:      null,
            subprocessRef:   null,
            ticketId:        null,
            taskId:          null,
            stageId:         null,
            owner:           0,
            authorName:      self::REDACTED_PARENT_AUTHOR,
            authorAvatar:    null,
            createdAt:       '',
            updatedAt:       ''
        );
    }

    /** @param array<string, mixed> $row */
    public function formatAuthorName(array $row): string
    {
        $origin = strtolower(trim((string) ($row['author_origin_type'] ?? '')));
        $customAuthor = trim((string) ($row['author_display_name'] ?? ''));
        if ($customAuthor !== '' && in_array($origin, ['cms_customer', 'helpdesk_contact', 'portal'], true)) {
            return $customAuthor;
        }
        $first = trim((string) ($row['first_name'] ?? ''));
        $last = trim((string) ($row['last_name'] ?? ''));
        $full = trim($first . ' ' . $last);
        if ($full !== '') {
            return $full;
        }

        return $customAuthor !== '' ? $customAuthor : (string) ($row['username'] ?? 'User');
    }

    /** @param array<string, mixed> $row */
    public function hydrateAttachment(array $row): CommentAttachment
    {
        return new CommentAttachment(
            id:            (int) $row['id'],
            commentId:     (int) $row['comment_id'],
            fileName:      (string) $row['file_name'],
            filePath:      (string) $row['file_path'],
            fileSize:      (int) $row['file_size'],
            fileExtension: (string) $row['file_extension'],
            mimeType:      (string) $row['mime_type'],
            token:         (string) $row['token'],
            createdBy:     (int) ($row['created_by'] ?? 1),
            createdAt:     (string) ($row['created_at'] ?? date('Y-m-d H:i:s'))
        );
    }
}
