<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain persistence contract for querying comment @mentions inbox items, counts, tokens, and read watermarks.
 */
interface CommentMentionsInboxRepositoryInterface
{
    /**
     * Returns the user's persisted `comments_read_watermark_at` timestamp, or null when unset.
     */
    public function getUserWatermark(int $userId): ?string;

    /**
     * Updates the user's `comments_read_watermark_at` watermark to the provided timestamp.
     */
    public function markAllAsRead(int $userId, string $watermarkAt): void;

    /**
     * Monotonically advances the user's `comments_read_watermark_at` up to the target comment's `created_at`.
     */
    public function markAsReadUpToComment(int $userId, int $commentId): void;

    /**
     * Resolves direct username and active organizational structure mention tokens for a user.
     *
     * @return array{direct: list<string>, structure: list<string>, all: list<string>}
     */
    public function resolveUserMentionTokens(int $userId): array;

    /**
     * Fetches distinct candidate rows (`id`, `target_module`, `target_record_id`) matching a mention scope.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchScopeCandidateRows(
        string $tokenSql,
        string $scopeSql,
        string $searchSql,
        array $params,
    ): array;

    /**
     * Fetches paginated comment mention feed rows joined with author metadata.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchMentionFeedRows(
        string $tokenSql,
        string $scopeSql,
        string $searchSql,
        array $params,
        int $limit,
        int $offset,
    ): array;
}
