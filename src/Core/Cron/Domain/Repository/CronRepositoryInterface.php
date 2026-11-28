<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for managing cron tasks and execution records.
 *
 * @package App\Core\Cron\Domain\Repository
 */
interface CronRepositoryInterface
{
    /**
     * Lists all active cron job definitions.
     *
     * @return list<array<string, mixed>> List of cron job records.
     */
    public function listActiveTasks(): array;

    /**
     * Locks a cron job for execution.
     *
     * @param int $jobId Cron task primary key.
     * @return bool True if successfully locked.
     */
    public function lockTask(int $jobId): bool;

    /**
     * Unlocks a cron job and records execution outcome.
     *
     * @param int         $jobId      Cron task primary key.
     * @param int         $status     Execution exit status (1 for success, 0 for failure).
     * @param int         $durationMs Duration in milliseconds.
     * @param string|null $nextRunAt  Optional next scheduled execution time.
     * @return bool True if successfully unlocked.
     */
    public function unlockTask(int $jobId, int $status, int $durationMs, ?string $nextRunAt = null): bool;

    /**
     * Logs an execution history record into cron audit log.
     *
     * @param int         $jobId           Cron task primary key.
     * @param int         $status          Execution status code.
     * @param int         $durationMs      Execution duration in ms.
     * @param int         $memoryPeakBytes Peak memory usage in bytes.
     * @param string|null $outputLog       Standard output log.
     * @param string|null $errorMessage    Optional error details.
     * @return bool True if log was saved.
     */
    public function logExecution(
        int $jobId,
        int $status,
        int $durationMs,
        int $memoryPeakBytes,
        ?string $outputLog,
        ?string $errorMessage
    ): bool;

    /**
     * Unlocks a timed-out cron job and writes a timeout failure execution log.
     *
     * @param int $jobId          Cron task primary key.
     * @param int $elapsedSeconds Elapsed runtime in seconds.
     * @param int $timeoutSeconds Configured timeout threshold in seconds.
     * @return bool True if successfully unlocked and logged.
     */
    public function unlockTimedOutTask(int $jobId, int $elapsedSeconds, int $timeoutSeconds): bool;

    /**
     * Deletes cron execution logs older than specified retention days.
     *
     * @param int $retentionDays Number of retention days.
     * @return int Number of deleted log rows.
     */
    public function cleanupLogs(int $retentionDays): int;

    /**
     * Cleans up expired user session records.
     *
     * @param int $lifetimeSeconds Session lifetime in seconds.
     * @return int Number of deleted session rows.
     */
    public function cleanupExpiredSessions(int $lifetimeSeconds): int;
}
