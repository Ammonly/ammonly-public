<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Start\Comments\Application\DTO\CommentMentionsInboxDto;

/**
 * Interface defining contract for querying mentions inbox and managing read watermarks.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
interface CommentMentionsQueryServiceInterface
{
    /**
     * Retrieves mentions inbox DTO for the given user, scope, and optional search query.
     */
    public function getInbox(
        int $userId,
        string $scope = 'unread',
        string $query = '',
        int $limit = 50,
        int $offset = 0,
        ?PermissionContext $context = null
    ): CommentMentionsInboxDto;

    /**
     * Gets unread mentions counter for topbar badge.
     */
    public function getUnreadCount(int $userId, ?PermissionContext $context = null): int;

    /**
     * Marks all mentions as read up to current timestamp.
     */
    public function markAllAsRead(int $userId): void;

    /**
     * Marks mentions as read up to the creation date of a specific comment.
     */
    public function markAsReadUpToComment(int $userId, int $commentId): void;
}
