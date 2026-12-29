<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for CRON execution telemetry, KPI summaries, time-series buckets, and recent logs.
 */
interface CronActivityQueryRepositoryInterface
{
    /**
     * Fetches CRON job definition metadata (`id`, `name`, `label`, `expression`, `is_active`, timestamps).
     *
     * @return array<string, mixed>
     */
    public function fetchTaskMetadata(int $jobId): array;

    /**
     * Fetches aggregated execution KPI counters and duration bounds for `$jobId`.
     *
     * @return array<string, mixed>
     */
    public function fetchSummaryRow(int $jobId, ?string $cutoff): array;

    /**
     * Fetches time-bucketed execution counts and average durations grouped by `$dateFormatPattern`.
     *
     * @return array<string, array{success_count: int, fail_count: int, avg_duration: float}>
     */
    public function fetchSlotAggregations(int $jobId, ?string $cutoff, string $dateFormatPattern): array;

    /**
     * Fetches most recent execution log rows for `$jobId`.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchRecentLogs(int $jobId, int $limit = 10): array;
}
