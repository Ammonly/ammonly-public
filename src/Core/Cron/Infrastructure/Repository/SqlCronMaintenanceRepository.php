<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;

/**
 * Infrastructure SQL repository for CRON job timeout recovery and execution log pruning.
 *
 * @package App\Core\Cron\Infrastructure\Repository
 */
final readonly class SqlCronMaintenanceRepository
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Unlocks a timed-out cron job and records a timeout failure log entry.
     */
    public function unlockTimedOutJob(
        string $tablePrefix,
        int $jobId,
        int $elapsedSeconds,
        int $timeoutSeconds
    ): void {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix');
        $cronTable = SqlIdentifierValidator::assertIdentifier($safePrefix . 'mod_cron_records', 'table');
        $logTable = SqlIdentifierValidator::assertIdentifier($safePrefix . 'logs_cron_records', 'table');
        $now = date(self::DATETIME_FORMAT);

        $updateSql = sprintf(
            'UPDATE `%s` SET `is_running` = 0, `last_status` = 0, `updated_at` = :now WHERE `id` = :id',
            $cronTable
        );
        $updateStmt = $this->pdo->prepare($updateSql);
        $updateStmt->execute([
            ':now' => $now,
            ':id'  => $jobId,
        ]);

        $logSql = sprintf(
            'INSERT INTO `%s` (`job_id`, `status`, `duration_ms`, `memory_peak_bytes`, '
            . '`error_message`, `created_at`) VALUES (:job_id, 0, :duration_ms, 0, :error_msg, :now)',
            $logTable
        );
        $logStmt = $this->pdo->prepare($logSql);
        $logStmt->execute([
            ':job_id'      => $jobId,
            ':duration_ms' => $elapsedSeconds * 1000,
            ':error_msg'   => sprintf(
                'Job execution timed out after %d seconds (limit: %d)',
                $elapsedSeconds,
                $timeoutSeconds
            ),
            ':now'         => $now,
        ]);
    }

    /**
     * Deletes cron execution logs older than the specified cutoff timestamp.
     */
    public function deleteLogsOlderThan(string $tablePrefix, string $cutoffDate): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix');
        $tableName = SqlIdentifierValidator::assertIdentifier($safePrefix . 'logs_cron_records', 'table');
        $sql = sprintf('DELETE FROM `%s` WHERE `created_at` < :cutoff', $tableName);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cutoff' => $cutoffDate]);

        return $stmt->rowCount();
    }
}
