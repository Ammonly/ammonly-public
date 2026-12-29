<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Start\Comments\Domain\Model\Comment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentFilterScope;
use JsonSerializable;

/**
 * Data transfer object encapsulating a loaded comment stream with filter counts.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\DTO
 */
final readonly class CommentStreamDto implements JsonSerializable
{
    /**
     * CommentStreamDto constructor.
     *
     * @param array<int, Comment>                                     $comments
     * @param array{all: int, mine: int, pinned: int, verified: int} $counts
     */
    public function __construct(
        public array $comments,
        public CommentFilterScope $scope,
        public array $counts,
        public int $totalCount,
        public string $targetModule,
        public int $targetRecordId,
        public ?int $currentUserId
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
            'comments'         => array_map(static fn(Comment $c): array => $c->toArray(), $this->comments),
            'scope'            => $this->scope->value,
            'counts'           => $this->counts,
            'total_count'      => $this->totalCount,
            'target_module'    => $this->targetModule,
            'target_record_id' => $this->targetRecordId,
            'current_user_id'  => $this->currentUserId,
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
