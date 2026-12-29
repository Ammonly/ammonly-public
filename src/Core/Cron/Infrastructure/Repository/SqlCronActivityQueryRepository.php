<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Repository\CronActivityQueryRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * SQL query implementation loading CRON task metadata, KPI summaries, slot series, and recent logs.
 */
final readonly class SqlCronActivityQueryRepository implements CronActivityQueryRepositoryInterface
{
    private const array ALLOWED_PATTERNS = ['%Y-%m-%d', '%Y-%m-%d %H:%i', '%Y-%m-%d %H:00'];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    public function fetchTaskMetadata(int $jobId): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_cron_records');
        $sql = 'SELECT `id`, `name`, `label`, `expression`, `is_active`, `last_run_at`, `next_run_at` '
            . "FROM {$table} WHERE `id` = :id LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $jobId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : [];
        } catch (Exception $e) {
            error_log('[SqlCronActivityQueryRepository] fetchTaskMetadata failed: ' . $e->getMessage());

            return [];
        }
    }

    public function fetchSummaryRow(int $jobId, ?string $cutoff): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_cron_records');
        $sql = 'SELECT COUNT(*) AS total_runs, '
            . 'SUM(CASE WHEN `status` = 1 THEN 1 ELSE 0 END) AS success_runs, '
            . 'SUM(CASE WHEN `status` = 0 THEN 1 ELSE 0 END) AS fail_runs, '
            . 'COALESCE(AVG(`duration_ms`), 0) AS avg_duration_ms, '
            . 'COALESCE(MIN(`duration_ms`), 0) AS min_duration_ms, '
            . 'COALESCE(MAX(`duration_ms`), 0) AS max_duration_ms '
            . "FROM {$table} WHERE `job_id` = :job_id";
        $bindings = [':job_id' => $jobId];
        if ($cutoff !== null) {
            $sql .= ' AND `created_at` >= :cutoff';
            $bindings[':cutoff'] = $cutoff;
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : [];
        } catch (Exception $e) {
            error_log('[SqlCronActivityQueryRepository] fetchSummaryRow failed: ' . $e->getMessage());

            return [];
        }
    }

    public function fetchSlotAggregations(int $jobId, ?string $cutoff, string $dateFormatPattern): array
    {
        $format = in_array($dateFormatPattern, self::ALLOWED_PATTERNS, true)
            ? $dateFormatPattern
            : '%Y-%m-%d %H:00';
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_cron_records');
        $sql = "SELECT DATE_FORMAT(`created_at`, '{$format}') AS slot_key, "
            . 'SUM(CASE WHEN `status` = 1 THEN 1 ELSE 0 END) AS success_count, '
            . 'SUM(CASE WHEN `status` = 0 THEN 1 ELSE 0 END) AS fail_count, '
            . 'COALESCE(AVG(`duration_ms`), 0) AS avg_duration '
            . "FROM {$table} WHERE `job_id` = :job_id";
        $bindings = [':job_id' => $jobId];
        if ($cutoff !== null) {
            $sql .= ' AND `created_at` >= :cutoff';
            $bindings[':cutoff'] = $cutoff;
        }
        $sql .= ' GROUP BY slot_key ORDER BY slot_key ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[SqlCronActivityQueryRepository] fetchSlotAggregations failed: ' . $e->getMessage());

            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $key = (string) ($row['slot_key'] ?? '');
            $result[$key] = [
                'success_count' => (int) ($row['success_count'] ?? 0),
                'fail_count'    => (int) ($row['fail_count'] ?? 0),
                'avg_duration'  => (float) ($row['avg_duration'] ?? 0),
            ];
        }

        return $result;
    }

    public function fetchRecentLogs(int $jobId, int $limit = 10): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_cron_records');
        $sql = 'SELECT `id`, `status`, `duration_ms`, `memory_peak_bytes`, `created_at`, `error_message` '
            . "FROM {$table} WHERE `job_id` = :job_id ORDER BY `id` DESC LIMIT :limit";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':job_id', $jobId, PDO::PARAM_INT);
            $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[SqlCronActivityQueryRepository] fetchRecentLogs failed: ' . $e->getMessage());

            return [];
        }
    }
}
