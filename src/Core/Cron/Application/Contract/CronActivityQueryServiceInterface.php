<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for querying CRON task execution activity, metrics, and time series payloads.
 *
 * @package App\Core\Cron\Application\Contract
 */
interface CronActivityQueryServiceInterface
{
    /**
     * Computes complete activity summary, chart time series, and recent logs for a CRON task.
     *
     * @param int    $jobId     CRON task identifier.
     * @param string $range     Time range filter token (1h, 6h, 12h, 24h, 7d, 30d, all).
     * @param string $chartType Chart presentation type (bar, stacked_bar, line, area).
     * @return array<string, mixed>
     */
    public function getActivityPayload(int $jobId, string $range = '24h', string $chartType = 'bar'): array;
}
