<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Start\Comments\Application\DTO\CommentStreamDto;
use App\Modules\Workspace\Start\Comments\Application\DTO\CreateCommentDto;
use App\Modules\Workspace\Start\Comments\Domain\Model\Comment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentAttachment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentFilterScope;

/**
 * Interface for CommentService.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
interface CommentServiceInterface
{
    /**
     * Retrieves conversation stream with filter scope and aggregate tab counts.
     */
    public function getStream(
        string $module,
        int $recordId,
        CommentFilterScope $scope,
        ?int $currentUserId,
        int $limit = 100,
        int $offset = 0,
        ?PermissionContext $context = null
    ): CommentStreamDto;

    /**
     * Retrieves aggregate counts for conversation filter scopes [all, mine, pinned, verified].
     *
     * @return array{all: int, mine: int, pinned: int, verified: int}
     */
    public function getStreamCounts(
        string $module,
        int $recordId,
        ?int $currentUserId,
        ?PermissionContext $context = null
    ): array;

    /**
     * Posts a new comment or reply with automatic hierarchy rollup and attachments.
     */
    public function createComment(CreateCommentDto $dto, int $authorUserId, string $authorName): Comment;

    /**
     * Toggles comment pinned highlight state.
     */
    public function togglePin(int $commentId): bool;

    /**
     * Toggles comment verified state for client portal.
     */
    public function toggleVerify(int $commentId): bool;

    /**
     * Deletes a comment with authorization verification.
     */
    public function deleteComment(int $commentId, ?int $currentUserId, bool $isAuthorized = false): bool;

    /**
     * Finds single comment attachment by secure public token.
     */
    public function findAttachmentByToken(string $token): ?CommentAttachment;

    /**
     * Finds single comment by primary key ID.
     */
    public function findCommentById(int $commentId): ?Comment;

    /**
     * Transforms comment content to rich sanitized HTML.
     */
    public function renderFormattedContent(string $rawContent): string;
}
