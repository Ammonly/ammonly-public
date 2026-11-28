<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Repository\CronRepositoryInterface;
use App\Core\Cron\Infrastructure\Repository\SqlCronMaintenanceRepository;
use PDO;

/**
 * Cron Job Timeout Recovery Handler.
 *
 * Handles resetting execution state and recording timeout logs for stalled cron jobs.
 *
 * @package App\Core\Cron\Application\Service
 */
class CronTimeoutHandler
{
    /**
     * Unlocks a timed-out cron job and writes a failure log via a repository contract.
     */
    public static function unlockViaRepository(
        CronRepositoryInterface $repository,
        int $jobId,
        int $elapsedSeconds,
        int $timeoutSeconds
    ): bool {
        return $repository->unlockTimedOutTask($jobId, $elapsedSeconds, $timeoutSeconds);
    }

    /**
     * Unlocks a timed-out cron job and writes failure log.
     *
     * @param PDO    $pdo            Database connection.
     * @param string $tablePrefix    Table prefix.
     * @param int    $jobId          Cron job ID.
     * @param int    $elapsedSeconds Elapsed execution seconds.
     * @param int    $timeoutSeconds Configured timeout threshold.
     */
    public static function unlockJob(
        PDO $pdo,
        string $tablePrefix,
        int $jobId,
        int $elapsedSeconds,
        int $timeoutSeconds
    ): void {
        (new SqlCronMaintenanceRepository($pdo))->unlockTimedOutJob(
            $tablePrefix,
            $jobId,
            $elapsedSeconds,
            $timeoutSeconds
        );
    }
}
