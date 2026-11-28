<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Repository\CronRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Session\Infrastructure\Handler\SessionLifecycleArchiver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use Exception;

/**
 * SQL persistence implementation of CronRepositoryInterface.
 *
 * @package App\Core\Cron\Infrastructure\Repository
 */
final readonly class SqlCronRepository implements CronRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private string $tablePrefix;

    /**
     * SqlCronRepository constructor.
     *
     * @param PDO         $pdo         PDO database connection instance.
     * @param string|null $tablePrefix Optional database table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /**
     * {@inheritdoc}
     */
    public function listActiveTasks(): array
    {
        $cronTable = $this->tablePrefix . 'mod_cron_records';
        $sql = sprintf(
            'SELECT `id`, `name`, `label`, `command_class`, `expression`, `timeout_seconds`, ' .
            '`is_running`, `last_run_at` FROM `%s` WHERE `is_active` = 1',
            $cronTable
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt === false) {
                return [];
            }
            $stmt->execute();
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[SqlCronRepository] listActiveTasks error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function lockTask(int $jobId): bool
    {
        $cronTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_cron_records');
        $sql = sprintf(
            'UPDATE %s SET `is_running` = 1, `last_run_at` = :now WHERE `id` = :id AND `is_running` = 0',
            $cronTable
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            $executed = $stmt->execute([
                ':now' => date(self::DATETIME_FORMAT),
                ':id'  => $jobId,
            ]);
            $locked = $executed && $stmt->rowCount() === 1;
            $stmt->closeCursor();

            return $locked;
        } catch (Exception $e) {
            error_log('[SqlCronRepository] lockTask error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function unlockTask(int $jobId, int $status, int $durationMs, ?string $nextRunAt = null): bool
    {
        $cronTable = $this->tablePrefix . 'mod_cron_records';
        $sql = sprintf(
            'UPDATE `%s` SET `is_running` = 0, `last_status` = :status, `last_duration_ms` = :duration, ' .
            '`next_run_at` = COALESCE(:next_run, `next_run_at`), `updated_at` = :now WHERE `id` = :id',
            $cronTable
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            return $stmt->execute([
                ':status'   => $status,
                ':duration' => $durationMs,
                ':next_run' => $nextRunAt,
                ':now'      => date(self::DATETIME_FORMAT),
                ':id'       => $jobId,
            ]);
        } catch (Exception $e) {
            error_log('[SqlCronRepository] unlockTask error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function logExecution(
        int $jobId,
        int $status,
        int $durationMs,
        int $memoryPeakBytes,
        ?string $outputLog,
        ?string $errorMessage
    ): bool {
        $logTable = $this->tablePrefix . 'logs_cron_records';
        $sql = sprintf(
            'INSERT INTO `%s` (`job_id`, `status`, `duration_ms`, `memory_peak_bytes`, `output_log`, ' .
            '`error_message`, `created_at`) ' .
            'VALUES (:job_id, :status, :duration_ms, :mem_peak, :output, :error, :now)',
            $logTable
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            return $stmt->execute([
                ':job_id'      => $jobId,
                ':status'      => $status,
                ':duration_ms' => $durationMs,
                ':mem_peak'    => $memoryPeakBytes,
                ':output'      => $outputLog,
                ':error'       => $errorMessage,
                ':now'         => date(self::DATETIME_FORMAT),
            ]);
        } catch (Exception $e) {
            error_log('[SqlCronRepository] logExecution error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function unlockTimedOutTask(int $jobId, int $elapsedSeconds, int $timeoutSeconds): bool
    {
        try {
            (new SqlCronMaintenanceRepository($this->pdo))->unlockTimedOutJob(
                $this->tablePrefix,
                $jobId,
                $elapsedSeconds,
                $timeoutSeconds
            );

            return true;
        } catch (Exception $e) {
            error_log('[SqlCronRepository] unlockTimedOutTask error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function cleanupLogs(int $retentionDays): int
    {
        $tableName = $this->tablePrefix . 'logs_cron_records';
        $cutoffDate = date('Y-m-d H:i:s', time() - (max(1, $retentionDays) * 86400));

        try {
            $sql = sprintf('DELETE FROM `%s` WHERE `created_at` < :cutoff', $tableName);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':cutoff' => $cutoffDate]);
            return (int) $stmt->rowCount();
        } catch (\PDOException $e) {
            error_log('[SqlCronRepository] cleanupLogs error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function cleanupExpiredSessions(int $lifetimeSeconds): int
    {
        $tableName = $this->tablePrefix . 'mod_user_sessions';
        $cutoff = time() - max(60, $lifetimeSeconds);

        try {
            $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
            $res = SessionLifecycleArchiver::archiveExpired($this->pdo, $tableName, $cutoff, 43200, $isSqlite);

            return $res !== false ? $res : 0;
        } catch (\PDOException $e) {
            error_log('[SqlCronRepository] cleanupExpiredSessions error: ' . $e->getMessage());
            throw $e;
        }
    }
}
