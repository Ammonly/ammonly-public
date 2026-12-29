<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Start\Comments\Domain\Model\Comment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentAttachment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentFilterScope;

/**
 * Repository interface for comment persistence and stream resolution.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Repository
 */
interface CommentRepositoryInterface
{
    /**
     * Finds stream of comments related to target record and its hierarchy rollup.
     *
     * @param string             $module        Target module machine name.
     * @param int                $recordId      Target record ID.
     * @param CommentFilterScope $scope         Active filter scope.
     * @param int|null           $currentUserId Current logged user ID for 'mine' scope.
     * @param int                $limit         Limit of comments to retrieve.
     * @param int                $offset        Offset for pagination.
     * @return array<int, Comment> List of comments ordered chronologically.
     */
    public function findStream(
        string $module,
        int $recordId,
        CommentFilterScope $scope,
        ?int $currentUserId,
        int $limit = 100,
        int $offset = 0,
        ?PermissionContext $context = null
    ): array;

    /**
     * Counts comments matching scope and hierarchy rollup.
     *
     * @param string                 $module        Target module name.
     * @param int                    $recordId      Target record ID.
     * @param CommentFilterScope     $scope         Active filter scope.
     * @param int|null               $currentUserId Current logged user ID.
     * @param PermissionContext|null $context       Optional CBAC permission context.
     * @return int Total matching comments count.
     */
    public function countStream(
        string $module,
        int $recordId,
        CommentFilterScope $scope,
        ?int $currentUserId,
        ?PermissionContext $context = null
    ): int;

    /**
     * Obtains aggregate counts for all filter tabs [all, mine, pinned, verified].
     *
     * @param string                 $module        Target module name.
     * @param int                    $recordId      Target record ID.
     * @param int|null               $currentUserId Current logged user ID.
     * @param PermissionContext|null $context       Optional CBAC permission context.
     * @return array{all: int, mine: int, pinned: int, verified: int}
     */
    public function getStreamCounts(
        string $module,
        int $recordId,
        ?int $currentUserId,
        ?PermissionContext $context = null
    ): array;

    /**
     * Finds a single comment by ID with loaded attachments and parent.
     *
     * @param int $commentId Comment primary key.
     * @return Comment|null Comment entity or null.
     */
    public function findById(int $commentId): ?Comment;

    /**
     * Persists a new comment into database and returns its new ID.
     *
     * @param Comment $comment Comment entity to insert.
     * @return int Inserted comment primary key ID.
     */
    public function save(Comment $comment): int;

    /**
     * Toggles pinned highlight state for a comment.
     *
     * @param int $commentId Comment ID.
     * @return bool New pinned state (true=pinned, false=unpinned).
     */
    public function togglePin(int $commentId): bool;

    /**
     * Toggles verified state for a comment.
     *
     * @param int $commentId Comment ID.
     * @return bool New verified state (true=verified, false=unverified).
     */
    public function toggleVerify(int $commentId): bool;

    /**
     * Marks a comment as deleted (record_status = 3 or hard delete).
     *
     * @param int $commentId Comment ID.
     * @return bool True if record was updated.
     */
    public function delete(int $commentId): bool;

    /**
     * Persists an uploaded comment attachment record.
     *
     * @param CommentAttachment $attachment Attachment entity.
     * @return int New attachment ID.
     */
    public function saveAttachment(CommentAttachment $attachment): int;

    /**
     * Finds comment attachment by primary key ID.
     *
     * @param int $attachmentId Attachment ID.
     * @return CommentAttachment|null Found attachment or null.
     */
    public function findAttachmentById(int $attachmentId): ?CommentAttachment;

    /**
     * Finds comment attachment by secure public token.
     *
     * @param string $token Secure random token.
     * @return CommentAttachment|null Found attachment or null.
     */
    public function findAttachmentByToken(string $token): ?CommentAttachment;

    /**
     * Removes an attachment record.
     *
     * @param int $attachmentId Attachment ID.
     * @return bool True on success.
     */
    public function deleteAttachment(int $attachmentId): bool;
}
