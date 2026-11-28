<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Synchronization Audit Repository Contract.
 *
 * Persists REST API communication events, durations, HTTP statuses, and JSON diffs.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface SyncAuditRepositoryInterface
{
    /**
     * Records a synchronization REST API audit log entry.
     *
     * @param array<string, mixed> $entry Audit event data dictionary.
     * @return int Created audit log ID.
     */
    public function log(array $entry): int;

    /**
     * Finds a specific synchronization audit event by its primary key ID.
     *
     * @param int $id
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array;

    /**
     * Retrieves recent synchronization events for live monitor stream.
     *
     * @param int $limit Number of recent entries to fetch.
     * @return list<array<string, mixed>>
     */
    public function findRecentEvents(int $limit = 50): array;

    /**
     * Creates an OffsetPaginator for audit events stream using Yii3 Data Reader.
     *
     * @param int $page     Current page number (1-based).
     * @param int $pageSize Items per page.
     * @return \Yiisoft\Data\Paginator\OffsetPaginator
     */
    public function createEventsPaginator(int $page = 1, int $pageSize = 20): \Yiisoft\Data\Paginator\OffsetPaginator;

    /**
     * Retrieves aggregated KPI statistics for Sync Monitor dashboard.
     *
     * @return array<string, mixed> Counts of 2xx, 4xx/5xx, avg latency ms, pending queue.
     */
    public function getKpiSummary(): array;
}
