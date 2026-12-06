<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * DataGrid Result Data Container.
 *
 * Holds row dataset, total record count, pagination metadata, and active request state.
 *
 * @package App\Core\Grid
 */
final readonly class GridResult
{
    public int $totalPages;
    public int $startRecord;
    public int $endRecord;

    /**
     * GridResult constructor.
     *
     * @param array<int, array<string, mixed>> $rows             Dataset rows array.
     * @param int                              $totalRecords     Total count of matching records across all pages.
     * @param GridRequest                      $gridRequest      Active GridRequest state.
     * @param array<int, Column>               $columns          Array of Column instances.
     * @param array<string, int>               $statusCounts     Record counts grouped by lifecycle status.
     * @param list<string>|null                $availableLetters Distinct uppercase first letters when requested.
     * @param bool                             $facetsIncluded   False when total and status counts were not
     *                                                           computed because the client reuses its own.
     */
    public function __construct(
        public array $rows,
        public int $totalRecords,
        public GridRequest $gridRequest,
        public array $columns = [],
        public array $statusCounts = [],
        public ?array $availableLetters = null,
        public bool $facetsIncluded = true,
    ) {
        $this->totalPages = (int) ceil($totalRecords / max(1, $gridRequest->limit));
        $this->startRecord = $totalRecords > 0 ? (($gridRequest->page - 1) * $gridRequest->limit) + 1 : 0;
        $this->endRecord = min($totalRecords, $gridRequest->page * $gridRequest->limit);
    }
}
