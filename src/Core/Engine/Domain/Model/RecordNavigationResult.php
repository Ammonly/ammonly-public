<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Record Navigation Result Value Object.
 *
 * Immutable data structure representing record navigation metadata (previous, next,
 * current position, total records in active filter) within the Central Engine.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class RecordNavigationResult
{
    /**
     * RecordNavigationResult constructor.
     *
     * @param int|null $prevId          Previous record primary key, or null if at first position.
     * @param int|null $nextId          Next record primary key, or null if at last position.
     * @param int      $currentPosition 1-indexed position of the active record within the dataset.
     * @param int      $totalRecords    Total matching records in active filter/query.
     * @param int      $page            Current page number in the list window.
     * @param int      $totalPages      Total available pages.
     */
    public function __construct(
        public ?int $prevId,
        public ?int $nextId,
        public int  $currentPosition,
        public int  $totalRecords,
        public int  $page,
        public int  $totalPages,
    ) {
    }

    /**
     * Checks if a previous record exists.
     *
     * @return bool True if previous record exists.
     */
    public function hasPrev(): bool
    {
        return $this->prevId !== null;
    }

    /**
     * Checks if a next record exists.
     *
     * @return bool True if next record exists.
     */
    public function hasNext(): bool
    {
        return $this->nextId !== null;
    }

    /**
     * Converts navigation result to array format for API serialization.
     *
     * @return array{
     *     prev_id: int|null,
     *     next_id: int|null,
     *     current_position: int,
     *     total_records: int,
     *     page: int,
     *     total_pages: int,
     *     has_prev: bool,
     *     has_next: bool
     * } Array representation.
     */
    public function toArray(): array
    {
        return [
            'prev_id'          => $this->prevId,
            'next_id'          => $this->nextId,
            'current_position' => $this->currentPosition,
            'total_records'    => $this->totalRecords,
            'page'             => $this->page,
            'total_pages'      => $this->totalPages,
            'has_prev'         => $this->hasPrev(),
            'has_next'         => $this->hasNext(),
        ];
    }

    /**
     * Reconstructs navigation result from array representation.
     *
     * @param array<string, mixed> $data Array representation.
     * @return self Reconstructed navigation result.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            prevId: isset($data['prev_id']) ? (int) $data['prev_id'] : null,
            nextId: isset($data['next_id']) ? (int) $data['next_id'] : null,
            currentPosition: (int) ($data['current_position'] ?? 1),
            totalRecords: (int) ($data['total_records'] ?? 0),
            page: (int) ($data['page'] ?? 1),
            totalPages: (int) ($data['total_pages'] ?? 1),
        );
    }
}
