<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use JsonSerializable;

/**
 * Data transfer object encapsulating the full Mentions Inbox view state.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\DTO
 */
final readonly class CommentMentionsInboxDto implements JsonSerializable
{
    /**
     * CommentMentionsInboxDto constructor.
     *
     * @param array<int, CommentMentionItemDto> $items Mentions list.
     * @param array<string, int>                $counts Counts by scope tab.
     */
    public function __construct(
        public array $items,
        public string $scope,
        public array $counts,
        public int $unreadCount,
        public string $searchQuery = '',
        public ?string $watermarkAt = null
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
            'items'        => array_map(static fn(CommentMentionItemDto $i): array => $i->toArray(), $this->items),
            'scope'        => $this->scope,
            'counts'       => $this->counts,
            'unread_count' => $this->unreadCount,
            'search_query' => $this->searchQuery,
            'watermark_at' => $this->watermarkAt,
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
