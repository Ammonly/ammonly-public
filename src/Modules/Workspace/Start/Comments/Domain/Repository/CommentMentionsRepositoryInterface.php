<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for mentions token resolution, read watermarks, and candidate queries.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Repository
 */
interface CommentMentionsRepositoryInterface
{
    /**
     * Fetches direct user mention profile (`username` and `comments_read_watermark_at`) in a single query.
     *
     * @return array{username: string|null, watermark: string|null}
     */
    public function findUserProfileAndWatermark(int $userId): array;

    /**
     * Fetches user read watermark timestamp.
     */
    public function getUserWatermark(int $userId): ?string;

    /**
     * Updates user read watermark to the given timestamp.
     */
    public function markAllAsRead(int $userId, string $timestamp): void;

    /**
     * Advances user read watermark up to the creation timestamp of the specified comment.
     */
    public function markAsReadUpToComment(int $userId, int $commentId): void;

    /**
     * Fetches active direct mention tokens (username) for the user.
     *
     * @return list<string>
     */
    public function findDirectTokens(int $userId): array;

    /**
     * Fetches active organizational structure mention tokens for the user.
     *
     * @return list<string>
     */
    public function findStructureTokens(int $userId): array;

    /**
     * Fetches active candidate mention comment rows matching any token and optional search term.
     *
     * @param list<string> $tokens
     * @return array<int, array<string, mixed>>
     */
    public function fetchCandidateMentions(
        array $tokens,
        string $searchQuery = '',
        ?int $excludeOwnerId = null,
        ?string $afterWatermark = null
    ): array;
}
