<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Logs\SyncMonitor\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;

/**
 * Application service building the Synchronization Center dashboard view model
 * (KPI summary plus a bounded, paginated audit event stream).
 *
 * @package App\Modules\Panel\Logs\SyncMonitor\Application\Service
 */
final readonly class SyncMonitorDashboardService
{
    private const int MAX_PAGE_SIZE = 100;

    public function __construct(private SyncAuditRepositoryInterface $auditRepo)
    {
    }

    /**
     * Builds the dashboard view model for the requested page; page and size are clamped to safe bounds.
     *
     * @return array{
     *     kpi: array<string, mixed>,
     *     events: array<array-key, mixed>,
     *     paginator: array{current_page: int, page_size: int, total_items: int, total_pages: int}
     * }
     */
    public function buildDashboard(int $page, int $pageSize): array
    {
        $paginator = $this->auditRepo->createEventsPaginator(
            max(1, $page),
            max(1, min(self::MAX_PAGE_SIZE, $pageSize))
        );

        return [
            'kpi'       => $this->auditRepo->getKpiSummary(),
            'events'    => iterator_to_array($paginator->read()),
            'paginator' => [
                'current_page' => $paginator->getCurrentPage(),
                'page_size'    => $paginator->getPageSize(),
                'total_items'  => $paginator->getTotalItems(),
                'total_pages'  => $paginator->getTotalPages(),
            ],
        ];
    }
}
