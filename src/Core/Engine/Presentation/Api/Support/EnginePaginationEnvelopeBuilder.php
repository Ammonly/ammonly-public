<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;

/**
 * Builds backward-compatible Engine DataGrid and Timeline REST API envelopes
 * exposing top-level canonical `meta` (`page`, `per_page`, `total_count`, `total_pages`).
 *
 * @package App\Core\Engine\Presentation\Api\Support
 */
final readonly class EnginePaginationEnvelopeBuilder
{
    /**
     * Resolves bounded `[page, per_page]` pagination parameters for record timeline requests.
     *
     * @param array<string, mixed> $queryParams
     * @return array{0: int, 1: int}
     */
    public static function resolveTimelineBounds(array $queryParams): array
    {
        $page = max(1, min(GridRequest::MAX_PAGE, (int) ($queryParams['page'] ?? 1)));
        $rawPerPage = isset($queryParams['per_page']) && $queryParams['per_page'] !== ''
            ? $queryParams['per_page']
            : ($queryParams['limit'] ?? 20);
        $perPage = max(1, min(100, (int) $rawPerPage));

        return [$page, $perPage];
    }

    /**
     * Formats the standardized JSON envelope for `CentralEngineCrudApiController::actionList`.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public static function buildListPayload(GridResult $result, array $rows): array
    {
        $page = $result->gridRequest->page;
        $perPage = $result->gridRequest->limit;

        return [
            'success' => true,
            'status'  => true,
            'data'    => [
                'records'           => $rows,
                'total'             => $result->totalRecords,
                'total_count'       => $result->totalRecords,
                'page'              => $page,
                'per_page'          => $perPage,
                'limit'             => $perPage,
                'total_pages'       => $result->totalPages,
                'sort_by'           => $result->gridRequest->sortColumn,
                'sort_order'        => $result->gridRequest->sortDirection,
                'status_counts'     => $result->statusCounts,
                'available_letters' => $result->availableLetters,
                'facets'            => $result->facetsIncluded,
            ],
            'meta'    => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total_count' => $result->totalRecords,
                'total_pages' => $result->totalPages,
            ],
        ];
    }

    /**
     * Formats the standardized JSON envelope for `CentralEngineCrudApiController::actionTimeline`.
     *
     * @param list<array<string, mixed>> $events
     * @param array<string, string>      $fieldLabels
     * @return array<string, mixed>
     */
    public static function buildTimelinePayload(
        string $module,
        int $recordId,
        int $page,
        int $perPage,
        int $totalCount,
        array $events,
        array $fieldLabels,
    ): array {
        $totalPages = (int) ceil($totalCount / max(1, $perPage));

        return [
            'success' => true,
            'status'  => true,
            'data'    => [
                'module'       => $module,
                'record_id'    => $recordId,
                'count'        => count($events),
                'total_count'  => $totalCount,
                'page'         => $page,
                'per_page'     => $perPage,
                'limit'        => $perPage,
                'total_pages'  => $totalPages,
                'has_more'     => (($page - 1) * $perPage + $perPage) < $totalCount,
                'events'       => $events,
                'field_labels' => $fieldLabels,
            ],
            'meta'    => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total_count' => $totalCount,
                'total_pages' => $totalPages,
            ],
        ];
    }
}
