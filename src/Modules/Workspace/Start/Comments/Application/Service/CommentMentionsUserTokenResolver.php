<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentMentionsInboxRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Infrastructure\Repository\SqlCommentMentionsInboxRepository;
use DateTimeImmutable;
use PDO;

/**
 * Resolves user tokens, mention entities, and watermark read timestamps for comments inbox.
 */
final readonly class CommentMentionsUserTokenResolver
{
    private CommentMentionsInboxRepositoryInterface $repository;

    public function __construct(
        PDO|CommentMentionsInboxRepositoryInterface $source,
        string $tableUsers = '',
        string $tableStructure = '',
        string $tableRelStructure = '',
        string $tableComments = '',
    ) {
        $this->repository = $source instanceof CommentMentionsInboxRepositoryInterface
            ? $source
            : new SqlCommentMentionsInboxRepository(
                $source,
                $tableComments,
                $tableUsers,
                $tableStructure,
                $tableRelStructure
            );
    }

    /**
     * Resolves user watermark timestamp from database.
     */
    public function getUserWatermark(int $userId): ?string
    {
        return $this->repository->getUserWatermark($userId);
    }

    /**
     * Marks all mentions as read up to current timestamp.
     */
    public function markAllAsRead(int $userId): void
    {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s.u');
        $this->repository->markAllAsRead($userId, $now);
    }

    /**
     * Marks mentions as read up to the creation date of a specific comment.
     */
    public function markAsReadUpToComment(int $userId, int $commentId): void
    {
        $this->repository->markAsReadUpToComment($userId, $commentId);
    }

    /**
     * Resolves all direct user tokens and associated structure tokens for the user.
     *
     * @return array{direct: array<int, string>, structure: array<int, string>, all: array<int, string>}
     */
    public function resolveUserMentionTokens(int $userId): array
    {
        return $this->repository->resolveUserMentionTokens($userId);
    }
}
