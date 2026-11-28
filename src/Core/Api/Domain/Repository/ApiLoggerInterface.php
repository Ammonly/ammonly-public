<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiLogDetail;
use App\Core\Api\Domain\Model\ApiLogEntry;

/**
 * API Request Logger Repository Interface.
 *
 * Defines persistence contract for API access logs and performance metrics (NIST AU-3 / AU-9).
 *
 * @package App\Core\Api\Domain\Repository
 */
interface ApiLoggerInterface
{
    /**
     * Records an API request entry and optional payload details.
     *
     * @param ApiLogEntry       $entry  Request metadata value object.
     * @param ApiLogDetail|null $detail Optional payload and exception dump.
     * @return void
     */
    public function logRequest(ApiLogEntry $entry, ?ApiLogDetail $detail = null): void;

    /**
     * Purges expired API logs based on retention policy.
     *
     * @param int $standardRetentionDays Days to keep normal (2xx/3xx fast) request logs.
     * @param int $errorRetentionDays    Days to keep error (4xx/5xx) and slow request logs.
     * @return int Total deleted records count.
     */
    public function purgeExpiredLogs(int $standardRetentionDays = 14, int $errorRetentionDays = 90): int;
}
