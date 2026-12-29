<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuRecordsQueryRepositoryInterface;
use App\Modules\Panel\System\Menu\Infrastructure\Repository\SqlMenuRecordsQueryRepository;
use PDO;

/**
 * Application query service for paginated menu records with mandatory `special_access = 1`
 * and CBAC/record-level visibility filtering.
 */
final readonly class MenuRecordsQueryService
{
    private ?MenuRecordsQueryRepositoryInterface $queryRepository;

    public function __construct(
        ?object $pdo,
        ?string $tablePrefix = null,
    ) {
        if ($pdo instanceof MenuRecordsQueryRepositoryInterface) {
            $this->queryRepository = $pdo;
        } elseif ($pdo instanceof PDO) {
            $this->queryRepository = new SqlMenuRecordsQueryRepository($pdo, $tablePrefix);
        } else {
            $this->queryRepository = null;
        }
    }

    /**
     * Fetches paginated active menu records enforcing `special_access = 1` and record-level security.
     *
     * @return array{
     *     status: bool,
     *     page: int,
     *     limit: int,
     *     totalRecords: int,
     *     totalPages: int,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function fetchRecords(GridRequest $gridRequest, ?PermissionContext $ctx = null): array
    {
        if ($this->queryRepository === null) {
            return $this->emptyResult($gridRequest);
        }

        $limit = max(1, min($gridRequest->limit, 200));
        $page = max(1, $gridRequest->page);
        $search = trim((string) ($gridRequest->filters['label'] ?? $gridRequest->filters['q'] ?? ''));
        $scopedOwnerId = ($ctx !== null && $ctx->ownerScopeEnabled) ? $ctx->actorUserId : null;

        $result = $this->queryRepository->fetchPaginatedActiveRecords(
            $page,
            $limit,
            $gridRequest->sortColumn,
            $gridRequest->sortDirection,
            $search,
            $scopedOwnerId
        );

        return [
            'status'       => true,
            'page'         => $page,
            'limit'        => $limit,
            'totalRecords' => $result['total'],
            'totalPages'   => max(1, (int) ceil($result['total'] / $limit)),
            'rows'         => $result['rows'],
        ];
    }

    /**
     * @return array{
     *     status: bool,
     *     page: int,
     *     limit: int,
     *     totalRecords: int,
     *     totalPages: int,
     *     rows: list<array<string, mixed>>
     * }
     */
    private function emptyResult(GridRequest $gridRequest): array
    {
        return [
            'status'       => true,
            'page'         => max(1, $gridRequest->page),
            'limit'        => max(1, min($gridRequest->limit, 200)),
            'totalRecords' => 0,
            'totalPages'   => 1,
            'rows'         => [],
        ];
    }
}
