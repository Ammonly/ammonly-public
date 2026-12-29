<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Read-model repository contract for paginated active menu records with owner scoping and search filtering.
 *
 * @package App\Modules\Panel\System\Menu\Domain\Repository
 */
interface MenuRecordsQueryRepositoryInterface
{
    /**
     * Queries active (`special_access = 1`) menu records with pagination, sorting, search, and optional owner filter.
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function fetchPaginatedActiveRecords(
        int $page,
        int $limit,
        string $sortColumn,
        string $sortDirection,
        string $searchTerm = '',
        ?int $scopedOwnerId = null,
    ): array;
}
